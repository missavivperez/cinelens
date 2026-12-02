<?php
require __DIR__ . '/db.php';
need_login();

$uid  = (int)$_SESSION['uid'];
$role = $_SESSION['role'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'Invalid request.'], 405);

$f      = fn(string $k): string => trim((string)($_POST[$k] ?? ''));
$action = $f('action');

/* ---------- Save profile ---------- */
if ($action === 'save') {
    $s = $pdo->prepare('SELECT first_name, last_name, verification_status FROM users WHERE id = ?');
    $s->execute([$uid]);
    $u = $s->fetch();
    if (!$u) out(['ok' => false, 'error' => 'Account not found.'], 404);

    $first = $u['first_name'];
    $last  = $u['last_name'];
    $nameLocked = $role === 'member' && $u['verification_status'] === 'verified';   // the name must match the verified ID
    if (!$nameLocked && $f('name') !== '') {
        $parts = preg_split('/\s+/', $f('name'));
        if (count($parts) < 2) out(['ok' => false, 'error' => 'Enter your first and last name.'], 422);
        $last  = array_pop($parts);
        $first = implode(' ', $parts);
    }

    $contact = $f('contact');
    if ($contact !== '' && !preg_match('/^[0-9+\s-]{10,15}$/', $contact)) out(['ok' => false, 'error' => 'Enter a valid phone number.'], 422);
    if ($contact === '') out(['ok' => false, 'error' => 'Your contact number is required.'], 422);

    $m = $pdo->prepare('SELECT id FROM payment_methods WHERE name = ?');
    $m->execute([$f('method')]);
    $methodId = $m->fetchColumn() ?: null;

    $theme = in_array($f('theme'), ['auto', 'light', 'dark'], true) ? $f('theme') : 'auto';

    $pdo->prepare('UPDATE users SET first_name = ?, last_name = ?, contact_number = ?, default_pickup_location = ?,
                                    preferred_payment_method_id = ?, theme = ? WHERE id = ?')
        ->execute([$first, $last, $contact, $f('loc') ?: null, $methodId, $theme, $uid]);
    out(['ok' => true]);
}

/* ---------- Change password ---------- */
if ($action === 'password') {
    $s = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
    $s->execute([$uid]);
    if (!password_verify((string)($_POST['current'] ?? ''), (string)$s->fetchColumn()))
        out(['ok' => false, 'error' => 'Your current password is incorrect.'], 403);

    $new = (string)($_POST['next'] ?? '');
    if (strlen($new) < 8 || !preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new))
        out(['ok' => false, 'error' => 'The new password needs 8+ characters with letters and numbers.'], 422);

    $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
    session_regenerate_id(true);
    out(['ok' => true]);
}

/* ---------- Notification switches ---------- */
if ($action === 'prefs') {
    $v = fn(string $k): int => !empty($_POST[$k]) && $_POST[$k] !== '0' ? 1 : 0;
    $pdo->prepare('INSERT INTO notification_preferences (user_id, payments, rentals, due_dates, listings, messages, account)
                   VALUES (?,?,?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE payments = VALUES(payments), rentals = VALUES(rentals), due_dates = VALUES(due_dates),
                                           listings = VALUES(listings), messages = VALUES(messages), account = VALUES(account)')
        ->execute([$uid, $v('payments'), $v('rentals'), $v('due_dates'), $v('listings'), $v('messages'), $v('account')]);
    out(['ok' => true]);
}

/* ---------- Light / dark preference ---------- */
if ($action === 'theme') {
    $theme = in_array($f('theme'), ['auto', 'light', 'dark'], true) ? $f('theme') : 'auto';
    $pdo->prepare('UPDATE users SET theme = ? WHERE id = ?')->execute([$theme, $uid]);
    out(['ok' => true]);
}

out(['ok' => false, 'error' => 'Unknown action.'], 400);
