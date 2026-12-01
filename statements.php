<?php
// statements.php — Printable Member Statement Separating Share Savings, Welfare, Loans & Penalties (UC-04, BR-12)
require_once 'session.php';
require_once 'database.php';

$user    = current_user();
if (!$user) {
    header('Location: login.html');
    exit;
}

$groupId      = current_group_id();
$isOfficial   = in_array($user['role'], ['Treasurer', 'Chairperson', 'Administrator'], true);
$targetUserId = ($isOfficial && isset($_GET['user_id'])) ? (int) $_GET['user_id'] : (int) $user['user_id'];
$fromDate     = $_GET['from'] ?? date('Y-01-01');
$toDate       = $_GET['to']   ?? date('Y-m-d');

$grpStmt = $pdo->prepare('SELECT * FROM savings_groups WHERE group_id = :gid LIMIT 1');
$grpStmt->execute([':gid' => $groupId]);
$group = $grpStmt->fetch();

$memStmt = $pdo->prepare('SELECT user_id, full_name, phone, email FROM users WHERE user_id = :uid LIMIT 1');
$memStmt->execute([':uid' => $targetUserId]);
$member = $memStmt->fetch();

$savStmt = $pdo->prepare(
    'SELECT * FROM contributions
     WHERE group_id = :gid AND user_id = :uid AND contribution_date BETWEEN :from AND :to
     ORDER BY contribution_date ASC'
);
$savStmt->execute([':gid' => $groupId, ':uid' => $targetUserId, ':from' => $fromDate, ':to' => $toDate]);
$savings = $savStmt->fetchAll();

$welStmt = $pdo->prepare(
    'SELECT * FROM welfare_contributions
     WHERE group_id = :gid AND user_id = :uid AND contribution_date BETWEEN :from AND :to
     ORDER BY contribution_date ASC'
);
$welStmt->execute([':gid' => $groupId, ':uid' => $targetUserId, ':from' => $fromDate, ':to' => $toDate]);
$welfare = $welStmt->fetchAll();

$loanStmt = $pdo->prepare('SELECT * FROM loans WHERE group_id = :gid AND user_id = :uid ORDER BY loan_id DESC');
$loanStmt->execute([':gid' => $groupId, ':uid' => $targetUserId]);
$loans = $loanStmt->fetchAll();

$penStmt = $pdo->prepare('SELECT * FROM penalties WHERE group_id = :gid AND user_id = :uid ORDER BY penalty_id DESC');
$penStmt->execute([':gid' => $groupId, ':uid' => $targetUserId]);
$penalties = $penStmt->fetchAll();

