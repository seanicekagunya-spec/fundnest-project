<?php
// group_settings.php — Chairperson Chama Bylaws & Membership Governance (UC-C2, UC-C6, BR-12)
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
$action   = trim($rawInput['action'] ?? 'bylaws');

try {
    if ($action === 'bylaws') {
        $interestRate = (float) ($rawInput['interest_rate_pa']            ?? 10);
        $multiplier   = (float) ($rawInput['loan_multiplier']             ?? 3);
        $target       = (float) ($rawInput['monthly_contribution_target'] ?? 2000);
        $dueDay       = (int)   ($rawInput['contribution_due_day']        ?? 5);
        $lateFee      = (float) ($rawInput['late_penalty_fee']            ?? 500);

        if ($interestRate < 0 || $multiplier < 1 || $target < 100 || $dueDay < 1 || $dueDay > 28) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid bylaws values. Ensure multiplier >= 1x, target >= KES 100, and due day between 1 and 28.']);
            exit;
        }

        $pdo->beginTransaction();

        $upd = $pdo->prepare(
            'UPDATE savings_groups
             SET interest_rate_pa = :rate, loan_multiplier = :mult, monthly_contribution_target = :target,
                 contribution_due_day = :due, late_penalty_fee = :fee
             WHERE group_id = :gid'
        );
        $upd->execute([
            ':rate'   => $interestRate,
            ':mult'   => $multiplier,
            ':target' => $target,
            ':due'    => $dueDay,
            ':fee'    => $lateFee,
            ':gid'    => $groupId,
        ]);

        log_audit($pdo, $actorId, $groupId, 'BYLAWS_UPDATED', 'savings_groups', $groupId, "Updated bylaws: Interest {$interestRate}% p.a., Multiplier {$multiplier}x, Monthly Target KES {$target}");
        $pdo->commit();

        echo json_encode(['success' => true, 'message' => 'Chama constitution & lending bylaws updated successfully.']);
        exit;
    }

    if ($action === 'member_role') {
        $targetMemberId = (int)  ($rawInput['member_id']  ?? $rawInput['user_id'] ?? 0);
        $newRole        = trim(   $rawInput['group_role'] ?? 'Member');
        $newStatus      = trim(   $rawInput['status']     ?? 'active');

        if ($targetMemberId <= 0 || !in_array($newRole, ['Member', 'Treasurer', 'Chairperson'], true) || !in_array($newStatus, ['active', 'suspended'], true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid member, group role, or status specified.']);
            exit;
        }

        $pdo->beginTransaction();

        $upd = $pdo->prepare('UPDATE memberships SET group_role = :role, status = :status WHERE group_id = :gid AND member_id = :mid');
        $upd->execute([':role' => $newRole, ':status' => $newStatus, ':gid' => $groupId, ':mid' => $targetMemberId]);

        $updMember = $pdo->prepare('UPDATE member SET system_role = :role WHERE member_id = :mid AND system_role != "Administrator"');
        $updMember->execute([':role' => $newRole, ':mid' => $targetMemberId]);

        log_audit($pdo, $actorId, $groupId, 'MEMBER_ROLE_UPDATED', 'memberships', $targetMemberId, "Set member #{$targetMemberId} group role to {$newRole} ({$newStatus})");
        $pdo->commit();

        echo json_encode(['success' => true, 'message' => "Member role updated to {$newRole} ({$newStatus})."]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid governance action.']);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Group settings error: ' . $e->getMessage()]);
}