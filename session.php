<?php
// session.php — Session Security, Timeout & Role-Based Access Control (NFR-04, BR-12)
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_samesite', 'Lax');
    session_start();
}

const SGMS_SESSION_TIMEOUT = 1800; // 30 minutes inactivity timeout

if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > SGMS_SESSION_TIMEOUT) {$_SESSION = [];
    session_destroy();
    session_start();
}
$_SESSION['last_activity'] = time();

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function current_member(): ?array
{
    return $_SESSION['user'] ?? null;
}

function current_group_id(): int
{
    return (int) ($_SESSION['user']['group_id'] ?? 1);
}

function require_login(): array
{
    $member = current_member();
    if (!$member) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'message' => 'Authentication required. Please sign in again.',
        ]);
        exit;
    }
    return $member;
}

function require_role(array $allowedRoles): array
{
    $member = require_login();
    if (!in_array($member['role'],$allowedRoles, true)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'message' => 'Access denied for role: ' . $member['role'],
        ]);
        exit;
    }
    return $member;
}