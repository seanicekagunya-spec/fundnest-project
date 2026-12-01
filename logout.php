<?php
// logout.php — Audit-Logged Session Termination
require_once 'session.php';
require_once 'database.php';

$member = current_member();
if ($member) {
    $memberId = (int) ($member['member_id'] ?? $member['user_id'] ?? 0);
    log_audit($pdo, $memberId, $member['group_id'], 'MEMBER_LOGOUT', 'member', $memberId, "{$member['full_name']} ({$member['role']}) logged out");
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

session_destroy();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'message' => 'Logged out successfully.']);
    exit;
}

header('Location: logout.html');
exit;