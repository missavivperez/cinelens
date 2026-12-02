<?php
require __DIR__ . '/db.php';

/* ---------- GET: list cameras (everyone, even visitors) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = $pdo->query("SELECT c.id, c.owner_id, c.name, c.description, c.condition_note, c.pickup_location,
                                c.daily_rate, c.stock, c.photo_path, c.approval_status,
                                (SELECT COUNT(*) FROM rentals r WHERE r.camera_id = c.id AND r.status IN ('approved','paid','picked_up')) AS held,
                                cat.name AS category, CONCAT(u.first_name, ' ', u.last_name) AS owner_name
                         FROM cameras c
                         JOIN categories cat ON cat.id = c.category_id
                         LEFT JOIN users u ON u.id = c.owner_id
                         WHERE c.is_active = 1
                         ORDER BY c.id DESC")->fetchAll();

    $uid  = (int)($_SESSION['uid'] ?? 0);
    $role = $_SESSION['role'] ?? '';
    $items = [];
    foreach ($rows as $r) {
        // Pending listings are only visible to staff/admin and to the owner
        if ($r['approval_status'] !== 'approved' && !in_array($role, ['staff', 'admin'], true) && (int)$r['owner_id'] !== $uid) continue;
        $items[] = $r;
    }
    out(['ok' => true, 'items' => $items]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'Invalid request.'], 405);

/* ---------- POST: add / stock / remove / approve ---------- */
need_login();
$uid    = (int)$_SESSION['uid'];
$role   = $_SESSION['role'];
$f      = fn(string $k): string => trim((string)($_POST[$k] ?? ''));
$action = $f('action');

function held_units(PDO $pdo, int $cameraId): int {
    $s = $pdo->prepare("SELECT COUNT(*) FROM rentals WHERE camera_id = ? AND status IN ('approved','paid','picked_up')");
    $s->execute([$cameraId]);
    return (int)$s->fetchColumn();
}

function save_camera_photo(): ?string {
    if (!isset($_FILES['photo']) || $_FILES['photo']['error'] === UPLOAD_ERR_NO_FILE) return null;
    $file = $_FILES['photo'];
    if ($file['error'] !== UPLOAD_ERR_OK) out(['ok' => false, 'error' => 'The photo could not be uploaded.'], 422);
    if ($file['size'] > 5 * 1024 * 1024) out(['ok' => false, 'error' => 'The photo must be under 5 MB.'], 422);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext) out(['ok' => false, 'error' => 'Photos must be JPG, PNG or WEBP.'], 422);
    $dir = dirname(__DIR__) . '/images/cameras/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . $name)) out(['ok' => false, 'error' => 'Could not save the photo.'], 500);
    return 'images/cameras/' . $name;
}

