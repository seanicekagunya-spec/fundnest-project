<?php
// merry_go_round.php — Member ROSCA Schedule & Receipt Confirmation (UC-M7, BR-12)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

$member   = require_login();
$memberId = (int) ($member['member_id'] ?? $member['user_id']);
$groupId  = current_group_id();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->prepare(
        'SELECT c.*, m.full_name AS beneficiary_name, m.phone AS beneficiary_phone
         FROM merry_go_round_cycles c
         JOIN member m ON c.beneficiary_member_id = m.member_id
         WHERE c.group_id = :gid
         ORDER BY c.round_number ASC'
    );
    $stmt->execute([':gid' => $groupId]);
    echo json_encode(['success' => true, 'cycles' => $stmt->fetchAll()]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$rawInput = json_decode(file_get_contents('php://input'), true);
$cycleId  = (int) ($rawInput['cycle_id'] ?? 0);

if ($cycleId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Valid cycle_id is required.']);
    exit;
}

try {
    $stmt = $pdo->prepare('SELECT * FROM merry_go_round_cycles WHERE cycle_id = :cid AND group_id = :gid LIMIT 1');
    $stmt->execute([':cid' => $cycleId, ':gid' => $groupId]);
    $cycle = $stmt->fetch();

    if (!$cycle || (int) $cycle['beneficiary_member_id'] !== $memberId) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Only the scheduled beneficiary can confirm receipt for this round.']);
        exit;
    }

    if ($cycle['status'] !== 'Paid Out') {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'Treasurer must trigger the pot payout before you can confirm receipt.']);
        exit;
    }

    log_audit($pdo, $memberId, $groupId, 'ROSCA_RECEIPT_CONFIRMED', 'merry_go_round_cycles', $cycleId, "{$member['full_name']} confirmed receipt of Round #{$cycle['round_number']} ROSCA pot (KES {$cycle['pot_amount']})");
    echo json_encode(['success' => true, 'message' => "Confirmed receipt of Round #{$cycle['round_number']} payout (KES " . number_format((float) $cycle['pot_amount'], 2) . ")."]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ROSCA error: ' . $e->getMessage()]);
}