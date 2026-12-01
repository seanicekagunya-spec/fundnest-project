<?php
// register.php — Member-Only Public Registration (Officials Provisioned by Admin Only)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$rawInput      = json_decode(file_get_contents('php://input'), true);
$fullName      = trim($rawInput['full_name'] ?? $_POST['full_name'] ?? '');
$phone         = trim($rawInput['phone']     ?? $_POST['phone']     ?? '');
$email         = trim($rawInput['email']     ?? $_POST['email']     ?? '');
$password      =      $rawInput['password']  ?? $_POST['password']  ?? '';
$requestedRole = trim($rawInput['role']      ?? $_POST['role']      ?? 'Member');

if ($fullName === '' or $phone === '' or $email === '' or $password === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Full name, phone number, email, and password are required.']);
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Please enter a valid email address.']);
    exit;
}

if (strlen($password) < 6) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Password must be at least 6 characters long.']);
    exit;
}

$currentActor    = current_member();
$isAdminCreating = ($currentActor and ($currentActor['role'] ?? '') === 'Administrator');
$allowedRoles    = ['Member', 'Treasurer', 'Chairperson', 'Administrator'];

if (!$isAdminCreating and $requestedRole !== 'Member') {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'message' => 'Official roles (Treasurer, Chairperson, Administrator) cannot be self-registered. Register as a Member or contact your Chama Administrator.',
    ]);
    exit;
}

$role = ($isAdminCreating and in_array($requestedRole, $allowedRoles, true))
    ? $requestedRole
    : 'Member';

try {
    $checkStmt = $pdo->prepare('SELECT member_id FROM member WHERE email = :email OR phone = :phone LIMIT 1');
    $checkStmt->execute([':email' => $email, ':phone' => $phone]);
    if ($checkStmt->fetch()) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'An account with this email or phone number already exists.']);
        exit;
    }

    $pdo->beginTransaction();

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $insertMember = $pdo->prepare(
        'INSERT INTO member (full_name, phone, email, password_hash, system_role, status)
         VALUES (:full_name, :phone, :email, :password_hash, :system_role, :status)'
    );
    $insertMember->execute([
        ':full_name'     => $fullName,
        ':phone'         => $phone,
        ':email'         => $email,
        ':password_hash' => $passwordHash,
        ':system_role'   => $role,
        ':status'        => 'active',
    ]);
    $newMemberId = (int) $pdo->lastInsertId();

    $defaultGroupId = ($role === 'Administrator') ? null : 1;
    if ($role !== 'Administrator') {
        $pdo->exec(
            "INSERT IGNORE INTO savings_groups (group_id, group_name, registration_no, status)
             VALUES (1, 'Umoja Chama Savings Group', 'CBO/NRB/2024/0841', 'active')"
        );

        $insertMembership = $pdo->prepare(
            'INSERT INTO memberships (member_id, group_id, group_role, joined_at, status)
             VALUES (:member_id, :group_id, :group_role, CURDATE(), :status)'
        );
        $insertMembership->execute([
            ':member_id'  => $newMemberId,
            ':group_id'   => $defaultGroupId,
            ':group_role' => $role,
            ':status'     => 'active',
        ]);
    }

    if (function_exists('log_audit')) {
        log_audit($pdo, $newMemberId, $defaultGroupId, 'MEMBER_REGISTER', 'member', $newMemberId, "Registered {$role} account: {$fullName} ({$email})");
    }

    $pdo->commit();

    http_response_code(201);
    echo json_encode([
        'success' => true,
        'message' => "Registration successful as {$role}. You can now sign in.",
        'data'    => [
            'member_id' => $newMemberId,
            'full_name' => $fullName,
            'phone'     => $phone,
            'email'     => $email,
            'role'      => $role,
            'group_id'  => $defaultGroupId,
        ],
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Registration error: ' . $e->getMessage()]);
}