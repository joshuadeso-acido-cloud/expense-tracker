<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$uid = require_auth();
guard(['GET']);

$month = v_month($_GET['month'] ?? date('Y-m'));
if ($month === null) fail_validation(['month' => 'Month must be YYYY-MM.']);

$s = db()->prepare(
    'SELECT c.id AS category_id, c.name AS category,
            COALESCE(SUM(e.amount), 0) AS spent, b.amount AS budget
       FROM categories c
       LEFT JOIN expenses e ON e.category_id = c.id AND e.user_id = c.user_id
            AND e.expense_date >= ? AND e.expense_date < DATE_ADD(?, INTERVAL 1 MONTH)
       LEFT JOIN budgets b ON b.category_id = c.id AND b.user_id = c.user_id AND b.month = ?
      WHERE c.user_id = ?
      GROUP BY c.id, c.name, b.amount
      ORDER BY spent DESC, c.name'
);
$s->execute([$month . '-01', $month . '-01', $month, $uid]);
$rows = $s->fetchAll();

$totalSpent = 0.0;
$totalBudget = 0.0;
foreach ($rows as &$r) {
    $r['spent']  = (float) $r['spent'];
    $r['budget'] = $r['budget'] === null ? null : (float) $r['budget'];
    $totalSpent += $r['spent'];
    $totalBudget += $r['budget'] ?? 0.0;
    $r['over'] = $r['budget'] !== null && $r['spent'] > $r['budget'];
}
unset($r);

json_out(['ok' => true, 'month' => $month, 'categories' => $rows,
          'total_spent' => round($totalSpent, 2), 'total_budget' => round($totalBudget, 2)]);