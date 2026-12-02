<?php
require __DIR__ . '/db.php';
date_default_timezone_set('Asia/Manila');
need_login();

$uid     = (int)$_SESSION['uid'];
$role    = $_SESSION['role'];
$isStaff = in_array($role, ['staff', 'admin'], true);

/* Units of a camera that are already taken on overlapping dates */
function overlap(PDO $pdo, int $camera, string $from, string $to, int $exclude = 0): int {
    $s = $pdo->prepare("SELECT COUNT(*) FROM rentals
                        WHERE camera_id = ? AND id <> ? AND status IN ('approved','paid','picked_up')
                          AND start_date <= ? AND end_date >= ?");
    $s->execute([$camera, $exclude, $to, $from]);
    return (int)$s->fetchColumn();
}

/* ---------- GET: rentals this person is allowed to see ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $sql = "SELECT r.id, r.camera_id, r.renter_id, r.start_date, r.end_date, r.payment_option, r.down_payment_percent, r.total_amount, r.status,
                   pm.name AS method, CONCAT(u.first_name, ' ', u.last_name) AS renter_name,
                   COALESCE((SELECT SUM(p.amount)  FROM payments  p  WHERE p.rental_id  = r.id AND p.status = 'confirmed'), 0) AS paid,
                   COALESCE((SELECT SUM(pe.amount) FROM penalties pe WHERE pe.rental_id = r.id), 0) AS penalty,
                   (SELECT p.reference_no FROM payments p WHERE p.rental_id = r.id ORDER BY p.id DESC LIMIT 1) AS ref,
                   (SELECT p.status       FROM payments p WHERE p.rental_id = r.id ORDER BY p.id DESC LIMIT 1) AS pay_status,
                   (SELECT p.receipt_path IS NOT NULL FROM payments p WHERE p.rental_id = r.id ORDER BY p.id DESC LIMIT 1) AS has_receipt,
                   (SELECT p.id           FROM payments p WHERE p.rental_id = r.id ORDER BY p.id DESC LIMIT 1) AS last_pid
            FROM rentals r
            JOIN cameras c ON c.id = r.camera_id
            JOIN users u   ON u.id = r.renter_id
            LEFT JOIN payment_methods pm ON pm.id = r.payment_method_id";
    $params = [];
    if (!$isStaff) {            // renters see their own rentals, owners see requests on their cameras
        $sql .= " WHERE r.renter_id = :a OR c.owner_id = :b";
        $params = [':a' => $uid, ':b' => $uid];
    }
    $st = $pdo->prepare($sql . " ORDER BY r.id DESC");
    $st->execute($params);
    out(['ok' => true, 'items' => $st->fetchAll()]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'Invalid request.'], 405);

$f      = fn(string $k): string => trim((string)($_POST[$k] ?? ''));
$action = $f('action');

/* ---------- Request to rent ---------- */
if ($action === 'request') {
    if ($role !== 'member') out(['ok' => false, 'error' => 'Only members can rent cameras.'], 403);

    $s = $pdo->prepare('SELECT u.verification_status, u.is_blocked, b.penalty_owed
                        FROM users u JOIN v_user_penalty_balance b ON b.user_id = u.id WHERE u.id = ?');
    $s->execute([$uid]);
    $u = $s->fetch();
    if (!$u || $u['verification_status'] !== 'verified') out(['ok' => false, 'error' => 'Your ID is still being verified.'], 403);
    if ($u['is_blocked'])                              out(['ok' => false, 'error' => 'Your account is blocked. Contact staff.'], 403);
    if ((float)$u['penalty_owed'] > 0)                 out(['ok' => false, 'error' => 'You have unpaid penalties. Settle them with staff before renting.'], 403);

    $s = $pdo->prepare("SELECT id, owner_id, daily_rate, stock FROM cameras
                        WHERE id = ? AND is_active = 1 AND approval_status = 'approved'");
    $s->execute([(int)$f('camera_id')]);
    $cam = $s->fetch();
    if (!$cam) out(['ok' => false, 'error' => 'This camera is not available.'], 404);
    if ((int)$cam['owner_id'] === $uid) out(['ok' => false, 'error' => 'This is your own listing.'], 422);

    $from = $f('from'); $to = $f('to');
    $okFrom = DateTime::createFromFormat('Y-m-d', $from);
    $okTo   = DateTime::createFromFormat('Y-m-d', $to);
    if (!$okFrom || !$okTo || $from < date('Y-m-d') || $to < $from)
        out(['ok' => false, 'error' => 'Choose a valid pickup and return date.'], 422);

    if (overlap($pdo, (int)$cam['id'], $from, $to) >= (int)$cam['stock'])
        out(['ok' => false, 'error' => 'All units are booked for those dates.'], 409);

    $days  = (int)$okFrom->diff($okTo)->days + 1;
    $total = $days * (float)$cam['daily_rate'];
    $pay   = $f('pay') === 'full' ? 'full' : 'down';

    $m = $pdo->prepare('SELECT id FROM payment_methods WHERE name = ? AND is_active = 1');
    $m->execute([$f('method')]);
    $methodId = $m->fetchColumn() ?: null;
    $down = (int)$pdo->query('SELECT down_payment_percent FROM settings WHERE id = 1')->fetchColumn();

    $pdo->prepare('INSERT INTO rentals (camera_id, renter_id, start_date, end_date, days, daily_rate, total_amount,
                                        payment_option, down_payment_percent, payment_method_id)
                   VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$cam['id'], $uid, $from, $to, $days, $cam['daily_rate'], $total, $pay, $down, $methodId]);
    out(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
}

/* ---------- Approve / decline / cancel ---------- */
if (in_array($action, ['approve', 'decline', 'cancel'], true)) {
    $s = $pdo->prepare('SELECT r.id, r.camera_id, r.renter_id, r.start_date, r.end_date, r.status, c.owner_id, c.stock
                        FROM rentals r JOIN cameras c ON c.id = r.camera_id WHERE r.id = ?');
    $s->execute([(int)$f('id')]);
    $r = $s->fetch();
    if (!$r) out(['ok' => false, 'error' => 'Rental not found.'], 404);

    if ($action === 'cancel') {
        if ((int)$r['renter_id'] !== $uid) out(['ok' => false, 'error' => 'Not allowed.'], 403);
        if (!in_array($r['status'], ['requested', 'approved'], true)) out(['ok' => false, 'error' => 'This rental can no longer be cancelled.'], 422);
        $pdo->prepare("UPDATE rentals SET status = 'cancelled' WHERE id = ?")->execute([$r['id']]);
        out(['ok' => true]);
    }

    // approve / decline: the camera's owner, or staff/admin (they handle shop cameras)
    if (!$isStaff && (int)$r['owner_id'] !== $uid) out(['ok' => false, 'error' => 'Not allowed.'], 403);
    if ($r['status'] !== 'requested') out(['ok' => false, 'error' => 'This request was already handled.'], 422);

    if ($action === 'approve') {
        if (overlap($pdo, (int)$r['camera_id'], $r['start_date'], $r['end_date'], (int)$r['id']) >= (int)$r['stock'])
            out(['ok' => false, 'error' => 'No units are free for those dates.'], 409);
        $new = 'approved';
    } else {
        $new = 'declined';
    }
    $pdo->prepare('UPDATE rentals SET status = ?, decided_by = ?, decided_at = NOW() WHERE id = ?')->execute([$new, $uid, $r['id']]);
    out(['ok' => true]);
}

/* ---------- Pickup and return (owner of the camera, or staff/admin) ---------- */
if (in_array($action, ['pickup', 'return'], true)) {
    $s = $pdo->prepare('SELECT r.*, c.owner_id FROM rentals r JOIN cameras c ON c.id = r.camera_id WHERE r.id = ?');
    $s->execute([(int)$f('id')]);
    $r = $s->fetch();
    if (!$r) out(['ok' => false, 'error' => 'Rental not found.'], 404);
    if (!$isStaff && (int)$r['owner_id'] !== $uid) out(['ok' => false, 'error' => 'Not allowed.'], 403);

    if ($action === 'pickup') {
        if ($r['status'] !== 'paid') out(['ok' => false, 'error' => 'The payment must be confirmed before pickup.'], 422);
        try {
            $pdo->beginTransaction();
            $s = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE rental_id = ? AND status = 'confirmed'");
            $s->execute([$r['id']]);
            $balance = round((float)$r['total_amount'] - (float)$s->fetchColumn(), 2);
            if ($balance > 0) {   // the rest of the money is collected at pickup
                $methodId = $r['payment_method_id'] ?: $pdo->query("SELECT id FROM payment_methods WHERE name = 'Cash'")->fetchColumn();
                $pdo->prepare("INSERT INTO payments (rental_id, method_id, amount, kind, status, reviewed_by, reviewed_at)
                               VALUES (?,?,?, 'balance', 'confirmed', ?, NOW())")->execute([$r['id'], $methodId, $balance, $uid]);
            }
            $pdo->prepare("UPDATE rentals SET status = 'picked_up', picked_up_at = NOW(), handled_by = ? WHERE id = ?")->execute([$uid, $r['id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            out(['ok' => false, 'error' => 'Could not record the pickup.'], 500);
        }
        out(['ok' => true]);
    }

    // return
    if ($r['status'] !== 'picked_up') out(['ok' => false, 'error' => 'This camera has not been picked up.'], 422);
    $damage   = max(0, round((float)$f('damage'), 2));
    $latePct  = (int)$pdo->query('SELECT late_fee_percent FROM settings WHERE id = 1')->fetchColumn();
    $daysLate = max(0, (int)floor((strtotime(date('Y-m-d')) - strtotime($r['end_date'])) / 86400));
    $lateFee  = round($daysLate * (float)$r['daily_rate'] * $latePct / 100, 2);
    try {
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE rentals SET status = 'returned', returned_at = NOW(), return_condition = ?, handled_by = ? WHERE id = ?")
            ->execute([$damage > 0 ? 'damaged' : 'ok', $uid, $r['id']]);
        $ins = $pdo->prepare('INSERT INTO penalties (rental_id, user_id, type, days_late, amount, description, recorded_by) VALUES (?,?,?,?,?,?,?)');
        if ($lateFee > 0) $ins->execute([$r['id'], $r['renter_id'], 'late', $daysLate, $lateFee, "Returned $daysLate day(s) late", $uid]);
        if ($damage > 0)  $ins->execute([$r['id'], $r['renter_id'], 'damage', null, $damage, 'Damage found on return', $uid]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        out(['ok' => false, 'error' => 'Could not record the return.'], 500);
    }
    out(['ok' => true, 'penalty' => $lateFee + $damage]);
}

out(['ok' => false, 'error' => 'Unknown action.'], 400);
