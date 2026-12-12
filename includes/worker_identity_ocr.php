<?php
/** OCR is advisory. This module never changes worker verification decisions. */
require_once __DIR__ . '/worker_identity_precheck.php';

/**
 * Preprocess ID image for optimal OCR extraction:
 * 1. Correct EXIF orientation from mobile phone cameras.
 * 2. Proportional scale-down if oversized (>1800px) to maintain DPI while reducing memory.
 * 3. Grayscale normalization to eliminate color noise and contrast shadows.
 */
function workerIdentityPreprocessImage(string $path): ?string
{
    $info = @getimagesize($path);
    if (!is_array($info)) return null;
    $mime = $info['mime'] ?? '';
    if (!in_array($mime, ['image/jpeg', 'image/png'], true)) return null;

    $img = match($mime) {
        'image/jpeg' => @imagecreatefromjpeg($path),
        'image/png'  => @imagecreatefrompng($path),
        default      => null
    };
    if (!$img) return null;

    // 1. Correct mobile camera EXIF orientation
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($path);
        $orientation = (int)($exif['Orientation'] ?? 1);
        if ($orientation === 3) {
            $rotated = imagerotate($img, 180, 0);
            if ($rotated) { imagedestroy($img); $img = $rotated; }
        } elseif ($orientation === 6) {
            $rotated = imagerotate($img, -90, 0);
            if ($rotated) { imagedestroy($img); $img = $rotated; }
        } elseif ($orientation === 8) {
            $rotated = imagerotate($img, 90, 0);
            if ($rotated) { imagedestroy($img); $img = $rotated; }
        }
    }

    $w = imagesx($img);
    $h = imagesy($img);

    // 2. Bound dimensions to max 1800px width/height for fast execution and high text clarity
    $maxDim = 1800;
    if ($w > $maxDim || $h > $maxDim) {
        if ($w >= $h) {
            $newW = $maxDim;
            $newH = (int)round($h * ($maxDim / $w));
        } else {
            $newH = $maxDim;
            $newW = (int)round($w * ($maxDim / $h));
        }
        $scaled = imagescale($img, max(1, $newW), max(1, $newH), IMG_BILINEAR_FIXED);
        if ($scaled) {
            imagedestroy($img);
            $img = $scaled;
        }
    }

    // 3. Grayscale conversion for OCR text segmentation
    imagefilter($img, IMG_FILTER_GRAYSCALE);

    $privateDir = dirname(__DIR__) . '/storage/private/identity_prechecks';
    if (!is_dir($privateDir) && !@mkdir($privateDir, 0750, true)) {
        imagedestroy($img);
        return null;
    }
    if (!is_file($privateDir . '/.htaccess')) {
        @file_put_contents($privateDir . '/.htaccess', "Require all denied\nDeny from all\n");
    }
    $tmp = tempnam($privateDir, 'fx_ocr_');
    if (!$tmp) {
        imagedestroy($img);
        return null;
    }
    $written = imagepng($img, $tmp);
    imagedestroy($img);
    if (!$written) { @unlink($tmp); return null; }
    return $tmp;
}

/** Parse one Tesseract TSV pass, preserving spatial line groups and confidence. */
function workerIdentityParseTsv(string $output): array
{
    $words = [];
    $lines = [];
    $rows = preg_split('/\R/', $output) ?: [];
    foreach (array_slice($rows, 1) as $row) {
        $cols = str_getcsv($row, "\t");
        if (count($cols) < 12 || (int)$cols[0] !== 5 || (int)$cols[5] < 1) continue;
        $word = trim((string)$cols[11]);
        if ($word === '') continue;
        $conf = is_numeric($cols[10]) ? (float)$cols[10] : 0.0;
        $lineKey = implode(':', [(int)$cols[1], (int)$cols[2], (int)$cols[3], (int)$cols[4]]);
        $entry = ['text'=>$word,'confidence'=>$conf,'left'=>(int)$cols[6],
            'top'=>(int)$cols[7],'width'=>(int)$cols[8],'height'=>(int)$cols[9],
            'line'=>$lineKey];
        $words[] = $entry;
        $lines[$lineKey][] = $entry;
    }
    $textLines = [];
    foreach ($lines as $lineWords) {
        usort($lineWords, static fn(array $a,array $b): int => $a['left'] <=> $b['left']);
        $textLines[] = implode(' ', array_column($lineWords, 'text'));
    }
    $text = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', implode("\n", $textLines)) ?? '');
    return ['text'=>mb_substr($text, 0, 2000), 'words'=>array_slice($words, 0, 1200)];
}

