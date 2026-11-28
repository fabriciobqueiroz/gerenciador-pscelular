# Gerenciador PS Celular

Sistema de gestão da PS Celular: ordens de serviço, vendas, orçamentos, PDV, financeiro, clientes, fornecedores, estoque e dados para notas fiscais.

Roda em hospedagem com PHP 7.4+ e MySQL (HostGator / cPanel). Instalação: veja `LEIA-ME.txt`.

## Atualizações
O administrador vê o aviso **“Nova versão disponível”** dentro do sistema e clica em **Atualizar agora**.
O arquivo `atualizar.php` baixa deste repositório os arquivos listados em `versao.json` (somente `index.html`, `api.php` e `atualizar.php`).

O `config.php` (senha do banco) **nunca** fica neste repositório; use `config.exemplo.php` como modelo.
