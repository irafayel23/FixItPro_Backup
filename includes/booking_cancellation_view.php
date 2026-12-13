<?php
require_once __DIR__ . '/classes/BookingCancellation.php';

function cancellationCaseLabel(string $state): string
{
    return match ($state) {
        'pending_counterparty' => 'Waiting for the other participant',
        'pending_admin' => 'Administrator review',
        'cancelled' => 'Cancelled',
        'ended_early' => 'Ended early',
        'withdrawn' => 'Withdrawn',
        'rejected' => 'Rejected',
        'superseded' => 'Closed by a qualifying no-show report',
        default => 'Resolved',
    };
}

function renderBookingCancellation(PDO $pdo, array $booking, string $role, int $userId, ?array $case = null): void
{
    if (!BookingCancellation::isGoverned($booking)) return;
    if ($role !== 'admin' && (int)($booking[$role . '_id'] ?? 0) !== $userId) return;
    if (!$case) {
        $stmt = $pdo->prepare('SELECT * FROM booking_cancellation_cases WHERE booking_id=? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$booking['id']]);
        $case = $stmt->fetch() ?: null;
    }
    $waiting = ($case['state'] ?? '') === 'pending_counterparty';
    $reviewing = ($case['state'] ?? '') === 'pending_admin';
    $held = $waiting || $reviewing;
    $beforeDeadline = $waiting && $case['reply_due_at'] > BookingCancellation::now()->format('Y-m-d H:i:s.v');
    $early = ($case['case_type'] ?? '') === 'early_termination';
    $initiator = (int)($case['initiator_id'] ?? 0) === $userId;
    $actions = [];
    if ($role === 'admin' && $reviewing) {
        $actions['resolve_cancellation'] = 'Record decision';
    } elseif ($role !== 'admin') {
        if ($beforeDeadline && $initiator) $actions['withdraw_cancellation'] = 'Withdraw request';
        if ($beforeDeadline && !$initiator) {
            $actions['agree_cancellation'] = 'Agree to cancel';
            $actions['dispute_cancellation'] = 'Dispute and request review';
        }
        if ($reviewing) $actions['cancellation_statement'] = 'Add a statement';
        if (!$held) {
            $status = $booking['status'];
            if ($status === 'in_progress') $actions['request_early_termination'] = 'Report that work stopped early';
            if (in_array($status,['accepted','arrived'],true) && BookingCancellation::afterTravel($booking)) {
                $actions['request_cancellation'] = 'Request cancellation';
            } elseif ($status === 'accepted' || ($role === 'customer' && in_array($status,['pending','reschedule_requested'],true))) {
                $actions['cancel'] = 'Cancel booking';
            }
        }
    }
    if (!$case && !$actions) return;
    $bookingId = (int)$booking['id'];
    $returnTo = match ($role) {
        'admin' => '/admin/complaints.php?tab=cancellations&case=' . (int)$case['id'],
        'worker' => '/worker/dashboard.php?booking_id=' . $bookingId . '#booking-cancellation-' . $bookingId,
        default => '/customer/history.php#booking-' . $bookingId,
    };
    $historyRequested = $role === 'admin' || ($case && filter_var($_GET['case_history'] ?? null, FILTER_VALIDATE_INT) === (int)$case['id']);
    $stateKey = (string)($case['resolution'] ?? ($case['state'] ?? ''));
    $statusTone = match ($stateKey) {
        'pending_counterparty', 'pending_admin' => 'warning',
        'cancelled', 'superseded' => 'danger',
        'ended_early' => 'info',
        default => 'neutral',
    };
    $actionVariant = static function (string $actionKey): string {
        return match ($actionKey) {
            'cancel', 'request_cancellation', 'dispute_cancellation', 'request_early_termination' => 'danger',
            'agree_cancellation' => 'secondary',
            'resolve_cancellation' => 'primary',
            default => 'outline',
        };
    };
    static $dialogSeq = 0;
    $panelTag = $case ? 'section' : 'div';
    ?>
    <<?= $panelTag ?> class="booking-cancellation-panel<?= $case ? ' has-case' : ' is-action-only' ?> booking-cancellation-panel--<?= e($role) ?>" id="booking-cancellation-<?= $bookingId ?>">
      <?php if ($case): ?>
      <div class="booking-cancellation-header">
        <div class="booking-cancellation-heading">
          <h3 class="booking-cancellation-title"><?= $early ? 'Early termination' : 'Booking cancellation' ?></h3>
          <span class="booking-cancellation-status booking-cancellation-status--<?= e($statusTone) ?>"><?= e(cancellationCaseLabel($stateKey)) ?></span>
        </div>
      </div>
        <?php if ($held): ?><p class="booking-cancellation-notice" role="status">The appointment remains reserved. Location sharing and job actions are paused during review.</p><?php endif; ?>
        <div class="booking-cancellation-meta">
          <p class="booking-cancellation-meta-item"><strong>Reason</strong> <span><?= e($case['reason'] ?: 'No reason provided') ?></span></p>
          <?php if ($case['is_late']): ?><p class="booking-cancellation-meta-item is-note">Late cancellation recorded. No cancellation fee applies.</p><?php endif; ?>
          <?php if ($beforeDeadline): ?><p class="booking-cancellation-meta-item is-deadline">Response due <?= e((new DateTimeImmutable($case['reply_due_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Manila'))->format('M j, Y g:i A')) ?> (Philippine time).</p><?php endif; ?>
          <?php if ($waiting && !$beforeDeadline): ?><p class="booking-cancellation-meta-item is-note">The response deadline passed. The case is waiting for scheduled administrator escalation.</p><?php endif; ?>
          <?php if ($early): ?>
            <p class="booking-cancellation-meta-item">Reported work duration <?= (int)$case['elapsed_seconds'] ?> seconds.<?php if ($case['reviewed_elapsed_seconds'] !== null): ?> Reviewed duration <?= (int)$case['reviewed_elapsed_seconds'] ?> seconds.<?php endif; ?></p>
            <p class="booking-cancellation-meta-item is-muted">Cash and materials entries are reported amounts for review. They do not change the booking bill.</p>
          <?php endif; ?>
        </div>
        <?php if (!$historyRequested):
          $historyUrl = $role === 'worker'
              ? '/worker/dashboard.php?' . http_build_query(['booking_id'=>$bookingId,'case_history'=>(int)$case['id']])
              : '/customer/history.php?' . http_build_query(['page'=>max(1,(int)($_GET['page'] ?? 1)), 'case_history'=>(int)$case['id']]);
          ?>
          <div class="booking-cancellation-history-row"><a class="booking-cancellation-history-link" href="<?= e(BASE_URL . $historyUrl . '#booking-cancellation-' . $bookingId) ?>">View case history</a></div>
        <?php else: ?>
        <details class="booking-cancellation-history" open>
          <summary class="booking-cancellation-history-toggle">Case history</summary>
          <?php
          $events = $pdo->prepare("SELECT action,actor_role,occurred_at,cash_reported,materials_reported,
              CASE WHEN ?='admin' OR actor_role<>'admin' THEN note ELSE '' END AS note
              FROM booking_cancellation_events WHERE case_id=? ORDER BY id");
          $events->execute([$role,$case['id']]);
          ?>
          <ol class="booking-cancellation-timeline">
          <?php foreach ($events as $event): ?>
            <li class="booking-cancellation-timeline-item">
              <div class="booking-cancellation-timeline-head">
                <strong><?= e(ucwords(str_replace('_',' ',$event['action']))) ?></strong>
                <span class="booking-cancellation-timeline-meta"><?= e(ucfirst($event['actor_role'])) ?> · <?= e($event['occurred_at']) ?> UTC</span>
              </div>
              <?php if ($event['note'] !== ''): ?><p class="booking-cancellation-timeline-note"><?= e($event['note']) ?></p><?php endif; ?>
              <?php if ($event['cash_reported'] !== null): ?><p class="booking-cancellation-timeline-amount">Cash reported ₱<?= e($event['cash_reported']) ?></p><?php endif; ?>
              <?php if ($event['materials_reported'] !== null): ?><p class="booking-cancellation-timeline-amount">Materials reported ₱<?= e($event['materials_reported']) ?></p><?php endif; ?>
            </li>
          <?php endforeach; ?>
          </ol>
        </details>
        <?php endif; ?>
      <?php endif; ?>
      <?php if ($actions): ?>
      <div class="booking-cancellation-actions">
      <?php foreach ($actions as $action => $label):
        $variant = $actionVariant($action);
        $dialogId = 'cancellationModal-' . $bookingId . '-' . preg_replace('/[^a-z0-9_-]/i', '-', $action) . '-' . (++$dialogSeq);
        $dialogTitleId = $dialogId . '-title';
        $requiresReason = match ($action) {
            'cancel' => ($booking['status'] === 'accepted' && BookingCancellation::late($booking, BookingCancellation::now())),
            'request_cancellation', 'dispute_cancellation', 'request_early_termination',
            'resolve_cancellation', 'cancellation_statement' => true,
            default => false,
        };
        ?>
        <button type="button" class="btn btn-sm booking-cancellation-trigger booking-cancellation-trigger--<?= e($variant) ?>" data-cancellation-modal-open="<?= e($dialogId) ?>"><?= e($label) ?></button>
        <dialog id="<?= e($dialogId) ?>" class="workflow-dialog booking-cancellation-dialog" aria-labelledby="<?= e($dialogTitleId) ?>">
          <div class="booking-cancellation-dialog-shell">
            <header class="booking-cancellation-dialog-header">
              <div class="booking-cancellation-dialog-heading">
                <h4 id="<?= e($dialogTitleId) ?>" class="booking-cancellation-dialog-title"><?= e($label) ?></h4>
                <p class="booking-cancellation-dialog-subtitle">Booking #<?= $bookingId ?><?= $early ? ' · Early termination' : '' ?></p>
              </div>
              <button type="button" class="btn btn-ghost booking-cancellation-dialog-close" data-cancellation-dialog-close aria-label="Close <?= e($label) ?> dialog">&times;</button>
            </header>
            <form method="post" action="<?= BASE_URL ?>/api/booking.php" class="booking-cancellation-form booking-cancellation-dialog-body">
              <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
              <input type="hidden" name="id" value="<?= $bookingId ?>">
              <input type="hidden" name="action" value="<?= e($action) ?>">
              <input type="hidden" name="case_id" value="<?= (int)($case['id'] ?? 0) ?>">
              <input type="hidden" name="case_request_key" value="<?= bin2hex(random_bytes(16)) ?>">
              <input type="hidden" name="redirect_to" value="<?= e($returnTo) ?>">
              <?php if ($action === 'withdraw_cancellation'): ?>
                <p class="booking-cancellation-dialog-note">Withdraw your cancellation request for Booking #<?= $bookingId ?>? Your appointment remains active.</p>
              <?php elseif ($action === 'agree_cancellation'): ?>
                <p class="booking-cancellation-dialog-note">Confirm that you agree to cancel Booking #<?= $bookingId ?>.</p>
              <?php elseif ($action === 'cancel' && $booking['status'] !== 'accepted'): ?>
                <p class="booking-cancellation-dialog-note">Confirm cancellation for Booking #<?= $bookingId ?>. You may optionally share a brief reason below.</p>
              <?php endif; ?>
              <?php if ($action === 'resolve_cancellation'): ?>
                <label class="booking-cancellation-field">Decision
                  <select class="form-control" name="decision" required>
                    <option value="">Choose a decision</option>
                    <?php if ($early): ?><option value="ended_early">End the booking early</option>
                    <?php else: ?><option value="cancelled">Approve cancellation</option><option value="rejected">Reject and release the hold</option><?php endif; ?>
                  </select>
                </label>
                <?php if ($early): ?><label class="booking-cancellation-field">Reviewed stop time (Philippine time, optional)<input class="form-control" type="datetime-local" name="reviewed_stop"></label><?php endif; ?>
              <?php endif; ?>
              <?php if (!in_array($action,['withdraw_cancellation','agree_cancellation'],true)): ?>
                <label class="booking-cancellation-field"><?= $action === 'resolve_cancellation' ? 'Decision rationale' : 'Reason or statement' ?>
                  <textarea class="form-control" name="reason" rows="3" maxlength="1000" <?= $requiresReason ? 'required' : '' ?>></textarea>
                </label>
              <?php endif; ?>
              <?php if ($action === 'request_early_termination'): ?>
                <label class="booking-cancellation-checkbox"><input type="checkbox" name="work_stopped" value="1" required> <span>I confirm work has stopped.</span></label>
              <?php endif; ?>
              <?php if ($action === 'request_early_termination' || ($early && $action === 'cancellation_statement')): ?>
                <label class="booking-cancellation-field">Cash reported (₱, optional)<input class="form-control" type="number" name="cash_reported" min="0" max="99999999.99" step=".01"></label>
                <label class="booking-cancellation-field">Materials reported (₱, optional)<input class="form-control" type="number" name="materials_reported" min="0" max="99999999.99" step=".01"></label>
              <?php endif; ?>
              <footer class="booking-cancellation-form-actions booking-cancellation-dialog-footer">
                <button type="button" class="btn btn-outline btn-sm booking-cancellation-dismiss" data-cancellation-dialog-close><?= $action === 'cancel' ? 'Keep booking' : 'Cancel' ?></button>
                <button type="submit" class="btn btn-<?= e($variant) ?> btn-sm booking-cancellation-submit"><?= e($label) ?></button>
              </footer>
            </form>
          </div>
        </dialog>
      <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </<?= $panelTag ?>>
    <?php
}

/** Render an accessible administrator cancellation trigger + modal following policy 2026-11-10-v1. */
function renderAdminCancelBookingDialog(array $booking, string $buttonLabel, string $returnTo, string $dialogIdPrefix = 'adminCancelModal'): void
{
    $bookingId = (int)$booking['id'];
    $dialogId = $dialogIdPrefix . '-' . $bookingId;
    $titleId = $dialogId . '-title';
    $statusLabel = ucwords(str_replace('_', ' ', (string)($booking['status'] ?? 'booking')));
    ?>
    <button type="button" class="btn btn-sm btn-danger" data-cancellation-modal-open="<?= e($dialogId) ?>"><?= e($buttonLabel) ?></button>
    <dialog id="<?= e($dialogId) ?>" class="workflow-dialog booking-cancellation-dialog" aria-labelledby="<?= e($titleId) ?>">
      <div class="booking-cancellation-dialog-shell">
        <header class="booking-cancellation-dialog-header">
          <div class="booking-cancellation-dialog-heading">
            <h4 id="<?= e($titleId) ?>" class="booking-cancellation-dialog-title"><?= e($buttonLabel) ?></h4>
            <p class="booking-cancellation-dialog-subtitle">Booking #<?= $bookingId ?> · <?= e($statusLabel) ?></p>
          </div>
          <button type="button" class="btn btn-ghost booking-cancellation-dialog-close" data-cancellation-dialog-close aria-label="Close cancellation dialog">&times;</button>
        </header>
        <form method="POST" action="<?= BASE_URL ?>/api/booking.php" class="booking-cancellation-form booking-cancellation-dialog-body">
          <input type="hidden" name="csrf_token" value="<?= e(csrf()) ?>">
          <input type="hidden" name="id" value="<?= $bookingId ?>">
          <input type="hidden" name="action" value="cancel">
          <input type="hidden" name="case_request_key" value="<?= bin2hex(random_bytes(16)) ?>">
          <input type="hidden" name="redirect_to" value="<?= e($returnTo) ?>">
          <p class="booking-cancellation-dialog-note">
            Cancelling Booking #<?= $bookingId ?> records an administrator cancellation event, preserves booking history, and notifies both the customer and worker.
          </p>
          <label class="booking-cancellation-field">
            Administrator cancellation reason (required)
            <textarea class="form-control" name="reason" rows="3" maxlength="1000" required placeholder="Document why this booking is being closed or cancelled after administrator review."></textarea>
          </label>
          <footer class="booking-cancellation-form-actions booking-cancellation-dialog-footer">
            <button type="button" class="btn btn-outline btn-sm booking-cancellation-dismiss" data-cancellation-dialog-close>Keep booking</button>
            <button type="submit" class="btn btn-secondary btn-sm booking-cancellation-submit" data-warning="true" data-confirm="Cancel Booking #<?= $bookingId ?> and notify both participants?">Confirm cancellation</button>
          </footer>
        </form>
      </div>
    </dialog>
    <?php
}
