<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');

$DB_HOST = 'localhost';
$DB_NAME = 'cinelens';
$DB_USER = 'root';   // XAMPP default
$DB_PASS = '';       // XAMPP default is empty

try {
    $pdo = new PDO("mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4", $DB_USER, $DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Database connection failed.']);
    exit;
}

ini_set('session.gc_maxlifetime', '2592000'); // 30 days, for "Keep me signed in"
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
session_start();

function out(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data);
    exit;
}
function need_login(): void {
    if (empty($_SESSION['uid'])) out(['ok' => false, 'error' => 'Please sign in.'], 401);
}
function need_role(array $roles): void {
    need_login();
    if (!in_array($_SESSION['role'], $roles, true)) out(['ok' => false, 'error' => 'Not allowed.'], 403);
}