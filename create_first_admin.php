<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth_workflows.php';

function readAdminField(string $label, bool $secret = false): string {
    fwrite(STDERR, $label . ': ');
    static $interactive;
    $interactive ??= stream_isatty(STDIN);
    $hide = $secret && $interactive;
    if ($hide) {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('exec')) {
            throw new RuntimeException('Provide the four input lines through a private pipe.');
        }
        exec('stty -echo', $output, $status);
        if ($status !== 0) {
            throw new RuntimeException('Cannot hide terminal input.');
        }
    }
    try {
        $value = fgets(STDIN);
        if ($value === false) {
            throw new RuntimeException('Input ended early.');
        }
        return $secret ? rtrim($value, "\r\n") : trim($value);
    } finally {
        if ($hide) {
            exec('stty echo');
            fwrite(STDERR, PHP_EOL);
        }
    }
}

try {
    $pdo = getDB();
    $hasAdmin = "SELECT 1 FROM users WHERE role = 'admin' LIMIT 1";
    if ($pdo->query($hasAdmin)->fetchColumn()) {
        throw new RuntimeException('An administrator already exists.');
    }
    $name = readAdminField('Name');
    $email = readAdminField('Email');
    if ($name === '' || mb_strlen($name) > 100 || strlen($email) > 150
        || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Enter a valid name and email.');
    }
    $password = readAdminField('Password', true);
    $error = newPasswordError($password);
    if ($error !== null || $password !== readAdminField('Confirm password', true)) {
        throw new RuntimeException($error ?? 'Passwords differ.');
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    unset($password);
    // Serialize competing bootstrap processes and check again after prompting.
    if ((int)$pdo->query("SELECT GET_LOCK('fixitpro_first_admin', 5)")->fetchColumn() !== 1) {
        throw new RuntimeException('Another administrator setup is running.');
    }
    try {
        if ($pdo->query($hasAdmin)->fetchColumn()) {
            throw new RuntimeException('An administrator already exists.');
        }
        $insert = $pdo->prepare("INSERT INTO users
            (name, email, password, role, is_active, is_verified, email_verified_at)
            VALUES (?, ?, ?, 'admin', 1, 1, NOW())");
        $insert->execute([$name, $email, $hash]);
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('fixitpro_first_admin')");
    }
    echo "Administrator created. Sign in with the configured email.\n";
} catch (Throwable $error) {
    $message = $error instanceof PDOException ? 'Check database setup and email uniqueness.' : $error->getMessage();
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
