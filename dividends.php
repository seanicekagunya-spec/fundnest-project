<?php
// dividends.php — Annual Pro-Rata Dividend & Profit Distribution (UC-C5, BR-11, BR-12)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

$chair   = require_role(['Chairperson', 'Administrator']);
$actorId = (int) ($chair['member_id'] ?? $chair['user_id']);
$groupId = current_group_id();

try {
    // 1. Net Distributable Profit = Realized Loan Interest + Paid Penalties - Group Operational Expenses
    $intStmt = $pdo->prepare('SELECT COALESCE(SUM(interest_amount), 0) AS total_int FROM loans WHERE group_id = :gid AND status IN ("Active", "Cleared")');
    $intStmt->execute([':gid' => $groupId]);
    $realizedInterest = (float) $intStmt->fetch()['total_int'];

    $penStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS total_pen FROM penalties WHERE group_id = :gid AND status = "Paid"');
    $penStmt->execute([':gid' => $groupId]);
    $paidPenalties = (float) $penStmt->fetch()['total_pen'];

    $expStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS total_exp FROM group_expenses WHERE group_id = :gid');
    $expStmt->execute([':gid' => $groupId]);
    $expenses = (float) $expStmt->fetch()['total_exp'];

    $netProfit = max(0, round($realizedInterest + $paidPenalties - $expenses, 2));

    // 2. Pro-Rata Share Savings Weights (BR-11)
    $memStmt = $pdo->prepare(
        'SELECT m.member_id, m.full_name, COALESCE(SUM(c.amount), 0) AS member_savings
         FROM memberships ms
         JOIN member m ON ms.member_id = m.member_id
         LEFT JOIN contributions c ON c.member_id = m.member_id AND c.group_id = :gid1 AND c.status = "Confirmed"
         WHERE ms.group_id = :gid2 AND ms.status = "active"
         GROUP BY m.member_id, m.full_name
         ORDER BY member_savings DESC'
    );
    $memStmt->execute([':gid1' => $groupId, ':gid2' => $groupId]);
    $rows = $memStmt->fetchAll();

    $totalGroupSavings = array_sum(array_column($rows, 'member_savings'));
    $allocations = [];

    foreach ($rows as $r) {
        $sav   = (float) $r['member_savings'];
        $share = ($totalGroupSavings > 0) ? ($sav / $totalGroupSavings) : 0;
        $payout = round($netProfit * $share, 2);
        $allocations[] = [
            'member_id'      => (int) $r['member_id'],
            'user_id'        => (int) $r['member_id'],
            'full_name'      => $r['full_name'],
            'member_savings' => $sav,
            'share_percent'  => round($share * 100, 2),
            'dividend_share' => $payout,
        ];
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $rawInput = json_decode(file_get_contents('php://input'), true);
        $action   = trim($rawInput['action'] ?? 'preview');

        if ($action === 'distribute') {
            if ($netProfit <= 0 || $totalGroupSavings <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'No distributable net profit or eligible member savings available.']);
                exit;
            }

            $pdo->beginTransaction();

            $ins = $pdo->prepare(
                'INSERT INTO contributions (group_id, member_id, recorded_by, receipt_no, amount, payment_method, reference_no, contribution_date, status)
                 VALUES (:gid, :mid, :actor, :rcp, :amt, "Cash", :ref, CURDATE(), "Confirmed")'
            );

            foreach ($allocations as $a) {
                if ($a['dividend_share'] <= 0) {
                    continue;
                }
                $rcp = 'DIV-' . date('Y') . '-' . $a['member_id'] . '-' . random_int(100, 999);
                $ins->execute([
                    ':gid'   => $groupId,
                    ':mid'   => $a['member_id'],
                    ':actor' => $actorId,
                    ':rcp'   => $rcp,
                    ':amt'   => $a['dividend_share'],
                    ':ref'   => 'ANNUAL-DIVIDEND-' . date('Y'),
                ]);
                queue_notification($pdo, $groupId, $a['member_id'], 'SMS', 'Annual Dividend Credited', "Your pro-rata annual dividend of KES " . number_format($a['dividend_share'], 2) . " ({$a['share_percent']}% share) has been credited to your Share Savings.");
            }

            log_audit($pdo, $actorId, $groupId, 'DIVIDENDS_DISTRIBUTED', 'contributions', null, "Distributed KES {$netProfit} net profit pro-rata across active members");
            $pdo->commit();

            echo json_encode([
                'success' => true,
                'message' => "Distributed KES " . number_format($netProfit, 2) . " pro-rata to members' Share Savings accounts.",
            ]);
            exit;
        }
    }

    echo json_encode([
        'success'             => true,
        'realized_interest'   => $realizedInterest,
        'paid_penalties'      => $paidPenalties,
        'group_expenses'      => $expenses,
        'net_profit'          => $netProfit,
        'total_group_savings' => $totalGroupSavings,
        'allocations'         => $allocations,
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Dividend error: ' . $e->getMessage()]);
}