if ($action === 'add') {
    if (!in_array($role, ['member', 'admin'], true)) out(['ok' => false, 'error' => 'Not allowed.'], 403);
    if ($role === 'member') {
        $s = $pdo->prepare('SELECT verification_status, is_blocked FROM users WHERE id = ?');
        $s->execute([$uid]);
        $u = $s->fetch();
        if (!$u || $u['verification_status'] !== 'verified' || $u['is_blocked'])
            out(['ok' => false, 'error' => 'Your ID must be verified before you can list a camera.'], 403);
    }
    $name  = $f('name');
    $price = (float)$f('price');
    if ($name === '' || strlen($name) > 120 || $price <= 0) out(['ok' => false, 'error' => 'Enter a camera name and a daily rate.'], 422);

    $c = $pdo->prepare('SELECT id FROM categories WHERE name = ?');
    $c->execute([$f('category')]);
    $cat = $c->fetchColumn();
    if (!$cat) out(['ok' => false, 'error' => 'Choose a valid category.'], 422);

    $admin = $role === 'admin';
    $photo = save_camera_photo();
    $pdo->prepare('INSERT INTO cameras (owner_id, category_id, name, description, condition_note, pickup_location,
                                        daily_rate, stock, photo_path, approval_status, approved_by)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([
            $admin ? null : $uid, $cat, $name,
            $f('desc') ?: 'Includes battery, charger and memory card.',
            $f('cond') ?: 'Good', $f('loc') ?: null, $price,
            $admin ? max(1, (int)$f('stock')) : 1, $photo,
            $admin ? 'approved' : 'pending', $admin ? $uid : null,
        ]);
    out(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
}

if ($action === 'edit') {
    if (!in_array($role, ['member', 'admin'], true)) out(['ok' => false, 'error' => 'Not allowed.'], 403);
    $id = (int)$f('id');
    $s = $pdo->prepare('SELECT owner_id, photo_path FROM cameras WHERE id = ? AND is_active = 1');
    $s->execute([$id]);
    $cam = $s->fetch();
    if (!$cam) out(['ok' => false, 'error' => 'Camera not found.'], 404);

    $admin = $role === 'admin';
    if (!$admin && (int)$cam['owner_id'] !== $uid) out(['ok' => false, 'error' => 'Not allowed.'], 403);
    $held = held_units($pdo, $id);
    if (!$admin && $held > 0) out(['ok' => false, 'error' => 'This camera has active rentals. You can edit it after they are returned.'], 422);

    $name  = $f('name');
    $price = (float)$f('price');
    if ($name === '' || strlen($name) > 120 || $price <= 0) out(['ok' => false, 'error' => 'Enter a camera name and a daily rate.'], 422);
    $c = $pdo->prepare('SELECT id FROM categories WHERE name = ?');
    $c->execute([$f('category')]);
    $cat = $c->fetchColumn();
    if (!$cat) out(['ok' => false, 'error' => 'Choose a valid category.'], 422);

    $sql  = 'UPDATE cameras SET name = ?, category_id = ?, description = ?, condition_note = ?, pickup_location = ?, daily_rate = ?';
    $args = [$name, $cat, $f('desc') ?: 'Includes battery, charger and memory card.', $f('cond') ?: 'Good', $f('loc') ?: null, $price];

    if ($admin && $f('stock') !== '') {
        $stock = (int)$f('stock');
        if ($stock < 1) out(['ok' => false, 'error' => 'Stock must be at least 1.'], 422);
        if ($stock < $held) out(['ok' => false, 'error' => 'Stock cannot be lower than the units currently rented.'], 422);
        $sql .= ', stock = ?'; $args[] = $stock;
    }
    $photo = save_camera_photo();
    if ($photo) {
        $sql .= ', photo_path = ?'; $args[] = $photo;
        if ($cam['photo_path']) {   // remove the old picture from the disk
            $old = realpath(dirname(__DIR__) . '/' . $cam['photo_path']);
            $dir = realpath(dirname(__DIR__) . '/images/cameras');
            if ($old && $dir && strpos($old, $dir) === 0 && is_file($old)) @unlink($old);
        }
    }
    $pdo->prepare($sql . ' WHERE id = ?')->execute(array_merge($args, [$id]));
    out(['ok' => true]);
}

if ($action === 'stock') {
    need_role(['admin']);
    $id = (int)$f('id'); $stock = (int)$f('stock');
    if ($stock < 1) out(['ok' => false, 'error' => 'Stock must be at least 1.'], 422);
    if ($stock < held_units($pdo, $id)) out(['ok' => false, 'error' => 'Stock cannot be lower than the units currently rented.'], 422);
    $pdo->prepare('UPDATE cameras SET stock = ? WHERE id = ?')->execute([$stock, $id]);
    out(['ok' => true]);
}

if ($action === 'remove') {
    $id = (int)$f('id');
    $s = $pdo->prepare('SELECT owner_id FROM cameras WHERE id = ? AND is_active = 1');
    $s->execute([$id]);
    $cam = $s->fetch();
    if (!$cam) out(['ok' => false, 'error' => 'Camera not found.'], 404);
    if ($role !== 'admin' && (int)$cam['owner_id'] !== $uid) out(['ok' => false, 'error' => 'Not allowed.'], 403);
    if (held_units($pdo, $id) > 0) out(['ok' => false, 'error' => 'This camera has active rentals. Remove it after they are returned.'], 422);
    $pdo->prepare('UPDATE cameras SET is_active = 0 WHERE id = ?')->execute([$id]);  // soft remove keeps rental history
    out(['ok' => true]);
}

if ($action === 'approve') {
    need_role(['admin']);
    $pdo->prepare("UPDATE cameras SET approval_status = 'approved', approved_by = ? WHERE id = ?")->execute([$uid, (int)$f('id')]);
    out(['ok' => true]);
}

out(['ok' => false, 'error' => 'Unknown action.'], 400);
