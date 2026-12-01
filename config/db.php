<?php
/**
 * config/db.php - Connexion MySQLi à la base de données immolode + sécurité, sessions, CSRF et utilitaires
 */
declare(strict_types=1);

// -----------------------------------------------------------------------
// Masquer les erreurs techniques en production (InfinityFree) tout en loguant
// -----------------------------------------------------------------------
$httpHost = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
$hostOnly = explode(':', $httpHost)[0];
$isLocalEnv = (PHP_SAPI === 'cli') || in_array($hostOnly, ['localhost', '127.0.0.1', '::1'], true);
if (!$isLocalEnv) {
    @ini_set('display_errors', '0');
    @ini_set('log_errors', '1');
}

// -----------------------------------------------------------------------
// En-têtes de sécurité HTTP émis côté PHP (compatibles InfinityFree sans mod_headers)
// -----------------------------------------------------------------------
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(self)');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://unpkg.com; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://unpkg.com; font-src 'self' https://fonts.gstatic.com data:; img-src 'self' data: blob: https:; connect-src 'self' https://nominatim.openstreetmap.org; frame-ancestors 'self'; base-uri 'self'; form-action 'self';");
}

// -----------------------------------------------------------------------
// Compatibilité PHP 7.4 (si l'hébergeur exécute une version antérieure à PHP 8)
// -----------------------------------------------------------------------
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool {
        return $needle === '' || substr($haystack, -strlen($needle)) === $needle;
    }
}

// -----------------------------------------------------------------------
// BASE_URL : site hébergé à la racine du domaine (InfinityFree & htdocs local)
// -----------------------------------------------------------------------
if (!defined('BASE_URL')) {
    define('BASE_URL', '');
}

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__));
}

