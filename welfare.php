<?php
// welfare.php — Member Ring-Fenced Welfare Kitty & Benevolent Claims (UC-M5, UC-M6, BR-01, BR-12)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

$member   = require_login();
$memberId = (int) ($member['member_id'] ?? $member['user_id']);
$groupId  = current_group_id();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $myStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS total FROM welfare_contributions WHERE group_id = :gid AND member_id = :mid');
        $myStmt->execute([':gid' => $groupId, ':mid' => $memberId]);
        $myWelfare = (float) $myStmt->fetch()['total'];

        $poolStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS total FROM welfare_contributions WHERE group_id = :gid');
        $poolStmt->execute([':gid' => $groupId]);
        $totalDeposits = (float) $poolStmt->fetch()['total'];

        $paidOutStmt = $pdo->prepare('SELECT COALESCE(SUM(COALESCE(approved_amount, requested_amount)), 0) AS paid FROM welfare_claims WHERE group_id = :gid AND status = "Disbursed"');
        $paidOutStmt->execute([':gid' => $groupId]);
        $totalDisbursed = (float) $paidOutStmt->fetch()['paid'];

        $claimsStmt = $pdo->prepare(
            'SELECT wc.*, m.full_name AS claimant_name
             FROM welfare_claims wc
             JOIN member m ON wc.member_id = m.member_id
             WHERE wc.group_id = :gid
             ORDER BY wc.claim_id DESC'
        );
        $claimsStmt->execute([':gid' => $groupId]);

        echo json_encode([
            'success'      => true,
            'my_welfare'   => $myWelfare,
            'welfare_pool' => max(0, $totalDeposits - $totalDisbursed),
            'claims'       => $claimsStmt->fetchAll(),
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Error loading welfare data: ' . $e->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$rawInput = json_decode(file_get_contents('php://input'), true);
$action   = trim($rawInput['action'] ?? $_POST['action'] ?? 'claim');

if ($action === 'claim') {
    $category    = trim($rawInput['category']         ?? $_POST['category']         ?? '');
    $amount      = (float) ($rawInput['requested_amount'] ?? $_POST['requested_amount'] ?? 0);
    $description = trim($rawInput['description']      ?? $_POST['description']      ?? '');

    $allowedCategories = ['Bereavement', 'Medical Emergency', 'Wedding/Celebration', 'Emergency Support'];
    if (!in_array($category, $allowedCategories, true) || $amount <= 0 || $description === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Valid category, requested amount (> 0), and description are required.']);
        exit;
    }

    try {
        // Verify paid-up welfare standing (UC-M6)
        $balStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS total FROM welfare_contributions WHERE group_id = :gid AND member_id = :mid');
        $balStmt->execute([':gid' => $groupId, ':mid' => $memberId]);
        $myWelfare = (float) $balStmt->fetch()['total'];

        if ($myWelfare <= 0) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'You must have at least one confirmed contribution to My Welfare before submitting a claim.']);
            exit;
        }

        // Prevent duplicate open claims
        $dupStmt = $pdo->prepare(
            'SELECT claim_id FROM welfare_claims
             WHERE group_id = :gid AND member_id = :mid AND status IN ("Pending Treasurer", "Pending Chairperson", "Approved")
             LIMIT 1'
        );
        $dupStmt->execute([':gid' => $groupId, ':mid' => $memberId]);
        if ($dupStmt->fetch()) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'You already have an active welfare claim under review.']);
            exit;
        }

        $pdo->beginTransaction();

        $ins = $pdo->prepare(
            'INSERT INTO welfare_claims (group_id, member_id, category, requested_amount, description, status)
             VALUES (:gid, :mid, :cat, :amt, :descr, "Pending Treasurer")'
        );
        $ins->execute([
            ':gid'   => $groupId,
            ':mid'   => $memberId,
            ':cat'   => $category,
            ':amt'   => $amount,
            ':descr' => $description,
        ]);
        $claimId = (int) $pdo->lastInsertId();

        log_audit($pdo, $memberId, $groupId, 'WELFARE_CLAIM_SUBMITTED', 'welfare_claims', $claimId, "Submitted {$category} welfare claim #{$claimId} for KES {$amount}");
        queue_notification($pdo, $groupId, $memberId, 'In-App', 'Welfare Claim Submitted', "Your {$category} welfare claim #{$claimId} for KES " . number_format($amount, 2) . " is awaiting Treasurer verification.");

        $pdo->commit();

        http_response_code(201);
        echo json_encode([
            'success' => true,
            'message' => "Welfare claim #{$claimId} ({$category}) submitted to Treasurer for verification.",
        ]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Welfare claim error: ' . $e->getMessage()]);
    }
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Unsupported action. Use action=deposit via mpesa_stk.php or action=claim here.']);