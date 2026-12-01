<?php
// merry_go_round_manage.php — Treasurer ROSCA Cycle Management (UC-T8, BR-12)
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
$action   = trim($rawInput['action'] ?? 'generate');

try {
    if ($action === 'generate') {
        $perMemberContribution = (float) ($rawInput['per_member_amount'] ?? $rawInput['contribution_per_member'] ?? 1000);
        if ($perMemberContribution < 100) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Minimum per-member ROSCA contribution is KES 100.']);
            exit;
        }

        $memStmt = $pdo->prepare(
            'SELECT m.member_id, m.full_name
             FROM memberships ms JOIN member m ON ms.member_id = m.member_id
             WHERE ms.group_id = :gid AND ms.status = "active"
             ORDER BY ms.joined_at ASC, m.member_id ASC'
        );
        $memStmt->execute([':gid' => $groupId]);
        $activeMembers = $memStmt->fetchAll();

        if (count($activeMembers) < 2) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'At least 2 active Chama members are required to start a Merry-Go-Round cycle.']);
            exit;
        }

        $potAmount = round($perMemberContribution * count($activeMembers), 2);

        $pdo->beginTransaction();

        // Clear any unstarted Upcoming rounds before generating fresh rotation
        $pdo->prepare('DELETE FROM merry_go_round_cycles WHERE group_id = :gid AND status = "Upcoming"')->execute([':gid' => $groupId]);

        $maxStmt = $pdo->prepare('SELECT COALESCE(MAX(round_number), 0) AS max_r FROM merry_go_round_cycles WHERE group_id = :gid');
        $maxStmt->execute([':gid' => $groupId]);
        $startRound = (int) $maxStmt->fetch()['max_r'];

        $ins = $pdo->prepare(
            'INSERT INTO merry_go_round_cycles (group_id, round_number, beneficiary_member_id, pot_amount, payout_date, status)
             VALUES (:gid, :rnum, :mid, :pot, DATE_ADD(CURDATE(), INTERVAL :offset MONTH), :status)'
        );

        foreach ($activeMembers as $idx => $m) {
            $roundNum = $startRound + $idx + 1;
            $status   = ($idx === 0) ? 'Active' : 'Upcoming';
            $ins->execute([
                ':gid'    => $groupId,
                ':rnum'   => $roundNum,
                ':mid'    => $m['member_id'],
                ':pot'    => $potAmount,
                ':offset' => $idx,
                ':status' => $status,
            ]);
        }

        log_audit($pdo, $actorId, $groupId, 'ROSCA_CYCLE_GENERATED', 'merry_go_round_cycles', null, "Generated " . count($activeMembers) . "-round Merry-Go-Round cycle (Pot: KES {$potAmount})");
        $pdo->commit();

        http_response_code(201);
        echo json_encode([
            'success' => true,
            'message' => "Generated " . count($activeMembers) . " ROSCA rounds with pot of KES " . number_format($potAmount, 2) . " per round.",
        ]);
        exit;
    }

    if ($action === 'payout') {
        $cycleId = (int) ($rawInput['cycle_id'] ?? 0);
        $stmt = $pdo->prepare(
            'SELECT c.*, m.full_name
             FROM merry_go_round_cycles c
             JOIN member m ON c.beneficiary_member_id = m.member_id
             WHERE c.cycle_id = :cid AND c.group_id = :gid
             LIMIT 1'
        );
        $stmt->execute([':cid' => $cycleId, ':gid' => $groupId]);
        $cycle = $stmt->fetch();

        if (!$cycle) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'ROSCA round not found in your group.']);
            exit;
        }

        if ($cycle['status'] === 'Paid Out') {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'This ROSCA round has already been paid out.']);
            exit;
        }

        $pdo->beginTransaction();

        $pdo->prepare('UPDATE merry_go_round_cycles SET status = "Paid Out", payout_date = CURDATE() WHERE cycle_id = :cid')
            ->execute([':cid' => $cycleId]);

        // Advance the next Upcoming round to Active
        $nextStmt = $pdo->prepare(
            'SELECT cycle_id FROM merry_go_round_cycles WHERE group_id = :gid AND status = "Upcoming" ORDER BY round_number ASC LIMIT 1'
        );
        $nextStmt->execute([':gid' => $groupId]);
        $next = $nextStmt->fetch();
        if ($next) {
            $pdo->prepare('UPDATE merry_go_round_cycles SET status = "Active" WHERE cycle_id = :cid')->execute([':cid' => $next['cycle_id']]);
        }

        log_audit($pdo, $actorId, $groupId, 'ROSCA_PAYOUT', 'merry_go_round_cycles', $cycleId, "Disbursed Round #{$cycle['round_number']} pot of KES {$cycle['pot_amount']} to {$cycle['full_name']}");
        queue_notification($pdo, $groupId, (int) $cycle['beneficiary_member_id'], 'SMS', 'Merry-Go-Round Payout', "Your Round #{$cycle['round_number']} ROSCA pot of KES " . number_format((float) $cycle['pot_amount'], 2) . " has been paid out!");

        $pdo->commit();
        echo json_encode(['success' => true, 'message' => "Round #{$cycle['round_number']} pot paid out to {$cycle['full_name']}."]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid action. Use generate or payout.']);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ROSCA management error: ' . $e->getMessage()]);
}