<?php
/* Instalação única: cria as tabelas e o primeiro usuário (administrador).
   Depois de instalar, APAGUE este arquivo do servidor. */
declare(strict_types=1);
require __DIR__ . '/config.php';
header('Content-Type: text/html; charset=utf-8');
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
$msg = ''; $ok = false;
try {
  $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $pdo->exec("CREATE TABLE IF NOT EXISTS gf_docs (
      col VARCHAR(40) NOT NULL, id VARCHAR(128) NOT NULL, data LONGTEXT NOT NULL,
      rev BIGINT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0,
      PRIMARY KEY (col, id), KEY idx_rev (rev)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS gf_rev (n BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB");
  $pdo->exec("CREATE TABLE IF NOT EXISTS gf_users (
      id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(120) NOT NULL, usuario VARCHAR(40) NOT NULL UNIQUE,
      senha VARCHAR(255) NOT NULL, admin TINYINT NOT NULL DEFAULT 0, ativo TINYINT NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $temUsuario = (int)$pdo->query('SELECT COUNT(*) FROM gf_users')->fetchColumn() > 0;
  if (!$temUsuario && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $nome = trim($_POST['nome'] ?? ''); $u = trim($_POST['usuario'] ?? ''); $p = (string)($_POST['senha'] ?? '');
    if ($nome === '' || !preg_match('/^[\w.@-]{3,40}$/', $u)) $msg = 'Informe o nome e um usuário de 3 a 40 letras/números, sem espaços.';
    elseif (strlen($p) < 8) $msg = 'Use uma senha com pelo menos 8 caracteres.';
    else {
      $pdo->prepare('INSERT INTO gf_users (nome, usuario, senha, admin, ativo) VALUES (?, ?, ?, 1, 1)')->execute([$nome, $u, password_hash($p, PASSWORD_DEFAULT)]);
      $temUsuario = true; $ok = true;
    }
  }
} catch (Throwable $e) { $msg = 'Não foi possível conectar no banco. Confira os dados do config.php (nome do banco, usuário e senha) e se o usuário foi adicionado ao banco com todos os privilégios.'; $temUsuario = null; }
?><!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Instalação</title>
<style>body{font:16px/1.5 system-ui,sans-serif;background:#fbfbf2;color:#13242e;margin:0;padding:6vh 16px}.c{max-width:460px;margin:auto;background:#fff;border:1px solid #e2e2d3;border-radius:14px;padding:24px}h1{font-size:24px;margin:0 0 8px}label{display:block;margin:12px 0 4px;font-size:14px;color:#566872}input{width:100%;box-sizing:border-box;font:inherit;padding:10px;border:1px solid #ccc;border-radius:8px;min-height:44px}button,a.b{display:inline-block;margin-top:16px;background:#d6127e;color:#fff;border:0;border-radius:10px;padding:12px 18px;font:inherit;font-weight:600;text-decoration:none;cursor:pointer}.e{color:#b3261e}.w{background:#fff4d6;border-radius:8px;padding:10px;margin-top:14px}</style></head><body><div class="c">
<h1>Instalação do gerenciador</h1>
<?php if ($msg): ?><p class="e"><?= h($msg) ?></p><?php endif; ?>
<?php if ($temUsuario === false): ?>
  <p>Banco conectado e tabelas criadas. Agora crie o usuário <b>administrador</b> (o proprietário):</p>
  <form method="post"><label>Seu nome<input name="nome" required></label><label>Usuário para entrar (sem espaços)<input name="usuario" required autocomplete="username"></label><label>Senha (mínimo 8 caracteres)<input name="senha" type="password" required autocomplete="new-password"></label><button>Criar administrador</button></form>
<?php elseif ($temUsuario === true): ?>
  <p><?= $ok ? '<b>Pronto! Administrador criado.</b>' : 'O sistema já está instalado.' ?></p>
  <div class="w"><b>Importante:</b> agora apague o arquivo <b>instalar.php</b> pelo Gerenciador de Arquivos do cPanel.</div>
  <a class="b" href="./">Abrir o sistema</a>
<?php endif; ?>
</div></body></html>
