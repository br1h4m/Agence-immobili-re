<?php
/**
 * config/db.php - Connexion MySQLi à la base de données immolode + fonctions utilitaires de base
 */
declare(strict_types=1);

// -----------------------------------------------------------------------
// BASE_URL : site hébergé à la racine du domaine (InfinityFree & htdocs local)
// -----------------------------------------------------------------------
if (!defined('BASE_URL')) {
    define('BASE_URL', '');
}

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__));
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// -----------------------------------------------------------------------
// Connexion BDD — surcharge optionnelle via config/local.php (ex: InfinityFree)
// -----------------------------------------------------------------------
$db_host = '127.0.0.1';
$db_user = 'root';
$db_pass = '';
$db_name = 'immolode';
$db_port = 3306;

if (file_exists(__DIR__ . '/local.php')) {
    include __DIR__ . '/local.php';
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = new mysqli($db_host, $db_user, $db_pass, $db_name, (int)$db_port);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    // En local uniquement : créer automatiquement la BDD si elle n'existe pas encore (code 1049)
    if ($e->getCode() === 1049) {
        try {
            $conn = new mysqli($db_host, $db_user, $db_pass, '', (int)$db_port);
            $conn->query("CREATE DATABASE IF NOT EXISTS `{$db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $conn->select_db($db_name);
            $conn->set_charset('utf8mb4');
        } catch (mysqli_sql_exception $e2) {
            die("<div style='font-family:sans-serif;padding:20px;background:#FFF0F0;border:1px solid #FFC0C0;color:#900;border-radius:8px;'>
                    <h3>Erreur de connexion à la base de données MySQL</h3>
                    <p><strong>Détail :</strong> " . htmlspecialchars($e2->getMessage()) . "</p>
                 </div>");
        }
    } else {
        die("<div style='font-family:sans-serif;padding:20px;background:#FFF0F0;border:1px solid #FFC0C0;color:#900;border-radius:8px;'>
                <h3>Erreur de connexion à la base de données MySQL</h3>
                <p>Vérifiez la configuration dans <code>config/db.php</code> (ou <code>config/local.php</code>).</p>
                <p><strong>Détail :</strong> " . htmlspecialchars($e->getMessage()) . "</p>
             </div>");
    }
}

function e($str): string {
    return htmlspecialchars((string)($str ?? ''), ENT_QUOTES, 'UTF-8');
}

function format_price($price, ?string $period = null): string {
    if ($price === null || $price === '' || !is_numeric($price)) {
        return 'Prix sur demande';
    }
    $formatted = number_format((float)$price, 0, ',', ' ') . ' DA';
    if (!empty($period)) {
        $formatted .= ' / ' . e($period);
    }
    return $formatted;
}

function format_surface($surface): string {
    if ($surface === null || $surface === '' || !is_numeric($surface) || (float)$surface <= 0) {
        return '—';
    }
    return number_format((float)$surface, 0, ',', ' ') . ' m²';
}

function format_date(?string $dateStr): string {
    if (empty($dateStr)) return '—';
    $ts = strtotime($dateStr);
    if (!$ts) return e($dateStr);
    $mois = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
    return date('j', $ts) . ' ' . $mois[(int)date('n', $ts) - 1] . ' ' . date('Y', $ts);
}

function format_datetime(?string $dateStr): string {
    if (empty($dateStr)) return '—';
    $ts = strtotime($dateStr);
    if (!$ts) return e($dateStr);
    return format_date($dateStr) . ' à ' . date('H:i', $ts);
}

/**
 * Résout une URL d'image/document stockée en BDD vers une URL racine propre utilisable dans <img src>.
 * Fonctionne à la racine (InfinityFree et htdocs local) et nettoie d'éventuels anciens préfixes.
 */
function asset_url(?string $path): string {
    $path = trim((string)$path);
    if ($path === '') return '';

    // URL externe ou data URI -> intacte
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, 'data:')) {
        return $path;
    }

    // Normaliser séparateurs Windows et retirer ../ éventuels ou ancien préfixe /immolode-php/
    $path = str_replace('\\', '/', $path);
    $path = preg_replace('#^(\.\./)+#', '', $path) ?? $path;
    $path = preg_replace('#^/?immolode-php/#i', '/', $path) ?? $path;
    $path = preg_replace('#^/?uploads/uploads/#i', 'uploads/', $path) ?? $path;

    $base = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';

    // Déjà préfixé par BASE_URL non vide -> ne pas doubler
    if ($base !== '' && str_starts_with($path, $base . '/')) {
        return $path;
    }

    $clean = ltrim($path, '/');

    // Si c'est un sous-dossier connu de uploads sans le préfixe "uploads/"
    if (preg_match('#^(properties|avatars|cms|documents|signatures)/#', $clean)) {
        $clean = 'uploads/' . $clean;
    }

    return $base . '/' . $clean;
}

/**
 * Récupère tous les paramètres de l'agence depuis la table `parametres`
 */
function load_site_settings(mysqli $conn): array {
    $settings = [];
    $res = $conn->query("SELECT `cle`, `valeur` FROM `parametres`");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $settings[$row['cle']] = $row['valeur'];
        }
    }
    return $settings;
}
