<?php
declare(strict_types=1);

use RmcConecta\Admin;

require __DIR__ . '/bootstrap.php';
requireLogin();
header('Cache-Control: no-store');

$path = $config['conecta_admin_path'] ?? dirname($configPath, 2) . '/rmc-conecta/card-admin.php';
$page = filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: 1;
$flash = $_SESSION['conecta_flash'] ?? [];
unset($_SESSION['conecta_flash']);
$error = $flash['error'] ?? '';
$orders = $cards = [];
$available = false;
$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$dateBr = static fn (string $date): string => implode('/', array_reverse(explode('-', $date)));

try {
    if (!is_string($path) || !is_file($path)) {
        throw new RuntimeException('Módulo privado do RMC Conecta indisponível.');
    }
    require_once $path;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (empty($_SESSION['csrf']) || !is_string($_POST['csrf'] ?? null)) {
            http_response_code(419);
            exit('Solicitação inválida.');
        }
        requireCsrf();
        $input = static fn (string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
        $slug = $input('slug');
        try {
            $db = Admin\connect();
            $result = match ($input('action')) {
                'activate' => Admin\activate($db, $slug, $input('reference')),
                'register' => Admin\register($db, $slug, $input('expiry')),
                'rotate' => ['code' => Admin\rotateCode($db, $slug)],
                default => throw new InvalidArgumentException('Ação inválida.'),
            };
            $_SESSION['conecta_flash'] = $result + ['slug' => $slug];
        } catch (InvalidArgumentException $exception) {
            $_SESSION['conecta_flash'] = ['error' => $exception->getMessage()];
        }
        header('Location: conecta.php' . ($page > 1 ? '?pagina=' . $page : ''), true, 303);
        exit;
    }
    $db = Admin\connect();
    $orders = Admin\orders($db);
    $cards = Admin\cards($db, $page);
    $available = true;
} catch (Throwable $exception) {
    error_log('Central RMC Conecta: ' . $exception::class . ' (' . $exception->getCode() . ')');
    http_response_code(503);
    $error = 'O gerenciamento do RMC Conecta está indisponível. Confira a instalação do módulo privado e a conexão com o banco do Conecta.';
}

