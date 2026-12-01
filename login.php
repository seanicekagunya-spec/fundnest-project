<?php
// login.php — Member Authentication & Group Context Binding (UC-03)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$rawInput   = json_decode(file_get_contents('php://input'), true);
$identifier = trim($rawInput['identifier'] ?? $rawInput['email'] ?? $_POST['identifier'] ?? '');
$password   =      $rawInput['password']   ?? $_POST['password'] ?? '';

if ($identifier === '' || $password === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Email/phone and password are required.']);
    exit;
}

try {
    $stmt = $pdo->prepare(
        'SELECT m_tbl.member_id, m_tbl.full_name, m_tbl.phone, m_tbl.email, m_tbl.password_hash, m_tbl.system_role, m_tbl.status,
                ms.group_id, ms.group_role, sg.group_name
         FROM member m_tbl
         LEFT JOIN memberships ms ON m_tbl.member_id = ms.member_id AND ms.status = "active"
         LEFT JOIN savings_groups sg ON ms.group_id = sg.group_id
         WHERE m_tbl.email = :id_email OR m_tbl.phone = :id_phone
         LIMIT 1'
    );
    $stmt->execute([
        ':id_email' => $identifier,
        ':id_phone' => $identifier,
    ]);
    $member = $stmt->fetch();

    if (!$member || !password_verify($password, $member['password_hash'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Invalid email/phone or password.']);
        exit;
    }

    if (strtolower($member['status']) !== 'active') {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Account is inactive. Contact your Administrator.']);
        exit;
    }

    session_regenerate_id(true);
    $_SESSION['last_activity'] = time();

    $activeRole = $member['system_role'];
    $groupId    = $member['group_id'] ? (int) $member['group_id'] : 1;
    $groupName  = $member['group_name'] ?? 'Platform Administration';

    $sessionMember = [
        'member_id'  => (int) $member['member_id'],
        'user_id'    => (int) $member['member_id'],
        'full_name'  => $member['full_name'],
        'phone'      => $member['phone'],
        'email'      => $member['email'],
        'role'       => $activeRole,
        'group_id'   => $groupId,
        'group_name' => $groupName,
    ];

    $_SESSION['user'] = $sessionMember;

    if (function_exists('log_audit')) {
        log_audit($pdo, (int) $member['member_id'], $groupId, 'MEMBER_LOGIN', 'member', (int) $member['member_id'], "{$member['full_name']} signed in as {$activeRole}");
    }

    echo json_encode([
        'success' => true,
        'message' => 'Login successful.',
        'data'    => $sessionMember,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Login error: ' . $e->getMessage()]);
}