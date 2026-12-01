<?php
/**
 * admin/logout.php - Déconnexion sécurisée de l'administration (POST + CSRF)
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_is_valid()) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'] ?? '/',
            $params['domain'] ?? '',
            (bool)($params['secure'] ?? false),
            (bool)($params['httponly'] ?? true)
        );
    }
    session_destroy();
    header('Location: ' . BASE_URL . '/admin/login');
    exit;
}

if (!empty($_SESSION['admin_user']['id'])) {
    header('Location: ' . BASE_URL . '/admin/');
    exit;
}

header('Location: ' . BASE_URL . '/admin/login');
exit;
