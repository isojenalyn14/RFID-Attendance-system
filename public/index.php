<?php
declare(strict_types=1);

// Entry point: send the visitor to their role dashboard if already logged in,
// otherwise to the login page.
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

$targets = [
    'student'    => '/student/dashboard.html',
    'instructor' => '/instructor/dashboard.html',
    'dean'       => '/dean/dashboard.html',
];

$role = $_SESSION['user']['role'] ?? '';
header('Location: ' . ($targets[$role] ?? '/login.html'), true, 302);
exit;
