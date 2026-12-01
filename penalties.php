<?php
// penalties.php — Treasurer Late Penalty Assessment (UC-T5, BR-02, BR-09, BR-12)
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

$rawInput       = json_decode(file_get_contents('php://input'), true);
$targetMemberId = (int)   ($rawInput['member_id'] ?? $rawInput['user_id'] ?? $_POST['member_id'] ?? $_POST['user_id'] ?? 0);
$amount         = (float) ($rawInput['amount']    ?? $_POST['amount']    ?? 0);
$reason         = trim(    $rawInput['reason']    ?? $_POST['reason']    ?? '');

if ($targetMemberId <= 0 || $amount <= 0 || $reason === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Select a member, enter a penalty amount, and state a reason.']);
    exit;
}

try {
    $memStmt = $pdo->prepare(
        'SELECT m.full_name FROM memberships ms JOIN member m ON ms.member_id = m.member_id WHERE ms.group_id = :gid AND ms.member_id = :mid LIMIT 1'
    );
    $memStmt->execute([':gid' => $groupId, ':mid' => $targetMemberId]);
    $member = $memStmt->fetch();

    if (!$member) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Member does not belong to your active Chama group.']);
        exit;
    }

    $pdo->beginTransaction();

    $ins = $pdo->prepare(
        'INSERT INTO penalties (group_id, member_id, issued_by, amount, reason, status)
         VALUES (:gid, :mid, :actor, :amt, :reason, "Unpaid")'
    );
    $ins->execute([
        ':gid'    => $groupId,
        ':mid'    => $targetMemberId,
        ':actor'  => $actorId,
        ':amt'    => $amount,
        ':reason' => $reason,
    ]);
    $penId = (int) $pdo->lastInsertId();

    log_audit($pdo, $actorId, $groupId, 'PENALTY_ISSUED', 'penalties', $penId, "Issued penalty of KES {$amount} to {$member['full_name']}. Reason: {$reason}");
    queue_notification($pdo, $groupId, $targetMemberId, 'SMS', 'Penalty Assessed', "A penalty of KES " . number_format($amount, 2) . " has been assessed on your account. Reason: {$reason}.");

    $pdo->commit();

    http_response_code(201);
    echo json_encode([
        'success' => true,
        'message' => "Penalty of KES " . number_format($amount, 2) . " assessed to {$member['full_name']}.",
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Penalty error: ' . $e->getMessage()]);
}