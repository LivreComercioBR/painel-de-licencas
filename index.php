<?php require __DIR__.'/bootstrap.php';
if (isset($_GET['logout'])) { session_destroy(); header('Location: index.php'); exit; }
if (!isLogged() && $_SERVER['REQUEST_METHOD'] === 'POST') { requireCsrf(); if (password_verify($_POST['password'] ?? '', $config['admin_password_hash'])) { $_SESSION['rmc_license_admin'] = true; header('Location: index.php'); exit; } $error = 'Senha inválida.'; }
if (!isLogged()): ?>
<!doctype html><html lang="pt-BR"><meta charset="utf-8"><title>Painel de Licenças RMC</title><link rel="stylesheet" href="assets/app.css"><main class="login"><h1>RMC Flow Oficina Pro</h1><p>Painel privado de licenças</p><?php if (!empty($error)) echo '<p class="error">'.$error.'</p>'; ?><form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars(csrf())?>"><input type="password" name="password" required placeholder="Senha do administrador" autofocus><button>Entrar</button></form></main></html><?php exit; endif;

if ($_SERVER['REQUEST_METHOD'] === 'POST') { requireCsrf();
    if (($_POST['action'] ?? '') === 'create') {
        $productCode = trim((string) ($_POST['product_code'] ?? ''));
        $product = db()->prepare("SELECT code FROM products WHERE code=? AND license_model='perpetual' AND status='active'");
        $product->execute([$productCode]);
        if (!$product->fetchColumn()) throw new RuntimeException('Selecione um produto permanente ativo.');
        $statement = db()->prepare('INSERT INTO licenses (license_code, product_code, customer_name, customer_email, customer_document, plan, status) VALUES (?, ?, ?, ?, ?, ?, "available")');
        $statement->execute([code(), $productCode, trim($_POST['customer_name']), trim($_POST['customer_email']), trim($_POST['customer_document']), 'local_perpetual']);
        header('Location: index.php?created=1'); exit;
    }
    if (($_POST['action'] ?? '') === 'toggle_license_block') {
        $licenseId = filter_var($_POST['license_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$licenseId) throw new RuntimeException('Invalid license.');
        db()->prepare("UPDATE licenses SET status=IF(status='blocked',IF(activation_payload IS NULL OR activation_payload='', 'available', 'activated'),'blocked') WHERE id=?")->execute([$licenseId]);
        header('Location: index.php?updated=1'); exit;
    }
    if (($_POST['action'] ?? '') === 'activate') {
        $licenseId = (int) $_POST['license_id']; $request = trim($_POST['request_code']);
        $row = db()->prepare('SELECT l.*, p.product_claim, p.features_json, p.license_model FROM licenses l JOIN products p ON p.code=l.product_code WHERE l.id = ?'); $row->execute([$licenseId]); $license = $row->fetch(PDO::FETCH_ASSOC);
        if (!$license || $license['status'] !== 'available' || !$request || $license['license_model'] !== 'perpetual') throw new RuntimeException('Licença indisponível ou código de solicitação inválido.');
        $features = $license['features_json'] ? json_decode($license['features_json'], true) : [];
        if (!is_array($features)) throw new RuntimeException('A configuração dos recursos deste produto é inválida.');
        $payload = ['product' => $license['product_claim'], 'license_code' => $license['license_code'], 'request_code' => $request, 'type' => 'local_perpetual', 'issued_at' => gmdate('c'), 'features' => $features];
        $signed = signLicense($payload, $license['product_code']);
        db()->prepare('UPDATE licenses SET status="activated", request_code=?, activation_payload=?, activated_at=NOW() WHERE id=?')->execute([$request, $signed, $licenseId]);
        header('Location: index.php?license='.$licenseId); exit;
    }
    if (($_POST['action'] ?? '') === 'issue_recovery') {
        $parts=explode('|',trim($_POST['recovery_request']??''));
        if(count($parts)!==3||$parts[0]!=='RMCREC1'||!$parts[1]||!$parts[2]||!preg_match('/^[a-f0-9]{32}$/i',$parts[2])) throw new RuntimeException('Solicitação de recuperação inválida.');
        // Sign using the same product claim and private key as this license.
        $licenseId=(int)($_POST['license_id']??0);
        $row=db()->prepare("SELECT l.*,p.product_claim,p.license_model FROM licenses l JOIN products p ON p.code=l.product_code WHERE l.id=? AND l.request_code=? AND l.status='activated' AND p.license_model='perpetual'"); $row->execute([$licenseId,$parts[1]]); $license=$row->fetch(PDO::FETCH_ASSOC);
        if(!$license) throw new RuntimeException('Nenhuma licença ativada corresponde a esta solicitação.');
        $expires=gmdate('c',time()+1200);
        $payload=['product'=>$license['product_claim'],'purpose'=>'admin_password_reset','license_code'=>$license['license_code'],'request_code'=>$license['request_code'],'recovery_nonce'=>$parts[2],'issued_at'=>gmdate('c'),'expires_at'=>$expires];
        $signed=signLicense($payload,$license['product_code']);
        db()->prepare('INSERT INTO license_recovery_events (license_id,request_nonce,expires_at) VALUES (?,?,?)')->execute([$licenseId,$parts[2],gmdate('Y-m-d H:i:s',time()+1200)]);
        $_SESSION['recovery_authorization']=$signed; header('Location: index.php?license='.$licenseId); exit;
    }
}
$licenses = db()->query('SELECT l.*, p.name AS product_name FROM licenses l JOIN products p ON p.code=l.product_code ORDER BY l.id DESC')->fetchAll(PDO::FETCH_ASSOC); $selected = null;
$perpetualProducts = db()->query("SELECT code, name FROM products WHERE license_model='perpetual' AND status='active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
if (!empty($_GET['license'])) { $q = db()->prepare('SELECT l.*, p.name AS product_name, p.license_model FROM licenses l JOIN products p ON p.code=l.product_code WHERE l.id=?'); $q->execute([(int)$_GET['license']]); $selected = $q->fetch(PDO::FETCH_ASSOC); }
$selectedCanSign = false;
if ($selected && $selected['status'] !== 'activated') {
    $productKeyPaths = $config['product_private_key_paths'] ?? [];
    $selectedKeyPath = $selected['product_code'] === 'oficina-pro-local'
        ? (string) ($config['private_key_path'] ?? '')
        : (string) (is_array($productKeyPaths) ? ($productKeyPaths[$selected['product_code']] ?? '') : '');
    $selectedCanSign = $selectedKeyPath !== '' && is_file($selectedKeyPath);
}
$recoveryAuthorization=$_SESSION['recovery_authorization']??null; unset($_SESSION['recovery_authorization']);
?>
<!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Painel de Licenças RMC</title><link rel="stylesheet" href="assets/app.css">
<style>
.licenses-table-scroll { max-width: 100%; overflow-x: auto; }
.licenses-table-scroll:focus-visible { outline: 2px solid #71eaff; outline-offset: 2px; }
.licenses-table { min-width: 840px; table-layout: fixed; }
.licenses-table th, .licenses-table td { overflow-wrap: anywhere; }
.license-actions { display: flex; flex-direction: column; align-items: flex-start; gap: 6px; }
.license-actions form { margin: 0; max-width: 100%; }
.license-actions button { max-width: 100%; white-space: normal; overflow-wrap: anywhere; }
</style>
<body><header><strong>RMC Sites — Central de Licenças</strong><nav><a href="subscriptions.php">Produtos e assinaturas</a><a href="conecta.php">RMC Conecta</a><a href="?logout=1">Sair</a></nav></header><main><h1>Licenças da Edição Local</h1><?php if (isset($_GET['created'])) echo '<p class="success">Licença criada com sucesso.</p>'; ?>
<section class="card"><h2>Nova venda</h2><form method="post" class="grid"><input type="hidden" name="csrf" value="<?=htmlspecialchars(csrf())?>"><input type="hidden" name="action" value="create"><label>Produto<select name="product_code" required><?php foreach ($perpetualProducts as $product): ?><option value="<?=htmlspecialchars($product['code'], ENT_QUOTES, 'UTF-8')?>"><?=htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8')?></option><?php endforeach; ?></select></label><label>Cliente<input name="customer_name" required></label><label>E-mail de compra<input name="customer_email" type="email" required></label><label>CPF/CNPJ<input name="customer_document"></label><button>Criar licença permanente</button></form></section>
<?php if ($selected): ?><section class="card"><h2><?=htmlspecialchars($selected['product_name'])?> — <?=htmlspecialchars($selected['license_code'])?></h2><?php if ($selected['status'] === 'activated'): ?><p class="success">Licença assinada. Copie o bloco abaixo e envie ao cliente.</p><textarea readonly rows="7"><?=htmlspecialchars($selected['activation_payload'])?></textarea><?php if ($selected['license_model'] === 'perpetual'): ?><hr><h3>Recuperação de administrador</h3><p>Receba do cliente a solicitação iniciada por <code>RMCREC1|</code>. A autorização emitida abaixo expira em 20 minutos e só pode ser usada naquela solicitação.</p><form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars(csrf())?>"><input type="hidden" name="action" value="issue_recovery"><input type="hidden" name="license_id" value="<?=$selected['id']?>"><label>Solicitação de recuperação<input name="recovery_request" required placeholder="RMCREC1|RMC-...|..."></label><button>Gerar autorização temporária</button></form><?php if($recoveryAuthorization): ?><p class="success">Autorização gerada. Copie o bloco abaixo e envie ao cliente.</p><textarea readonly rows="7"><?=htmlspecialchars($recoveryAuthorization)?></textarea><?php endif; ?><?php endif; ?><?php else: ?><?php if ($selectedCanSign): ?><form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars(csrf())?>"><input type="hidden" name="action" value="activate"><input type="hidden" name="license_id" value="<?=$selected['id']?>"><label>Código de solicitação do computador<input name="request_code" required placeholder="RMC-..."></label><button>Gerar licença assinada</button></form><?php else: ?><p class="error">A chave privada deste produto ainda não está configurada no arquivo privado do painel.</p><?php endif; ?><?php endif; ?></section><?php endif; ?>
<section class="card"><h2 id="licenses-heading">Licenças</h2><p>Bloquear aqui altera o cadastro central; uma licença offline já ativada no computador do cliente não é desativada remotamente. Os registros são preservados para auditoria.</p><div class="licenses-table-scroll" role="region" aria-labelledby="licenses-heading" tabindex="0">
<table class="licenses-table">
<colgroup><col style="width:14%"><col style="width:23%"><col style="width:14%"><col style="width:12%"><col style="width:17%"><col style="width:8%"><col style="width:12%"></colgroup>
<thead><tr><th scope="col">Código</th><th scope="col">Solicitação do computador</th><th scope="col">Produto</th><th scope="col">Cliente</th><th scope="col">E-mail</th><th scope="col">Status</th><th scope="col">Ações</th></tr></thead><tbody><?php foreach ($licenses as $license): ?><tr><td><?=htmlspecialchars($license['license_code'])?></td><td><?=htmlspecialchars($license['request_code']??'-')?></td><td><?=htmlspecialchars($license['product_name'])?></td><td><?=htmlspecialchars($license['customer_name'])?></td><td><?=htmlspecialchars($license['customer_email'])?></td><td><?=htmlspecialchars($license['status'])?></td><td><div class="license-actions"><a href="?license=<?=$license['id']?>">Abrir</a><form method="post"><input type="hidden" name="csrf" value="<?=htmlspecialchars(csrf())?>"><input type="hidden" name="action" value="toggle_license_block"><input type="hidden" name="license_id" value="<?=$license['id']?>"><button class="secondary" title="Bloqueia somente o registro central; não desativa um app offline já ativado." onclick="return confirm('Confirma a alteração do status deste registro?')"><?=$license['status']==='blocked'?'Reativar':'Bloquear registro'?></button></form></div></td></tr><?php endforeach; ?></tbody></table></div></section></main></body></html>
