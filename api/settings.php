<?php
require __DIR__ . '/db.php';

/* ---------- GET: the rental rules (public, the site shows them to visitors) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $r = $pdo->query('SELECT down_payment_percent, late_fee_percent FROM settings WHERE id = 1')->fetch();
    out(['ok' => true, 'down' => (int)$r['down_payment_percent'], 'late' => (int)$r['late_fee_percent']]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'Invalid request.'], 405);

/* ---------- POST: only the admin can change the rules ---------- */
need_role(['admin']);
$down = (int)($_POST['down'] ?? 0);
$late = (int)($_POST['late'] ?? -1);
if ($down < 10 || $down > 100) out(['ok' => false, 'error' => 'Down payment must be between 10 and 100 percent.'], 422);
if ($late < 0  || $late > 100) out(['ok' => false, 'error' => 'Late fee must be between 0 and 100 percent.'], 422);

$pdo->prepare('UPDATE settings SET down_payment_percent = ?, late_fee_percent = ? WHERE id = 1')->execute([$down, $late]);
out(['ok' => true]);
