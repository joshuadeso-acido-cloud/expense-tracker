<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$uid = require_auth();
$m   = guard(['GET', 'POST', 'PUT', 'DELETE']);
$pdo = db();
$id  = v_int($_GET['id'] ?? null);

function category_name(array $in): string
{
    $name = clean_text($in['name'] ?? '');
    if ($name === '' || mb_strlen($name) > 50)
        fail_validation(['name' => 'Category name is required (max 50 characters).']);
    return $name;
}

if ($m === 'GET') {
    $s = $pdo->prepare(
        'SELECT c.id, c.name, COUNT(e.id) AS expense_count
           FROM categories c LEFT JOIN expenses e ON e.category_id = c.id
          WHERE c.user_id = ? GROUP BY c.id, c.name ORDER BY c.name'
    );
    $s->execute([$uid]);
    json_out(['ok' => true, 'data' => $s->fetchAll()]);
}

if ($m === 'POST') {
    $name = category_name(body());
    try {
        $pdo->prepare('INSERT INTO categories (user_id, name) VALUES (?, ?)')->execute([$uid, $name]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') fail_validation(['name' => 'You already have a category with that name.']);
        throw $e;
    }
    json_out(['ok' => true, 'id' => (int) $pdo->lastInsertId()], 201);
}

if ($id === null) throw new HttpException(400, 'A valid id is required.');

if ($m === 'PUT') {
    $name = category_name(body());
    if (!owned_category($uid, $id)) throw new HttpException(404, 'Category not found.');
    try {
        $pdo->prepare('UPDATE categories SET name = ? WHERE id = ? AND user_id = ?')->execute([$name, $id, $uid]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') fail_validation(['name' => 'You already have a category with that name.']);
        throw $e;
    }
    json_out(['ok' => true]);
}

if ($m === 'DELETE') {
    if (!owned_category($uid, $id)) throw new HttpException(404, 'Category not found.');
    try {
        $pdo->prepare('DELETE FROM categories WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000')
            throw new HttpException(409, 'This category still has expenses. Reassign or delete them first.');
        throw $e;
    }
    json_out(['ok' => true]);
}