<?php
require __DIR__ . '/db.php';
need_login();

$uid     = (int)$_SESSION['uid'];
$role    = $_SESSION['role'];
$isStaff = in_array($role, ['staff', 'admin'], true);

/* ---------- GET: every conversation this person may see, with its messages ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $sql = "SELECT t.id, t.camera_id, t.renter_id, t.rental_id,
                   CONCAT(ru.first_name, ' ', ru.last_name) AS renter_name,
                   COALESCE((SELECT mr.last_read_message_id FROM message_reads mr
                             WHERE mr.thread_id = t.id AND mr.user_id = :me), 0) AS last_read
            FROM message_threads t
            JOIN cameras c ON c.id = t.camera_id
            JOIN users ru  ON ru.id = t.renter_id";
    $params = [':me' => $uid];
    if (!$isStaff) {   // renters see their own chats, lenders see chats about their cameras
        $sql .= " WHERE t.renter_id = :a OR c.owner_id = :b";
        $params[':a'] = $uid;
        $params[':b'] = $uid;
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $threads = $st->fetchAll();

    $ms = $pdo->prepare("SELECT m.id, m.sender_id, m.body, m.created_at,
                                CONCAT(u.first_name, ' ', u.last_name) AS sender_name, u.role AS sender_role
                         FROM messages m JOIN users u ON u.id = m.sender_id
                         WHERE m.thread_id = ? ORDER BY m.id");
    $out = [];
    foreach ($threads as $t) {
        $ms->execute([$t['id']]);
        $t['messages'] = $ms->fetchAll();
        if ($t['messages']) $out[] = $t;      // hide chats that have no messages yet
    }
    out(['ok' => true, 'threads' => $out]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'Invalid request.'], 405);

$f      = fn(string $k): string => trim((string)($_POST[$k] ?? ''));
$action = $f('action');

/* Finds the conversation (or creates it when allowed). Returns its id, or null when not allowed. */
function find_thread(PDO $pdo, int $uid, bool $isStaff, bool $create): ?int {
    $rentalId = (int)($_POST['rental_id'] ?? 0);

    if ($rentalId) {   // a conversation about one rental
        $s = $pdo->prepare('SELECT r.camera_id, r.renter_id, c.owner_id
                            FROM rentals r JOIN cameras c ON c.id = r.camera_id WHERE r.id = ?');
        $s->execute([$rentalId]);
        $x = $s->fetch();
        if (!$x) return null;
        if (!$isStaff && (int)$x['renter_id'] !== $uid && (int)$x['owner_id'] !== $uid) return null;

        $t = $pdo->prepare('SELECT id FROM message_threads WHERE rental_id = ?');
        $t->execute([$rentalId]);
        $id = $t->fetchColumn();
        if (!$id) {
            if (!$create) return null;
            $pdo->prepare('INSERT INTO message_threads (camera_id, renter_id, rental_id) VALUES (?,?,?)')
                ->execute([$x['camera_id'], $x['renter_id'], $rentalId]);
            $id = $pdo->lastInsertId();
        }
        return (int)$id;
    }

    // a question asked before booking ("Ask the owner")
    $camera = (int)($_POST['camera_id'] ?? 0);
    $renter = (int)($_POST['renter_id'] ?? 0);
    $s = $pdo->prepare('SELECT owner_id FROM cameras WHERE id = ? AND is_active = 1');
    $s->execute([$camera]);
    $cam = $s->fetch();
    if (!$cam || !$renter) return null;
    if ((int)$cam['owner_id'] === $renter) return null;
    if (!$isStaff && $renter !== $uid && (int)$cam['owner_id'] !== $uid) return null;

    $t = $pdo->prepare('SELECT id FROM message_threads WHERE camera_id = ? AND renter_id = ? AND rental_id IS NULL');
    $t->execute([$camera, $renter]);
    $id = $t->fetchColumn();
    if (!$id) {
        if (!$create || $renter !== $uid) return null;   // only the person asking can start the chat
        $pdo->prepare('INSERT INTO message_threads (camera_id, renter_id, rental_id) VALUES (?,?,NULL)')->execute([$camera, $renter]);
        $id = $pdo->lastInsertId();
    }
    return (int)$id;
}

function mark_read(PDO $pdo, int $thread, int $uid): void {
    $s = $pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM messages WHERE thread_id = ?');
    $s->execute([$thread]);
    $last = (int)$s->fetchColumn();
    $pdo->prepare('INSERT INTO message_reads (thread_id, user_id, last_read_message_id) VALUES (?,?,?)
                   ON DUPLICATE KEY UPDATE last_read_message_id = VALUES(last_read_message_id)')
        ->execute([$thread, $uid, $last]);
}

if ($action === 'send') {
    $body = $f('body');
    if ($body === '' || mb_strlen($body) > 1000) out(['ok' => false, 'error' => 'Write a message of up to 1000 characters.'], 422);
    $thread = find_thread($pdo, $uid, $isStaff, true);
    if (!$thread) out(['ok' => false, 'error' => 'You cannot message in this conversation.'], 403);
    $pdo->prepare('INSERT INTO messages (thread_id, sender_id, body) VALUES (?,?,?)')->execute([$thread, $uid, $body]);
    mark_read($pdo, $thread, $uid);
    out(['ok' => true]);
}

if ($action === 'read') {
    $thread = find_thread($pdo, $uid, $isStaff, false);
    if ($thread) mark_read($pdo, $thread, $uid);
    out(['ok' => true]);
}

out(['ok' => false, 'error' => 'Unknown action.'], 400);
