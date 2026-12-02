<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$uid = require_auth();
$m   = guard(['GET', 'POST', 'PUT', 'DELETE']);
$pdo = db();
$id  = v_int($_GET['id'] ?? null);

function expense_input(int $uid, array $in): array
{
    $errors = [];
    $catId  = v_int($in['category_id'] ?? null);
    $amount = v_amount($in['amount'] ?? null);
    $date   = v_date($in['expense_date'] ?? null);
    $desc   = clean_text($in['description'] ?? '');

    if ($catId === null || !owned_category($uid, $catId)) $errors['category_id'] = 'Choose a valid category.';
    if ($amount === null) $errors['amount'] = 'Amount must be a positive number with up to 2 decimals.';
    if ($date === null) $errors['expense_date'] = 'Enter a valid date (YYYY-MM-DD).';
    elseif ($date > date('Y-m-d', strtotime('+1 day'))) $errors['expense_date'] = 'Date cannot be in the future.';
    if (mb_strlen($desc) > 255) $errors['description'] = 'Description is limited to 255 characters.';
    if ($errors) fail_validation($errors);
    return [$catId, $amount, $desc, $date];
}

if ($m === 'GET') {
    if ($id !== null) {
        $s = $pdo->prepare(
            'SELECT e.id, e.category_id, c.name AS category, e.amount, e.description, e.expense_date
               FROM expenses e JOIN categories c ON c.id = e.category_id
              WHERE e.id = ? AND e.user_id = ?'
        );
        $s->execute([$id, $uid]);
        $row = $s->fetch();
        if (!$row) throw new HttpException(404, 'Expense not found.');
        json_out(['ok' => true, 'data' => $row]);
    }

    $where  = ['e.user_id = ?'];
    $params = [$uid];

    if (!empty($_GET['month'])) {
        $month = v_month($_GET['month']);
        if ($month === null) fail_validation(['month' => 'Month must be YYYY-MM.']);
        $where[]  = 'e.expense_date >= ? AND e.expense_date < DATE_ADD(?, INTERVAL 1 MONTH)';
        $params[] = $month . '-01';
        $params[] = $month . '-01';
    }
    if (!empty($_GET['category_id'])) {
        $cid = v_int($_GET['category_id']);
        if ($cid === null) fail_validation(['category_id' => 'Invalid category.']);
        $where[]  = 'e.category_id = ?';
        $params[] = $cid;
    }
    if (!empty($_GET['q'])) {
        $q = clean_text($_GET['q']);
        $where[]  = 'e.description LIKE ?';
        $params[] = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
    }

    $page  = max(1, (int) ($_GET['page'] ?? 1));
    $limit = 15;
    $off   = ($page - 1) * $limit;
    $w     = implode(' AND ', $where);

    $cnt = $pdo->prepare("SELECT COUNT(*) FROM expenses e WHERE $w");
    $cnt->execute($params);
    $total = (int) $cnt->fetchColumn();

    $s = $pdo->prepare(
        "SELECT e.id, e.category_id, c.name AS category, e.amount, e.description, e.expense_date
           FROM expenses e JOIN categories c ON c.id = e.category_id
          WHERE $w ORDER BY e.expense_date DESC, e.id DESC LIMIT $limit OFFSET $off"
    );
    $s->execute($params);
    json_out(['ok' => true, 'data' => $s->fetchAll(), 'page' => $page,
              'pages' => max(1, (int) ceil($total / $limit)), 'total' => $total]);
}

if ($m === 'POST') {
    [$catId, $amount, $desc, $date] = expense_input($uid, body());
    $pdo->prepare('INSERT INTO expenses (user_id, category_id, amount, description, expense_date) VALUES (?, ?, ?, ?, ?)')
        ->execute([$uid, $catId, $amount, $desc, $date]);
    json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()], 201);
}

if ($id === null) throw new HttpException(400, 'A valid id is required.');

if ($m === 'PUT') {
    [$catId, $amount, $desc, $date] = expense_input($uid, body());
    $exists = $pdo->prepare('SELECT 1 FROM expenses WHERE id = ? AND user_id = ?');
    $exists->execute([$id, $uid]);
    if (!$exists->fetchColumn()) throw new HttpException(404, 'Expense not found.');
    $pdo->prepare('UPDATE expenses SET category_id = ?, amount = ?, description = ?, expense_date = ?
                    WHERE id = ? AND user_id = ?')
        ->execute([$catId, $amount, $desc, $date, $id, $uid]);
    json_out(['ok' => true]);
}

if ($m === 'DELETE') {
    $s = $pdo->prepare('DELETE FROM expenses WHERE id = ? AND user_id = ?');
    $s->execute([$id, $uid]);
    if ($s->rowCount() === 0) throw new HttpException(404, 'Expense not found.');
    json_out(['ok' => true]);
}