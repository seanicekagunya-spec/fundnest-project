<?php
// loans.php — Member Loan Application & Eligibility Verification (UC-M3, BR-03, BR-04, BR-12)
require_once 'session.php';
require_once 'database.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$member   = require_login();
$memberId = (int) ($member['member_id'] ?? $member['user_id']);$groupId  = current_group_id();

$rawInput  = json_decode(file_get_contents('php://input'), true);$principal = (float) ($rawInput['principal_amount'] ?? $_POST['principal_amount'] ?? 0);
$months    = (int)   ($rawInput['repayment_months'] ?? $_POST['repayment_months'] ?? 0);$purpose   = trim(    $rawInput['purpose']          ?? $_POST['purpose']          ?? '');

if ($principal < 500 \vert{}\vert{}$months < 1 || $months > 36 \vert{}\vert{}$purpose === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Principal (min KES 500), repayment period (1-36 months), and purpose are required.']);
    exit;
}

try {
    // 1. Fetch Group Bylaws
    $gStmt =$pdo->prepare('SELECT interest_rate_pa, loan_multiplier FROM savings_groups WHERE group_id = :gid LIMIT 1');
    $gStmt->execute([':gid' =>$groupId]);
    $group =$gStmt->fetch();
    if (!$group) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Active Chama group bylaws not found.']);
        exit;
    }

    // 2. Check Unpaid Penalties (BR-04)
    $penStmt =$pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS unpaid FROM penalties WHERE group_id = :gid AND member_id = :mid AND status = "Unpaid"');
    $penStmt->execute([':gid' => $groupId, ':mid' =>$memberId]);
    $unpaidPenalties = (float)$penStmt->fetch()['unpaid'];
    if ($unpaidPenalties > 0) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'BR-04 Blocked: Clear unpaid penalties of KES ' . number_format($unpaidPenalties, 2) . ' before applying for a loan.',
        ]);
        exit;
    }

    // 3. Check Existing Active/Overdue/Pending Loans
    $actStmt =$pdo->prepare(
        'SELECT loan_id FROM loans
         WHERE group_id = :gid AND member_id = :mid
           AND status IN ("Pending Treasurer", "Pending Chairperson", "Approved", "Active", "Overdue")
         LIMIT 1'
    );
    $actStmt->execute([':gid' => $groupId, ':mid' =>$memberId]);
    if ($actStmt->fetch()) {
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'message' => 'You already have an active or pending loan application in this Chama.',
        ]);
        exit;
    }

    // 4. Verify Loan Limit = Confirmed Share Savings * Multiplier (BR-03)
    $savStmt =$pdo->prepare('SELECT COALESCE(SUM(amount), 0) AS savings FROM contributions WHERE group_id = :gid AND member_id = :mid AND status = "Confirmed"');
    $savStmt->execute([':gid' =>$groupId, ':mid' => $memberId]);$mySavings  = (float) $savStmt->fetch()['savings'];$multiplier = (float) $group['loan_multiplier'];$maxLimit   = round($mySavings * $multiplier, 2);

    if ($principal >$maxLimit) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => "BR-03 Limit Exceeded: Your Share Savings (KES " . number_format($mySavings, 2) . ") x {$multiplier}x allows up to KES " . number_format($maxLimit, 2) . ".",
        ]);
        exit;
    }

    // 5. Calculate Flat/Prorated Interest & Total Payable
    $ratePa       = (float) $group['interest_rate_pa'];$interestAmt  = round($principal * ($ratePa / 100) * ($months / 12), 2);$totalPayable = round($principal +$interestAmt, 2);

    $pdo->beginTransaction();

    $ins =$pdo->prepare(
        'INSERT INTO loans (group_id, member_id, principal_amount, interest_rate_applied, interest_amount, total_payable, amount_paid, repayment_months, purpose, status)
         VALUES (:gid, :mid, :prin, :rate, :int_amt, :tot, 0.00, :months, :purpose, "Pending Treasurer")'
    );
    $ins->execute([
        ':gid'     => $groupId,
        ':mid'     => $memberId,
        ':prin'    => $principal,
        ':rate'    => $ratePa,
        ':int_amt' => $interestAmt,
        ':tot'     => $totalPayable,
        ':months'  => $months,
        ':purpose' => $purpose,
    ]);
    $loanId = (int)$pdo->lastInsertId();

    log_audit($pdo,$memberId, $groupId, 'LOAN_APPLIED', 'loans',$loanId, "Applied for loan #{$loanId} of KES {$principal} ({$months} mos, total payable KES {$totalPayable})");
    queue_notification($pdo, $groupId,$memberId, 'In-App', 'Loan Application Submitted', "Your loan application #{$loanId} for KES " . number_format($principal, 2) . " has been submitted to the Treasurer for Stage 1 verification.");

    $pdo->commit();

    http_response_code(201);
    echo json_encode([
        'success' => true,
        'message' => "Loan #{$loanId} submitted! Total payable: KES " . number_format($totalPayable, 2) . " over {$months} month(s).",
        'data'    => [
            'loan_id'       => $loanId,
            'principal'     => $principal,
            'interest'      => $interestAmt,
            'total_payable' => $totalPayable,
        ],
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {$pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Loan application error: ' . $e->getMessage()]);
}