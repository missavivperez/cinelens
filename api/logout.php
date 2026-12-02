<?php
require __DIR__ . '/db.php';
$_SESSION = [];
session_destroy();
out(['ok' => true]);