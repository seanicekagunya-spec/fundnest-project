<?php
// admin_users.php — System Administrator Member Account Governance (UC-A3, UC-A4)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

$admin   = require_role(['Administrator']);
$actorId = (int) ($admin['member_id'] ?? $admin['user_id']);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->query('SELECT member_id, member_id AS user_id, full_name, phone, email, system_role, status, created_at FROM member ORDER BY member_id ASC');
    echo json_encode(['success' => true, 'users' => $stmt->fetchAll()]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$rawInput       = json_decode(file_get_contents('php://input'), true);
$action         = trim($rawInput['action'] ?? '');
$targetMemberId = (int) ($rawInput['member_id'] ?? $rawInput['user_id'] ?? 0);

if ($targetMemberId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Valid member_id is required.']);
    exit;
}

if ($targetMemberId === $actorId && $action === 'toggle_status') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'You cannot deactivate your own Administrator account.']);
    exit;
}

try {
    if ($action === 'toggle_status') {
        $newStatus = ($rawInput['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        $stmt = $pdo->prepare('UPDATE member SET status = :status WHERE member_id = :mid');
        $stmt->execute([':status' => $newStatus, ':mid' => $targetMemberId]);

        log_audit($pdo, $actorId, null, 'ADMIN_MEMBER_STATUS', 'member', $targetMemberId, "Changed member #{$targetMemberId} status to {$newStatus}");
        echo json_encode(['success' => true, 'message' => "Member #{$targetMemberId} status updated to {$newStatus}."]);
        exit;
    }

    if ($action === 'reset_password') {
        $tempPass = trim($rawInput['new_password'] ?? 'Password@123');
        if (strlen($tempPass) < 6) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Password must be at least 6 characters.']);
            exit;
        }
        $hash = password_hash($tempPass, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare('UPDATE member SET password_hash = :hash WHERE member_id = :mid');
        $stmt->execute([':hash' => $hash, ':mid' => $targetMemberId]);

        log_audit($pdo, $actorId, null, 'ADMIN_PASSWORD_RESET', 'member', $targetMemberId, "Reset password for member #{$targetMemberId}");
        echo json_encode(['success' => true, 'message' => "Password reset for Member #{$targetMemberId} to '{$tempPass}'."]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid admin member action.']);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Admin member error: ' . $e->getMessage()]);
}