if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    session_start([
        'cookie_httponly' => true,
        'cookie_secure'   => $isHttps,
        'use_strict_mode' => true,
        'cookie_samesite' => 'Lax',
    ]);
} elseif (session_status() === PHP_SESSION_NONE && PHP_SAPI === 'cli') {
    @session_start();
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
    if ($e->getCode() === 1049 && $isLocalEnv && preg_match('/^[a-zA-Z0-9_]+$/', (string)$db_name)) {
        try {
            $conn = new mysqli($db_host, $db_user, $db_pass, '', (int)$db_port);
            $conn->query("CREATE DATABASE IF NOT EXISTS `{$db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $conn->select_db($db_name);
            $conn->set_charset('utf8mb4');
        } catch (mysqli_sql_exception $e2) {
            error_log('MySQL init error: ' . $e2->getMessage());
            http_response_code(503);
            die("<div style='font-family:sans-serif;padding:20px;background:#FFF0F0;border:1px solid #FFC0C0;color:#900;border-radius:8px;'>
                    <h3>Erreur de connexion à la base de données MySQL</h3>
                    <p><strong>Détail :</strong> " . htmlspecialchars($e2->getMessage(), ENT_QUOTES, 'UTF-8') . "</p>
                 </div>");
        }
    } else {
        error_log('MySQL connection error: ' . $e->getMessage());
        http_response_code(503);
        if ($isLocalEnv) {
            die("<div style='font-family:sans-serif;padding:20px;background:#FFF0F0;border:1px solid #FFC0C0;color:#900;border-radius:8px;'>
                    <h3>Erreur de connexion à la base de données MySQL</h3>
                    <p>Vérifiez la configuration dans <code>config/db.php</code> (ou <code>config/local.php</code>).</p>
                    <p><strong>Détail :</strong> " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "</p>
                 </div>");
        }
        die("<div style='font-family:sans-serif;padding:20px;background:#FFF0F0;border:1px solid #FFC0C0;color:#900;border-radius:8px;'>
                <h3>Service temporairement indisponible</h3>
                <p>Impossible d'établir la connexion avec la base de données pour le moment.</p>
             </div>");
    }
}

function e($str): string {
    if ($str === null || is_array($str) || is_object($str)) {
        return '';
    }
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

function safe_str($val, string $default = ''): string {
    return is_string($val) ? trim($val) : $default;
}

/**
 * Génère ou retourne le jeton CSRF de la session courante.
 */
function csrf_token(): string {
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Champ caché HTML prêt à être inséré dans un formulaire POST.
 */
function csrf_field(): string {
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/**
 * Vérifie si le jeton CSRF transmis en POST ou via en-tête X-CSRF-Token est valide.
 */
function csrf_is_valid(): bool {
    $expected = $_SESSION['csrf_token'] ?? '';
    $rawPost = $_POST['_csrf'] ?? null;
    $rawHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    $provided = is_string($rawPost) ? $rawPost : (is_string($rawHeader) ? $rawHeader : '');
    if (!is_string($expected) || $expected === '' || $provided === '') {
        return false;
    }
    return hash_equals($expected, $provided);
}

/**
 * Interrompt la requête HTTP 403 si le jeton CSRF est invalide.
 */
function csrf_verify_or_abort(bool $isJson = false): void {
    if (!csrf_is_valid()) {
        http_response_code(403);
        if ($isJson) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Jeton de sécurité CSRF invalide ou expiré. Rechargez la page.']);
            exit;
        }
        die("<div style='font-family:sans-serif;max-width:520px;margin:60px auto;padding:24px;background:#FFF5F5;border:1px solid #FECACA;color:#991B1B;border-radius:8px;'>
                <h3 style='margin-top:0'>Requête refusée (sécurité CSRF)</h3>
                <p>Votre session a expiré ou la requête est invalide. Veuillez revenir en arrière, actualiser la page et réessayer.</p>
             </div>");
    }
}

/**
 * Valide qu'une chaîne est soit une URL http(s) sûre, soit (si autorisé) un chemin local /uploads/... sûr.
 */
function is_safe_url_or_upload(?string $url, bool $allowRelativeUpload = true): bool {
    $url = trim((string)$url);
    if ($url === '') {
        return true;
    }
    if (preg_match('/[\x00-\x1F\x7F\\\\]/', $url) || str_contains($url, '..')) {
        return false;
    }
    if (preg_match('#^https?://#i', $url)) {
        return filter_var($url, FILTER_VALIDATE_URL) !== false;
    }
    if ($allowRelativeUpload) {
        $clean = ltrim($url, '/');
        $clean = preg_replace('#^immolode-php/#i', '', $clean) ?? $clean;
        return (bool)preg_match('#^(?:uploads/)?(?:properties|avatars|cms|documents|signatures)/[a-zA-Z0-9_.\-/]+$#', $clean);
    }
    return false;
}

/**
 * Retourne un lien externe sûr (http:// ou https://) ou une valeur de repli (bloque javascript:/data:).
 */
function safe_external_href(?string $url, string $fallback = '#'): string {
    $url = trim((string)$url);
    if ($url !== '' && preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL) !== false) {
        return $url;
    }
    return $fallback;
}

/**
 * Encode une valeur PHP en JSON sûr pour injection dans une balise <script> (bloque </script>).
 */
function safe_json_for_script($value): string {
    return json_encode(
        $value,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) ?: 'null';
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
 * Les fichiers confidentiels (documents, signatures) passent par le proxy authentifié /admin/media.
 */
function asset_url(?string $path): string {
    $path = trim((string)$path);
    if ($path === '') return '';

    // URL externe http(s) ou image raster base64 sûre uniquement (bloque javascript: et svg+xml)
    if (preg_match('#^https?://#i', $path)) {
        return $path;
    }
    if (preg_match('#^data:image/(?:png|jpeg|jpg|webp|gif);base64,[A-Za-z0-9+/=\s]+$#', $path)) {
        return $path;
    }

    // Normaliser séparateurs Windows et bloquer tout autre schéma URI (javascript:, data:image/svg+xml, etc.)
    $path = str_replace('\\', '/', $path);
    if (preg_match('/[\x00-\x1F\x7F]/', $path) || preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*:#', $path)) {
        return '';
    }

    // Tolérer uniquement un éventuel préfixe ../ hérité devant uploads/ ou assets/, bloquer tout autre ..
    $path = preg_replace('#^(?:\.\./)+(?=(?:uploads|assets)/)#i', '', $path) ?? $path;
    if (str_contains($path, '..')) {
        return '';
    }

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

    // Les pièces d'identité et signatures sont protégées derrière /admin/media
    if (preg_match('#^uploads/(documents|signatures)/#', $clean)) {
        $encodedParts = implode('/', array_map('rawurlencode', explode('/', $clean)));
        return $base . '/admin/media?file=' . $encodedParts;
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
