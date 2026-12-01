<?php
// repayments.php — Waterfall Loan Repayment Allocation (UC-T7, BR-07, BR-08, BR-12)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$member   = require_login();
$actorId  = (int) ($member['member_id'] ?? $member['user_id']);
$groupId  = current_group_id();

$rawInput  = json_decode(file_get_contents('php://input'), true);
$loanId    = (int)   ($rawInput['loan_id']      ?? $_POST['loan_id']      ?? 0);
$totalPaid = (float) ($rawInput['amount']       ?? $_POST['amount']       ?? 0);
$ref       = trim(    $rawInput['reference_no'] ?? $_POST['reference_no'] ?? '');

if ($loanId <= 0 || $totalPaid <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Valid loan_id and payment amount (> 0) are required.']);
    exit;
}

try {
    $lStmt = $pdo->prepare('SELECT * FROM loans WHERE loan_id = :lid AND group_id = :gid LIMIT 1');
    $lStmt->execute([':lid' => $loanId, ':gid' => $groupId]);
    $loan = $lStmt->fetch();

    if (!$loan) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Loan record not found in your Chama group.']);
        exit;
    }

    if (!in_array($loan['status'], ['Active', 'Overdue'], true)) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => "Repayments can only be posted to Active or Overdue loans (Current: {$loan['status']})."]);
        exit;
    }

    $borrowerId = (int) $loan['member_id'];

    // Members can only pay their own loans; Officials can post for any group member
    if ($member['role'] === 'Member' && $borrowerId !== $actorId) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'You can only submit repayments for your own active loan.']);
        exit;
    }

    $pdo->beginTransaction();

    // BR-07 Waterfall Allocation Step 1: Clear Unpaid Penalties First
    $penStmt = $pdo->prepare(
        'SELECT penalty_id, amount FROM penalties
         WHERE group_id = :gid AND member_id = :mid AND status = "Unpaid"
         ORDER BY penalty_id ASC'
    );
    $penStmt->execute([':gid' => $groupId, ':mid' => $borrowerId]);
    $unpaidPenalties = $penStmt->fetchAll();

    $remaining        = $totalPaid;
    $penaltyAllocated = 0.00;

    foreach ($unpaidPenalties as $pen) {
        if ($remaining <= 0) {
            break;
        }
        $penAmt = (float) $pen['amount'];
        if ($remaining >= $penAmt) {
            $pdo->prepare('UPDATE penalties SET status = "Paid", paid_date = CURDATE() WHERE penalty_id = :pid')
                ->execute([':pid' => $pen['penalty_id']]);
            $remaining        = round($remaining - $penAmt, 2);
            $penaltyAllocated = round($penaltyAllocated + $penAmt, 2);
        }
    }

    // BR-07 Waterfall Allocation Step 2: Apply Remainder to Loan Balance
    $loanAllocated = $remaining;
    $newAmountPaid = round((float) $loan['amount_paid'] + $loanAllocated, 2);
    $totalPayable  = (float) $loan['total_payable'];

    // BR-08: Auto-Transition to 'Cleared' once balance reaches zero
    $newStatus = ($newAmountPaid >= $totalPayable) ? 'Cleared' : $loan['status'];

    $updLoan = $pdo->prepare('UPDATE loans SET amount_paid = :paid, status = :st WHERE loan_id = :lid');
    $updLoan->execute([
        ':paid' => $newAmountPaid,
        ':st'   => $newStatus,
        ':lid'  => $loanId,
    ]);

    $receiptNo = 'REP-' . date('Ymd') . '-' . random_int(1000, 9999);
    if ($ref === '') {
        $ref = 'RPY-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    }

    $ins = $pdo->prepare(
        'INSERT INTO repayments (group_id, loan_id, member_id, recorded_by, receipt_no, total_paid, penalty_allocated, loan_allocated, reference_no, repayment_date)
         VALUES (:gid, :lid, :mid, :actor, :rcp, :tot, :pen_alloc, :loan_alloc, :ref, CURDATE())'
    );
    $ins->execute([
        ':gid'        => $groupId,
        ':lid'        => $loanId,
        ':mid'        => $borrowerId,
        ':actor'      => $actorId,
        ':rcp'        => $receiptNo,
        ':tot'        => $totalPaid,
        ':pen_alloc'  => $penaltyAllocated,
        ':loan_alloc' => $loanAllocated,
        ':ref'        => $ref,
    ]);

    $balLeft = max(0, round($totalPayable - $newAmountPaid, 2));
    log_audit($pdo, $actorId, $groupId, 'LOAN_REPAYMENT', 'repayments', (int) $pdo->lastInsertId(), "Posted repayment {$receiptNo} of KES {$totalPaid} on Loan #{$loanId} (Penalties: KES {$penaltyAllocated}, Loan: KES {$loanAllocated}, Status: {$newStatus})");
    queue_notification($pdo, $groupId, $borrowerId, 'SMS', 'Loan Repayment Receipt', "Receipt {$receiptNo}: KES " . number_format($totalPaid, 2) . " received for Loan #{$loanId}. Balance: KES " . number_format($balLeft, 2) . " ({$newStatus}).");

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'message' => "Repayment {$receiptNo} posted! Penalties cleared: KES " . number_format($penaltyAllocated, 2) . " | Applied to loan: KES " . number_format($loanAllocated, 2) . " | Loan Status: {$newStatus}.",
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Repayment error: ' . $e->getMessage()]);
}