<?php
// database.php — PDO Connection & Global Audit/Notification Helpers for 'fundnest'
$host     = '127.0.0.1';
$dbname   = 'fundnest';
$username = 'root';
$password = '';
$charset  = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$dbname;charset=$charset";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $username, $password, $options);
} catch (PDOException $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'message' => 'Database connection failed: ' . $e->getMessage(),
    ]);
    exit;
}

if (!function_exists('log_audit')) {
    function log_audit(PDO $pdo, ?int $memberId, ?int $groupId, string $actionType, string $targetTable, ?int $targetId, string $details): void
    {
        try {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            $stmt = $pdo->prepare(
                'INSERT INTO audit_logs (group_id, member_id, action_type, target_table, target_id, details, ip_address)
                 VALUES (:group_id, :member_id, :action_type, :target_table, :target_id, :details, :ip)'
            );
            $stmt->execute([
                ':group_id'     => $groupId,
                ':member_id'    => $memberId,
                ':action_type'  => $actionType,
                ':target_table' => $targetTable,
                ':target_id'    => $targetId,
                ':details'      => $details,
                ':ip'           => $ip,
            ]);
        } catch (Throwable $t) {
            // Non-blocking audit log
        }
    }
}

if (!function_exists('queue_notification')) {
    function queue_notification(PDO $pdo, ?int $groupId, int $memberId, string $channel, string $title, string $message): void
    {
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO notifications (group_id, member_id, channel, title, message)
                 VALUES (:group_id, :member_id, :channel, :title, :message)'
            );
            $stmt->execute([
                ':group_id'  => $groupId,
                ':member_id' => $memberId,
                ':channel'   => $channel,
                ':title'     => $title,
                ':message'   => $message,
            ]);
        } catch (Throwable $t) {
            // Non-blocking notification queue
        }
    }
}