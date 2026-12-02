<?php
require __DIR__ . '/db.php';
need_role(['admin']);

/* ---------- GET: all staff accounts ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = $pdo->query("SELECT id, first_name, last_name, email, contact_number, created_at
                         FROM users WHERE role = 'staff' ORDER BY id DESC")->fetchAll();
    out(['ok' => true, 'items' => $rows]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'Invalid request.'], 405);

$f      = fn(string $k): string => trim((string)($_POST[$k] ?? ''));
$action = $f('action');

/* ---------- Create a staff account ---------- */
if ($action === 'create') {
    $first = $f('first'); $last = $f('last'); $email = strtolower($f('email')); $contact = $f('contact');
    $pw = (string)($_POST['password'] ?? '');

    if ($first === '' || $last === '') out(['ok' => false, 'error' => 'Enter the first and last name.'], 422);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) out(['ok' => false, 'error' => 'Enter a valid email address.'], 422);
    if (!preg_match('/^[0-9+\s-]{10,15}$/', $contact)) out(['ok' => false, 'error' => 'Enter a valid contact number.'], 422);
    if (strlen($pw) < 8 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw))
        out(['ok' => false, 'error' => 'The password needs 8+ characters with letters and numbers.'], 422);

    $s = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $s->execute([$email]);
    if ($s->fetch()) out(['ok' => false, 'error' => 'That email already has an account.'], 409);

    try {
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO users (first_name, last_name, gender, birth_date, contact_number, email, password_hash, address,
                                          emergency_name, emergency_contact, id_type, id_number, id_photo_path, selfie_photo_path,
                                          role, verification_status, verified_at)
                       VALUES (?,?, 'prefer_not_to_say', '1990-01-01', ?, ?, ?, 'CineLens Office',
                               'CineLens', '09000000000', 'Company ID', 'STAFF', 'n/a', 'n/a', 'staff', 'verified', NOW())")
            ->execute([$first, $last, $contact, $email, password_hash($pw, PASSWORD_DEFAULT)]);
        $pdo->prepare('INSERT INTO notification_preferences (user_id) VALUES (?)')->execute([$pdo->lastInsertId()]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        out(['ok' => false, 'error' => 'Could not create the staff account.'], 500);
    }
    out(['ok' => true]);
}

/* ---------- Reset a staff member's password (shows a temporary one) ---------- */
if ($action === 'reset') {
    $id = (int)$f('id');
    $s = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'staff'");
    $s->execute([$id]);
    if (!$s->fetch()) out(['ok' => false, 'error' => 'Staff member not found.'], 404);
    $temp = 'Cl' . random_int(1000, 9999) . substr(bin2hex(random_bytes(3)), 0, 4);
    $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($temp, PASSWORD_DEFAULT), $id]);
    out(['ok' => true, 'temp' => $temp]);
}

/* ---------- Remove a staff member ---------- */
if ($action === 'remove') {
    $id = (int)$f('id');
    if ($id === (int)$_SESSION['uid']) out(['ok' => false, 'error' => 'You cannot remove your own account.'], 422);
    try {
        $s = $pdo->prepare("DELETE FROM users WHERE id = ? AND role = 'staff'");
        $s->execute([$id]);
        if (!$s->rowCount()) out(['ok' => false, 'error' => 'Staff member not found.'], 404);
    } catch (Throwable $e) {
        out(['ok' => false, 'error' => 'This staff member has message history and cannot be deleted.'], 422);
    }
    out(['ok' => true]);
}

out(['ok' => false, 'error' => 'Unknown action.'], 400);
