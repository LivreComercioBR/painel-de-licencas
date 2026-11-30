<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function recoveryResponse(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') recoveryResponse(405, ['error' => 'Use a solicitação de recuperação novamente.']);
$raw = file_get_contents('php://input', false, null, 0, 8193);
if (!is_string($raw) || strlen($raw) > 8192) recoveryResponse(413, ['error' => 'Solicitação inválida.']);
$input = json_decode($raw, true);
if (!is_array($input)) recoveryResponse(400, ['error' => 'Solicitação inválida.']);

$action = (string) ($input['action'] ?? '');
$productCode = strtolower(trim((string) ($input['product_code'] ?? '')));
$licenseCode = strtoupper(trim((string) ($input['license_code'] ?? '')));
$requestCode = strtoupper(trim((string) ($input['request_code'] ?? '')));
$nonce = strtoupper(trim((string) ($input['nonce'] ?? '')));

if (!in_array($action, ['request', 'complete'], true)
    || !in_array($productCode, ['comercio-local', 'oficina-pro-local'], true)
    || !preg_match('/^RMC-[A-Z0-9-]{8,64}$/', $licenseCode)
    || !preg_match('/^RMC-[A-Z0-9]{16,64}$/', $requestCode)
    || !preg_match('/^[A-F0-9]{32}$/', $nonce)) {
    recoveryResponse(400, ['error' => 'Confira os dados e tente novamente.']);
}

try {
    $pdo = db();
    $find = $pdo->prepare("SELECT l.id, l.customer_name, l.customer_email, l.status, p.product_claim
        FROM licenses l JOIN products p ON p.code=l.product_code
        WHERE l.license_code=? AND l.product_code=? AND l.request_code=? AND l.status='activated'");
    $find->execute([$licenseCode, $productCode, $requestCode]);
    $license = $find->fetch(PDO::FETCH_ASSOC);

    if ($action === 'request') {
        // Always return the same response for unknown e-mails/licenses to avoid account discovery.
        $generic = ['accepted' => true, 'message' => 'Se os dados corresponderem ao cadastro, enviaremos um código ao e-mail.'];
        if (!$license) recoveryResponse(200, $generic);

        $count = $pdo->prepare('SELECT COUNT(*) FROM license_password_recovery_codes WHERE license_id=? AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)');
        $count->execute([(int) $license['id']]);
        if ((int) $count->fetchColumn() >= 5) recoveryResponse(200, $generic);
        $recent = $pdo->prepare('SELECT id FROM license_password_recovery_codes WHERE license_id=? AND sent_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 SECOND) LIMIT 1');
        $recent->execute([(int) $license['id']]);
        if ($recent->fetchColumn()) recoveryResponse(200, $generic);

        $plainCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expires = gmdate('Y-m-d H:i:s', time() + 900);
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE license_password_recovery_codes SET consumed_at=UTC_TIMESTAMP() WHERE license_id=? AND consumed_at IS NULL')->execute([(int) $license['id']]);
        $deliveryEmail = strtolower((string) $license['customer_email']);
        $pdo->prepare('INSERT INTO license_password_recovery_codes (license_id, product_code, request_code, email, request_nonce, code_hash, expires_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([(int) $license['id'], $productCode, $requestCode, $deliveryEmail, $nonce, password_hash($plainCode, PASSWORD_DEFAULT), $expires]);
        $recoveryId = (int) $pdo->lastInsertId();
        $pdo->commit();

        $configEmail = (string) ($config['recovery_from_email'] ?? 'admin@rmcsites.com.br');
        $configName = (string) ($config['recovery_from_name'] ?? 'RMC Sites');
        if (!filter_var($configEmail, FILTER_VALIDATE_EMAIL)) {
            $pdo->prepare('DELETE FROM license_password_recovery_codes WHERE id=?')->execute([$recoveryId]);
            error_log('Password recovery sender address is invalid.');
            recoveryResponse(503, ['error' => 'O envio de e-mail ainda não está configurado. Tente mais tarde ou contate o suporte.']);
        }
        $subject = 'Código para recuperar o acesso - RMC Sites';
        $body = "Olá, {$license['customer_name']}.\n\nSeu código para redefinir a senha do administrador é: {$plainCode}\n\nO código expira em 15 minutos e pode ser usado uma única vez. Se você não solicitou essa recuperação, ignore esta mensagem.\n\nRMC Sites";
        $headers = "From: {$configName} <{$configEmail}>\r\nReply-To: {$configEmail}\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8";
        if (!mail($deliveryEmail, $subject, $body, $headers)) {
            $pdo->prepare('DELETE FROM license_password_recovery_codes WHERE id=?')->execute([$recoveryId]);
            error_log('Password recovery email delivery failed for license '.$licenseCode);
            recoveryResponse(503, ['error' => 'Não foi possível enviar o e-mail agora. Tente novamente mais tarde.']);
        }
        recoveryResponse(200, $generic);
    }

    if (!$license) {
        recoveryResponse(422, ['error' => 'Código inválido ou expirado. Solicite outro código.']);
    }
    $pdo->beginTransaction();
    $query = $pdo->prepare('SELECT * FROM license_password_recovery_codes WHERE license_id=? AND product_code=? AND request_code=? AND request_nonce=? AND consumed_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE');
    $query->execute([(int) $license['id'], $productCode, $requestCode, $nonce]);
    $record = $query->fetch(PDO::FETCH_ASSOC);
    $submittedCode = trim((string) ($input['code'] ?? ''));
    if (!$record || (int) $record['attempts'] >= 5 || strtotime((string) $record['expires_at'].' UTC') <= time()) {
        if ($record) $pdo->prepare('UPDATE license_password_recovery_codes SET consumed_at=UTC_TIMESTAMP() WHERE id=?')->execute([(int) $record['id']]);
        $pdo->commit();
        recoveryResponse(422, ['error' => 'Código inválido ou expirado. Solicite outro código.']);
    }
    if (!password_verify($submittedCode, (string) $record['code_hash'])) {
        $pdo->prepare('UPDATE license_password_recovery_codes SET attempts=attempts+1 WHERE id=?')->execute([(int) $record['id']]);
        $pdo->commit();
        recoveryResponse(422, ['error' => 'Código inválido ou expirado. Solicite outro código.']);
    }

    $payload = [
        'product' => $license['product_claim'],
        'purpose' => 'admin_password_reset',
        'license_code' => $licenseCode,
        'request_code' => $requestCode,
        'recovery_nonce' => $nonce,
        'issued_at' => gmdate('c'),
        'expires_at' => gmdate('c', time() + 300),
    ];
    $authorization = signLicense($payload, $productCode);
    $pdo->prepare('UPDATE license_password_recovery_codes SET consumed_at=UTC_TIMESTAMP() WHERE id=?')->execute([(int) $record['id']]);
    $pdo->commit();
    recoveryResponse(200, ['recovery_authorization' => $authorization]);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Password recovery failed: '.$exception->getMessage());
    recoveryResponse(500, ['error' => 'Falha temporária ao processar a recuperação. Tente mais tarde.']);
}