$totalConfirmedSavings = 0;
foreach ($savings as $s) {
    if ($s['status'] === 'Confirmed') $totalConfirmedSavings += (float) $s['amount'];
}
$totalWelfare = array_sum(array_column($welfare, 'amount'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>SGMS Member Statement — <?= htmlspecialchars($member['full_name'] ?? 'Member') ?></title>
  <link rel="stylesheet" href="styles.css">
  <style>
    @media print { .no-print { display: none !important; } body { background: #fff; } .card { box-shadow: none; border: 1px solid #d1d5db; } }
    table { width: 100%; border-collapse: collapse; font-size: 0.88rem; margin-top: 8px; }
    th, td { padding: 8px 10px; border-bottom: 1px solid #e5e7eb; text-align: left; }
    th { background: #f9fafb; color: #374151; }
  </style>
</head>
<body style="padding:24px;">
  <div class="container" style="max-width:900px;">
    <div class="no-print" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:18px;">
      <a href="dashboard.html" class="btn btn-outline btn-sm">&larr; Back to Dashboard</a>
      <button onclick="window.print()" class="btn btn-primary btn-sm">Print / Save PDF Statement</button>
    </div>

    <div class="card">
      <div style="display:flex;justify-content:space-between;border-bottom:2px solid #10b981;padding-bottom:14px;margin-bottom:18px;">
        <div>
          <h2 style="margin:0;"><?= htmlspecialchars($group['group_name'] ?? 'SGMS Savings Group') ?></h2>
          <p class="muted text-xs">Reg No: <?= htmlspecialchars($group['registration_no'] ?? 'N/A') ?> &bull; Auditable Member Financial Statement</p>
        </div>
        <div style="text-align:right;">
          <strong><?= htmlspecialchars($member['full_name'] ?? '') ?></strong>
          <p class="muted text-xs"><?= htmlspecialchars($member['phone'] ?? '') ?> &bull; <?= htmlspecialchars($member['email'] ?? '') ?></p>
          <p class="muted text-xs">Period: <?= htmlspecialchars($fromDate) ?> to <?= htmlspecialchars($toDate) ?></p>
        </div>
      </div>

      <div class="grid-2 mb-24">
        <div style="padding:12px;background:#ecfdf5;border-radius:8px;">
          <p class="text-xs muted">CONFIRMED SHARE SAVINGS (3X LOAN BASE)</p>
          <h3 style="color:#047857;">KES <?= number_format($totalConfirmedSavings, 2) ?></h3>
        </div>
        <div style="padding:12px;background:#eef2ff;border-radius:8px;">
          <p class="text-xs muted">RING-FENCED MY WELFARE KITTY</p>
          <h3 style="color:#4338ca;">KES <?= number_format($totalWelfare, 2) ?></h3>
        </div>
      </div>

      <h4>1. Share Savings Ledger (RCP-...)</h4>
      <table>
        <thead><tr><th>Receipt No.</th><th>Date</th><th>Method / Ref</th><th>Status</th><th>Amount (KES)</th></tr></thead>
        <tbody>
          <?php if (!$savings): ?>
            <tr><td colspan="5" class="muted">No share savings transactions in this period.</td></tr>
          <?php else: foreach ($savings as $s): ?>
            <tr>
              <td><?= htmlspecialchars($s['receipt_no']) ?></td>
              <td><?= htmlspecialchars($s['contribution_date']) ?></td>
              <td><?= htmlspecialchars($s['payment_method']) ?> (<?= htmlspecialchars($s['reference_no'] ?? '-') ?>)</td>
              <td><?= htmlspecialchars($s['status']) ?></td>
              <td><?= number_format((float)$s['amount'], 2) ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>

      <h4 style="margin-top:22px;">2. Ring-Fenced My Welfare Contributions (WLF-...)</h4>
      <table>
        <thead><tr><th>Receipt No.</th><th>Date</th><th>Method / Ref</th><th>Amount (KES)</th></tr></thead>
        <tbody>
          <?php if (!$welfare): ?>
            <tr><td colspan="4" class="muted">No welfare contributions in this period.</td></tr>
          <?php else: foreach ($welfare as $w): ?>
            <tr>
              <td><?= htmlspecialchars($w['receipt_no']) ?></td>
              <td><?= htmlspecialchars($w['contribution_date']) ?></td>
              <td><?= htmlspecialchars($w['payment_method']) ?> (<?= htmlspecialchars($w['reference_no'] ?? '-') ?>)</td>
              <td><?= number_format((float)$w['amount'], 2) ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>

      <h4 style="margin-top:22px;">3. Loan Register</h4>
      <table>
        <thead><tr><th>Loan #</th><th>Principal</th><th>Total Payable</th><th>Paid</th><th>Status</th></tr></thead>
        <tbody>
          <?php if (!$loans): ?>
            <tr><td colspan="5" class="muted">No loan records.</td></tr>
          <?php else: foreach ($loans as $l): ?>
            <tr>
              <td>#<?= (int)$l['loan_id'] ?></td>
              <td>KES <?= number_format((float)$l['principal_amount'], 2) ?></td>
              <td>KES <?= number_format((float)$l['total_payable'], 2) ?></td>
              <td>KES <?= number_format((float)$l['amount_paid'], 2) ?></td>
              <td><?= htmlspecialchars($l['status']) ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>

      <h4 style="margin-top:22px;">4. Penalties Register</h4>
      <table>
        <thead><tr><th>Penalty #</th><th>Reason</th><th>Status</th><th>Amount (KES)</th></tr></thead>
        <tbody>
          <?php if (!$penalties): ?>
            <tr><td colspan="4" class="muted">No penalties recorded.</td></tr>
          <?php else: foreach ($penalties as $p): ?>
            <tr>
              <td>#<?= (int)$p['penalty_id'] ?></td>
              <td><?= htmlspecialchars($p['reason']) ?></td>
              <td><?= htmlspecialchars($p['status']) ?></td>
              <td><?= number_format((float)$p['amount'], 2) ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</body>
</html>