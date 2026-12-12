<?php
/**
 * Booking Action API
 * POST /api/booking.php with an allowed role-specific booking action.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';
require_once __DIR__ . '/../includes/classes/BookingStateMachine.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteTravelService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteAccountabilityService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteSettlementService.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
require_once __DIR__ . '/../includes/phase5d_maintenance.php';
require_once __DIR__ . '/../includes/cancellation_maintenance.php';
require_once __DIR__ . '/../includes/booking_errors.php';

requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('Method Not Allowed. Use POST.');
}

$action    = $_POST['action'] ?? '';
$bookingId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]]);
$csrfToken = $_POST['csrf_token'] ?? '';

// Verify CSRF
if (!isValidCsrfToken($csrfToken)) {
    http_response_code(403); die('Invalid CSRF token.');
}
foreach (['action','reason','time','gps_failure_details','resolution_reason','redirect_to','delay_choice','ack_kind'] as $field) {
    if (isset($_POST[$field]) && !is_string($_POST[$field])) {
        http_response_code(400); die('Invalid booking request fields.');
    }
}
$arrivalRequestId = isset($_POST['request_id'])
    ? filter_var($_POST['request_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]])
    : 0;
if ($bookingId === false || $arrivalRequestId === false) {
    http_response_code(400); die('Invalid booking or arrival request ID.');
}

$pdo    = getDB();
$currentUser = getCurrentUser();
$userId = (int)$currentUser['id'];
$role = (string)$currentUser['role'];

if ($role === ROLE_WORKER && (empty($currentUser['email_verified_at']) || !$currentUser['is_verified']) && in_array($action, ['accept','decline','request_travel_readiness','start_travel','report_travel_eta','confirm_worker_arrival','mark_arrived','request_manual_arrival','start','complete','reschedule','accept_reschedule','reject_reschedule'], true)) {
    flash('error', 'Your account must be email-verified and approved before managing bookings.');
    redirect('/worker/dashboard.php');
}

// Load booking
try {
$stmt = $pdo->prepare('SELECT * FROM bookings WHERE id=?');
$stmt->execute([$bookingId]);
$booking = $stmt->fetch();

if (!$booking) {
    flash('error', 'Booking not found.');
    match($role) {
        ROLE_WORKER   => redirect('/worker/dashboard.php'),
        ROLE_CUSTOMER => redirect('/customer/history.php'),
        default       => redirect('/admin/bookings.php'),
    };
}

// Permission check
$caseActions = ['request_cancellation','request_early_termination','agree_cancellation',
    'dispute_cancellation','withdraw_cancellation','cancellation_statement'];
$allowedActions = match($role) {
    ROLE_CUSTOMER => array_merge(['cancel','confirm_travel_readiness','withdraw_travel_readiness','emergency_withdraw','choose_delay_remedy','confirm_customer_arrival','acknowledge_customer_safety','confirm_completion','dispute_completion','report_no_show','report_false_arrival','dispute_incident','propose_settlement','approve_settlement','reject_settlement','dispute_settlement','submit_specific_review','escalate_pending_ack','reschedule','accept_reschedule','reject_reschedule','approve_manual_arrival','reject_manual_arrival'], $caseActions),
    ROLE_WORKER   => array_merge(['accept','decline','cancel','request_travel_readiness','withdraw_travel_readiness','emergency_withdraw','report_travel_eta','confirm_worker_arrival','acknowledge_worker_safety','finish_work_day','submit_completion_report','report_no_show','dispute_incident','propose_settlement','approve_settlement','reject_settlement','dispute_settlement','submit_specific_review','escalate_pending_ack','start_travel','mark_arrived','request_manual_arrival','start','complete','reschedule','accept_reschedule','reject_reschedule'], $caseActions),
    ROLE_ADMIN    => ['cancel','complete','resolve_cancellation','emergency_withdraw','resolve_completion_dispute'],
    default       => [],
};

$usesLegacyStateMachine = $action !== 'reject'
    && BookingStateMachine::supports($action)
    && ($booking['booking_model'] ?? 'legacy_hourly') !== 'specific_quote';
if (!$usesLegacyStateMachine && !in_array($action, $allowedActions, true)) {
    flash('error','Action not permitted.'); redirectToDashboard();
}

// Guard: worker must own booking, customer must own booking
if (!$usesLegacyStateMachine) {
    if ($role === ROLE_WORKER && $booking['worker_id'] != $userId) { flash('error','Not your booking.'); redirect('/worker/dashboard.php'); }
    if ($role === ROLE_CUSTOMER && $booking['customer_id'] != $userId) { flash('error','Not your booking.'); redirect('/customer/history.php'); }
}

$legacyWorkerCancel = $role === ROLE_WORKER && $action === 'cancel' && !BookingCancellation::isGoverned($booking);
if ($legacyWorkerCancel && (empty($currentUser['email_verified_at']) || !$currentUser['is_verified'])) {
    flash('error', 'Your account must be email-verified and approved before managing bookings.');
    redirect('/worker/dashboard.php');
}

if ($action === 'escalate_pending_ack' && ($booking['booking_model'] ?? 'legacy_hourly') !== 'specific_quote') {
    try {
        phase5dEscalate($pdo, $bookingId, $userId, $role, (string)($_POST['ack_kind'] ?? ''));
        flash('success', 'Your request for administrator review was recorded. The cash acknowledgment remains open.');
    } catch (Throwable $e) {
        flash('error', bookingErrorResponse($e, 'action')['message']);
    }
    $redirectTarget = safeAuthRedirect($_POST['redirect_to'] ?? null, $role);
    if ($redirectTarget !== null) redirect($redirectTarget);
    redirect($role === ROLE_WORKER ? '/worker/dashboard.php?booking_id=' . $bookingId : '/customer/tracking.php?id=' . $bookingId);
}

if (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote') {
    $phase4aActions = ['request_travel_readiness','confirm_travel_readiness','withdraw_travel_readiness','start_travel','cancel','emergency_withdraw','report_travel_eta','choose_delay_remedy','confirm_worker_arrival','confirm_customer_arrival','acknowledge_customer_safety','acknowledge_worker_safety','start','finish_work_day','submit_completion_report','confirm_completion','dispute_completion','resolve_completion_dispute','report_no_show','report_false_arrival','dispute_incident','propose_settlement','approve_settlement','reject_settlement','dispute_settlement','submit_specific_review','escalate_pending_ack','reschedule','accept_reschedule','reject_reschedule','request_cancellation','request_early_termination','agree_cancellation','dispute_cancellation','withdraw_cancellation','cancellation_statement','resolve_cancellation'];
    if (!in_array($action, $phase4aActions, true)) {
        flash('error', 'Specific-service quotation bookings cannot use legacy booking lifecycle actions.');
        if (BookingPricing::specificQuoteEnabled($pdo)) {
            redirect('/quotation_requests.php?id=' . $bookingId);
        }
        match ($role) {
            ROLE_WORKER => redirect('/worker/dashboard.php'),
            ROLE_CUSTOMER => redirect('/customer/history.php'),
            default => redirect('/admin/bookings.php'),
        };
    }
    $travelSvc = new SpecificQuoteTravelService($pdo);
    $newStatus = null;
    try {
        switch ($action) {
            case 'request_travel_readiness':
                $travelSvc->requestReadiness(
                    $bookingId,
                    $_POST['estimated_travel_minutes'] ?? '',
                    is_string($_POST['travel_request_key'] ?? null) ? $_POST['travel_request_key'] : ''
                );
                flash('success', 'Customer readiness confirmation requested.');
                break;
            case 'confirm_travel_readiness':
                $authId = filter_var($_POST['auth_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($authId === false) {
                    throw new InvalidArgumentException('Travel readiness request not found.');
                }
                $travelSvc->confirmReadiness($bookingId, (int)$authId, ($_POST['recipient_ready'] ?? '') === '1');
                flash('success', 'Travel readiness confirmed. The worker can now depart.');
                break;
            case 'withdraw_travel_readiness':
                $travelSvc->withdrawReadiness($bookingId, (string)($_POST['reason'] ?? ''));
                flash('success', 'Travel readiness withdrawn.');
                break;
            case 'start_travel':
                $travelSvc->depart($bookingId);
                flash('success', 'Authorized departure recorded. Live travel tracking is active.');
                break;
            case 'cancel':
                $travelSvc->cancelBeforeDeparture($bookingId, (string)($_POST['reason'] ?? ''));
                flash('success', 'Booking cancelled before departure.');
                break;
            case 'emergency_withdraw':
                $travelSvc->emergencyWithdraw($bookingId, (string)($_POST['reason'] ?? ''));
                flash('success', 'Emergency / safety withdrawal recorded and booking cancelled.');
                break;
            case 'report_travel_eta':
                $travelSvc->reportEta($bookingId, $_POST['remaining_minutes'] ?? null);
                flash('success', 'Updated arrival estimate recorded for the customer.');
                break;
            case 'choose_delay_remedy':
                $choice = (string)($_POST['delay_choice'] ?? '');
                $travelSvc->chooseDelayRemedy($bookingId, $choice, (string)($_POST['reason'] ?? ''));
                flash('success', $choice === 'cancel' ? 'Penalty-free overdue arrival cancellation recorded.' : 'Your delay choice was recorded and sent to the worker.');
                break;
            case 'confirm_worker_arrival':
                $arrival = $travelSvc->confirmWorkerArrival($bookingId, (string)($_POST['arrival_method'] ?? ''), (string)($_POST['reason'] ?? ''), (string)($_POST['gps_failure_details'] ?? ''));
                flash('success', $arrival === 'arrived' ? 'Mutual arrival verified. Live travel tracking ended.' : 'Your arrival was recorded; customer confirmation is still required.');
                break;
            case 'confirm_customer_arrival':
                $arrival = $travelSvc->confirmCustomerArrival($bookingId, ($_POST['recipient_checked'] ?? '') === '1');
                flash('success', $arrival === 'arrived' ? 'Mutual arrival verified. Live travel tracking ended.' : 'Your arrival confirmation was recorded; worker confirmation is still required.');
                break;
            case 'acknowledge_customer_safety':
                $safety = $travelSvc->acknowledgeCustomerSafety($bookingId, ($_POST['recipient_checked'] ?? '') === '1');
                flash('success', !empty($safety['safety_verified_at']) ? 'Mutual safety acknowledged. The worker may now start work.' : 'Your safety acknowledgment was recorded; worker acknowledgment is still required.');
                break;
            case 'acknowledge_worker_safety':
                $safety = $travelSvc->acknowledgeWorkerSafety($bookingId);
                flash('success', !empty($safety['safety_verified_at']) ? 'Mutual safety acknowledged. You may now start work.' : 'Your safety acknowledgment was recorded; customer acknowledgment is still required.');
                break;
            case 'start':
                $travelSvc->startWork($bookingId);
                flash('success', 'Work started on the agreed quotation services.');
                break;
            case 'finish_work_day':
                $travelSvc->finishWorkDay($bookingId,(int)($_POST['day_id']??0),is_string($_POST['progress_notes']??null)?$_POST['progress_notes']:'');
                flash('success','Progress saved. The next workday is scheduled.');
                break;
            case 'submit_completion_report':
                $rawOutcomes = is_array($_POST['service_outcomes'] ?? null) ? $_POST['service_outcomes'] : [];
                $proofImage = $_FILES['proof_image'] ?? null;
                $travelSvc->submitCompletionReport(
                    $bookingId,
                    $rawOutcomes,
                    (string)($_POST['completion_notes'] ?? ''),
                    $proofImage,
                    ($_POST['completion_details_version'] ?? '') === '1'
                );
                flash('success', 'Itemized completion report submitted. Customer confirmation is required.');
                break;
            case 'confirm_completion':
                $travelSvc->confirmCompletion($bookingId, ($_POST['recipient_checked'] ?? '') === '1');
                flash('success', 'Mutual job completion confirmed.');
                break;
            case 'dispute_completion':
                $travelSvc->disputeCompletion($bookingId, (string)($_POST['reason'] ?? ''));
                flash('success', 'Completion dispute recorded. An administrator has been notified.');
                break;
            case 'resolve_completion_dispute':
                $travelSvc->resolveCompletionDispute($bookingId, (string)($_POST['resolution_reason'] ?? ''));
                flash('success', 'Administrator completion review recorded. The original dispute remains on record.');
                break;
            case 'report_no_show':
                (new SpecificQuoteAccountabilityService($pdo))->reportNoShow($bookingId, (string)($_POST['reason'] ?? ''), ($_POST['recipient_consulted'] ?? '') === '1');
                flash('success', 'No-show allegation submitted for administrator review.');
                break;
            case 'report_false_arrival':
                (new SpecificQuoteAccountabilityService($pdo))->reportFalseArrival($bookingId, (string)($_POST['reason'] ?? ''), ($_POST['recipient_consulted'] ?? '') === '1');
                flash('success', 'False-arrival dispute submitted for administrator review.');
                break;
            case 'dispute_incident':
                $incidentId = filter_var($_POST['incident_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($incidentId === false) {
                    throw new InvalidArgumentException('Accountability incident not found.');
                }
                (new SpecificQuoteAccountabilityService($pdo))->disputeIncident((int)$incidentId, (string)($_POST['reason'] ?? ''));
                flash('success', 'Your explanation was submitted for administrator review.');
                break;
            case 'propose_settlement':
                $itemized = is_array($_POST['itemized'] ?? null) ? $_POST['itemized'] : [];
                (new SpecificQuoteSettlementService($pdo))->proposeSettlement($bookingId, $_POST['settlement_amount'] ?? '', (string)($_POST['settlement_type'] ?? 'partial'), (string)($_POST['reason'] ?? ''), $itemized);
                flash('success', 'Cash settlement proposal submitted for counterparty approval.');
                break;
            case 'approve_settlement':
                $settlementId = filter_var($_POST['settlement_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($settlementId === false) {
                    throw new InvalidArgumentException('Settlement proposal not found.');
                }
                (new SpecificQuoteSettlementService($pdo))->approveSettlement((int)$settlementId);
                flash('success', 'Cash settlement mutually approved.');
                break;
            case 'reject_settlement':
            case 'dispute_settlement':
                $settlementId = filter_var($_POST['settlement_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($settlementId === false) {
                    throw new InvalidArgumentException('Settlement proposal not found.');
                }
                (new SpecificQuoteSettlementService($pdo))->rejectOrDisputeSettlement((int)$settlementId, $action === 'dispute_settlement' ? 'disputed' : 'rejected', (string)($_POST['reason'] ?? ''));
                flash('success', $action === 'dispute_settlement' ? 'Settlement disputed for administrator review.' : 'Settlement proposal rejected.');
                break;
            case 'submit_specific_review':
                $rev = (new SpecificQuoteReviewService($pdo))->submitOrEditReview($bookingId, $_POST['rating'] ?? null, $_POST['comment'] ?? '');
                flash('success', (int)$rev['is_published'] === 1 ? 'Both reviews are now published and visible.' : 'Your review was saved privately until the counterparty submits or the 7-day deadline expires.');
                break;
            case 'escalate_pending_ack':
                phase5dEscalate($pdo, $bookingId, $userId, $role, (string)($_POST['ack_kind'] ?? ''));
                flash('success', 'Your request for administrator review was recorded. The pending acknowledgment remains open.');
                break;
            case 'reschedule':
                $proposedTime = '';
                if (is_string($_POST['date'] ?? null) && is_string($_POST['slot'] ?? null)
                    && in_array($_POST['slot'], AppointmentValidator::STANDARD_SLOTS, true)) {
                    $proposedTime = $_POST['date'] . ' ' . $_POST['slot'] . ':00';
                } else {
                    $proposedTime = $_POST['time'] ?? '';
                }
                if (is_string($proposedTime) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $proposedTime)) {
                    $proposedTime = str_replace('T', ' ', $proposedTime) . ':00';
                }
                if (!is_string($proposedTime)) throw new InvalidArgumentException('Choose a valid replacement appointment time.');
                (new BookingService($pdo, $userId, $role))->reschedule($booking, $proposedTime, $_POST);
                flash('success', 'Reschedule proposal sent. The original appointment and agreed pricing remain effective until accepted.');
                break;
            case 'accept_reschedule':
                $rescheduleResult = (new BookingService($pdo, $userId, $role))->acceptReschedule($booking);
                if ($rescheduleResult === 'proposal_expired') {
                    flash('error', 'The reschedule proposal expired. The original appointment and agreed pricing remain on record.');
                } else {
                    flash('success', 'The replacement appointment is confirmed. Agreed pricing remains unchanged.');
                }
                break;
            case 'reject_reschedule':
                $rescheduleResult = (new BookingService($pdo, $userId, $role))->rejectReschedule($booking);
                if ($rescheduleResult === 'overdue') {
                    flash('error', 'The proposal was rejected after the original appointment time. The booking remains on record for explicit follow-up.');
                } else {
                    flash('success', 'The proposal was rejected. The original appointment remains reserved and confirmed.');
                }
                break;
            case 'request_cancellation':
            case 'request_early_termination':
            case 'agree_cancellation':
            case 'dispute_cancellation':
            case 'withdraw_cancellation':
            case 'cancellation_statement':
            case 'resolve_cancellation':
                (new BookingService($pdo, $userId, $role))->changeCancellation($bookingId, $action, $_POST);
                if ($role === ROLE_ADMIN && $action === 'resolve_cancellation'
                    && BookingCancellation::installed($pdo) && BookingCancellation::isGoverned($booking) && !$pdo->inTransaction()) {
                    deliverBookingNotificationOutbox($pdo);
                }
                flash('success', 'Cancellation case updated.');
                break;
        }
    } catch (Throwable $e) {
        flash('error', bookingErrorResponse($e, 'action')['message']);
    }
    $redirectTarget = safeAuthRedirect($_POST['redirect_to'] ?? null, $role);
    if ($redirectTarget !== null) {
        redirect($redirectTarget);
    }
    redirect(match ($role) {
        ROLE_WORKER => '/worker/dashboard.php?booking_id=' . $bookingId,
        ROLE_CUSTOMER => '/customer/tracking.php?id=' . $bookingId,
        default => '/admin/bookings.php',
    });
}

$bookingService = new BookingService($pdo, $userId, $role);
$stateMachine = new BookingStateMachine($pdo, $userId, $role);
$newStatus = null;

    switch ($action) {
        case 'accept':
            $newStatus = $stateMachine->transition($bookingId, $action, $_POST);
            break;
        case 'decline':
            $reason = trim($_POST['reason'] ?? '');
            $newStatus = $stateMachine->transition($bookingId, $action, ['reason' => $reason]);
            break;
        case 'cancel':
            $newStatus = $stateMachine->transition($bookingId, $action, $_POST);
            break;
        case 'reschedule':
            $newStatus = $stateMachine->transition($bookingId, $action, $_POST);
            break;
        case 'accept_reschedule':
            $newStatus = $stateMachine->transition($bookingId, $action, $_POST);
            break;
        case 'reject_reschedule':
            $newStatus = $stateMachine->transition($bookingId, $action, $_POST);
            break;
        case 'start_travel':
            $newStatus = $stateMachine->transition($bookingId, $action, $_POST);
            break;
        case 'mark_arrived':
            $newStatus = $stateMachine->transition($bookingId, $action, $_POST);
            break;
        case 'request_manual_arrival':
            $newStatus = $bookingService->requestManualArrival(
                $bookingId,
                (string)($_POST['reason'] ?? ''),
                (string)($_POST['gps_failure_details'] ?? '')
            );
            break;
        case 'approve_manual_arrival':
            $transitionInput = $_POST;
            $transitionInput['request_id'] = $arrivalRequestId;
            $newStatus = $stateMachine->transition($bookingId, $action, $transitionInput);
            break;
        case 'reject_manual_arrival':
            $newStatus = $bookingService->resolveManualArrival(
                $bookingId,
                $arrivalRequestId,
                false,
                (string)($_POST['resolution_reason'] ?? '')
            );
            break;
        case 'start':
            $newStatus = $stateMachine->transition($bookingId, $action, $_POST);
            break;
        case 'complete':
            $newStatus = $stateMachine->transition($bookingId, $action, $_POST, $_FILES);
            break;
        default:
            $newStatus = $bookingService->changeCancellation((int)$bookingId, $action, $_POST);
            break;
    }

    if ($newStatus) {
        if ($role === ROLE_ADMIN && $action === 'cancel' && $newStatus === 'cancelled' && ($booking['status'] ?? '') !== 'cancelled') {
            $auditReason = trim((string)($_POST['reason'] ?? ''));
            recordAdminAudit(
                $pdo,
                $userId,
                'booking.cancelled',
                'booking',
                (int)$bookingId,
                $auditReason !== '' ? $auditReason : null,
                ['status' => (string)$booking['status']],
                ['status' => 'cancelled']
            );
        }
        if ($role === ROLE_ADMIN && in_array($action, ['cancel', 'resolve_cancellation'], true)
            && BookingCancellation::installed($pdo) && BookingCancellation::isGoverned($booking) && !$pdo->inTransaction()) {
            deliverBookingNotificationOutbox($pdo);
        }
        if (in_array($action, $caseActions, true) || $action === 'resolve_cancellation') {
            flash('success', 'Cancellation case updated.');
        } elseif ($newStatus === 'proposal_expired') {
            flash('error', 'The reschedule proposal expired. The original booking remains on record.');
        } elseif ($newStatus === 'manual_arrival_pending') {
            flash('success', 'Manual arrival request sent to the customer.');
        } elseif ($newStatus === 'manual_arrival_rejected') {
            flash('success', 'Manual arrival was not confirmed; work cannot start until the customer confirms.');
        } else {
            flash('success', 'Booking status updated to: ' . ucwords(str_replace('_', ' ', $newStatus)));
        }
    }
} catch (Throwable $e) {
    $message = $e instanceof BookingStateMachineException
        ? $e->publicMessage
        : bookingErrorResponse($e, 'action')['message'];
    flash('error', $message);
}

// Redirect back
$redirectTarget = safeAuthRedirect($_POST['redirect_to'] ?? null, $role);
if ($redirectTarget !== null) {
    redirect($redirectTarget);
}

match($role) {
    ROLE_WORKER   => redirect('/worker/dashboard.php?booking_id=' . $bookingId . '#activeJobHandoffSection'),
    ROLE_CUSTOMER => redirect('/customer/history.php'),
    default       => redirect('/admin/bookings.php'),
};
