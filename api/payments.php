<?php
require __DIR__ . '/db.php';
need_login();

$uid     = (int)$_SESSION['uid'];
$role    = $_SESSION['role'];
$isStaff = in_array($role, ['staff', 'admin'], true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'Invalid request.'], 405);

$f      = fn(string $k): string => trim((string)($_POST[$k] ?? ''));
$action = $f('action');

function load_rental(PDO $pdo, int $id): ?array {
    $s = $pdo->prepare('SELECT r.*, c.owner_id FROM rentals r JOIN cameras c ON c.id = r.camera_id WHERE r.id = ?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}
function amount_due(array $r): float {
    return $r['payment_option'] === 'full'
        ? (float)$r['total_amount']
        : round((float)$r['total_amount'] * (int)$r['down_payment_percent'] / 100, 2);
}
function save_receipt(): ?string {
    if (!isset($_FILES['receipt']) || $_FILES['receipt']['error'] === UPLOAD_ERR_NO_FILE) return null;
    $file = $_FILES['receipt'];
    if ($file['error'] !== UPLOAD_ERR_OK) out(['ok' => false, 'error' => 'The receipt could not be uploaded.'], 422);
    if ($file['size'] > 5 * 1024 * 1024) out(['ok' => false, 'error' => 'The receipt must be under 5 MB.'], 422);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext) out(['ok' => false, 'error' => 'The receipt must be a JPG, PNG or WEBP image.'], 422);
    $dir = dirname(__DIR__) . '/private/receipts/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . $name)) out(['ok' => false, 'error' => 'Could not save the receipt.'], 500);
    return 'private/receipts/' . $name;
}

/* ---------- Renter submits proof of payment ---------- */
if ($action === 'submit') {
    $r = load_rental($pdo, (int)$f('id'));
    if (!$r || (int)$r['renter_id'] !== $uid) out(['ok' => false, 'error' => 'Not allowed.'], 403);
    if ($r['status'] !== 'approved') out(['ok' => false, 'error' => 'This rental is not waiting for payment.'], 422);

    $s = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE rental_id = ? AND status = 'submitted'");
    $s->execute([$r['id']]);
    if ((int)$s->fetchColumn() > 0) out(['ok' => false, 'error' => 'You already submitted a payment. Wait for staff to confirm it.'], 422);

    $m = $pdo->prepare('SELECT id FROM payment_methods WHERE name = ? AND is_active = 1');
    $m->execute([$f('method')]);
    $methodId = $m->fetchColumn();
    if (!$methodId) out(['ok' => false, 'error' => 'Choose a payment method.'], 422);

    $ref     = $f('ref');
    $receipt = save_receipt();
    if ($ref === '' && !$receipt) out(['ok' => false, 'error' => 'Add a reference number or upload your receipt.'], 422);

    $pdo->prepare('INSERT INTO payments (rental_id, method_id, amount, kind, reference_no, receipt_path)
                   VALUES (?,?,?,?,?,?)')
        ->execute([$r['id'], $methodId, amount_due($r), $r['payment_option'] === 'full' ? 'full_payment' : 'down_payment',
                   $ref ?: null, $receipt]);
    $pdo->prepare('UPDATE rentals SET payment_method_id = ? WHERE id = ?')->execute([$methodId, $r['id']]);
    out(['ok' => true]);
}

/* ---------- Staff confirms (or records a cash payment) ---------- */
if ($action === 'pay') {
    need_role(['staff', 'admin']);
    $r = load_rental($pdo, (int)$f('id'));
    if (!$r) out(['ok' => false, 'error' => 'Rental not found.'], 404);
    if ($r['status'] !== 'approved') out(['ok' => false, 'error' => 'This rental is not waiting for payment.'], 422);

    $s = $pdo->prepare("SELECT id FROM payments WHERE rental_id = ? AND status = 'submitted' ORDER BY id DESC LIMIT 1");
    $s->execute([$r['id']]);
    $pid = $s->fetchColumn();

    try {
        $pdo->beginTransaction();
        if ($pid) {
            $pdo->prepare("UPDATE payments SET status = 'confirmed', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")->execute([$uid, $pid]);
        } else {   // no proof was submitted: staff received the money in person
            $methodId = $r['payment_method_id'] ?: $pdo->query("SELECT id FROM payment_methods WHERE name = 'Cash'")->fetchColumn();
            $pdo->prepare("INSERT INTO payments (rental_id, method_id, amount, kind, status, reviewed_by, reviewed_at)
                           VALUES (?,?,?,?, 'confirmed', ?, NOW())")
                ->execute([$r['id'], $methodId, amount_due($r), $r['payment_option'] === 'full' ? 'full_payment' : 'down_payment', $uid]);
        }
        $pdo->prepare("UPDATE rentals SET status = 'paid' WHERE id = ?")->execute([$r['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        out(['ok' => false, 'error' => 'Could not confirm the payment.'], 500);
    }
    out(['ok' => true]);
}

/* ---------- Staff rejects the submitted proof ---------- */
if ($action === 'rej') {
    need_role(['staff', 'admin']);
    $s = $pdo->prepare("UPDATE payments SET status = 'rejected', reject_reason = ?, reviewed_by = ?, reviewed_at = NOW()
                        WHERE rental_id = ? AND status = 'submitted'");
    $s->execute([$f('reason') ?: 'Receipt not accepted', $uid, (int)$f('id')]);
    if (!$s->rowCount()) out(['ok' => false, 'error' => 'There is no submitted payment to reject.'], 422);
    out(['ok' => true]);
}

out(['ok' => false, 'error' => 'Unknown action.'], 400);
