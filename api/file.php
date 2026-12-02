<?php
// Safe viewer for private images.
//   ?id=PAYMENT_ID                      -> a payment receipt (staff/admin, the renter, or the camera's owner)
//   ?type=id&uid=USER_ID&which=id       -> a member's ID photo   (staff/admin only)
//   ?type=id&uid=USER_ID&which=selfie   -> a member's selfie     (staff/admin only)
require __DIR__ . '/db.php';
need_login();

$uid  = (int)$_SESSION['uid'];
$role = $_SESSION['role'];
$isStaff = in_array($role, ['staff', 'admin'], true);

if (($_GET['type'] ?? '') === 'id') {
    if (!$isStaff) { http_response_code(403); exit('Not allowed'); }
    $col = ($_GET['which'] ?? 'id') === 'selfie' ? 'selfie_photo_path' : 'id_photo_path';
    $s = $pdo->prepare("SELECT $col FROM users WHERE id = ?");
    $s->execute([(int)($_GET['uid'] ?? 0)]);
    $rel  = $s->fetchColumn();
    $base = realpath(dirname(__DIR__) . '/private/ids');
} else {
    $s = $pdo->prepare('SELECT p.receipt_path, r.renter_id, c.owner_id
                        FROM payments p
                        JOIN rentals r ON r.id = p.rental_id
                        JOIN cameras c ON c.id = r.camera_id
                        WHERE p.id = ?');
    $s->execute([(int)($_GET['id'] ?? 0)]);
    $row = $s->fetch();
    if (!$row || !$row['receipt_path']) { http_response_code(404); exit('Not found'); }
    if (!($isStaff || (int)$row['renter_id'] === $uid || (int)$row['owner_id'] === $uid)) { http_response_code(403); exit('Not allowed'); }
    $rel  = $row['receipt_path'];
    $base = realpath(dirname(__DIR__) . '/private/receipts');
}

if (!$rel) { http_response_code(404); exit('Not found'); }
$path = realpath(dirname(__DIR__) . '/' . $rel);
if (!$path || !$base || strpos($path, $base) !== 0 || !is_file($path)) { http_response_code(404); exit('Not found'); }

header('Content-Type: ' . (new finfo(FILEINFO_MIME_TYPE))->file($path));
header('Cache-Control: private, max-age=3600');
readfile($path);
