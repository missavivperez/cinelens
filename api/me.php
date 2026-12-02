<?php
require __DIR__ . '/db.php';
need_login();

$st = $pdo->prepare('SELECT u.id, u.first_name, u.last_name, u.email, u.role, u.verification_status, u.is_blocked,
                            u.contact_number, u.default_pickup_location, u.theme,
                            pm.name AS preferred_method, b.penalty_owed
                     FROM users u
                     JOIN v_user_penalty_balance b ON b.user_id = u.id
                     LEFT JOIN payment_methods pm ON pm.id = u.preferred_payment_method_id
                     WHERE u.id = ?');
$st->execute([$_SESSION['uid']]);
$u = $st->fetch();
if (!$u) out(['ok' => false, 'error' => 'Account not found.'], 404);

// Notification switches (everything is on until the person changes it)
$np = $pdo->prepare('SELECT payments, rentals, due_dates, listings, messages, account FROM notification_preferences WHERE user_id = ?');
$np->execute([$u['id']]);
$prefs = $np->fetch() ?: ['payments' => 1, 'rentals' => 1, 'due_dates' => 1, 'listings' => 1, 'messages' => 1, 'account' => 1];

out(['ok' => true, 'user' => $u, 'prefs' => $prefs]);
