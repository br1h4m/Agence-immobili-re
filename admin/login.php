<?php
/**
 * admin/login.php - Connexion à l'administration Imolode (HTML brut + PHP Session)
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/admin_helpers.php';

$b = BASE_URL;

// Déjà authentifié -> redirection sécurisée vers tableau de bord
if (!empty($_SESSION['admin_user']['id'])) {
    $dest = safe_admin_redirect($_GET['redirect'] ?? '', $b . '/admin/');
    header('Location: ' . $dest);
    exit;
}

$loginError = '';
$emailVal = '';

/**
 * Helpers légers de protection anti-brute-force (par IP + table login_attempts).
 */
function ensure_login_attempts_table(mysqli $conn): bool {
    static $checked = null;
    if ($checked !== null) return $checked;
    try {
        $conn->query("
            CREATE TABLE IF NOT EXISTS `login_attempts` (
                `ip_hash` VARCHAR(64) NOT NULL PRIMARY KEY,
                `attempts` INT NOT NULL DEFAULT 0,
                `first_attempt_at` INT NOT NULL DEFAULT 0,
                `locked_until` INT NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $checked = true;
    } catch (Throwable $e) {
        $checked = false;
    }
    return $checked;
}

function get_client_ip_hash(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    return hash('sha256', 'immolode_auth_' . $ip);
}

function check_login_lockout(mysqli $conn): int {
    $now = time();
    $sessionLocked = (int)($_SESSION['login_locked_until'] ?? 0);
    if ($sessionLocked > $now) {
        return $sessionLocked - $now;
    }
    if (!ensure_login_attempts_table($conn)) {
        return 0;
    }
    try {
        $ipHash = get_client_ip_hash();
        $stmt = $conn->prepare("SELECT `attempts`, `first_attempt_at`, `locked_until` FROM `login_attempts` WHERE `ip_hash` = ? LIMIT 1");
        $stmt->bind_param("s", $ipHash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if ($row && (int)$row['locked_until'] > $now) {
            return (int)$row['locked_until'] - $now;
        }
    } catch (Throwable $e) {
    }
    return 0;
}

function record_failed_login(mysqli $conn): void {
    $now = time();
    $window = 900; // 15 minutes
    $maxAttempts = 5;

    $sAttempts = (int)($_SESSION['login_attempts_count'] ?? 0);
    $sFirst = (int)($_SESSION['login_attempts_first'] ?? 0);
    if ($sFirst === 0 || ($now - $sFirst) > $window) {
        $sAttempts = 1;
        $sFirst = $now;
    } else {
        $sAttempts++;
    }
    $_SESSION['login_attempts_count'] = $sAttempts;
    $_SESSION['login_attempts_first'] = $sFirst;
    if ($sAttempts >= $maxAttempts) {
        $_SESSION['login_locked_until'] = $now + $window;
    }

    if (!ensure_login_attempts_table($conn)) return;
    try {
        $ipHash = get_client_ip_hash();
        $stmt = $conn->prepare("SELECT `attempts`, `first_attempt_at` FROM `login_attempts` WHERE `ip_hash` = ? LIMIT 1");
        $stmt->bind_param("s", $ipHash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $attempts = 1;
        $first = $now;
        if ($row && ($now - (int)$row['first_attempt_at']) <= $window) {
            $attempts = (int)$row['attempts'] + 1;
            $first = (int)$row['first_attempt_at'];
        }
        $lockedUntil = ($attempts >= $maxAttempts) ? ($now + $window) : 0;
        $up = $conn->prepare("
            INSERT INTO `login_attempts` (`ip_hash`, `attempts`, `first_attempt_at`, `locked_until`)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `attempts` = VALUES(`attempts`),
                `first_attempt_at` = VALUES(`first_attempt_at`),
                `locked_until` = VALUES(`locked_until`)
        ");
        $up->bind_param("siii", $ipHash, $attempts, $first, $lockedUntil);
        $up->execute();
    } catch (Throwable $e) {
    }
}

function clear_failed_logins(mysqli $conn): void {
    unset($_SESSION['login_attempts_count'], $_SESSION['login_attempts_first'], $_SESSION['login_locked_until']);
    if (!ensure_login_attempts_table($conn)) return;
    try {
        $ipHash = get_client_ip_hash();
        $del = $conn->prepare("DELETE FROM `login_attempts` WHERE `ip_hash` = ?");
        $del->bind_param("s", $ipHash);
        $del->execute();
    } catch (Throwable $e) {
    }
}

$rawRedirect = $_GET['redirect'] ?? ($_POST['redirect'] ?? '');
$safeRedirectValue = is_string($rawRedirect) ? safe_admin_redirect($rawRedirect, '') : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $emailVal = $email;

    $remainingLock = check_login_lockout($conn);

    if (!csrf_is_valid()) {
        $loginError = 'Session expirée ou requête invalide. Veuillez actualiser la page et réessayer.';
    } elseif ($remainingLock > 0) {
        $mins = (int)ceil($remainingLock / 60);
        $loginError = "Trop de tentatives échouées. Veuillez patienter {$mins} minute(s) avant de réessayer.";
    } elseif ($email === '' || $password === '' || strlen($email) > 190 || strlen($password) > 256) {
        $loginError = 'Identifiants invalides ou incomplets.';
    } else {
        $cleanEmail = strtolower($email);
        $stmt = $conn->prepare("SELECT * FROM `utilisateurs` WHERE LOWER(`email`) = ? AND `actif` = 1 LIMIT 1");
        $stmt->bind_param("s", $cleanEmail);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();

        $valid = false;
        if ($user) {
            $storedHash = (string)$user['mot_de_passe'];
            $hashInfo = password_get_info($storedHash);
            if ($hashInfo['algo'] !== null) {
                $valid = password_verify($password, $storedHash);
                if ($valid && password_needs_rehash($storedHash, PASSWORD_BCRYPT)) {
                    $newHash = password_hash($password, PASSWORD_BCRYPT);
                    $upd = $conn->prepare("UPDATE `utilisateurs` SET `mot_de_passe` = ? WHERE `id` = ?");
                    $uidTmp = (int)$user['id'];
                    $upd->bind_param("si", $newHash, $uidTmp);
                    $upd->execute();
                }
            } elseif ($storedHash !== '' && hash_equals($storedHash, $password)) {
                // Migration transparente d'un éventuel ancien mot de passe en clair vers Bcrypt
                $valid = true;
                $newHash = password_hash($password, PASSWORD_BCRYPT);
                $upd = $conn->prepare("UPDATE `utilisateurs` SET `mot_de_passe` = ? WHERE `id` = ?");
                $uidTmp = (int)$user['id'];
                $upd->bind_param("si", $newHash, $uidTmp);
                $upd->execute();
            }
        }

        if (!$valid) {
            record_failed_login($conn);
            $loginError = 'Identifiants incorrects ou compte inactif.';
        } else {
            clear_failed_logins($conn);
            session_regenerate_id(true);
            unset($_SESSION['csrf_token']);
            csrf_token();

            $_SESSION['admin_user'] = [
                'id'        => (int)$user['id'],
                'nom'       => $user['nom'],
                'email'     => $user['email'],
                'role'      => $user['role'],
                'poste'     => $user['poste'] ?? 'Gestionnaire',
                'telephone' => $user['telephone'] ?? '',
                'avatar'    => $user['avatar'] ?? null
            ];
            $dest = safe_admin_redirect((string)($_POST['redirect'] ?? $_GET['redirect'] ?? ''), $b . '/admin/');
            header('Location: ' . $dest);
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Connexion — Administration Imolode</title>
  <link rel="icon" type="image/svg+xml" href="<?= $b ?>/assets/images/logo.svg">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@300;400;500;600;700&family=Playfair+Display:wght@500;600&display=swap">
  <link rel="stylesheet" href="<?= $b ?>/admin/assets/css/admin.css">
</head>
<body class="login-page">
  <div class="login-card">
    <div class="login-brand">
      <img src="<?= $b ?>/assets/images/logo.svg" alt="Imolode Logo">
      <h1>Imolode</h1>
      <p>Portail d'administration</p>
    </div>

    <?php if ($loginError !== ''): ?>
      <div class="login-alert"><?= e($loginError) ?></div>
    <?php endif; ?>

    <form method="POST" action="<?= $b ?>/admin/login<?= $safeRedirectValue !== '' ? '?redirect=' . urlencode($safeRedirectValue) : '' ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="redirect" value="<?= e($safeRedirectValue) ?>">

      <div class="form-group" style="margin-bottom: 16px;">
        <label class="form-label" for="email">Adresse e-mail</label>
        <input type="email" id="email" name="email" class="form-input" placeholder="conseiller@immolode.dz" required autofocus autocomplete="username" value="<?= e($emailVal) ?>">
      </div>

      <div class="form-group" style="margin-bottom: 24px;">
        <label class="form-label" for="password">Mot de passe</label>
        <input type="password" id="password" name="password" class="form-input" placeholder="••••••••" required autocomplete="current-password">
      </div>

      <button type="submit" class="btn btn-primary" style="width: 100%;">
        Se connecter
      </button>
    </form>

    <div style="text-align: center; margin-top: 24px;">
      <a href="<?= $b ?>/client/" style="font-size: 0.82rem; color: var(--admin-text-muted); text-decoration: underline;">
        &larr; Retourner sur le site public
      </a>
    </div>
  </div>
</body>
</html>
