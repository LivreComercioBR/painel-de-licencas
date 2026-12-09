# RMC Conecta na Central de Licenças

## Instalação

1. Atualize os arquivos privados do checkout no diretório `/home1/rona7916/private/rmc-conecta/`. Copie `commerce/private/card-admin.php` e a versão correspondente de `commerce/private/manage.php` do repositório `LivreComercioBR/rmc-conecta`. Mantenha o `config.php` já instalado. O módulo usa as tabelas existentes do Conecta.
2. Publique a atualização deste painel pelo deploy do cPanel. A tarefa `.cpanel.yml` copia `conecta.php` junto com as páginas da Central. Se houver deploy manual, copie `conecta.php`, `index.php` e `subscriptions.php` para o diretório público do painel.
3. Entre na Central com a senha habitual. Abra **RMC Conecta** pelo menu superior ou pela página **Produtos e assinaturas**. Confira os pedidos e cartões existentes antes de ativar um cartão.

Os dois aplicativos devem estar na mesma conta da hospedagem e o PHP do painel deve conseguir ler o módulo privado. Se a instalação usar outro diretório, defina `conecta_admin_path` com o caminho absoluto de `card-admin.php` no arquivo privado `license-config.php` do painel.

## Operação

- Após a publicação de um cartão vinculado a uma compra aprovada, informe seu identificador e a referência do pedido. A Central inicia a validade de 12 meses, vincula o pedido ao cartão e exibe o código para entregar ao cliente.
- Para um cartão pago já publicado, informe seu identificador e o vencimento acordado. Os cartões gratuitos podem continuar fora da cobrança.
- O código só é exibido após o cadastro, a ativação ou a emissão. Uma nova emissão invalida o código anterior e preserva o vencimento.
- O checkout continua processando as renovações avulsas. A Central mostra a validade do mesmo cartão e os últimos 100 pedidos. A publicação do cartão e o envio do código ao cliente são manuais.
- Pedidos de teste reconhecidos pelo identificador do Mercado Pago têm o rótulo **teste**. Para validar o fluxo, use um identificador de cartão exclusivo de teste.
