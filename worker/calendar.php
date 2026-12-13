<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingPricing.php';
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';
requireLogin(ROLE_WORKER);
$user = getCurrentUser();
$pdo  = getDB();
$wp   = getCurrentWorkerProfile();

// ── Handle availability note save ──────────────────────────
$successMsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_availability') {
  verifyCsrf();
  $availableValue = (string)($_POST['available'] ?? '');
  if (!in_array($availableValue, ['0', '1'], true)) {
    http_response_code(400);
    exit('Invalid availability value.');
  }
  $newAvail = (int)$availableValue;
  require_once __DIR__ . '/../includes/worker_onboarding.php';
  if ($newAvail === 1 && ($msg = workerOnlineEligibilityNotice($pdo, $user, $wp)) !== null) {
    flash('error', $msg);
    redirect('/worker/calendar.php');
  }
  $pdo->prepare('UPDATE worker_profiles SET is_available=? WHERE user_id=?')->execute([$newAvail, $user['id']]);
  flash('success', $newAvail ? 'You are now Online — ready to receive bookings!' : 'You are now Offline.');
  redirect('/worker/calendar.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_schedule') {
    verifyCsrf();
    $note = trim($_POST['schedule_note'] ?? '');
    $pdo->prepare('UPDATE worker_profiles SET availability_note=? WHERE user_id=?')->execute([$note, $user['id']]);
    flash('success', 'Schedule note updated.');
    redirect('/worker/calendar.php');
}

  if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_worker_schedule') {
    verifyCsrf();
    $workingDays = array_values(array_unique(array_filter(array_map('intval', $_POST['working_days'] ?? []), fn($day) => $day >= 0 && $day <= 6)));
    $startTimes = $_POST['start_time'] ?? [];
    $endTimes = $_POST['end_time'] ?? [];
    $validSchedule = count($workingDays) > 0;
    foreach ($workingDays as $day) {
      $start = (string)($startTimes[$day] ?? '');
      $end = (string)($endTimes[$day] ?? '');
      if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end) || $start >= $end) {
        $validSchedule = false;
        break;
      }
    }
    if (!$validSchedule) {
      flash('error', 'Choose at least one working day and valid start/end hours.');
      redirect('/worker/calendar.php');
    }

    $pdo->beginTransaction();
    try {
      $profileLock = $pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
      $profileLock->execute([(int)$user['id']]);
      $lockedProfileId = (int)$profileLock->fetchColumn();
      if ($lockedProfileId <= 0) {
        throw new RuntimeException('Worker profile not found.');
      }

      $pendingExpiryHours = defined('BOOKING_REQUEST_EXPIRY_HOURS') ? BOOKING_REQUEST_EXPIRY_HOURS : 24;
      $futureBkStmt = $pdo->prepare(BookingWorkDays::intervals($pdo,"
        SELECT b.id, {workday_start} AS scheduled_at, b.estimated_duration_hours, {workday_minutes} AS estimated_duration_minutes
        FROM bookings b
        {workday_join} LEFT JOIN booking_quotations q ON q.id = b.accepted_quotation_id
        WHERE b.worker_id = ?
          AND {workday_start} >= NOW()
          AND (
            b.status IN ('accepted', 'arrived', 'in_progress', 'reschedule_requested', 'overdue')
            OR (b.status='pending' AND (
              (b.pending_expires_at IS NOT NULL AND b.pending_expires_at > NOW())
              OR (b.pending_expires_at IS NULL AND b.created_at > DATE_SUB(NOW(), INTERVAL ? HOUR))
            ))
          )
      ",'b'));
      $futureBkStmt->execute([(int)$user['id'], $pendingExpiryHours]);
      $futureBookings = $futureBkStmt->fetchAll();

      foreach ($futureBookings as $fb) {
        $fbTs = strtotime($fb['scheduled_at']);
        $day = (int)date('w', $fbTs);
        $fbStart = date('H:i', $fbTs);
        $fbEnd = date('H:i', $fbTs + (int)(BookingPricing::reservationHours($fb) * 3600));

        if (!in_array($day, $workingDays, true)) {
          throw new DomainException("Cannot update weekly hours: You have an active booking on " . date('M d, Y', $fbTs) . " (" . date('g:i A', $fbTs) . ") on a day being marked non-working. Please resolve or reschedule this appointment first.");
        }

        $newStart = (string)($startTimes[$day] ?? '08:00');
        $newEnd = (string)($endTimes[$day] ?? '22:00');
        if ($fbStart < $newStart || $fbTs + (int)(BookingPricing::reservationHours($fb) * 3600) > strtotime(date('Y-m-d', $fbTs) . ' ' . $newEnd . ':00')) {
          throw new DomainException("Cannot update weekly hours: Your active appointment on " . date('M d, Y', $fbTs) . " (" . date('g:i A', $fbTs) . ") falls outside your proposed working hours ({$newStart} - {$newEnd}). Please resolve or reschedule this appointment first.");
        }
      }

      $saveDay = $pdo->prepare('INSERT INTO worker_schedule (worker_id, weekday, is_working, start_time, end_time) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE is_working=VALUES(is_working), start_time=VALUES(start_time), end_time=VALUES(end_time)');
      for ($day = 0; $day <= 6; $day++) {
        $isWorking = in_array($day, $workingDays, true);
        $start = $isWorking ? $startTimes[$day] : '08:00';
        $end = $isWorking ? $endTimes[$day] : '22:00';
        $saveDay->execute([$lockedProfileId, $day, $isWorking ? 1 : 0, $start . ':00', $end . ':00']);
      }
      $pdo->commit();
      flash('success', 'Your weekly working hours were updated.');
    } catch (DomainException $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      flash('error', $exception->getMessage());
      redirect('/worker/calendar.php');
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $exception;
    }
    redirect('/worker/calendar.php');
  }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['add_schedule_exception', 'delete_schedule_exception'], true)) {
    verifyCsrf();
    if (!AppointmentValidator::scheduleExceptionsEnabled($pdo)) {
        throw new RuntimeException('Worker time-off support is unavailable until the flexible-scheduling migration is applied.');
    }

    $profileId = (int)$wp['id'];
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO system_jobs (job_key) VALUES ('booking-offer-scheduling') ON DUPLICATE KEY UPDATE job_key=VALUES(job_key)")->execute();
        $pdo->query("SELECT job_key FROM system_jobs WHERE job_key='booking-offer-scheduling' FOR UPDATE")->fetchColumn();
        $profileLock = $pdo->prepare('SELECT id FROM worker_profiles WHERE id=? AND user_id=? FOR UPDATE');
        $profileLock->execute([$profileId, (int)$user['id']]);
        if (!$profileLock->fetchColumn()) throw new RuntimeException('Worker profile not found.');

        if ($_POST['action'] === 'delete_schedule_exception') {
            $exceptionId = filter_var($_POST['exception_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$exceptionId) throw new InvalidArgumentException('Choose a valid unavailable period.');
            $delete = $pdo->prepare('DELETE FROM worker_schedule_exceptions WHERE id=? AND worker_id=?');
            $delete->execute([$exceptionId, $profileId]);
            if ($delete->rowCount() !== 1) throw new DomainException('Unavailable period was not found or has already changed.');
            flash('success', 'Unavailable period removed.');
        } else {
            $parseLocal = static function ($value, string $label): DateTimeImmutable {
                if (!is_string($value)) throw new InvalidArgumentException("Enter a valid $label.");
                $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone('Asia/Manila'));
                $errors = DateTimeImmutable::getLastErrors();
                if (!$date || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
                    || $date->format('Y-m-d\TH:i') !== $value) {
                    throw new InvalidArgumentException("Enter a valid $label.");
                }
                return $date;
            };
            $from = $parseLocal($_POST['unavailable_from'] ?? null, 'start time');
            $until = $parseLocal($_POST['unavailable_until'] ?? null, 'end time');
            $rawReason = $_POST['reason'] ?? null;
            if (!is_string($rawReason)) throw new InvalidArgumentException('Add a valid reason.');
            $reason = trim($rawReason);
            if ($from <= new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'))) {
                throw new InvalidArgumentException('Unavailable periods must begin in the future.');
            }
            if ($until <= $from) throw new InvalidArgumentException('End time must be after start time.');
            if ($reason === '' || mb_strlen($reason) > 200) throw new InvalidArgumentException('Add a reason of up to 200 characters.');

            $start = $from->format('Y-m-d H:i:s');
            $end = $until->format('Y-m-d H:i:s');
            $bookings = $pdo->prepare(BookingWorkDays::intervals($pdo,"SELECT b.id,b.status,{workday_start} AS scheduled_at,b.created_at,b.pending_expires_at,
                    b.estimated_duration_hours,b.travel_buffer_minutes,{workday_minutes} AS estimated_duration_minutes
                FROM bookings b
                {workday_join} LEFT JOIN booking_quotations q ON q.id=b.accepted_quotation_id
                WHERE b.worker_id=? AND b.status IN ('pending','accepted','arrived','in_progress','reschedule_requested','overdue')
                  AND {workday_start} >= DATE_SUB(?, INTERVAL 1 DAY)
                  AND {workday_start} <= DATE_ADD(?, INTERVAL 1 DAY)
                ORDER BY {workday_start} FOR UPDATE",'b'));
            $bookings->execute([(int)$user['id'], $start, $end]);
            foreach ($bookings->fetchAll(PDO::FETCH_ASSOC) as $booking) {
                if ($booking['status'] === 'pending' && AppointmentValidator::isPendingRequestExpired($booking)) continue;
                $bookingStart = strtotime((string)$booking['scheduled_at']);
                $bookingEnd = $bookingStart + BookingPricing::reservationMinutes($booking) * 60;
                $buffer = BookingPricing::travelBufferMinutes($booking) * 60;
                if (strtotime($start) < $bookingEnd + $buffer && $bookingStart < strtotime($end) + $buffer) {
                    throw new DomainException('This unavailable period overlaps an active booking or its travel buffer. Resolve or reschedule the booking first.');
                }
            }
            $pdo->prepare('INSERT INTO worker_schedule_exceptions (worker_id,unavailable_from,unavailable_until,reason) VALUES (?,?,?,?)')
                ->execute([$profileId, $start, $end, $reason]);
            flash('success', 'Unavailable period saved. New appointment suggestions will avoid this time.');
        }
        $pdo->commit();
    } catch (DomainException | InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('error', $exception->getMessage());
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    redirect('/worker/calendar.php');
}

  $scheduleStmt = $pdo->prepare('SELECT weekday, is_working, start_time, end_time FROM worker_schedule WHERE worker_id=? ORDER BY weekday');
  $scheduleStmt->execute([$wp['id']]);
  $scheduleRows = [];
  foreach ($scheduleStmt->fetchAll() as $row) $scheduleRows[(int)$row['weekday']] = $row;
  $dayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  $scheduleExceptionsEnabled = AppointmentValidator::scheduleExceptionsEnabled($pdo);
  $scheduleExceptions = [];
  if ($scheduleExceptionsEnabled) {
    $exceptionQuery = $pdo->prepare('SELECT id,unavailable_from,unavailable_until,reason FROM worker_schedule_exceptions WHERE worker_id=? AND unavailable_until>NOW() ORDER BY unavailable_from LIMIT 20');
    $exceptionQuery->execute([(int)$wp['id']]);
    $scheduleExceptions = $exceptionQuery->fetchAll(PDO::FETCH_ASSOC);
  }

// ── Fetch bookings for calendar ─────────────────────────────
$scopeSql = BookingPricing::serviceScopeSql('b', 'c');
$stmt = $pdo->prepare(BookingWorkDays::intervals($pdo,"
    SELECT b.id, b.booking_model, b.accepted_quotation_id,
           EXISTS(SELECT 1 FROM booking_quotations bq WHERE bq.booking_id = b.id) AS has_quotations,
           {workday_start} AS scheduled_at, b.estimated_duration_hours, {workday_minutes} AS estimated_duration_minutes, {workday_status} AS status, {$scopeSql} AS cat_name, u.name AS customer_name
    FROM bookings b
    LEFT JOIN categories c ON b.category_id = c.id
    {workday_join} LEFT JOIN booking_quotations q ON q.id = b.accepted_quotation_id
    JOIN users u ON b.customer_id = u.id
    WHERE b.worker_id = ? AND b.status IN ('pending', 'accepted', 'arrived', 'in_progress', 'completed', 'overdue', 'quotation_pending')
",'b',true));
$stmt->execute([$user['id']]);
$bookings = $stmt->fetchAll();

$events = [];
$quotesEnabled = BookingPricing::specificQuoteEnabled($pdo);
foreach ($bookings as $b) {
    $color = match($b['status']) {
      'pending', 'quotation_pending' => '#EA580C',
        'completed'  => '#10b981',
        'in_progress'=> '#f59e0b',
        'arrived'    => '#f59e0b',
        'accepted'   => '#3b82f6',
        default      => '#8b5cf6',
    };
    $eventUrl = (($b['booking_model'] ?? 'legacy_hourly') === 'specific_quote')
        ? BASE_URL . '/quotation_requests.php?id=' . (int)$b['id']
        : BASE_URL . '/worker/dashboard.php?booking_id=' . (int)$b['id'] . '#activeJobHandoffSection';
    $events[] = [
        'id'    => $b['id'],
        'title' => $b['cat_name'] . ' — ' . $b['customer_name'],
        'start' => date('Y-m-d\TH:i:s', strtotime($b['scheduled_at'])),
        'end' => date('Y-m-d\TH:i:s', strtotime($b['scheduled_at']) + (int)round(BookingPricing::reservationHours($b) * 3600)),
        'color' => $color,
        'url'   => $eventUrl,
    ];
}

$pageTitle = 'My Schedule';
$extraHead = '<link rel="stylesheet" href="' . e(BASE_URL) . '/assets/css/worker_phase3b.css?v=' . filemtime(__DIR__ . '/../assets/css/worker_phase3b.css') . '">';
$shellModule = BASE_URL . '/assets/js/shell_pages/worker_calendar.js?v=' . filemtime(__DIR__ . '/../assets/js/shell_pages/worker_calendar.js');
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header worker-page-header worker-schedule-header">
  <div>
    <h1>Schedule &amp; Availability</h1>
    <p>Review appointments and set your working hours and online status.</p>
  </div>
</div>

<?php if ($successMsg): ?><div class="alert alert-success"><?= e($successMsg) ?></div><?php endif; ?>
<?php $flash = getFlash('success'); if ($flash): ?><div class="alert alert-success"><?= e($flash) ?></div><?php endif; ?>
<?php $errorFlash = getFlash('error'); if ($errorFlash): ?><div class="alert alert-danger" role="alert"><?= e($errorFlash) ?></div><?php endif; ?>

<div class="calendar-layout worker-schedule-layout">

  <!-- ── Full Calendar ─────────────────────────────────── -->
  <div class="card calendar-card" aria-label="Appointments calendar">
    <div class="worker-cal-legend">
      <span class="worker-cal-legend-item"><span class="worker-cal-dot is-confirmed"></span> Confirmed</span>
      <span class="worker-cal-legend-item"><span class="worker-cal-dot is-pending"></span> Pending / Quotation</span>
      <span class="worker-cal-legend-item"><span class="worker-cal-dot is-progress"></span> Arrived / In Progress</span>
      <span class="worker-cal-legend-item"><span class="worker-cal-dot is-completed"></span> Completed</span>
    </div>
    <div id="calendar"></div>
  </div>

  <!-- ── Right Panel ───────────────────────────────────── -->
  <div class="worker-schedule-side" style="display:flex;flex-direction:column;gap:1.25rem">

    <!-- Availability Status Card -->
    <div class="card worker-availability-card">
      <h2 class="worker-section-title" style="margin-bottom:1rem;display:flex;align-items:center;gap:6px;"><?= svgIcon('radio', 18) ?> Availability Status</h2>
      <div style="display:flex;flex-direction:column;gap:.75rem">
        <div class="worker-availability-row <?= $wp['is_available'] ? 'is-online' : 'is-offline' ?>">
          <div>
            <div class="worker-availability-status <?= $wp['is_available'] ? 'worker-availability-text' : '' ?>">
              <span class="worker-availability-dot" aria-hidden="true"></span>
              <?= $wp['is_available'] ? 'Online' : 'Offline' ?>
            </div>
            <div class="worker-availability-sub">
              <?= $wp['is_available'] ? 'Discoverable; immediate requests depend on your bookings' : 'Discoverable at your saved service location' ?>
            </div>
          </div>
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="action" value="toggle_availability"><input type="hidden" name="available" value="<?= $wp['is_available'] ? 0 : 1 ?>">
            <button type="submit" class="btn btn-sm <?= $wp['is_available'] ? 'btn-danger' : 'btn-primary' ?>"><?= $wp['is_available'] ? 'Go Offline' : 'Go Online' ?></button>
          </form>
        </div>
      </div>
    </div>

    <div class="card working-hours-card">
      <h2 class="worker-section-title" style="margin-bottom:.4rem;display:flex;align-items:center;gap:6px;"><?= svgIcon('calendar', 18) ?> Working Days &amp; Hours</h2>
      <p style="font-size:.875rem;color:var(--text-muted);margin-bottom:.85rem">Evening visits run from 6 PM to 10 PM and must fit within your shift. Urgent requests require you to be online with at least one hour of notice.</p>
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="action" value="save_worker_schedule">
        <div class="schedule-list">
          <?php foreach ($dayNames as $day => $dayName):
            $row = $scheduleRows[$day] ?? ['is_working' => 1, 'start_time' => '08:00:00', 'end_time' => '22:00:00'];
            $isWorking = !empty($row['is_working']);
          ?>
          <div class="schedule-day-row <?= $isWorking ? '' : 'is-off' ?>" id="schedule-row-<?= $day ?>">
            <label class="schedule-day-label" title="<?= $dayName ?>">
              <input type="checkbox" name="working_days[]" value="<?= $day ?>" <?= $isWorking ? 'checked' : '' ?> onchange="this.closest('.schedule-day-row').classList.toggle('is-off', !this.checked)">
              <span><?= substr($dayName, 0, 3) ?></span>
            </label>
            <div class="schedule-day-times">
              <input aria-label="<?= $dayName ?> start time" type="time" name="start_time[<?= $day ?>]" value="<?= e(substr($row['start_time'], 0, 5)) ?>" class="schedule-time-picker" onclick="this.showPicker &amp;&amp; this.showPicker()" title="Click to choose start time">
              <span class="schedule-time-sep">–</span>
              <input aria-label="<?= $dayName ?> end time" type="time" name="end_time[<?= $day ?>]" value="<?= e(substr($row['end_time'], 0, 5)) ?>" class="schedule-time-picker" onclick="this.showPicker &amp;&amp; this.showPicker()" title="Click to choose end time">
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <button type="submit" class="btn btn-primary btn-full" style="margin-top:.85rem">Save Working Hours</button>
      </form>
    </div>

    <?php if ($scheduleExceptionsEnabled): ?>
    <section class="card worker-time-off-card" aria-labelledby="workerTimeOffTitle" style="padding:1.1rem">
      <h2 id="workerTimeOffTitle" class="worker-section-title" style="margin-bottom:.4rem"><?= svgIcon('calendar', 18) ?> Time Off &amp; Breaks</h2>
      <p style="font-size:.875rem;color:var(--text-muted);margin-bottom:.85rem">Add a temporary unavailable period. Existing active appointments cannot be displaced.</p>
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="action" value="add_schedule_exception">
        <label class="form-group" style="display:block">Unavailable from
          <input class="form-control" type="datetime-local" name="unavailable_from" required>
        </label>
        <label class="form-group" style="display:block">Unavailable until
          <input class="form-control" type="datetime-local" name="unavailable_until" required>
        </label>
        <label class="form-group" style="display:block">Reason
          <input class="form-control" type="text" name="reason" maxlength="200" required placeholder="Personal break, appointment, or time off">
        </label>
        <button type="submit" class="btn btn-primary btn-full">Save Unavailable Period</button>
      </form>
      <?php if ($scheduleExceptions): ?>
        <ul class="worker-schedule-exception-list" style="list-style:none;padding:0;margin:1rem 0 0">
          <?php foreach ($scheduleExceptions as $exception): ?>
            <li style="display:flex;justify-content:space-between;align-items:flex-start;gap:.75rem;padding:.75rem 0;border-top:1px solid var(--border)">
              <div>
                <strong><?= e($exception['reason']) ?></strong>
                <div style="font-size:.82rem;color:var(--text-secondary)">
                  <?= e(date('M j, Y g:i A', strtotime($exception['unavailable_from']))) ?> –
                  <?= e(date('M j, Y g:i A', strtotime($exception['unavailable_until']))) ?> (Asia/Manila)
                </div>
              </div>
              <form method="POST" style="margin:0;flex:0 0 auto">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="action" value="delete_schedule_exception">
                <input type="hidden" name="exception_id" value="<?= (int)$exception['id'] ?>">
                <button type="submit" class="btn btn-ghost btn-sm">Remove</button>
              </form>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="worker-cal-empty" style="margin:1rem 0 0">No upcoming unavailable periods.</p>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <!-- Schedule Note -->
    <details class="card worker-note-disclosure" data-motion-disclosure><summary><?= svgIcon('edit', 18) ?> Availability Note <span>Optional note shown on your profile</span></summary>
      <div class="motion-disclosure-shell">
      <p style="font-size:.875rem;color:var(--text-muted);margin-bottom:.875rem">Leave a note about your schedule or availability hours. Customers see this on your profile.</p>
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="action" value="save_schedule">
        <div class="note-preset-chips" style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:0.625rem;">
          <button type="button" class="note-preset-chip" onclick="document.getElementById('scheduleNoteText').value='Available Mon–Sat, 8:00 AM – 5:00 PM. Closed on Sundays.'">Mon–Sat 8–5</button>
          <button type="button" class="note-preset-chip" onclick="document.getElementById('scheduleNoteText').value='Available Monday to Friday, 8:00 AM – 5:00 PM. Weekends off.'">Weekdays 8–5</button>
          <button type="button" class="note-preset-chip" onclick="document.getElementById('scheduleNoteText').value='Open 7 days a week for scheduled and emergency repairs.'">7 Days a Week</button>
        </div>
        <label for="scheduleNoteText">Availability note</label>
        <textarea id="scheduleNoteText" name="schedule_note" class="form-control" rows="3"
                  placeholder="e.g. Available Mon–Sat, 8AM–6PM. Closed on holidays."
                  style="font-size:.875rem"><?= e($wp['availability_note'] ?? '') ?></textarea>
        <button type="submit" class="btn btn-primary btn-full mt-2" style="margin-top:.75rem">Save Note</button>
      </form>
      </div>
    </details>


  </div>
</div>

<script type="application/json" id="workerCalendarEvents"><?= json_encode($events, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

<!-- FullCalendar styles managed in assets/css/dashboard.css -->

<?php include __DIR__ . '/../includes/footer.php'; ?>
