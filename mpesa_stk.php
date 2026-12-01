<?php
// mpesa_stk.php — Simulated M-Pesa STK Push Deposit (UC-M2 & UC-M5)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$member   = require_login();
$memberId = (int) ($member['member_id'] ?? $member['user_id']);
$groupId  = current_group_id();

$rawInput = json_decode(file_get_contents('php://input'), true);
$amount   = (float) ($rawInput['amount']    ?? $_POST['amount']    ?? 0);
$outcome  = trim($rawInput['outcome']   ?? $_POST['outcome']   ?? 'Confirmed');
$fundType = trim($rawInput['fund_type'] ?? $_POST['fund_type'] ?? 'Savings'); // 'Savings' or 'Welfare'
$phone    = trim($rawInput['phone']     ?? $_POST['phone']     ?? $member['phone']);

if ($amount < 50) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Minimum M-Pesa STK deposit is KES 50.']);
    exit;
}

// Handle Simulated User Cancellation (Zero ledger changes per UC-M2)
if (strcasecmp($outcome, 'Cancelled') === 0) {
    log_audit($pdo, $memberId, $groupId, 'MPESA_STK_CANCELLED', 'contributions', null, "Cancelled M-Pesa STK push of KES {$amount} ({$fundType})");
    echo json_encode([
        'success'   => false,
        'cancelled' => true,
        'message'   => 'M-Pesa STK Push was cancelled by member. No ledger changes were made.',
    ]);
    exit;
}

// Generate unique M-Pesa transaction code (SJM...) and receipt number
$mpesaCode = 'SJM' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 7));

try {
    $pdo->beginTransaction();

    if ($fundType === 'Welfare') {
        $receiptNo = 'WLF-' . date('Ymd') . '-' . random_int(1000, 9999);
        $stmt = $pdo->prepare(
            'INSERT INTO welfare_contributions (group_id, member_id, recorded_by, receipt_no, amount, payment_method, reference_no, contribution_date)
             VALUES (:gid, :mid, :rec_by, :rcp, :amt, "M-Pesa STK", :ref, CURDATE())'
        );
        $stmt->execute([
            ':gid'    => $groupId,
            ':mid'    => $memberId,
            ':rec_by' => $memberId,
            ':rcp'    => $receiptNo,
            ':amt'    => $amount,
            ':ref'    => $mpesaCode,
        ]);
        $recordId = (int) $pdo->lastInsertId();

        log_audit($pdo, $memberId, $groupId, 'WELFARE_STK_DEPOSIT', 'welfare_contributions', $recordId, "Confirmed M-Pesa STK Welfare deposit of KES {$amount} (Ref: {$mpesaCode}, Receipt: {$receiptNo})");
        queue_notification($pdo, $groupId, $memberId, 'SMS', 'M-Pesa Welfare Receipt', "{$mpesaCode} Confirmed. KES " . number_format($amount, 2) . " received for My Welfare Kitty. Receipt: {$receiptNo}.");
    } else {
        $receiptNo = 'RCP-' . date('Ymd') . '-' . random_int(1000, 9999);
        $stmt = $pdo->prepare(
            'INSERT INTO contributions (group_id, member_id, recorded_by, receipt_no, amount, payment_method, reference_no, contribution_date, status)
             VALUES (:gid, :mid, :rec_by, :rcp, :amt, "M-Pesa STK", :ref, CURDATE(), "Confirmed")'
        );
        $stmt->execute([
            ':gid'    => $groupId,
            ':mid'    => $memberId,
            ':rec_by' => $memberId,
            ':rcp'    => $receiptNo,
            ':amt'    => $amount,
            ':ref'    => $mpesaCode,
        ]);
        $recordId = (int) $pdo->lastInsertId();

        log_audit($pdo, $memberId, $groupId, 'SAVINGS_STK_DEPOSIT', 'contributions', $recordId, "Confirmed M-Pesa STK Share Savings deposit of KES {$amount} (Ref: {$mpesaCode}, Receipt: {$receiptNo})");
        queue_notification($pdo, $groupId, $memberId, 'SMS', 'M-Pesa Savings Receipt', "{$mpesaCode} Confirmed. KES " . number_format($amount, 2) . " credited to your Share Savings. Receipt: {$receiptNo}.");
    }

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'message' => "{$mpesaCode} Confirmed! KES " . number_format($amount, 2) . " credited ({$receiptNo}).",
        'data'    => [
            'receipt_no' => $receiptNo,
            'mpesa_code' => $mpesaCode,
            'amount'     => $amount,
            'fund_type'  => $fundType,
            'phone'      => $phone,
        ],
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'M-Pesa STK processing error: ' . $e->getMessage()]);
}