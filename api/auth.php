<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$action = $_GET['action'] ?? 'me';

function session_payload(): array
{
    $user = null;
    if (!empty($_SESSION['user_id'])) {
        $user = ['id' => (int) $_SESSION['user_id'], 'username' => $_SESSION['username'] ?? ''];
    }
    return ['ok' => true, 'user' => $user, 'csrf' => $_SESSION['csrf']];
}

switch ($action) {
    case 'me':
        guard(['GET']);
        json_out(session_payload());

    case 'register':
        guard(['POST']);
        $in = body();
        $username = clean_text($in['username'] ?? '');
        $email    = strtolower(clean_text($in['email'] ?? ''));
        $password = is_string($in['password'] ?? null) ? $in['password'] : '';
        $errors   = [];

        if (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $username))
            $errors['username'] = 'Username must be 3-30 characters: letters, numbers, underscore.';
        if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL))
            $errors['email'] = 'Enter a valid email address.';
        if (strlen($password) < 8 || strlen($password) > 72
            || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password))
            $errors['password'] = 'Password must be 8-72 characters and include a letter and a number.';
        if ($errors) fail_validation($errors);

        $pdo = db();
        $chk = $pdo->prepare('SELECT username, email FROM users WHERE username = ? OR email = ?');
        $chk->execute([$username, $email]);
        foreach ($chk->fetchAll() as $row) {
            if (strcasecmp($row['username'], $username) === 0) $errors['username'] = 'That username is already taken.';
            if ($row['email'] === $email) $errors['email'] = 'That email is already registered.';
        }
        if ($errors) fail_validation($errors);

        try {
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)')
                ->execute([$username, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $uid = (int) $pdo->lastInsertId();

            $cat = $pdo->prepare('INSERT INTO categories (user_id, name) VALUES (?, ?)');
            foreach (['Food', 'Transport', 'Housing', 'Utilities', 'Entertainment', 'Health', 'Other'] as $c) {
                $cat->execute([$uid, $c]);
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e->getCode() === '23000') fail_validation(['username' => 'Username or email already in use.']);
            throw $e;
        }

        session_regenerate_id(true);
        $_SESSION['user_id']  = $uid;
        $_SESSION['username'] = $username;
        $_SESSION['csrf']     = bin2hex(random_bytes(32));
        json_out(session_payload(), 201);

    case 'login':
        guard(['POST']);
        $_SESSION['attempts']   = $_SESSION['attempts'] ?? 0;
        $_SESSION['lock_until'] = $_SESSION['lock_until'] ?? 0;
        if ($_SESSION['lock_until'] > time())
            throw new HttpException(429, 'Too many failed attempts. Try again in a few minutes.');

        $in = body();
        $login    = clean_text($in['login'] ?? '');
        $password = is_string($in['password'] ?? null) ? $in['password'] : '';
        if ($login === '' || $password === '' || strlen($login) > 190 || strlen($password) > 72)
            fail_validation(['login' => 'Enter your username/email and password.']);

        $s = db()->prepare('SELECT id, username, password_hash FROM users WHERE username = ? OR email = ? LIMIT 1');
        $s->execute([$login, strtolower($login)]);
        $u = $s->fetch();

        $hash = $u['password_hash'] ?? password_hash('dummy-password-1', PASSWORD_DEFAULT); // constant-ish timing
        $okPw = password_verify($password, $hash);

        if (!$u || !$okPw) {
            $_SESSION['attempts']++;
            if ($_SESSION['attempts'] >= MAX_LOGIN_ATTEMPTS) {
                $_SESSION['lock_until'] = time() + LOGIN_LOCK_SECONDS;
                $_SESSION['attempts']   = 0;
            }
            throw new HttpException(401, 'Invalid credentials.');
        }

        session_regenerate_id(true);
        $_SESSION['user_id']    = (int) $u['id'];
        $_SESSION['username']   = $u['username'];
        $_SESSION['attempts']   = 0;
        $_SESSION['lock_until'] = 0;
        $_SESSION['csrf']       = bin2hex(random_bytes(32));
        json_out(session_payload());

    case 'logout':
        guard(['POST']);
        destroy_session();
        start_secure_session();
        json_out(session_payload());

    default:
        throw new HttpException(404, 'Unknown action.');
}