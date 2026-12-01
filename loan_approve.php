<?php
// loan_approve.php — Chairperson Stage-2 Final Loan Approval (UC-C3, BR-06, BR-10, BR-12)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$chair   = require_role(['Chairperson', 'Administrator']);
$actorId = (int) ($chair['member_id'] ?? $chair['user_id']);
$groupId = current_group_id();

$rawInput = json_decode(file_get_contents('php://input'), true);
$loanId   = (int)  ($rawInput['loan_id']  ?? $_POST['loan_id']  ?? 0);
$decision = trim(   $rawInput['decision'] ?? $_POST['decision'] ?? ''); // 'approve' or 'reject'
$reason   = trim(   $rawInput['reason']   ?? $_POST['reason']   ?? '');

if ($loanId <= 0 || !in_array($decision, ['approve', 'reject'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Valid loan_id and decision (approve, reject) are required.']);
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

    // BR-10: Segregation of Duties & Anti-Self-Approval
    if ((int) $loan['member_id'] === $actorId) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'BR-10 Violation: Chairperson cannot approve or reject their own loan.']);
        exit;
    }

    if ($loan['status'] !== 'Pending Chairperson') {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => "BR-06 Violation: Loan must be 'Pending Chairperson' after Treasurer verification (Current: {$loan['status']})."]);
        exit;
    }

    $pdo->beginTransaction();

    if ($decision === 'approve') {
        $upd = $pdo->prepare(
            'UPDATE loans SET status = "Approved", approved_by = :actor WHERE loan_id = :lid AND group_id = :gid'
        );
        $upd->execute([':actor' => $actorId, ':lid' => $loanId, ':gid' => $groupId]);

        log_audit($pdo, $actorId, $groupId, 'LOAN_STAGE2_APPROVED', 'loans', $loanId, "Chairperson granted final approval for loan #{$loanId}");
        queue_notification($pdo, $groupId, (int) $loan['member_id'], 'SMS', 'Loan Approved', "Congratulations! Your loan #{$loanId} for KES " . number_format((float) $loan['principal_amount'], 2) . " has been approved by the Chairperson and awaits Treasurer disbursement.");

        $msg = "Loan #{$loanId} approved! Ready for Treasurer disbursement.";
    } else {
        $rejReason = $reason !== '' ? $reason : 'Declined by Chairperson at Stage 2 review.';
        $upd = $pdo->prepare(
            'UPDATE loans SET status = "Rejected", approved_by = :actor, rejection_reason = :reason WHERE loan_id = :lid AND group_id = :gid'
        );
        $upd->execute([':actor' => $actorId, ':reason' => $rejReason, ':lid' => $loanId, ':gid' => $groupId]);

        log_audit($pdo, $actorId, $groupId, 'LOAN_STAGE2_REJECTED', 'loans', $loanId, "Chairperson rejected loan #{$loanId}. Reason: {$rejReason}");
        queue_notification($pdo, $groupId, (int) $loan['member_id'], 'SMS', 'Loan Rejected by Chairperson', "Your loan #{$loanId} was rejected at final review. Reason: {$rejReason}");

        $msg = "Loan #{$loanId} rejected.";
    }

    $pdo->commit();
    echo json_encode(['success' => true, 'message' => $msg]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Loan approval error: ' . $e->getMessage()]);
}