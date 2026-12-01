<?php
// admin_groups.php — System Administrator Chama Group Provisioning & Lifecycle (UC-A2)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

$admin   = require_role(['Administrator']);
$actorId = (int) ($admin['member_id'] ?? $admin['user_id']);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->query(
        'SELECT sg.*, (SELECT COUNT(*) FROM memberships ms WHERE ms.group_id = sg.group_id AND ms.status = "active") AS member_count
         FROM savings_groups sg ORDER BY sg.group_id ASC'
    );
    echo json_encode(['success' => true, 'groups' => $stmt->fetchAll()]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$rawInput = json_decode(file_get_contents('php://input'), true);
$action   = trim($rawInput['action'] ?? 'create');

try {
    if ($action === 'create') {
        $name  = trim($rawInput['group_name']      ?? '');
        $regNo = trim($rawInput['registration_no'] ?? '');

        if ($name === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Chama group name is required.']);
            exit;
        }

        $ins = $pdo->prepare('INSERT INTO savings_groups (group_name, registration_no, status) VALUES (:name, :reg, "active")');
        $ins->execute([':name' => $name, ':reg' => $regNo ?: null]);
        $newId = (int) $pdo->lastInsertId();

        log_audit($pdo, $actorId, $newId, 'ADMIN_GROUP_CREATED', 'savings_groups', $newId, "Provisioned new Chama group: {$name}");
        http_response_code(201);
        echo json_encode(['success' => true, 'message' => "Created new Chama group '{$name}' (ID #{$newId})."]);
        exit;
    }

    if ($action === 'toggle_status') {
        $targetGid = (int) ($rawInput['group_id'] ?? 0);
        $newStatus = ($rawInput['status'] ?? 'active') === 'suspended' ? 'suspended' : 'active';

        $upd = $pdo->prepare('UPDATE savings_groups SET status = :st WHERE group_id = :gid');
        $upd->execute([':st' => $newStatus, ':gid' => $targetGid]);

        log_audit($pdo, $actorId, $targetGid, 'ADMIN_GROUP_STATUS', 'savings_groups', $targetGid, "Changed group #{$targetGid} status to {$newStatus}");
        echo json_encode(['success' => true, 'message' => "Group #{$targetGid} status updated to {$newStatus}."]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid action.']);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Group admin error: ' . $e->getMessage()]);
}