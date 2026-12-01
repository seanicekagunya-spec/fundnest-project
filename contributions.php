<?php
// contributions.php — Treasurer Share Savings Entry & Immutable Reversal (UC-T2, UC-T4, BR-09, BR-12)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$official = require_role(['Treasurer', 'Administrator']);
$actorId  = (int) ($official['member_id'] ?? $official['user_id']);$groupId  = current_group_id();

$rawInput = json_decode(file_get_contents('php://input'), true);$action   = trim($rawInput['action'] ?? $_POST['action'] ?? 'record');

// 1. Record Manual Share Savings Contribution (UC-T2)
if ($action === 'record') {$targetMemberId = (int)   ($rawInput['member_id']      ?? $rawInput['user_id'] ?? $_POST['member_id'] ?? $_POST['user_id'] ?? 0);
    $amount         = (float) ($rawInput['amount']         ?? $_POST['amount']         ?? 0);$method         = trim($rawInput['payment_method']    ?? $_POST['payment_method'] ?? 'Cash');
    $ref            = trim($rawInput['reference_no']   ?? $_POST['reference_no']   ?? '');$date           = trim(    $rawInput['contribution_date'] ?? $_POST['contribution_date'] ?? date('Y-m-d'));

    if ($targetMemberId <= 0 \vert{}\vert{}$amount <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Please select a valid member and enter an amount greater than KES 0.']);
        exit;
    }

    $allowedMethods = ['Cash', 'M-Pesa Manual', 'M-Pesa STK'];
    if (!in_array($method, $allowedMethods, true)) {$method = 'Cash';
    }

    try {
        // Verify target member belongs to active Chama (BR-12)
        $memStmt = $pdo->prepare( 'SELECT m.full_name FROM memberships ms JOIN member m ON ms.member_id = m.member_id WHERE ms.group_id = :gid AND ms.member_id = :mid LIMIT 1' );$memStmt->execute([':gid' => $groupId, ':mid' =>$targetMemberId]);
        $member =$memStmt->fetch();

        if (!$member) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Selected member does not belong to your active Chama group.']);
            exit;
        }

        $receiptNo = 'RCP-' . date('Ymd') . '-' . random_int(1000, 9999);
        if ($ref === '') {$ref = 'CSH-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        }

        $pdo->beginTransaction();

        $ins =$pdo->prepare(
            'INSERT INTO contributions (group_id, member_id, recorded_by, receipt_no, amount, payment_method, reference_no, contribution_date, status)
             VALUES (:gid, :mid, :rec_by, :rcp, :amt, :method, :ref, :cdate, "Confirmed")'
        );
        $ins->execute([
            ':gid'    => $groupId,
            ':mid'    => $targetMemberId,
            ':rec_by' => $actorId,
            ':rcp'    => $receiptNo,
            ':amt'    => $amount,
            ':method' => $method,
            ':ref'    => $ref,
            ':cdate'  => $date ?: date('Y-m-d'),
        ]);
        $contribId = (int)$pdo->lastInsertId();

        log_audit($pdo,$actorId, $groupId, 'CONTRIBUTION_MANUAL_RECORDED', 'contributions',$contribId, "Recorded {$method} contribution of KES {$amount} for {$member['full_name']} ({$receiptNo})");
        queue_notification($pdo, $groupId,$targetMemberId, 'SMS', 'Contribution Receipt', "Confirmed: KES " . number_format($amount, 2) . " received via {$method}. Receipt: {$receiptNo}.");

        $pdo->commit();

        http_response_code(201);
        echo json_encode([
            'success' => true,
            'message' => "Recorded KES " . number_format($amount, 2) . " for {$member['full_name']} (Receipt: {$receiptNo}).",
        ]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {$pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Error recording contribution: ' . $e->getMessage()]);
    }
    exit;
}

// 2. Immutable Ledger Reversal (UC-T4, BR-09 — Never DELETE financial records)
if ($action === 'reverse') {
    $contribId = (int)  ($rawInput['contribution_id'] ?? $_POST['contribution_id'] ?? 0);$reason    = trim(   $rawInput['reason']          ?? $_POST['reason']          ?? '');

    if ($contribId <= 0 \vert{}\vert{}$reason === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Contribution ID and a mandatory reversal reason are required (BR-09).']);
        exit;
    }

    try {
        $stmt = $pdo->prepare('SELECT contribution_id, member_id, receipt_no, amount, status FROM contributions WHERE contribution_id = :cid AND group_id = :gid LIMIT 1');$stmt->execute([':cid' => $contribId, ':gid' =>$groupId]);
        $row =$stmt->fetch();

        if (!$row) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Contribution record not found in your group.']);
            exit;
        }

        if ($row['status'] === 'Reversed') {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'This contribution has already been reversed.']);
            exit;
        }

        $pdo->beginTransaction();

        $upd =$pdo->prepare(
            'UPDATE contributions
             SET status = "Reversed", reversal_reason = :reason, reversed_by = :actor
             WHERE contribution_id = :cid AND group_id = :gid'
        );
        $upd->execute([
            ':reason' => $reason,
            ':actor'  => $actorId,
            ':cid'    => $contribId,
            ':gid'    => $groupId,
        ]);

        log_audit($pdo,$actorId, $groupId, 'CONTRIBUTION_REVERSED', 'contributions',$contribId, "Reversed receipt {$row['receipt_no']} (KES {$row['amount']}). Reason: {$reason}");
        queue_notification($pdo, $groupId, (int)$row['member_id'], 'In-App', 'Contribution Reversed', "Receipt {$row['receipt_no']} (KES " . number_format((float) $row['amount'], 2) . ") was reversed. Reason: {$reason}");

        $pdo->commit();

        echo json_encode([
            'success' => true,
            'message' => "Receipt {$row['receipt_no']} marked as Reversed in the immutable ledger.",
        ]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {$pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Error reversing contribution: ' . $e->getMessage()]);
    }
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Invalid action specified.']);