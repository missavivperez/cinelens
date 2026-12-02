<?php
require __DIR__ . '/db.php';
need_role(['staff', 'admin']);

$uid = (int)$_SESSION['uid'];

/* ---------- GET: every member with status and what they owe ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = $pdo->query("SELECT u.id, u.first_name, u.middle_name, u.last_name, u.email, u.contact_number, u.birth_date,
                                u.address, u.id_type, u.id_number, u.verification_status, u.is_blocked, u.created_at,
                                b.penalty_owed
                         FROM users u
                         JOIN v_user_penalty_balance b ON b.user_id = u.id
                         WHERE u.role = 'member'
                         ORDER BY (u.verification_status = 'pending') DESC, u.id DESC")->fetchAll();
    out(['ok' => true, 'items' => $rows]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'Invalid request.'], 405);

/* ---------- POST: verify / reject / block / unblock / penalty_paid ---------- */
$action = trim((string)($_POST['action'] ?? ''));
$id     = (int)($_POST['id'] ?? 0);

$s = $pdo->prepare('SELECT role FROM users WHERE id = ?');
$s->execute([$id]);
if ($s->fetchColumn() !== 'member') out(['ok' => false, 'error' => 'Member not found.'], 404);

switch ($action) {
    case 'verify':
        $pdo->prepare("UPDATE users SET verification_status = 'verified', verified_by = ?, verified_at = NOW() WHERE id = ?")->execute([$uid, $id]);
        break;
    case 'reject':
        $pdo->prepare("UPDATE users SET verification_status = 'rejected', verified_by = ?, verified_at = NOW() WHERE id = ?")->execute([$uid, $id]);
        break;
    case 'block':
        $pdo->prepare('UPDATE users SET is_blocked = 1 WHERE id = ?')->execute([$id]);
        break;
    case 'unblock':
        $pdo->prepare('UPDATE users SET is_blocked = 0, block_reason = NULL WHERE id = ?')->execute([$id]);
        break;
    case 'penalty_paid':
        $pdo->prepare('UPDATE penalties SET is_paid = 1, paid_at = NOW() WHERE user_id = ? AND is_paid = 0')->execute([$id]);
        break;
    case 'reset_password':   // gives the member a temporary password (they change it in Settings)
        $temp = 'Cl' . random_int(1000, 9999) . substr(bin2hex(random_bytes(3)), 0, 4);
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($temp, PASSWORD_DEFAULT), $id]);
        out(['ok' => true, 'temp' => $temp]);
    default:
        out(['ok' => false, 'error' => 'Unknown action.'], 400);
}
out(['ok' => true]);
