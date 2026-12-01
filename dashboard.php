<?php
// dashboard.php — Multi-Tenant Role-Based Dashboard Aggregator (UC-M1, UC-T1, UC-C1, UC-A1)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

$auditLogs = [];
    if ($role === 'Administrator') {
        $aStmt = $pdo->prepare(
            'SELECT a.*, m.full_name AS actor_name
             FROM audit_logs a
             LEFT JOIN member m ON a.member_id = m.member_id
             WHERE a.group_id = :gid OR a.group_id IS NULL
             ORDER BY a.log_id DESC LIMIT 40'
        );
        $aStmt->execute([':gid' => $groupId]);
        $auditLogs = $aStmt->fetchAll();
    }

try {
    // 1. Group & Bylaws Context
    $gStmt = $pdo->prepare('SELECT * FROM savings_groups WHERE group_id = :gid LIMIT 1');
    $gStmt->execute([':gid' => $groupId]);
    $group = $gStmt->fetch() ?: [
        'group_id'                    => $groupId,
        'group_name'                  => $member['group_name'] ?? 'Umoja Chama Savings Group',
        'registration_no'             => 'CBO/NRB/2024/0841',
        'interest_rate_pa'            => 10.00,
        'loan_multiplier'             => 3.00,
        'monthly_contribution_target' => 2000.00,
        'contribution_due_day'        => 5,
        'late_penalty_fee'            => 500.00,
    ];

    // 2. Member Personal Metrics
    $mySavStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS total FROM contributions WHERE group_id = :gid AND member_id = :mid AND status = "Confirmed"');
    $mySavStmt->execute([':gid' => $groupId, ':mid' => $memberId]);
    $mySavings = (float) $mySavStmt->fetch()['total'];

    $myWelStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS total FROM welfare_contributions WHERE group_id = :gid AND member_id = :mid');
    $myWelStmt->execute([':gid' => $groupId, ':mid' => $memberId]);
    $myWelfare = (float) $myWelStmt->fetch()['total'];

    // 3. Group Pool Metrics
    $grpSavStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS total FROM contributions WHERE group_id = :gid AND status = "Confirmed"');
    $grpSavStmt->execute([':gid' => $groupId]);
    $groupSavingsPool = (float) $grpSavStmt->fetch()['total'];

    $grpWelStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS total FROM welfare_contributions WHERE group_id = :gid');
    $grpWelStmt->execute([':gid' => $groupId]);
    $groupWelfareGross = (float) $grpWelStmt->fetch()['total'];

    $grpWelPaidStmt = $pdo->prepare('SELECT COALESCE(SUM(COALESCE(approved_amount, requested_amount)), 0) AS paid FROM welfare_claims WHERE group_id = :gid AND status = "Disbursed"');
    $grpWelPaidStmt->execute([':gid' => $groupId]);
    $groupWelfareDisbursed = (float) $grpWelPaidStmt->fetch()['paid'];

    // 4. Penalties
    $myPenStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS total FROM penalties WHERE group_id = :gid AND member_id = :mid AND status = "Unpaid"');
    $myPenStmt->execute([':gid' => $groupId, ':mid' => $memberId]);
    $myUnpaidPenalties = (float) $myPenStmt->fetch()['total'];

    // 5. Contributions Ledger (Officials see full group; Members see own)
    if (in_array($role, ['Treasurer', 'Chairperson', 'Administrator'], true)) {
        $cStmt = $pdo->prepare(
            'SELECT c.*, m.full_name AS member_name
             FROM contributions c
             JOIN member m ON c.member_id = m.member_id
             WHERE c.group_id = :gid
             ORDER BY c.contribution_id DESC LIMIT 50'
        );
        $cStmt->execute([':gid' => $groupId]);
    } else {
        $cStmt = $pdo->prepare(
            'SELECT c.*, m.full_name AS member_name
             FROM contributions c
             JOIN member m ON c.member_id = m.member_id
             WHERE c.group_id = :gid AND c.member_id = :mid
             ORDER BY c.contribution_id DESC LIMIT 50'
        );
        $cStmt->execute([':gid' => $groupId, ':mid' => $memberId]);
    }
    $contributions = $cStmt->fetchAll();

    // 6. Loans Register
    if (in_array($role, ['Treasurer', 'Chairperson', 'Administrator'], true)) {
        $lStmt = $pdo->prepare(
            'SELECT l.*, m.full_name AS borrower_name, m.phone AS borrower_phone
             FROM loans l
             JOIN member m ON l.member_id = m.member_id
             WHERE l.group_id = :gid
             ORDER BY l.loan_id DESC LIMIT 50'
        );
        $lStmt->execute([':gid' => $groupId]);
    } else {
        $lStmt = $pdo->prepare(
            'SELECT l.*, m.full_name AS borrower_name, m.phone AS borrower_phone
             FROM loans l
             JOIN member m ON l.member_id = m.member_id
             WHERE l.group_id = :gid AND l.member_id = :mid
             ORDER BY l.loan_id DESC LIMIT 50'
        );
        $lStmt->execute([':gid' => $groupId, ':mid' => $memberId]);
    }
    $loans = $lStmt->fetchAll();

    // 7. Group Members List
    $mStmt = $pdo->prepare(
        'SELECT m.member_id, m.member_id AS user_id, m.full_name, m.phone, m.email, ms.group_role, ms.status, ms.joined_at,
                COALESCE((SELECT SUM(amount) FROM contributions c WHERE c.member_id = m.member_id AND c.group_id = :gid1 AND c.status = "Confirmed"), 0) AS total_savings
         FROM memberships ms
         JOIN member m ON ms.member_id = m.member_id
         WHERE ms.group_id = :gid2
         ORDER BY m.full_name ASC'
    );
    $mStmt->execute([':gid1' => $groupId, ':gid2' => $groupId]);
    $members = $mStmt->fetchAll();

    // 8. Audit Trail
    $aStmt = $pdo->prepare(
        'SELECT a.*, m.full_name AS actor_name
         FROM audit_logs a
         LEFT JOIN member m ON a.member_id = m.member_id
         WHERE a.group_id = :gid OR a.group_id IS NULL
         ORDER BY a.log_id DESC LIMIT 40'
    );
    $aStmt->execute([':gid' => $groupId]);
    $auditLogs = $aStmt->fetchAll();

    // 9. Welfare Claims
    $wcStmt = $pdo->prepare(
        'SELECT wc.*, m.full_name AS claimant_name
         FROM welfare_claims wc
         JOIN member m ON wc.member_id = m.member_id
         WHERE wc.group_id = :gid
         ORDER BY wc.claim_id DESC LIMIT 30'
    );
    $wcStmt->execute([':gid' => $groupId]);
    $welfareClaims = $wcStmt->fetchAll();

    // 10. All Groups & All Members (for Administrator)
    $allGroups  = [];
    $allMembers = [];
    if ($role === 'Administrator') {
        $agStmt = $pdo->query(
            'SELECT sg.*, (SELECT COUNT(*) FROM memberships ms WHERE ms.group_id = sg.group_id AND ms.status = "active") AS member_count
             FROM savings_groups sg ORDER BY sg.group_id ASC'
        );
        $allGroups = $agStmt->fetchAll();

        $amStmt = $pdo->query(
            'SELECT member_id, member_id AS user_id, full_name, phone, email, system_role, status
             FROM member ORDER BY member_id ASC'
        );
        $allMembers = $amStmt->fetchAll();
    }

    // 11. Peer Loan Guarantors
    $gListStmt = $pdo->prepare(
        'SELECT lg.*, l.principal_amount, l.purpose, l.status AS loan_status,
                b.full_name AS borrower_name, g.full_name AS guarantor_name
         FROM loan_guarantors lg
         JOIN loans l ON lg.loan_id = l.loan_id
         JOIN member b ON l.member_id = b.member_id
         JOIN member g ON lg.guarantor_member_id = g.member_id
         WHERE l.group_id = :gid
         ORDER BY lg.guarantor_id DESC'
    );
    $gListStmt->execute([':gid' => $groupId]);
    $guarantors = $gListStmt->fetchAll();

    // 12. Merry-Go-Round (ROSCA) Schedule
    $roscaStmt = $pdo->prepare(
        'SELECT c.*, m.full_name AS beneficiary_name, m.phone AS beneficiary_phone
         FROM merry_go_round_cycles c
         JOIN member m ON c.beneficiary_member_id = m.member_id
         WHERE c.group_id = :gid
         ORDER BY c.round_number ASC'
    );
    $roscaStmt->execute([':gid' => $groupId]);
    $roscaCycles = $roscaStmt->fetchAll();

    $multiplier   = (float) $group['loan_multiplier'];
    $maxLoanLimit = round($mySavings * $multiplier, 2);

    echo json_encode([
        'success'         => true,
        'user'            => $member,
        'member'          => $member,
        'group'           => $group,
        'kpis'            => [
            'my_savings'          => $mySavings,
            'my_welfare'          => $myWelfare,
            'my_unpaid_penalties' => $myUnpaidPenalties,
            'max_loan_limit'      => $maxLoanLimit,
            'group_savings_pool'  => $groupSavingsPool,
            'group_welfare_pool'  => max(0, $groupWelfareGross - $groupWelfareDisbursed),
            'member_count'        => count($members),
        ],
        'contributions'   => $contributions,
        'loans'           => $loans,
        'guarantors'      => $guarantors,
        'rosca_cycles'    => $roscaCycles,
        'welfare_claims'  => $welfareClaims,
        'members'         => $members,
        'audit_logs'      => $auditLogs,
        'all_groups'      => $allGroups,
        'all_users'       => $allMembers,
        'all_members'     => $allMembers,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Dashboard load error: ' . $e->getMessage()]);
}