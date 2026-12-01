<?php
// welfare_manage.php — Treasurer Welfare Deposits, Stage-1 Verification & Payouts (UC-T6, BR-10, BR-12)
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
$action   = trim($rawInput['action'] ?? $_POST['action'] ?? '');

try {
    // 1. Record Manual Welfare Deposit (WLF-...)
    if ($action === 'deposit') {
        $targetMemberId = (int)   ($rawInput['member_id']      ?? $rawInput['user_id'] ?? $_POST['member_id'] ?? $_POST['user_id'] ?? 0);
        $amount         = (float) ($rawInput['amount']         ?? $_POST['amount']    ?? 0);
        $method         = trim($rawInput['payment_method']    ?? $_POST['payment_method'] ?? 'Cash');
        $ref            = trim(    $rawInput['reference_no']   ?? $_POST['reference_no']   ?? '');

        if ($targetMemberId <= 0 || $amount <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Select a member and enter a valid amount.']);
            exit;
        }

        $memStmt = $pdo->prepare('SELECT m.full_name FROM memberships ms JOIN member m ON ms.member_id = m.member_id WHERE ms.group_id = :gid AND ms.member_id = :mid LIMIT 1');
        $memStmt->execute([':gid' => $groupId, ':mid' => $targetMemberId]);
        $member = $memStmt->fetch();
        if (!$member) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Member does not belong to your active group.']);
            exit;
        }

        $receiptNo = 'WLF-' . date('Ymd') . '-' . random_int(1000, 9999);
        if ($ref === '') {
            $ref = 'WCSH-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        }

        $pdo->beginTransaction();

        $ins = $pdo->prepare(
            'INSERT INTO welfare_contributions (group_id, member_id, recorded_by, receipt_no, amount, payment_method, reference_no, contribution_date)
             VALUES (:gid, :mid, :actor, :rcp, :amt, :method, :ref, CURDATE())'
        );
        $ins->execute([
            ':gid'    => $groupId,
            ':mid'    => $targetMemberId,
            ':actor'  => $actorId,
            ':rcp'    => $receiptNo,
            ':amt'    => $amount,
            ':method' => in_array($method, ['Cash', 'M-Pesa Manual', 'M-Pesa STK'], true) ? $method : 'Cash',
            ':ref'    => $ref,
        ]);

        log_audit($pdo, $actorId, $groupId, 'WELFARE_DEPOSIT_MANUAL', 'welfare_contributions', (int) $pdo->lastInsertId(), "Recorded manual welfare deposit of KES {$amount} for {$member['full_name']} ({$receiptNo})");
        queue_notification($pdo, $groupId, $targetMemberId, 'SMS', 'Welfare Deposit Receipt', "Confirmed: KES " . number_format($amount, 2) . " received for My Welfare. Receipt: {$receiptNo}.");

        $pdo->commit();
        echo json_encode(['success' => true, 'message' => "Welfare deposit recorded for {$member['full_name']} ({$receiptNo})."]);
        exit;
    }

    // 2. Stage-1 Verification or Payout Disbursement of Welfare Claim
    if (in_array($action, ['verify', 'reject', 'disburse'], true)) {
        $claimId = (int) ($rawInput['claim_id'] ?? $_POST['claim_id'] ?? 0);
        if ($claimId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Valid claim_id is required.']);
            exit;
        }

        $cStmt = $pdo->prepare('SELECT * FROM welfare_claims WHERE claim_id = :cid AND group_id = :gid LIMIT 1');
        $cStmt->execute([':cid' => $claimId, ':gid' => $groupId]);
        $claim = $cStmt->fetch();

        if (!$claim) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Welfare claim not found in your group.']);
            exit;
        }

        // BR-10: Block self-verification or self-disbursement
        if ((int) $claim['member_id'] === $actorId) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'BR-10 Violation: Treasurer cannot verify or disburse their own welfare claim.']);
            exit;
        }

        $pdo->beginTransaction();

        if ($action === 'verify') {
            if ($claim['status'] !== 'Pending Treasurer') {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => "Claim must be in 'Pending Treasurer' status (Current: {$claim['status']})."]);
                exit;
            }
            $upd = $pdo->prepare('UPDATE welfare_claims SET status = "Pending Chairperson", verified_by = :actor WHERE claim_id = :cid');
            $upd->execute([':actor' => $actorId, ':cid' => $claimId]);

            log_audit($pdo, $actorId, $groupId, 'WELFARE_STAGE1_VERIFIED', 'welfare_claims', $claimId, "Treasurer verified welfare claim #{$claimId} and forwarded to Chairperson");
            $msg = "Welfare claim #{$claimId} verified and routed to Chairperson.";
        } elseif ($action === 'reject') {
            if ($claim['status'] !== 'Pending Treasurer') {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Only Pending Treasurer claims can be rejected here.']);
                exit;
            }
            $upd = $pdo->prepare('UPDATE welfare_claims SET status = "Rejected", verified_by = :actor WHERE claim_id = :cid');
            $upd->execute([':actor' => $actorId, ':cid' => $claimId]);

            log_audit($pdo, $actorId, $groupId, 'WELFARE_STAGE1_REJECTED', 'welfare_claims', $claimId, "Treasurer rejected welfare claim #{$claimId}");
            $msg = "Welfare claim #{$claimId} rejected.";
        } else {
            // Disburse Approved Claim
            if ($claim['status'] !== 'Approved') {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'Claim must be Approved by Chairperson before payout.']);
                exit;
            }
            $payoutAmt = (float) ($claim['approved_amount'] ?? $claim['requested_amount']);
            $upd = $pdo->prepare('UPDATE welfare_claims SET status = "Disbursed", payout_date = CURDATE() WHERE claim_id = :cid');
            $upd->execute([':cid' => $claimId]);

            log_audit($pdo, $actorId, $groupId, 'WELFARE_DISBURSED', 'welfare_claims', $claimId, "Disbursed KES {$payoutAmt} for welfare claim #{$claimId}");
            queue_notification($pdo, $groupId, (int) $claim['member_id'], 'SMS', 'Welfare Payout Disbursed', "Your {$claim['category']} welfare payout of KES " . number_format($payoutAmt, 2) . " (Claim #{$claimId}) has been disbursed.");
            $msg = "Welfare payout of KES " . number_format($payoutAmt, 2) . " disbursed for Claim #{$claimId}.";
        }

        $pdo->commit();
        echo json_encode(['success' => true, 'message' => $msg]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid action. Use deposit, verify, reject, or disburse.']);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Welfare manage error: ' . $e->getMessage()]);
}