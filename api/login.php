<?php
require __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'Invalid request.'], 405);

$email = strtolower(trim((string)($_POST['email'] ?? '')));
$pw    = (string)($_POST['password'] ?? '');

$st = $pdo->prepare('SELECT id, first_name, last_name, email, password_hash, role,
                            verification_status, is_blocked FROM users WHERE email = ?');
$st->execute([$email]);
$u = $st->fetch();

// Same message for "no such email" and "wrong password" so nobody can probe which emails exist
if (!$u || !password_verify($pw, $u['password_hash']))
    out(['ok' => false, 'error' => 'Email or password is incorrect.'], 401);

session_regenerate_id(true);
$_SESSION['uid']  = (int)$u['id'];
$_SESSION['role'] = $u['role'];

// "Keep me signed in": make the session cookie last 30 days
if (!empty($_POST['remember'])) {
    setcookie(session_name(), session_id(), [
        'expires' => time() + 2592000, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

out([
    'ok'       => true,
    'redirect' => 'index.html',
    'user'     => [
        'id'      => (int)$u['id'],
        'name'    => $u['first_name'] . ' ' . $u['last_name'],
        'email'   => $u['email'],
        'role'    => $u['role'],
        'status'  => $u['verification_status'],
        'blocked' => (bool)$u['is_blocked'],
    ],
]);