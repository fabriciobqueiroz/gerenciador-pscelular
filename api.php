<?php
/* GF-API — Gerenciador: API de dados (PHP 7.4+ / MySQL). Não precisa editar este arquivo. */
declare(strict_types=1);
require __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('gfsess');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

function out(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

// Só aceita chamadas feitas pelo próprio sistema
if (($_SERVER['HTTP_X_GF'] ?? '') !== '1') out(['erro' => 'Requisição inválida'], 400);

try {
  $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (Throwable $e) { out(['erro' => 'Falha ao conectar no banco. Confira o config.php.'], 500); }

$a = (string)($_GET['a'] ?? '');
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $a !== 'me') out(['erro' => 'Método inválido'], 405);

const COLS = ['clientes', 'fornecedores', 'itens', 'vendas', 'os', 'lancs', 'config'];
const ID_RE = '/^[\w.~:@+-]{1,128}$/';

function nextRev(PDO $pdo): int { $pdo->exec('INSERT INTO gf_rev () VALUES ()'); return (int)$pdo->lastInsertId(); }
function userRow(array $r): array { return ['id' => (int)$r['id'], 'nome' => $r['nome'], 'usuario' => $r['usuario'], 'admin' => (int)$r['admin'], 'ativo' => (int)$r['ativo']]; }

/* ---------- sem login ---------- */
if ($a === 'login') {
  $u = trim((string)($in['usuario'] ?? '')); $p = (string)($in['senha'] ?? '');
  $s = $pdo->prepare('SELECT * FROM gf_users WHERE usuario = ? AND ativo = 1'); $s->execute([$u]); $r = $s->fetch();
  if (!$r || !password_verify($p, $r['senha'])) { sleep(1); out(['erro' => 'Usuário ou senha incorretos'], 401); }
  session_regenerate_id(true); $_SESSION['uid'] = (int)$r['id'];
  out(['ok' => true, 'me' => userRow($r)]);
}
if ($a === 'logout') { $_SESSION = []; session_destroy(); out(['ok' => true]); }

/* ---------- com login ---------- */
$me = null;
if (!empty($_SESSION['uid'])) { $s = $pdo->prepare('SELECT * FROM gf_users WHERE id = ? AND ativo = 1'); $s->execute([$_SESSION['uid']]); $me = $s->fetch() ?: null; }
if (!$me) out(['erro' => 'login'], 401);
$me = userRow($me);
$isAdmin = $me['admin'] === 1;

switch ($a) {
  case 'me': out(['ok' => true, 'me' => $me]);

  case 'list': {
    $since = max(0, (int)($in['since'] ?? 0));
    $s = $pdo->prepare('SELECT col, id, data, rev, deleted FROM gf_docs WHERE rev > ? ORDER BY rev');
    $s->execute([$since]);
    $docs = []; $max = $since;
    foreach ($s as $r) {
      $max = max($max, (int)$r['rev']);
      $docs[] = ['col' => $r['col'], 'id' => $r['id'], 'deleted' => (int)$r['deleted'], 'data' => $r['deleted'] ? null : json_decode($r['data'], true)];
    }
    out(['ok' => true, 'docs' => $docs, 'ts' => $max]);
  }

  case 'set': case 'bulk': {
    $items = $a === 'set' ? [$in] : ($in['docs'] ?? null);
    if (!is_array($items) || count($items) < 1 || count($items) > 200) out(['erro' => 'Lote inválido'], 400);
    $st = $pdo->prepare('INSERT INTO gf_docs (col, id, data, rev, deleted) VALUES (?, ?, ?, ?, 0)
      ON DUPLICATE KEY UPDATE data = VALUES(data), rev = VALUES(rev), deleted = 0');
    $pdo->beginTransaction();
    foreach ($items as $it) {
      $c = (string)($it['col'] ?? ''); $id = (string)($it['id'] ?? ''); $data = $it['data'] ?? null;
      if (!in_array($c, COLS, true) || !preg_match(ID_RE, $id) || !is_array($data)) { $pdo->rollBack(); out(['erro' => 'Registro inválido'], 400); }
      if ($c === 'config' && !$isAdmin) { $pdo->rollBack(); out(['erro' => 'Só o administrador altera os dados da empresa'], 403); }
      $json = json_encode($data, JSON_UNESCAPED_UNICODE);
      if ($json === false || strlen($json) > 262144) { $pdo->rollBack(); out(['erro' => 'Registro muito grande'], 400); }
      $st->execute([$c, $id, $json, nextRev($pdo)]);
    }
    $pdo->commit();
    out(['ok' => true, 'n' => count($items)]);
  }

  case 'del': {
    $c = (string)($in['col'] ?? ''); $id = (string)($in['id'] ?? '');
    if (!in_array($c, COLS, true) || $c === 'config' || !preg_match(ID_RE, $id)) out(['erro' => 'Registro inválido'], 400);
    $pdo->prepare("INSERT INTO gf_docs (col, id, data, rev, deleted) VALUES (?, ?, '{}', ?, 1)
      ON DUPLICATE KEY UPDATE data = '{}', rev = VALUES(rev), deleted = 1")->execute([$c, $id, nextRev($pdo)]);
    out(['ok' => true]);
  }

  case 'users': {
    $rows = $pdo->query('SELECT * FROM gf_users ORDER BY nome')->fetchAll();
    out(['ok' => true, 'users' => array_map(function ($r) use ($isAdmin) { $u = userRow($r); return $isAdmin ? $u : ['id' => $u['id'], 'nome' => $u['nome']]; }, $rows)]);
  }

  case 'user_save': {
    if (!$isAdmin) out(['erro' => 'Só o administrador gerencia usuários'], 403);
    $id = (int)($in['id'] ?? 0); $nome = trim((string)($in['nome'] ?? '')); $usuario = trim((string)($in['usuario'] ?? ''));
    $senha = (string)($in['senha'] ?? ''); $admin = !empty($in['admin']) ? 1 : 0; $ativo = array_key_exists('ativo', $in) ? (!empty($in['ativo']) ? 1 : 0) : 1;
    if ($nome === '' || !preg_match('/^[\w.@-]{3,40}$/', $usuario)) out(['erro' => 'Informe nome e um usuário de 3 a 40 letras/números (sem espaços)'], 400);
    if ($senha !== '' && strlen($senha) < 6) out(['erro' => 'A senha precisa ter pelo menos 6 caracteres'], 400);
    if ($id === $me['id'] && (!$admin || !$ativo)) out(['erro' => 'Você não pode tirar o seu próprio acesso de administrador'], 400);
    try {
      if ($id) {
        $pdo->prepare('UPDATE gf_users SET nome = ?, usuario = ?, admin = ?, ativo = ? WHERE id = ?')->execute([$nome, $usuario, $admin, $ativo, $id]);
        if ($senha !== '') $pdo->prepare('UPDATE gf_users SET senha = ? WHERE id = ?')->execute([password_hash($senha, PASSWORD_DEFAULT), $id]);
      } else {
        if ($senha === '') out(['erro' => 'Defina uma senha para o novo usuário'], 400);
        $pdo->prepare('INSERT INTO gf_users (nome, usuario, senha, admin, ativo) VALUES (?, ?, ?, ?, 1)')->execute([$nome, $usuario, password_hash($senha, PASSWORD_DEFAULT), $admin]);
      }
    } catch (PDOException $e) { out(['erro' => 'Esse nome de usuário já existe'], 400); }
    out(['ok' => true]);
  }

  case 'senha': {
    $atual = (string)($in['atual'] ?? ''); $nova = (string)($in['nova'] ?? '');
    $s = $pdo->prepare('SELECT senha FROM gf_users WHERE id = ?'); $s->execute([$me['id']]);
    if (!password_verify($atual, (string)$s->fetchColumn())) { sleep(1); out(['erro' => 'Senha atual incorreta'], 400); }
    if (strlen($nova) < 6) out(['erro' => 'A nova senha precisa ter pelo menos 6 caracteres'], 400);
    $pdo->prepare('UPDATE gf_users SET senha = ? WHERE id = ?')->execute([password_hash($nova, PASSWORD_DEFAULT), $me['id']]);
    out(['ok' => true]);
  }
}
out(['erro' => 'Ação desconhecida'], 404);