$csrfToken = $e(csrf());
$today = $available ? today() : '';
$statuses = ['approved' => 'Aprovado', 'waiting' => 'Aguardando pagamento', 'review' => 'Em revisão'];
?>
<!doctype html>
<html lang="pt-BR">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>RMC Conecta | Central RMC Sites</title>
<link rel="stylesheet" href="assets/app.css">
<style>
header, nav { flex-wrap: wrap; gap: 12px; }
.conecta-table { min-width: 650px; }
.conecta-table td { overflow-wrap: anywhere; }
.conecta-pagination { display: flex; gap: 16px; margin-top: 16px; }
</style>
<body>
<header><strong>Central RMC Sites</strong><nav><a href="index.php">Licenças permanentes</a><a href="subscriptions.php">Produtos e assinaturas</a><a href="index.php?logout=1">Sair</a></nav></header>
<main>
<h1>RMC Conecta</h1>
<p>Ative cartões digitais e acompanhe as renovações anuais avulsas.</p>
<?php if ($error !== ''): ?><p role="alert" class="error"><?= $e($error) ?></p><?php endif; ?>
<?php if (isset($flash['code'])): ?>
<section class="card">
<h2>Código de renovação de <?= $e($flash['slug']) ?></h2>
<?php if (isset($flash['expiry'])): ?><p>Vencimento: <?= $e($dateBr($flash['expiry'])) ?></p><?php endif; ?>
<label>Copie e envie ao cliente <input readonly value="<?= $e($flash['code']) ?>" spellcheck="false" autocomplete="off"></label>
</section>
<?php endif; ?>
<?php if ($available): ?>
<section class="card">
<h2>Ativar uma compra aprovada</h2>
<p>Após publicar o cartão, informe o identificador da página e a referência do pedido. A validade inicial é de 12 meses a partir da ativação.</p>
<form method="post" class="grid">
<input type="hidden" name="csrf" value="<?= $csrfToken ?>">
<input type="hidden" name="action" value="activate">
<label>Identificador do cartão <input name="slug" maxlength="96" pattern="[a-z0-9]+(?:\-[a-z0-9]+)*" placeholder="nome-da-empresa" required></label>
<label>Referência do pedido <input name="reference" minlength="32" maxlength="32" pattern="[a-f0-9]{32}" required></label>
<button>Ativar cartão</button>
</form>
</section>
<section class="card">
<h2>Cadastrar cartão pago já publicado</h2>
<p>Informe o vencimento acordado com o cliente para habilitar futuras renovações no checkout.</p>
<form method="post" class="grid">
<input type="hidden" name="csrf" value="<?= $csrfToken ?>">
<input type="hidden" name="action" value="register">
<label>Identificador do cartão <input name="slug" maxlength="96" pattern="[a-z0-9]+(?:\-[a-z0-9]+)*" placeholder="nome-da-empresa" required></label>
<label>Vencimento <input type="date" name="expiry" required></label>
<button>Cadastrar cartão</button>
</form>
</section>
<section class="card">
<h2>Cartões cadastrados</h2>
<?php if (!$cards): ?><p>Nenhum cartão nesta página.</p><?php endif; ?>
<div class="table-wrap" role="region" aria-label="Cartões cadastrados" tabindex="0">
<table class="conecta-table"><thead><tr><th>Cartão</th><th>Vencimento</th><th>Situação</th><th>Ação</th></tr></thead><tbody>
<?php foreach (array_slice($cards, 0, 50) as $card): ?>
<tr>
<td><a href="https://rmcsites.com.br/conecta/<?= $e(rawurlencode($card['slug'])) ?>/"><?= $e($card['slug']) ?></a></td>
<td><?= $e($dateBr($card['valid_until'])) ?></td>
<td><?= $card['valid_until'] < $today ? 'Vencido' : 'Dentro da validade' ?></td>
<td><details><summary>Emitir novo código</summary>
<p>Ao confirmar, o código anterior perde a validade.</p>
<form method="post">
<input type="hidden" name="csrf" value="<?= $csrfToken ?>">
<input type="hidden" name="action" value="rotate">
<input type="hidden" name="slug" value="<?= $e($card['slug']) ?>">
<button class="secondary">Confirmar emissão</button>
</form>
</details></td>
</tr>
<?php endforeach; ?>
</tbody></table>
</div>
<div class="conecta-pagination">
<?php if ($page > 1): ?><a href="?pagina=<?= $page - 1 ?>">Página anterior</a><?php endif; ?>
<?php if (count($cards) > 50 && $page < 1000000): ?><a href="?pagina=<?= $page + 1 ?>">Próxima página</a><?php endif; ?>
</div>
</section>
<section class="card">
<h2>Últimos 100 pedidos</h2>
<?php if (!$orders): ?><p>Nenhum pedido registrado.</p><?php endif; ?>
<div class="table-wrap" role="region" aria-label="Pedidos do RMC Conecta" tabindex="0">
<table class="conecta-table"><thead><tr><th>Referência e data</th><th>Tipo</th><th>Situação</th><th>E-mail</th><th>Cartão</th></tr></thead><tbody>
<?php foreach ($orders as $order): ?>
<tr>
<td><code><?= $e($order['reference']) ?></code><br><small><?= $e($order['created_at']) ?></small></td>
<td><?= $order['kind'] === 'purchase' ? 'Compra' : 'Renovação' ?><?= str_starts_with($order['provider_order_id'] ?? '', 'ORDTST') ? ' (teste)' : '' ?></td>
<td><?= $e($statuses[$order['status']] ?? $order['status']) ?><?= $order['kind'] === 'purchase' && $order['status'] === 'approved' && $order['slug'] === null ? ' · Aguardando ativação' : '' ?></td>
<td><?= $e($order['email'] ?? '—') ?></td>
<td><?= $e($order['slug'] ?? '—') ?></td>
</tr>
<?php endforeach; ?>
</tbody></table>
</div>
</section>
<?php endif; ?>
</main>
</body>
</html>