/** Confidence and line coherence, deliberately excluding raw word count as a score. */
function workerIdentityOcrLayoutEvidence(array $result): array
{
    $words = array_values(array_filter($result['words'] ?? [],
        static fn($w): bool => is_array($w) && (float)($w['confidence'] ?? -1) >= 0));
    if (!$words) return ['confidence'=>0.0,'coherent_lines'=>0,'sufficient'=>false];
    $confidence = array_sum(array_column($words,'confidence')) / count($words);
    $lines = [];
    foreach ($words as $word) {
        if ((float)$word['confidence'] >= 60) $lines[(string)$word['line']] = ($lines[(string)$word['line']] ?? 0) + 1;
    }
    $coherent = count(array_filter($lines,static fn(int $count): bool => $count >= 2));
    return ['confidence'=>$confidence,'coherent_lines'=>$coherent,
        'sufficient'=>$confidence >= 70 && $coherent >= 2];
}

function workerIdentityOcrImage(string $relativePath, string $executable, int $timeoutSeconds = 15, array $options = []): array
{
    $overallStart = microtime(true);
    $validEngine = PHP_OS_FAMILY === 'Linux'
        ? $executable === '/usr/bin/tesseract' && is_executable($executable)
        : strtolower(pathinfo($executable, PATHINFO_EXTENSION)) === 'exe';
    if (!is_file($executable) || !$validEngine) {
        return ['status'=>'engine_unavailable','text'=>''];
    }

    // Resolve path: supports relative upload path or existing private absolute file
    $path = null;
    $cleanRel = str_replace('\\', '/', $relativePath);
    if (is_file($relativePath) && (str_contains($cleanRel, '/storage/private/') || str_contains($cleanRel, '/assets/uploads/verifications/'))) {
        $path = realpath($relativePath) ?: $relativePath;
    } else {
        try { $path = profileUploadFile($relativePath, 'verifications'); }
        catch (DomainException $error) { return ['status'=>'file_unavailable','text'=>'']; }
    }

    $size = filesize($path);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    $dimensions = @getimagesize($path);
    if ($size === false || $size < 1 || $size > MAX_UPLOAD_BYTES
        || !in_array($mime, ['image/jpeg','image/png'], true) || !is_array($dimensions)
        || $dimensions[0] < 1 || $dimensions[1] < 1
        || $dimensions[0] * $dimensions[1] > 25000000) {
        return ['status'=>'unsupported_image','text'=>''];
    }

    // Optional preprocessing: EXIF rotation + dimension normalization
    $targetPath = $path;
    $tempPreprocessed = null;
    $usePreprocessing = (bool)($options['preprocess'] ?? true);
    if ($usePreprocessing) {
        $tempPreprocessed = workerIdentityPreprocessImage($path);
        if ($tempPreprocessed !== null && is_file($tempPreprocessed)) {
            $targetPath = $tempPreprocessed;
        }
    }

    $psmMode = (string)($options['psm'] ?? '6');
    $pipes = [];
    // Pin OpenMP thread limit to 1 to eliminate thread contention, barrier stalls,
    // and priority inversion under Windows background scheduler execution.
    $env = array_merge($_ENV, ['OMP_THREAD_LIMIT' => '1']);
    try {
        // TSV is produced by the same recognition pass as plain text. Its word
        // boxes let the profile parser keep columns/rows together without a
        // second, potentially conflicting OCR pass.
        $process = @proc_open([$executable, $targetPath, 'stdout', '-l', 'eng', '--psm', $psmMode, 'tsv'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, dirname($executable), $env,
            ['bypass_shell'=>true]);
    } catch (Throwable $error) {
        if ($tempPreprocessed) @unlink($tempPreprocessed);
        return ['status'=>'engine_error','text'=>''];
    }
    if (!is_resource($process)) {
        if ($tempPreprocessed) @unlink($tempPreprocessed);
        return ['status'=>'engine_error','text'=>''];
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $output = '';
    $start = microtime(true);
    $status = 'engine_error';
    try {
        while (true) {
            $output .= (string)stream_get_contents($pipes[1]);
            // Read stderr to prevent a blocked child, but never store or log it.
            stream_get_contents($pipes[2]);
            if (strlen($output) > 65536) { $status='output_too_large'; proc_terminate($process); break; }
            $state = proc_get_status($process);
            // Process completion check must precede timeout check so that processes
            // completing at the deadline are properly captured.
            if (!$state['running']) {
                $status = ($state['exitcode'] === 0) ? 'ok' : 'engine_error';
                break;
            }
            if (microtime(true) - $start >= $timeoutSeconds) {
                $status = 'timeout';
                proc_terminate($process);
                break;
            }
            usleep(25000); // 25ms polling for responsive termination
        }
        $output .= (string)stream_get_contents($pipes[1]);
    } finally {
        fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
    }
    if ($status !== 'ok') {
        if ($tempPreprocessed) @unlink($tempPreprocessed);
        return ['status'=>$status,'text'=>''];
    }
    $parsed = workerIdentityParseTsv($output);
    $best = ['status'=>$parsed['text'] === '' ? 'unreadable' : 'ok'] + $parsed;
    $best['orientation_degrees'] = 0;
    $baseEvidence = workerIdentityOcrLayoutEvidence($best);
    // Only uncertain layouts without a usable EXIF orientation earn extra passes.
    $exifOrientation = 1;
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exifOrientation = (int)((@exif_read_data($path))['Orientation'] ?? 1);
    }
    if (($options['orientation_retry'] ?? true) && !$baseEvidence['sufficient']
        && $exifOrientation === 1 && $tempPreprocessed && is_file($tempPreprocessed)) {
        $privateDir = __DIR__ . '/../storage/private/identity_prechecks';
        if (is_dir($privateDir)) {
            $source = @imagecreatefrompng($tempPreprocessed);
            if ($source) {
                foreach ([90,270] as $degrees) {
                    $remaining = $timeoutSeconds - (microtime(true) - $overallStart);
                    if ($remaining < 3) break;
                    $rotated = @imagerotate($source,$degrees,0xFFFFFF);
                    if (!$rotated) continue;
                    $rotatedPath = tempnam($privateDir,'fx_ocr_rot_');
                    if ($rotatedPath === false) { imagedestroy($rotated); break; }
                    try {
                        if (@imagepng($rotated,$rotatedPath)) {
                            $candidate = workerIdentityOcrImage($rotatedPath,$executable,(int)max(2,floor($remaining)),
                                ['preprocess'=>false,'psm'=>$psmMode,'orientation_retry'=>false]);
                            $candidateEvidence = workerIdentityOcrLayoutEvidence($candidate);
                            if ($candidateEvidence['sufficient']
                                && $candidateEvidence['confidence'] >= $baseEvidence['confidence'] + 20
                                && $candidateEvidence['confidence'] > workerIdentityOcrLayoutEvidence($best)['confidence']) {
                                $best = $candidate;
                                $best['orientation_degrees'] = $degrees;
                            }
                        }
                    } finally {
                        imagedestroy($rotated);
                        @unlink($rotatedPath);
                    }
                }
                imagedestroy($source);
            }
        }
    }
    if ($tempPreprocessed) @unlink($tempPreprocessed);
    return $best;
}

function processWorkerIdentityOcr(PDO $pdo, int $workerProfileId, string $group, string $executable): array
{
    $query=$pdo->prepare("SELECT evidence_kind,file_path,status FROM worker_verifications
        WHERE worker_id=? AND submission_group=? ORDER BY id");
    $query->execute([$workerProfileId,$group]);
    $rows=$query->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows || count(array_filter($rows,static fn($row)=>$row['status']!=='pending'))>0)
        throw new DomainException('The identity submission is no longer pending.');
    $results=[];
    foreach ($rows as $row) {
        if ($row['evidence_kind']==='selfie') continue; // Never OCR or compare faces.
        if (!in_array($row['evidence_kind'],['front','back'],true) || isset($results[$row['evidence_kind']]))
            throw new DomainException('The identity submission is incomplete.');
        $results[$row['evidence_kind']]=workerIdentityOcrImage($row['file_path'],$executable);
    }
    if (!isset($results['front'])) throw new DomainException('The identity submission is incomplete.');
    $readable=count(array_filter($results,static fn($result)=>$result['status']==='ok'));
    $allUnreadable=count(array_filter($results,static fn($result)=>$result['status']==='unreadable'))===count($results);
    $hasEngineFailure=count(array_filter($results,static fn($result)=>in_array($result['status'],['timeout','engine_error','engine_unavailable','file_unavailable','output_too_large'],true))) > 0;

    // Check bounded retry attempts for transient engine failures
    $precheckQuery = $pdo->prepare("SELECT id FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=?");
    $precheckQuery->execute([$workerProfileId, $group]);
    $precheckId = (int)$precheckQuery->fetchColumn();
    $attempts = 0;
    if ($precheckId > 0) {
        $attemptStmt = $pdo->prepare("SELECT COUNT(*) FROM worker_identity_precheck_events WHERE precheck_id=? AND new_status='processing'");
        $attemptStmt->execute([$precheckId]);
        $attempts = (int)$attemptStmt->fetchColumn();
    }

    if ($hasEngineFailure && $attempts < 3) {
        // Transient engine failure: retain pending state for next scheduler retry (max 2 retries)
        $next = 'pending';
        $rec = 'none';
    } else {
        $next = $allUnreadable ? 'needs_resubmission' : 'ready_for_review';
        $rec = $allUnreadable ? 'resubmit' : 'review';
    }

    recordWorkerIdentityPrecheck($pdo,$workerProfileId,$group,$next,[
        'image_quality_results'=>['status'=>'not_checked'],
        'ocr_results'=>['engine'=>'tesseract','language'=>'eng','images'=>$results],
        'name_comparison'=>'not_checked',
        'possible_duplicate'=>null,
        'authenticity_status'=>'not_checked',
        'recommendation'=>$rec,
    ]);
    return ['state'=>$next,'readable_images'=>$readable];
}
