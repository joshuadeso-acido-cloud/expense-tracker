<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$uid = require_auth();
$m   = guard(['GET', 'POST', 'PUT', 'DELETE']);
$pdo = db();
$id  = v_int($_GET['id'] ?? null);

function budget_input(int $uid, array $in): array
{
    $errors = [];
    $catId  = v_int($in['category_id'] ?? null);
    $amount = v_amount($in['amount'] ?? null);
    $month  = v_month($in['month'] ?? null);

    if ($catId === null || !owned_category($uid, $catId)) $errors['category_id'] = 'Choose a valid category.';
    if ($amount === null) $errors['amount'] = 'Budget must be a positive number with up to 2 decimals.';
    if ($month === null) $errors['month'] = 'Month must be YYYY-MM.';
    if ($errors) fail_validation($errors);
    return [$catId, $amount, $month];
}

if ($m === 'GET') {
    $month = v_month($_GET['month'] ?? date('Y-m'));
    if ($month === null) fail_validation(['month' => 'Month must be YYYY-MM.']);
    $s = $pdo->prepare(
        'SELECT b.id, b.category_id, c.name AS category, b.month, b.amount
           FROM budgets b JOIN categories c ON c.id = b.category_id
          WHERE b.user_id = ? AND b.month = ? ORDER BY c.name'
    );
    $s->execute([$uid, $month]);
    json_out(['ok' => true, 'data' => $s->fetchAll()]);
}

if ($m === 'POST') {
    [$catId, $amount, $month] = budget_input($uid, body());
    try {
        $pdo->prepare('INSERT INTO budgets (user_id, category_id, month, amount) VALUES (?, ?, ?, ?)')
            ->execute([$uid, $catId, $month, $amount]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000')
            fail_validation(['category_id' => 'A budget for this category and month already exists.']);
        throw $e;
    }
    json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()], 201);
}

if ($id === null) throw new HttpException(400, 'A valid id is required.');

if ($m === 'PUT') {
    [$catId, $amount, $month] = budget_input($uid, body());
    $exists = $pdo->prepare('SELECT 1 FROM budgets WHERE id = ? AND user_id = ?');
    $exists->execute([$id, $uid]);
    if (!$exists->fetchColumn()) throw new HttpException(404, 'Budget not found.');
    try {
        $pdo->prepare('UPDATE budgets SET category_id = ?, amount = ?, month = ? WHERE id = ? AND user_id = ?')
            ->execute([$catId, $amount, $month, $id, $uid]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000')
            fail_validation(['category_id' => 'A budget for this category and month already exists.']);
        throw $e;
    }
    json_out(['ok' => true]);
}

if ($m === 'DELETE') {
    $s = $pdo->prepare('DELETE FROM budgets WHERE id = ? AND user_id = ?');
    $s->execute([$id, $uid]);
    if ($s->rowCount() === 0) throw new HttpException(404, 'Budget not found.');
    json_out(['ok' => true]);
}