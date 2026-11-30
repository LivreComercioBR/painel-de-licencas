<?php
declare(strict_types=1);

$configPath = '/home1/rona7916/private/rmc-flow-licenses/license-config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    exit('Configuração privada não encontrada. Consulte o README.');
}
$config = require $configPath;

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('rmc_flow_license_center');
    session_set_cookie_params(['httponly' => true, 'secure' => !empty($_SERVER['HTTPS']), 'samesite' => 'Strict']);
    session_start();
}

function db(): PDO {
    global $config;
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO('mysql:host='.$config['db_host'].';dbname='.$config['db_name'].';charset=utf8mb4', $config['db_user'], $config['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
    return $pdo;
}
function csrf(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32)); return $_SESSION['csrf']; }
function requireCsrf(): void { if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(419); exit('Solicitação inválida.'); } }
function isLogged(): bool { return !empty($_SESSION['rmc_license_admin']); }
function requireLogin(): void { if (!isLogged()) { header('Location: index.php'); exit; } }
function code(): string { return 'RMC-'.strtoupper(bin2hex(random_bytes(3))).'-'.strtoupper(bin2hex(random_bytes(3))).'-'.strtoupper(bin2hex(random_bytes(3))); }
function b64url(string $value): string { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); }
function signLicense(array $payload, ?string $productCode = null): string {
    global $config;
    $keyPath = $config['private_key_path'];
    if ($productCode !== null && $productCode !== 'oficina-pro-local') {
        $productKeys = $config['product_private_key_paths'] ?? [];
        if (!is_array($productKeys) || empty($productKeys[$productCode])) {
            throw new RuntimeException('A chave privada deste produto ainda não foi configurada.');
        }
        $keyPath = (string) $productKeys[$productCode];
    }
    $private = @file_get_contents($keyPath);
    if (!$private || !extension_loaded('openssl')) throw new RuntimeException('Chave privada RSA ou extensão OpenSSL indisponível.');
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!openssl_sign($json, $signature, $private, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Não foi possível assinar a licença.');
    return b64url($json).'.'.b64url($signature);
}
function ensureRecoveryEvents(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS license_recovery_events (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        license_id INT UNSIGNED NOT NULL,
        request_nonce VARCHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX license_recovery_events_license_id_index (license_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}
ensureRecoveryEvents();
function ensurePasswordRecoveryCodes(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS license_password_recovery_codes (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        license_id INT UNSIGNED NOT NULL,
        product_code VARCHAR(64) NOT NULL,
        request_code VARCHAR(80) NOT NULL,
        email VARCHAR(190) NOT NULL,
        request_nonce VARCHAR(64) NOT NULL,
        code_hash VARCHAR(255) NOT NULL,
        expires_at DATETIME NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        consumed_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX password_recovery_license_created_index (license_id, created_at),
        INDEX password_recovery_request_nonce_index (request_nonce)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}
ensurePasswordRecoveryCodes();
