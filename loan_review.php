<?php
// loan_review.php — Treasurer Stage-1 Loan Review & Disbursement (UC-T3, BR-06, BR-10, BR-12)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$treasurer = require_role(['Treasurer', 'Administrator']);
$actorId   = (int) ($treasurer['member_id'] ?? $treasurer['user_id']);
$groupId   = current_group_id();

$rawInput = json_decode(file_get_contents('php://input'), true);
$loanId   = (int)  ($rawInput['loan_id'] ?? $_POST['loan_id'] ?? 0);
$decision = trim(   $rawInput['decision'] ?? $_POST['decision'] ?? ''); // 'forward', 'reject', 'disburse'
$reason   = trim(   $rawInput['reason']   ?? $_POST['reason']   ?? '');

if ($loanId <= 0 || !in_array($decision, ['forward', 'reject', 'disburse'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Valid loan_id and decision (forward, reject, disburse) are required.']);
    exit;
}

try {
    $stmt = $pdo->prepare('SELECT * FROM loans WHERE loan_id = :lid AND group_id = :gid LIMIT 1');
    $stmt->execute([':lid' => $loanId, ':gid' => $groupId]);
    $loan = $stmt->fetch();

    if (!$loan) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Loan record not found in your Chama group.']);
        exit;
    }

    // BR-10: Anti-Self-Approval & Segregation of Duties
    if ((int) $loan['member_id'] === $actorId) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'BR-10 Violation: Officials cannot review, reject, or disburse their own loan.']);
        exit;
    }

    $pdo->beginTransaction();

    if ($decision === 'forward') {
        if ($loan['status'] !== 'Pending Treasurer') {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => "BR-06 Violation: Only 'Pending Treasurer' loans can be forwarded (Current: {$loan['status']})."]);
            exit;
        }

        $upd = $pdo->prepare(
            'UPDATE loans SET status = "Pending Chairperson", reviewed_by = :actor WHERE loan_id = :lid AND group_id = :gid'
        );
        $upd->execute([':actor' => $actorId, ':lid' => $loanId, ':gid' => $groupId]);

        log_audit($pdo, $actorId, $groupId, 'LOAN_STAGE1_VERIFIED', 'loans', $loanId, "Treasurer verified loan #{$loanId} and forwarded to Chairperson");
        queue_notification($pdo, $groupId, (int) $loan['member_id'], 'In-App', 'Loan Verified by Treasurer', "Your loan #{$loanId} passed Stage 1 review and is now awaiting Chairperson approval.");

        $msg = "Loan #{$loanId} verified and forwarded to Chairperson for final approval.";
    } elseif ($decision === 'reject') {
        if ($loan['status'] !== 'Pending Treasurer') {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => "Only 'Pending Treasurer' loans can be rejected here."]);
            exit;
        }

        $rejReason = $reason !== '' ? $reason : 'Rejected during Treasurer Stage 1 review.';
        $upd = $pdo->prepare(
            'UPDATE loans SET status = "Rejected", reviewed_by = :actor, rejection_reason = :reason WHERE loan_id = :lid AND group_id = :gid'
        );
        $upd->execute([':actor' => $actorId, ':reason' => $rejReason, ':lid' => $loanId, ':gid' => $groupId]);

        log_audit($pdo, $actorId, $groupId, 'LOAN_STAGE1_REJECTED', 'loans', $loanId, "Treasurer rejected loan #{$loanId}. Reason: {$rejReason}");
        queue_notification($pdo, $groupId, (int) $loan['member_id'], 'SMS', 'Loan Application Rejected', "Your loan #{$loanId} was rejected by the Treasurer. Reason: {$rejReason}");

        $msg = "Loan #{$loanId} has been rejected.";
    } else {
        // Disbursement: Approved -> Active
        if ($loan['status'] !== 'Approved') {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => "BR-06 Violation: Loan must be 'Approved' by Chairperson before disbursement (Current: {$loan['status']})."]);
            exit;
        }

        $months = (int) $loan['repayment_months'];
        $upd = $pdo->prepare(
            'UPDATE loans
             SET status = "Active", disbursed_by = :actor, disbursed_date = CURDATE(), due_date = DATE_ADD(CURDATE(), INTERVAL :months MONTH)
             WHERE loan_id = :lid AND group_id = :gid'
        );
        $upd->execute([':actor' => $actorId, ':months' => $months, ':lid' => $loanId, ':gid' => $groupId]);

        log_audit($pdo, $actorId, $groupId, 'LOAN_DISBURSED', 'loans', $loanId, "Disbursed KES {$loan['principal_amount']} for loan #{$loanId}");
        queue_notification($pdo, $groupId, (int) $loan['member_id'], 'SMS', 'Loan Disbursed', "KES " . number_format((float) $loan['principal_amount'], 2) . " for Loan #{$loanId} has been disbursed. Total payable: KES " . number_format((float) $loan['total_payable'], 2) . ".");

        $msg = "Loan #{$loanId} marked as Active (Disbursed).";
    }

    $pdo->commit();
    echo json_encode(['success' => true, 'message' => $msg]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Loan review error: ' . $e->getMessage()]);
}