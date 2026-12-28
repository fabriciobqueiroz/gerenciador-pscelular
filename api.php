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

const COLS = ['clientes', 'fornecedores', 'itens', 'vendas', 'os', 'lancs', 'config', 'walog', 'caixas', 'estmov', 'notif', 'acertos', 'compras', 'rastreios', 'sucatas', 'usados', 'igposts', 'igbanco', 'soccom', 'agenda', 'fila', 'orcped', 'pedcomp', 'invhist', 'fechgeral'];
const ID_RE = '/^[\w.~:@+-]{1,128}$/';

function nextRev(PDO $pdo): int { $pdo->exec('INSERT INTO gf_rev () VALUES ()'); return (int)$pdo->lastInsertId(); }
function kvGet(PDO $pdo, string $k): string {
  try { $pdo->exec('CREATE TABLE IF NOT EXISTS gf_kv (k VARCHAR(64) PRIMARY KEY, v TEXT NOT NULL) DEFAULT CHARSET=utf8mb4'); $s = $pdo->prepare('SELECT v FROM gf_kv WHERE k = ?'); $s->execute([$k]); $v = $s->fetchColumn(); return $v === false ? '' : (string)$v; } catch (Throwable $e) { return ''; }
}
function kvSet(PDO $pdo, string $k, string $v): void {
  $pdo->exec('CREATE TABLE IF NOT EXISTS gf_kv (k VARCHAR(64) PRIMARY KEY, v TEXT NOT NULL) DEFAULT CHARSET=utf8mb4');
  if ($v === '') { $pdo->prepare('DELETE FROM gf_kv WHERE k = ?')->execute([$k]); return; }
  $pdo->prepare('INSERT INTO gf_kv (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]);
}
/* número da loja conectado pelo QR code tem prioridade sobre o config.php */
function waCfg(PDO $pdo): array {
  $t = kvGet($pdo, 'wa_token'); $p = kvGet($pdo, 'wa_phone_id');
  if ($t !== '' && $p !== '') return ['token' => $t, 'phone' => $p, 'waba' => kvGet($pdo, 'wa_waba_id'), 'loja' => true];
  return ['token' => defined('WA_TOKEN') ? (string)WA_TOKEN : '', 'phone' => defined('WA_PHONE_ID') ? (string)WA_PHONE_ID : '', 'waba' => defined('WA_WABA_ID') ? (string)WA_WABA_ID : '', 'loja' => false];
}
function graph(string $method, string $path, string $token, array $params = []): array {
  $ver = defined('WA_API_VER') ? WA_API_VER : 'v25.0';
  $url = (defined('WA_API_BASE') ? WA_API_BASE : 'https://graph.facebook.com') . '/' . $ver . '/' . ltrim($path, '/');
  $c = curl_init();
  $h = ['Content-Type: application/json']; if ($token !== '') $h[] = 'Authorization: Bearer ' . $token;
  if ($method === 'GET') { if ($params) $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params); }
  else { curl_setopt($c, CURLOPT_POST, true); curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($params, JSON_UNESCAPED_UNICODE)); }
  curl_setopt_array($c, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $h]);
  $res = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
  $j = json_decode((string)$res, true); if (!is_array($j)) $j = [];
  $j['_code'] = $code; return $j;
}
/* ---------- certificado digital A1 (guardado cifrado; a chave fica no banco e o arquivo no disco) ---------- */
function certDir(): string {
  $fora = dirname(__DIR__) . '/gf_privado';
  if (is_dir($fora) || @mkdir($fora, 0700, true)) { if (is_writable($fora)) return $fora; }
  $d = __DIR__ . '/privado';
  if (!is_dir($d)) @mkdir($d, 0700, true);
  if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n");
  if (!is_file($d . '/index.html')) @file_put_contents($d . '/index.html', '');
  return $d;
}
function certKey(PDO $pdo): string {
  if (defined('CERT_KEY') && CERT_KEY !== '') return hash('sha256', (string)CERT_KEY, true);
  $k = kvGet($pdo, 'cert_k'); if ($k === '') { $k = base64_encode(random_bytes(32)); kvSet($pdo, 'cert_k', $k); }
  return base64_decode($k);
}
function certSalvar(PDO $pdo, string $pfx, string $senha): void {
  $iv = random_bytes(12); $tag = '';
  $plain = json_encode(['pfx' => base64_encode($pfx), 'senha' => $senha]);
  $ct = openssl_encrypt($plain, 'aes-256-gcm', certKey($pdo), OPENSSL_RAW_DATA, $iv, $tag);
  if ($ct === false || file_put_contents(certDir() . '/certificado.bin', base64_encode($iv . $tag . $ct)) === false) throw new RuntimeException('Não foi possível guardar o certificado no servidor');
  @chmod(certDir() . '/certificado.bin', 0600);
}
function certCarregar(PDO $pdo): ?array {
  $f = certDir() . '/certificado.bin'; if (!is_file($f)) return null;
  $raw = base64_decode((string)file_get_contents($f)); if (strlen($raw) < 29) return null;
  $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', certKey($pdo), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
  if ($plain === false) return null; $j = json_decode($plain, true);
  return is_array($j) ? ['pfx' => base64_decode($j['pfx']), 'senha' => (string)$j['senha']] : null;
}
function certLer(string $pfx, string $senha): ?array {
  $c = []; if (!@openssl_pkcs12_read($pfx, $c, $senha)) return null;
  $x = openssl_x509_parse($c['cert']); if (!$x) return null;
  $cn = (string)($x['subject']['CN'] ?? ''); $cnpj = '';
  if (preg_match('/:(\d{14})$/', $cn, $m)) $cnpj = $m[1];
  if ($cnpj === '' && !empty($x['extensions']['subjectAltName']) && preg_match('/(\d{14})/', $x['extensions']['subjectAltName'], $m)) $cnpj = $m[1];
  return ['titular' => preg_replace('/:\d{11,14}$/', '', $cn), 'cnpj' => $cnpj, 'validade' => date('Y-m-d', (int)$x['validTo_time_t']), 'inicio' => date('Y-m-d', (int)$x['validFrom_time_t']), 'emissor' => (string)($x['issuer']['CN'] ?? $x['issuer']['O'] ?? '')];
}
if (is_file(__DIR__ . '/nfse_lib.php')) require_once __DIR__ . '/nfse_lib.php';
if (is_file(__DIR__ . '/nfce_lib.php')) require_once __DIR__ . '/nfce_lib.php';
if (is_file(__DIR__ . '/ig_lib.php')) require_once __DIR__ . '/ig_lib.php';
if (is_file(__DIR__ . '/bkp_lib.php')) require_once __DIR__ . '/bkp_lib.php';
if (is_file(__DIR__ . '/ml_lib.php')) require_once __DIR__ . '/ml_lib.php';
function gErr(array $j): string { return (string)($j['error']['error_user_msg'] ?? $j['error']['message'] ?? ('Falha de comunicação com a Meta (' . ($j['_code'] ?? 0) . ')')); }
const PERMS = ['os', 'agenda', 'wafila', 'vendas', 'usados', 'caixa', 'financeiro', 'notas', 'dono', 'estoque', 'compras', 'clientes', 'servicos', 'marketing', 'excluir'];
function userRow(array $r): array {
  $p = json_decode((string)($r['perms'] ?? ''), true);
  return ['id' => (int)$r['id'], 'nome' => $r['nome'], 'usuario' => $r['usuario'], 'admin' => (int)$r['admin'], 'ativo' => (int)$r['ativo'], 'master' => (int)($r['master'] ?? 0), 'perms' => is_array($p) ? array_values(array_intersect(PERMS, $p)) : []];
}
// Usuários v2: permissões por função + usuário master (o único que cria usuários e muda permissões)
function usersV2(PDO $pdo): void {
  if (kvGet($pdo, 'users_v2') === '1') return;
  $cols = array_column($pdo->query('SHOW COLUMNS FROM gf_users')->fetchAll(PDO::FETCH_ASSOC), 'Field');
  if (!in_array('perms', $cols, true)) $pdo->exec('ALTER TABLE gf_users ADD COLUMN perms TEXT NULL');
  if (!in_array('master', $cols, true)) $pdo->exec('ALTER TABLE gf_users ADD COLUMN master TINYINT NOT NULL DEFAULT 0');
  if (!(int)$pdo->query('SELECT COUNT(*) FROM gf_users WHERE master = 1')->fetchColumn()) {
    $id = (int)$pdo->query('SELECT MIN(id) FROM gf_users WHERE admin = 1 AND ativo = 1')->fetchColumn();
    if ($id) $pdo->prepare('UPDATE gf_users SET master = 1 WHERE id = ?')->execute([$id]);
  }
  kvSet($pdo, 'users_v2', '1');
}
try { usersV2($pdo); } catch (Throwable $e) {}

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
$isAdmin = $me['admin'] === 1 || $me['master'] === 1;
$isMaster = $me['master'] === 1;
function can(string $p): bool { global $me; return $me['admin'] === 1 || $me['master'] === 1 || in_array($p, $me['perms'], true); }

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
    if (function_exists('igTick') && function_exists('fastcgi_finish_request')) { http_response_code(200); echo json_encode(['ok' => true, 'docs' => $docs, 'ts' => $max], JSON_UNESCAPED_UNICODE); session_write_close(); fastcgi_finish_request(); igTick($pdo); if (function_exists('bkpTick')) bkpTick($pdo); if (function_exists('mlTick')) mlTick($pdo); exit; }
    if (function_exists('igTick')) { session_write_close(); igTick($pdo); }
    if (function_exists('bkpTick')) { session_write_close(); bkpTick($pdo); }
    if (function_exists('mlTick')) { session_write_close(); mlTick($pdo); }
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
    if (!can('excluir') && !in_array($c, ['estmov', 'notif', 'rastreios', 'igbanco'], true)) out(['erro' => 'Você não tem permissão para excluir registros. Peça ao usuário master.'], 403);
    $pdo->prepare("INSERT INTO gf_docs (col, id, data, rev, deleted) VALUES (?, ?, '{}', ?, 1)
      ON DUPLICATE KEY UPDATE data = '{}', rev = VALUES(rev), deleted = 1")->execute([$c, $id, nextRev($pdo)]);
    out(['ok' => true]);
  }

  case 'orc_pdf': {
    $d = (string)($in['data'] ?? '');
    if ($d === '' && !empty($in['apagar'])) { $ant = (string)($in['antigo'] ?? ''); $ok = preg_match('#^orcs/[a-f0-9]{24}(-[a-z0-9-]{1,40})?\.pdf$#', $ant) && is_file(__DIR__ . '/' . $ant) && @unlink(__DIR__ . '/' . $ant); out(['ok' => (bool)$ok]); }
    if (!preg_match('#^data:application/pdf;base64,#', $d)) out(['erro' => 'PDF inválido'], 400);
    $bin = base64_decode(substr($d, strpos($d, ',') + 1), true);
    if ($bin === false || strlen($bin) < 200 || strlen($bin) > 4000000 || substr($bin, 0, 5) !== '%PDF-') out(['erro' => 'PDF inválido ou muito grande'], 400);
    $dir = __DIR__ . '/orcs';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) out(['erro' => 'Não foi possível criar a pasta dos orçamentos'], 500);
    if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Options -Indexes\n<FilesMatch \"\\.(?i:php\\d?|phtml|phar|pl|py|cgi|sh|htaccess)$\">\nRequire all denied\n</FilesMatch>\n<IfModule mod_headers.c>\nHeader set X-Robots-Tag \"noindex, nofollow\"\n</IfModule>\n");
    if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
    $ant = (string)($in['antigo'] ?? '');
    if (preg_match('#^orcs/([a-f0-9]{24})(-[a-z0-9-]{1,40})?\.pdf$#', $ant) && is_file(__DIR__ . '/' . $ant)) @unlink(__DIR__ . '/' . $ant);
    $slug = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', (string)($in['nome'] ?? 'orcamento')));
    $slug = trim(substr($slug, 0, 40), '-') ?: 'orcamento';
    $nome = bin2hex(random_bytes(12)) . '-' . $slug . '.pdf';
    if (@file_put_contents($dir . '/' . $nome, $bin) === false) out(['erro' => 'Não foi possível salvar o PDF'], 500);
    out(['ok' => true, 'url' => 'orcs/' . $nome]);
  }

  case 'foto': {
    $d = (string)($in['data'] ?? '');
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $d)) out(['erro' => 'Imagem inválida'], 400);
    $bin = base64_decode(substr($d, strpos($d, ',') + 1), true);
    if ($bin === false || strlen($bin) < 100 || strlen($bin) > 900000) out(['erro' => 'Imagem muito grande ou inválida'], 400);
    $info = @getimagesizefromstring($bin);
    $tipos = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png'];
    if (defined('IMAGETYPE_WEBP')) $tipos[IMAGETYPE_WEBP] = 'webp';
    if (!$info || !isset($tipos[$info[2]]) || $info[0] > 4000 || $info[1] > 4000) out(['erro' => 'Formato de imagem não aceito'], 400);
    $dir = __DIR__ . '/fotos';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) out(['erro' => 'Não foi possível criar a pasta de fotos'], 500);
    if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Options -Indexes\n<FilesMatch \"\\.(?i:php\\d?|phtml|phar|pl|py|cgi|sh|htaccess)$\">\nRequire all denied\n</FilesMatch>\n");
    if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
    $nome = bin2hex(random_bytes(12)) . '.' . $tipos[$info[2]];
    if (@file_put_contents($dir . '/' . $nome, $bin) === false) out(['erro' => 'Não foi possível salvar a foto'], 500);
    out(['ok' => true, 'url' => 'fotos/' . $nome]);
  }
  case 'wa_status': {
    $wc = waCfg($pdo); $ok = $wc['token'] !== '' && $wc['phone'] !== '';
    $r = ['ok' => true, 'configured' => $ok, 'curl' => function_exists('curl_init'), 'loja' => $wc['loja'], 'numero' => $wc['loja'] ? kvGet($pdo, 'wa_numero') : ''];
    if ($isAdmin) {
      $r['appId'] = kvGet($pdo, 'wa_app_id') ?: (defined('WA_APP_ID') ? (string)WA_APP_ID : '1015900234252593');
      $r['esConfig'] = kvGet($pdo, 'wa_es_config') ?: (defined('WA_ES_CONFIG') ? (string)WA_ES_CONFIG : '');
      $r['secret'] = defined('WA_APP_SECRET') && WA_APP_SECRET !== '';
      $r['lojaDesde'] = kvGet($pdo, 'wa_desde'); $r['lojaNome'] = kvGet($pdo, 'wa_nome'); $r['lojaWaba'] = kvGet($pdo, 'wa_waba_id');
      $r['webhook'] = 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/webhook.php';
      $r['verify'] = defined('WA_VERIFY_TOKEN') && WA_VERIFY_TOKEN !== '' ? (string)WA_VERIFY_TOKEN : substr(hash('sha256', DB_PASS . '|gf-webhook|' . DB_NAME), 0, 32);
      try { $r['recebidos'] = (int)$pdo->query("SELECT COUNT(*) FROM gf_wa_in")->fetchColumn(); } catch (Throwable $e) { $r['recebidos'] = 0; }
    }
    out($r);
  }

  case 'wa_es_config': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $v = preg_replace('/\D/', '', (string)($in['id'] ?? ''));
    if ($v !== '' && (strlen($v) < 6 || strlen($v) > 25)) out(['erro' => 'ID da configuração inválido'], 400);
    $ap = preg_replace('/\D/', '', (string)($in['app'] ?? ''));
    if ($ap !== '' && (strlen($ap) < 10 || strlen($ap) > 20)) out(['erro' => 'ID do app inválido'], 400);
    kvSet($pdo, 'wa_es_config', $v); if (array_key_exists('app', $in)) kvSet($pdo, 'wa_app_id', $ap); out(['ok' => true]);
  }
  case 'wa_onboard': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    if (!defined('WA_APP_SECRET') || WA_APP_SECRET === '') out(['erro' => 'Falta a Chave Secreta do app (WA_APP_SECRET) no config.php do servidor'], 400);
    $code = (string)($in['code'] ?? ''); $waba = preg_replace('/\D/', '', (string)($in['waba_id'] ?? '')); $ph = preg_replace('/\D/', '', (string)($in['phone_number_id'] ?? ''));
    if ($code === '' || strlen($code) > 2000 || $waba === '' || $ph === '') out(['erro' => 'Dados da conexão incompletos. Tente conectar de novo.'], 400);
    $appId = kvGet($pdo, 'wa_app_id') ?: (defined('WA_APP_ID') ? (string)WA_APP_ID : '1015900234252593');
    $tk = graph('GET', 'oauth/access_token', '', ['client_id' => $appId, 'client_secret' => WA_APP_SECRET, 'code' => $code]);
    if (empty($tk['access_token'])) out(['erro' => 'A Meta não liberou o acesso: ' . gErr($tk)], 502);
    $tok = (string)$tk['access_token'];
    $sub = graph('POST', $waba . '/subscribed_apps', $tok, []);
    if (empty($sub['success'])) out(['erro' => 'Não foi possível ligar os avisos do número: ' . gErr($sub)], 502);
    $inf = graph('GET', $ph, $tok, ['fields' => 'display_phone_number,verified_name']);
    kvSet($pdo, 'wa_token', $tok); kvSet($pdo, 'wa_phone_id', $ph); kvSet($pdo, 'wa_waba_id', $waba);
    kvSet($pdo, 'wa_numero', (string)($inf['display_phone_number'] ?? '')); kvSet($pdo, 'wa_nome', (string)($inf['verified_name'] ?? '')); kvSet($pdo, 'wa_desde', date('c'));
    $sync = graph('POST', $ph . '/smb_app_data', $tok, ['messaging_product' => 'whatsapp', 'sync_type' => 'smb_app_state_sync']);
    out(['ok' => true, 'numero' => (string)($inf['display_phone_number'] ?? ''), 'nome' => (string)($inf['verified_name'] ?? ''), 'sync' => empty($sync['error'])]);
  }
  case 'wa_manual': {
    if (!$isMaster) out(['erro' => 'Somente o usuário master'], 403);
    $tok = trim((string)($in['token'] ?? '')); $ph = preg_replace('/\D/', '', (string)($in['phone_number_id'] ?? '')); $waba = preg_replace('/\D/', '', (string)($in['waba_id'] ?? ''));
    if (strlen($tok) < 50 || strlen($tok) > 1000 || !preg_match('/^[A-Za-z0-9_\-]+$/', $tok)) out(['erro' => 'Token inválido. Copie o token permanente inteiro, sem espaços.'], 400);
    if ($ph === '' || $waba === '') out(['erro' => 'Preencha o ID do número e o ID da conta do WhatsApp'], 400);
    $inf = graph('GET', $ph, $tok, ['fields' => 'display_phone_number,verified_name,quality_rating,code_verification_status']);
    if (empty($inf['display_phone_number'])) out(['erro' => 'A Meta não aceitou esses dados: ' . gErr($inf)], 502);
    $sub = graph('POST', $waba . '/subscribed_apps', $tok, []);
    kvSet($pdo, 'wa_token', $tok); kvSet($pdo, 'wa_phone_id', $ph); kvSet($pdo, 'wa_waba_id', $waba);
    kvSet($pdo, 'wa_numero', (string)$inf['display_phone_number']); kvSet($pdo, 'wa_nome', (string)($inf['verified_name'] ?? '')); kvSet($pdo, 'wa_desde', date('c')); kvSet($pdo, 'wa_modo', 'manual');
    out(['ok' => true, 'numero' => (string)$inf['display_phone_number'], 'nome' => (string)($inf['verified_name'] ?? ''), 'webhook' => !empty($sub['success'])]);
  }
  case 'wa_tpl_copy': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $tok = kvGet($pdo, 'wa_token'); $dest = kvGet($pdo, 'wa_waba_id');
    if ($tok === '' || $dest === '') out(['erro' => 'Conecte primeiro o número da loja'], 400);
    $src = defined('WA_WABA_ID') ? (string)WA_WABA_ID : '1181373064339392';
    if (!defined('WA_TOKEN') || WA_TOKEN === '') out(['erro' => 'Sem acesso aos modelos antigos (WA_TOKEN)'], 400);
    $L = graph('GET', $src . '/message_templates', (string)WA_TOKEN, ['fields' => 'name,language,category,components,status', 'limit' => 100]);
    if (!isset($L['data'])) out(['erro' => 'Não foi possível ler os modelos antigos: ' . gErr($L)], 502);
    $ja = graph('GET', $dest . '/message_templates', $tok, ['fields' => 'name,language', 'limit' => 200]);
    $tem = []; foreach (($ja['data'] ?? []) as $t) $tem[$t['name'] . '|' . $t['language']] = 1;
    $res = [];
    foreach ($L['data'] as $t) {
      if (($t['status'] ?? '') !== 'APPROVED' || ($t['name'] ?? '') === 'hello_world') continue;
      if (isset($tem[$t['name'] . '|' . $t['language']])) { $res[] = ['nome' => $t['name'], 'ok' => true, 'msg' => 'já existe']; continue; }
      $comp = array_map(function ($c) { unset($c['id']); return $c; }, $t['components'] ?? []);
      $r = graph('POST', $dest . '/message_templates', $tok, ['name' => $t['name'], 'language' => $t['language'], 'category' => $t['category'], 'components' => $comp]);
      $res[] = ['nome' => $t['name'], 'ok' => !empty($r['id']), 'msg' => !empty($r['id']) ? ($r['status'] ?? 'enviado') : gErr($r)];
    }
    out(['ok' => true, 'modelos' => $res]);
  }
  case 'wa_ping': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    if (!defined('WA_TOKEN') || WA_TOKEN === '') out(['erro' => 'Sem WA_TOKEN'], 400);
    $w = defined('WA_WABA_ID') ? (string)WA_WABA_ID : '1181373064339392';
    $r = [];
    foreach ([[$w, ['fields' => 'id,name']], [$w . '/phone_numbers', []], [$w . '/message_templates', ['limit' => 5, 'fields' => 'name,status']]] as $q) {
      $j = graph('GET', $q[0], (string)WA_TOKEN, $q[1]); $r[] = ['path' => preg_replace('/^\d+/', 'WABA', $q[0]), 'ok' => empty($j['error']), 'code' => $j['_code'], 'erro' => $j['error']['message'] ?? ''];
    }
    out(['ok' => true, 'chamadas' => $r]);
  }
  case 'cert_info': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $info = json_decode(kvGet($pdo, 'cert_info'), true);
    out(['ok' => true, 'prod' => kvGet($pdo, 'nfse_prod') === '1', 'nfceProd' => kvGet($pdo, 'nfce_prod') === '1', 'nfeProd' => kvGet($pdo, 'nfe_prod') === '1', 'nfceCsc' => kvGet($pdo, 'nfce_csc') !== '', 'nfceCscId' => kvGet($pdo, 'nfce_cscid'), 'openssl' => function_exists('openssl_pkcs12_read'), 'cert' => is_array($info) && is_file(certDir() . '/certificado.bin') ? $info : null]);
  }
  case 'cert_enviar': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    if (!function_exists('openssl_pkcs12_read')) out(['erro' => 'O servidor não tem a extensão OpenSSL do PHP'], 500);
    $pfx = base64_decode((string)($in['arquivo'] ?? ''), true); $senha = (string)($in['senha'] ?? '');
    if ($pfx === false || strlen($pfx) < 500 || strlen($pfx) > 60000) out(['erro' => 'Arquivo inválido: envie o certificado A1 (.pfx ou .p12)'], 400);
    $info = certLer($pfx, $senha);
    if (!$info) out(['erro' => 'Não consegui abrir o certificado. Confira a senha e se o arquivo é o .pfx/.p12 do certificado A1.'], 400);
    if ($info['validade'] < date('Y-m-d')) out(['erro' => 'Este certificado venceu em ' . date('d/m/Y', strtotime($info['validade'])) . '.'], 400);
    try { certSalvar($pdo, $pfx, $senha); } catch (Throwable $e) { out(['erro' => $e->getMessage()], 500); }
    $info['enviadoEm'] = date('c'); $info['por'] = $me['id'];
    kvSet($pdo, 'cert_info', json_encode($info, JSON_UNESCAPED_UNICODE));
    out(['ok' => true, 'cert' => $info]);
  }
  case 'nfse_emitir': {
    if (!function_exists('nfseDps')) out(['erro' => 'Atualize o sistema mais uma vez (falta o arquivo nfse_lib.php).'], 500);
    if (!can('notas')) out(['erro' => 'Você não tem permissão para emitir notas'], 403);
    $amb = ($in['amb'] ?? 'teste') === 'producao' ? 'producao' : 'teste';
    if ($amb === 'producao' && kvGet($pdo, 'nfse_prod') !== '1') out(['erro' => 'A emissão de verdade ainda não foi liberada. Use o ambiente de teste.'], 400);
    $info = json_decode(kvGet($pdo, 'cert_info'), true); $cnpj = preg_replace('/\D/', '', (string)($info['cnpj'] ?? ''));
    if (strlen($cnpj) !== 14) out(['erro' => 'Certificado sem CNPJ. Envie o certificado A1 da empresa.'], 400);
    $valor = round((float)($in['valor'] ?? 0), 2); $desc = trim(preg_replace('/\s+/', ' ', (string)($in['desc'] ?? '')));
    if ($valor <= 0) out(['erro' => 'Valor do serviço inválido'], 400);
    if (mb_strlen($desc) < 3) out(['erro' => 'Descreva o serviço'], 400);
    $doc = preg_replace('/\D/', '', (string)($in['tomaDoc'] ?? '')); if ($doc !== '' && strlen($doc) !== 11 && strlen($doc) !== 14) out(['erro' => 'CPF/CNPJ do cliente inválido'], 400);
    $serie = max(1, min(49999, (int)($in['serie'] ?? 1)));
    $kn = 'nfse_n_' . $amb . '_' . $serie; $n = ((int)kvGet($pdo, $kn)) + 1;
    $tz = new DateTimeZone('America/Sao_Paulo'); $agora = (new DateTime('now', $tz))->modify('-1 minute');
    $mun = '3549805';
    $d = ['tpAmb' => $amb === 'producao' ? '1' : '2', 'dhEmi' => $agora->format('Y-m-d\TH:i:sP'), 'verAplic' => 'PSCelular-GF1', 'serie' => (string)$serie, 'nDPS' => (string)$n,
      'dCompet' => $agora->format('Y-m-d'), 'tpEmit' => '1', 'cLocEmi' => $mun, 'prestCNPJ' => $cnpj,
      'prestFone' => substr(preg_replace('/\D/', '', (string)($in['fone'] ?? '')), 0, 20), 'prestEmail' => mb_substr(trim((string)($in['email'] ?? '')), 0, 80),
      'tomaDoc' => $doc, 'tomaNome' => mb_substr(trim((string)($in['tomaNome'] ?? '')) ?: 'CONSUMIDOR', 0, 300),
      'tomaFone' => strlen(preg_replace('/\D/', '', (string)($in['tomaFone'] ?? ''))) >= 10 ? substr(preg_replace('/\D/', '', (string)$in['tomaFone']), 0, 20) : '', 'tomaEmail' => '',
      'cTribNac' => '140101', 'cNBS' => '120011000', 'desc' => mb_substr($desc, 0, 2000), 'valor' => $valor, 'pSN' => (float)($in['pSN'] ?? 6)];
    $ver = (string)($in['versao'] ?? ''); if (!in_array($ver, ['1.00', '1.01', '1.02'], true)) $ver = kvGet($pdo, 'nfse_versao_' . $amb) ?: ($amb === 'producao' ? '1.01' : '1.02'); $d['versao'] = $ver;
    $d['id'] = 'DPS' . $mun . '2' . $cnpj . str_pad((string)$serie, 5, '0', STR_PAD_LEFT) . str_pad((string)$n, 15, '0', STR_PAD_LEFT);
    $lay = kvGet($pdo, 'nfse_layout_' . $amb); $tent = $amb === 'producao' ? ($lay === 'nt009' ? ['nt009', 'antigo'] : ['antigo', 'nt009']) : ['auto'];
    try {
      $p = nfseCertPem($pdo);
      foreach ($tent as $ti => $t) {
        $dd = $d; if ($t === 'nt009') $dd['nt009'] = 1;
        $xml = nfseAssinar(nfseDps($dd), $p);
        [$code, $r] = nfseHttp($pdo, 'POST', nfseUrls($amb)['sefin'] . '/nfse', ['dpsXmlGZipB64' => base64_encode(gzencode($xml))]);
        $j = json_decode($r, true);
        if (is_array($j) && !empty($j['nfseXmlGZipB64'])) { if ($t !== 'auto') kvSet($pdo, 'nfse_layout_' . $amb, $t); break; }
        if (!(is_array($j) && preg_match('/E1235/', nfseErros($j)))) break;
      }
    } catch (Throwable $e) { out(['erro' => $e->getMessage()], 502); }
    if (!is_array($j) || empty($j['nfseXmlGZipB64'])) {
      $m = is_array($j) ? nfseErros($j) : ''; if (preg_match('/E0014|duplic/i', $m)) kvSet($pdo, $kn, (string)$n);
      out(['erro' => 'Nota recusada pelo Sistema Nacional' . ($m ? ': ' . $m : ' (HTTP ' . $code . ')'), 'http' => $code, 'dps' => $d['id']], 422);
    }
    kvSet($pdo, $kn, (string)$n); kvSet($pdo, 'nfse_versao_' . $amb, $ver);
    $nx = gzdecode(base64_decode($j['nfseXmlGZipB64'])); $chave = (string)($j['chaveAcesso'] ?? ''); $num = '';
    $dn = new DOMDocument(); if ($nx && @$dn->loadXML($nx)) { $q = $dn->getElementsByTagName('nNFSe')->item(0); if ($q) $num = $q->textContent; if ($chave === '') { $ii = $dn->getElementsByTagName('infNFSe')->item(0); if ($ii) $chave = preg_replace('/^NFS/', '', $ii->getAttribute('Id')); } }
    $dir = certDir() . '/nfse'; if (!is_dir($dir)) @mkdir($dir, 0700, true); if ($chave !== '' && $nx) @file_put_contents($dir . '/' . $amb . '-' . $chave . '.xml', $nx);
    kvSet($pdo, 'nfse_os_' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)($in['osId'] ?? '')), json_encode(['amb' => $amb, 'chave' => $chave, 'num' => $num, 'dps' => $d['id'], 'em' => date('c')]));
    out(['ok' => true, 'amb' => $amb, 'chave' => $chave, 'num' => $num, 'dps' => $d['id'], 'nDPS' => $n, 'serie' => $serie, 'alertas' => isset($j['alertas']) ? nfseErros(['erros' => $j['alertas']]) : '']);
  }
  case 'nfce_status': {
    if (!function_exists('nfceMonta') || !function_exists('nfseCertPem')) out(['erro' => 'Atualize o sistema mais uma vez (faltam arquivos de nota).'], 500);
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $amb = ($in['amb'] ?? 'teste') === 'producao' ? 'producao' : 'teste'; $m55 = ($in['mod'] ?? '') === '55' && function_exists('nfeUrls');
    $corpo = '<consStatServ xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><tpAmb>' . ($amb === 'producao' ? '1' : '2') . '</tpAmb><cUF>35</cUF><xServ>STATUS</xServ></consStatServ>';
    try { [$code, $r] = nfceSoap($pdo, ($m55 ? nfeUrls($amb) : nfceUrls($amb))['status'], 'NFeStatusServico4', 'nfeStatusServicoNF', $corpo); } catch (Throwable $e) { out(['erro' => $e->getMessage()], 502); }
    $d = new DOMDocument(); $cs = ''; $mo = '';
    if (@$d->loadXML($r)) { $q = $d->getElementsByTagName('cStat')->item(0); $cs = $q ? $q->textContent : ''; $q = $d->getElementsByTagName('xMotivo')->item(0); $mo = $q ? $q->textContent : ''; }
    out(['ok' => $cs === '107', 'cStat' => $cs, 'motivo' => $mo ?: ('HTTP ' . $code)]);
  }
  case 'nfe_emitir':
  case 'nfce_emitir': {
    if (!function_exists('nfceMonta') || !function_exists('nfseCertPem')) out(['erro' => 'Atualize o sistema mais uma vez (faltam arquivos de nota).'], 500);
    if (!can('notas')) out(['erro' => 'Você não tem permissão para emitir notas'], 403);
    $n55 = $a === 'nfe_emitir'; if ($n55 && !function_exists('nfeUrls')) out(['erro' => 'Atualize o sistema mais uma vez (falta o arquivo da NF-e).'], 500);
    $pre = $n55 ? 'nfe' : 'nfce'; $NM = $n55 ? 'NF-e' : 'NFC-e';
    $amb = ($in['amb'] ?? 'teste') === 'producao' ? 'producao' : 'teste';
    if ($amb === 'producao' && kvGet($pdo, $pre . '_prod') !== '1') out(['erro' => 'A ' . $NM . ' de verdade ainda não foi liberada. Use a homologação (teste).'], 400);
    $info = json_decode(kvGet($pdo, 'cert_info'), true); $cnpj = preg_replace('/\D/', '', (string)($info['cnpj'] ?? ''));
    if (strlen($cnpj) !== 14) out(['erro' => 'Certificado sem CNPJ.'], 400);
    $itens = [];
    foreach ((array)($in['itens'] ?? []) as $i => $it) {
      $ncm = preg_replace('/\D/', '', (string)($it['ncm'] ?? '')); $q = round((float)($it['qtd'] ?? 0), 4); $vu = round((float)($it['vUn'] ?? 0), 2);
      $nm = trim(mb_substr(preg_replace('/\s+/', ' ', (string)($it['xProd'] ?? '')), 0, 120));
      if (strlen($ncm) !== 8) out(['erro' => 'O item "' . $nm . '" está sem NCM (8 dígitos). Complete no cadastro do produto.'], 400);
      if ($q <= 0 || $vu <= 0 || $nm === '') out(['erro' => 'Item inválido: ' . $nm], 400);
      $cfop = preg_replace('/\D/', '', (string)($it['cfop'] ?? '')); if (!preg_match('/^5\d{3}$/', $cfop)) $cfop = '5102';
      $ean = preg_replace('/\D/', '', (string)($it['ean'] ?? '')); if (!preg_match('/^(\d{8}|\d{12,14})$/', $ean)) $ean = '';
      $itens[] = ['cProd' => mb_substr(trim((string)($it['cProd'] ?? '')) ?: (string)($i + 1), 0, 60), 'ean' => $ean, 'xProd' => $nm, 'ncm' => $ncm, 'cfop' => $cfop,
        'cest' => preg_replace('/\D/', '', (string)($it['cest'] ?? '')), 'qtd' => $q, 'vUn' => $vu, 'desc' => max(0, round((float)($it['desc'] ?? 0), 2))];
    }
    if (!$itens) out(['erro' => 'A venda não tem itens'], 400);
    $vNF = 0; foreach ($itens as $it) $vNF += round($it['qtd'] * $it['vUn'], 2) - $it['desc']; $vNF = round($vNF, 2);
    $tp = ['Dinheiro' => '01', 'PIX' => '17', 'Cartão de Débito' => '04', 'Crédito à vista' => '03', 'Crédito 2x' => '03', 'Crédito 3x' => '03'];
    $pags = []; $pin = (array)($in['pags'] ?? []); foreach ($pin as $pg) { $v = round((float)($pg['v'] ?? 0), 2); if ($v <= 0 && count($pin) === 1) $v = $vNF; if ($v > 0) $pags[] = ['tPag' => $tp[(string)($pg['forma'] ?? '')] ?? '01', 'v' => $v]; }
    $sp = array_sum(array_column($pags, 'v')); if ($sp + 0.004 < $vNF) { if ($pags) $pags[count($pags) - 1]['v'] = round($pags[count($pags) - 1]['v'] + $vNF - $sp, 2); else $pags = [['tPag' => '01', 'v' => $vNF]]; }
    $doc = preg_replace('/\D/', '', (string)($in['destDoc'] ?? '')); if ($doc !== '' && strlen($doc) !== 11 && strlen($doc) !== 14) $doc = '';
    $dEnd = []; $dInd = '9'; $dIE = ''; $ieAuto = '';
    if ($n55) {
      if ($doc === '') out(['erro' => 'A NF-e precisa do CNPJ ou CPF do cliente.'], 400);
      $E = (array)($in['destEnd'] ?? []); $tx = fn($k, $l) => mb_substr(trim(preg_replace('/\s+/', ' ', (string)($E[$k] ?? ''))), 0, $l);
      $dEnd = ['xLgr' => $tx('xLgr', 60), 'nro' => $tx('nro', 60) ?: 'S/N', 'xCpl' => $tx('xCpl', 60), 'xBairro' => $tx('xBairro', 60), 'cMun' => preg_replace('/\D/', '', (string)($E['cMun'] ?? '')),
        'xMun' => $tx('xMun', 60), 'UF' => strtoupper($tx('UF', 2)), 'CEP' => preg_replace('/\D/', '', (string)($E['CEP'] ?? '')), 'fone' => substr(preg_replace('/\D/', '', (string)($E['fone'] ?? '')), 0, 14)];
      if ($dEnd['xLgr'] === '' || $dEnd['xBairro'] === '' || strlen($dEnd['cMun']) !== 7 || $dEnd['xMun'] === '' || strlen($dEnd['CEP']) !== 8) out(['erro' => 'Endereço do cliente incompleto (rua, bairro, cidade com código IBGE e CEP). Use “Buscar pelo CNPJ”.'], 400);
      if ($dEnd['UF'] !== 'SP') out(['erro' => 'Por enquanto o sistema emite NF-e só para clientes de SP. Para outro estado, emita pelo emissor que vocês já usam.'], 400);
      if (strlen($dEnd['fone']) < 6) $dEnd['fone'] = '';
      $dIE = preg_replace('/\D/', '', (string)($in['destIE'] ?? ''));
      if ($dIE === '' && strlen($doc) === 14 && function_exists('nfeConsCad')) { try { $cad = nfeConsCad($pdo, $doc, 'SP'); if (!empty($cad['ie']) && ($cad['sit'] ?? '') === '1') { $dIE = preg_replace('/\D/', '', $cad['ie']); $ieAuto = $dIE; } } catch (Throwable $e) {} }
      $dInd = $dIE !== '' ? '1' : (($in['destIndIE'] ?? '') === '2' ? '2' : '9');
      if ($dInd === '1' && (strlen($dIE) < 2 || strlen($dIE) > 14)) out(['erro' => 'Inscrição estadual do cliente inválida'], 400);
    }
    $sKv = kvGet($pdo, $pre . '_serie_' . $amb); $serie = max(1, min(999, (int)($in['serie'] ?? ($sKv !== '' ? $sKv : 2)))); $kn = $pre . '_n_' . $amb . '_' . $serie; $n = ((int)kvGet($pdo, $kn)) + 1;
    $tz = new DateTimeZone('America/Sao_Paulo'); $pulados = [];
    try { $p = nfseCertPem($pdo); $urls = $n55 ? nfeUrls($amb) : nfceUrls($amb); } catch (Throwable $ex) { out(['erro' => $ex->getMessage()], 502); }
    $g = function ($root, $tag) { $q = $root->getElementsByTagName($tag)->item(0); return $q ? trim($q->textContent) : ''; };
    for ($tent = 0; ; $tent++) {
    $ag = (new DateTime('now', $tz))->modify('-30 seconds');
    $cNF = str_pad((string)random_int(1, 99999999), 8, '0', STR_PAD_LEFT); if ($cNF === str_pad((string)$n, 8, '0', STR_PAD_LEFT)) $cNF = '13579246';
    $c43 = '35' . $ag->format('ym') . $cnpj . ($n55 ? '55' : '65') . str_pad((string)$serie, 3, '0', STR_PAD_LEFT) . str_pad((string)$n, 9, '0', STR_PAD_LEFT) . '1' . $cNF; $ch = $c43 . nfceDV($c43);
    $e = (array)($in['emit'] ?? []); $t = fn($k, $def, $len) => mb_substr(trim((string)($e[$k] ?? '')) ?: $def, 0, $len);
    $d = ['chave' => $ch, 'cNF' => $cNF, 'serie' => (string)$serie, 'nNF' => (string)$n, 'dhEmi' => $ag->format('Y-m-d\TH:i:sP'), 'cMun' => '3549805', 'tpAmb' => $amb === 'producao' ? '1' : '2', 'cnpj' => $cnpj,
      'xNome' => $t('razao', 'F & R COMERCIO DE APARELHOS DE TELECOMUNICACOES LTDA', 60), 'xFant' => $t('fantasia', 'PS CELULAR', 60), 'xLgr' => $t('xLgr', 'RUA JOSE BONIFACIO', 60), 'nro' => $t('nro', '469', 60),
      'xBairro' => $t('xBairro', 'VILA ERCILIA', 60), 'xMun' => 'SAO JOSE DO RIO PRETO', 'cep' => preg_replace('/\D/', '', $t('cep', '15013150', 9)) ?: '15013150', 'fone' => substr(preg_replace('/\D/', '', (string)($e['fone'] ?? '1733530880')), 0, 14),
      'ie' => preg_replace('/\D/', '', $t('ie', '647411980114', 14)), 'email' => $t('email', 'contato@pscelular.com.br', 60), 'destDoc' => $doc, 'destNome' => mb_substr(trim((string)($in['destNome'] ?? '')) ?: 'CONSUMIDOR', 0, 60),
      'pTrib' => max(0, min(50, (float)($in['pTrib'] ?? 0))), 'infCpl' => mb_substr(trim((string)($in['infCpl'] ?? '')), 0, 500), 'itens' => $itens, 'pags' => $pags,
      'mod' => $n55 ? '55' : '65', 'destEnd' => $dEnd, 'destIndIE' => $dInd, 'destIE' => $dIE, 'destEmail' => filter_var(trim((string)($in['destEmail'] ?? '')), FILTER_VALIDATE_EMAIL) ?: ''];
    if ($n55 && $d['destNome'] === 'CONSUMIDOR') out(['erro' => 'Informe o nome (razão social) do cliente.'], 400);
    try {
      $xml = nfceAssina(nfceMonta($d), $p, $urls, $d['tpAmb'], kvGet($pdo, 'nfce_csc'), kvGet($pdo, 'nfce_cscid'));
      $lote = '<enviNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><idLote>' . substr((string)time(), -9) . '</idLote><indSinc>1</indSinc>' . $xml . '</enviNFe>';
      [$code, $r] = nfceSoap($pdo, $urls['aut'], 'NFeAutorizacao4', 'nfeAutorizacaoLote', $lote);
    } catch (Throwable $ex) { out(['erro' => $ex->getMessage()], 502); }
    $rd = new DOMDocument(); if (!@$rd->loadXML($r)) out(['erro' => 'Resposta inválida da Sefaz (HTTP ' . $code . ')'], 502);
    $prot = $rd->getElementsByTagNameNS(NFE_NS, 'protNFe')->item(0);
    $cs = $prot ? $g($prot, 'cStat') : $g($rd, 'cStat'); $mo = $prot ? $g($prot, 'xMotivo') : $g($rd, 'xMotivo'); $np = $prot ? $g($prot, 'nProt') : '';
    if ($prot && in_array($cs, ['100', '150'], true)) break;
    /* número já usado (204/539) ou inutilizado (206/563): pula para o próximo e tenta de novo */
    if (in_array($cs, ['204', '206', '539', '563'], true)) { kvSet($pdo, $kn, (string)$n); $pulados[] = $n; $n++; if ($tent < 29) continue;
      out(['erro' => 'A Sefaz recusou ' . count($pulados) . ' números seguidos da série ' . $serie . ' (' . $cs . ' ' . $mo . '). Ajuste a série ou o próximo número em “Numeração”.', 'cStat' => $cs], 422); }
    out(['erro' => ($prot ? $NM . ' rejeitada: ' : 'Sefaz recusou o lote: ') . $cs . ' ' . $mo . ' (série ' . $serie . ', nº ' . $n . ')', 'cStat' => $cs], 422);
    }
    kvSet($pdo, $kn, (string)$n);
    $proc = '<?xml version="1.0" encoding="UTF-8"?><nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">' . $xml . $rd->saveXML($prot) . '</nfeProc>';
    $dir = certDir() . '/' . $pre; if (!is_dir($dir)) @mkdir($dir, 0700, true); @file_put_contents($dir . '/' . $amb . '-' . $ch . '.xml', $proc);
    preg_match('/<qrCode>(.*?)<\/qrCode>/s', $xml, $mq);
    out(['ok' => true, 'amb' => $amb, 'chave' => $ch, 'num' => (string)$n, 'serie' => (string)$serie, 'prot' => $np, 'dhEmi' => $d['dhEmi'], 'vNF' => $vNF, 'qr' => html_entity_decode($mq[1] ?? '', ENT_XML1), 'urlChave' => $urls['urlChave'] ?? '', 'ieAuto' => $ieAuto, 'pulados' => $pulados]);
  }
  case 'nfe_xml':
  case 'nfce_xml': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $amb = ($in['amb'] ?? 'teste') === 'producao' ? 'producao' : 'teste'; $ch = preg_replace('/\D/', '', (string)($in['chave'] ?? ''));
    if (strlen($ch) !== 44) out(['erro' => 'Chave inválida'], 400);
    $f = certDir() . '/' . ($a === 'nfe_xml' ? 'nfe' : 'nfce') . '/' . $amb . '-' . $ch . '.xml'; if (!is_file($f)) out(['erro' => 'XML da nota não encontrado'], 404);
    out(['ok' => true, 'xml' => (string)file_get_contents($f)]);
  }
  case 'nfse_consulta': {
    if (!function_exists('nfseHttp')) out(['erro' => 'Atualize o sistema mais uma vez'], 500);
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $amb = ($in['amb'] ?? 'teste') === 'producao' ? 'producao' : 'teste'; $ch = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string)($in['chave'] ?? '')));
    if (strlen($ch) !== 50) out(['erro' => 'Chave inválida'], 400);
    try { [$code, $r] = nfseHttp($pdo, 'GET', nfseUrls($amb)['sefin'] . '/nfse/' . $ch, null); } catch (Throwable $e) { out(['erro' => $e->getMessage()], 502); }
    $j = json_decode($r, true);
    if ($code === 404) out(['ok' => true, 'sit' => 'Não encontrada', 'cStat' => '']);
    if (!is_array($j) || empty($j['nfseXmlGZipB64'])) out(['erro' => 'O Sistema Nacional não respondeu a consulta' . (is_array($j) && nfseErros($j) ? ': ' . nfseErros($j) : ' (HTTP ' . $code . ')')], 502);
    $x = gzdecode(base64_decode($j['nfseXmlGZipB64'])); $cs = '';
    if ($x) { $d = new DOMDocument(); if (@$d->loadXML($x)) { $q = $d->getElementsByTagName('cStat')->item(0); if ($q) $cs = $q->textContent; }
      $f = certDir() . '/nfse/' . $amb . '-' . $ch . '.xml'; if (!is_file($f)) { @mkdir(dirname($f), 0700, true); @file_put_contents($f, $x); } }
    $map = ['100' => 'Autorizada', '101' => 'Autorizada (substituta)', '102' => 'Autorizada (decisão judicial)', '103' => 'Autorizada (avulsa)'];
    out(['ok' => true, 'cStat' => $cs, 'sit' => $map[$cs] ?? ('Situação ' . $cs)]);
  }
  case 'nfse_xml': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $amb = ($in['amb'] ?? 'teste') === 'producao' ? 'producao' : 'teste'; $ch = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string)($in['chave'] ?? '')));
    if (strlen($ch) !== 50) out(['erro' => 'Chave inválida'], 400);
    $f = certDir() . '/nfse/' . $amb . '-' . $ch . '.xml';
    if (!is_file($f) && function_exists('nfseHttp')) {
      try { [$code, $r] = nfseHttp($pdo, 'GET', nfseUrls($amb)['sefin'] . '/nfse/' . $ch, null); $j = json_decode($r, true);
        if (!empty($j['nfseXmlGZipB64'])) { $x = gzdecode(base64_decode($j['nfseXmlGZipB64'])); if ($x) { @mkdir(dirname($f), 0700, true); @file_put_contents($f, $x); } } } catch (Throwable $e) {}
    }
    if (!is_file($f)) out(['erro' => 'XML da nota não encontrado'], 404);
    out(['ok' => true, 'xml' => (string)file_get_contents($f)]);
  }
  case 'nfse_danfse': {
    if (!function_exists('nfseHttp')) out(['erro' => 'Atualize o sistema mais uma vez (falta o arquivo nfse_lib.php).'], 500);
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $amb = ($in['amb'] ?? 'teste') === 'producao' ? 'producao' : 'teste'; $ch = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string)($in['chave'] ?? '')));
    if (strlen($ch) !== 50) out(['erro' => 'Chave inválida'], 400);
    try { [$code, $r] = nfseHttp($pdo, 'GET', nfseUrls($amb)['adn'] . '/danfse/' . $ch, null, 'application/pdf'); } catch (Throwable $e) { out(['erro' => $e->getMessage()], 502); }
    if ($code !== 200 || substr($r, 0, 4) !== '%PDF') out(['erro' => 'O DANFSe ainda não está disponível (HTTP ' . $code . '). Tente de novo em alguns minutos.'], 502);
    out(['ok' => true, 'pdf' => base64_encode($r)]);
  }
  case 'nf_numeracao': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $pre = ($in['mod'] ?? '') === '55' ? 'nfe' : 'nfce'; $amb = ($in['amb'] ?? 'producao') === 'teste' ? 'teste' : 'producao';
    if (isset($in['serie'])) { $se = (int)$in['serie']; if ($se < 1 || $se > 889) out(['erro' => 'Série inválida (1 a 889)'], 400); kvSet($pdo, $pre . '_serie_' . $amb, (string)$se);
      $px = (int)($in['proximo'] ?? 0); if ($px < 1 || $px > 999999999) out(['erro' => 'Próximo número inválido'], 400); kvSet($pdo, $pre . '_n_' . $amb . '_' . $se, (string)($px - 1)); }
    $sk = kvGet($pdo, $pre . '_serie_' . $amb); $se = $sk !== '' ? (int)$sk : 2;
    out(['ok' => true, 'serie' => $se, 'proximo' => ((int)kvGet($pdo, $pre . '_n_' . $amb . '_' . $se)) + 1]);
  }
  case 'ia_info': out(['ok' => true, 'on' => kvGet($pdo, 'ia_key') !== '']);
  case 'ia_chave': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $k = trim((string)($in['chave'] ?? ''));
    if (!empty($in['remover'])) { kvSet($pdo, 'ia_key', ''); out(['ok' => true, 'on' => false]); }
    if (!preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,200}$/', $k)) out(['erro' => 'Chave inválida: ela começa com sk-ant-'], 400);
    kvSet($pdo, 'ia_key', $k); out(['ok' => true, 'on' => true]);
  }
  case 'ia_laudo': {
    $key = kvGet($pdo, 'ia_key'); if ($key === '') out(['erro' => 'A IA ainda não foi configurada (Empresa e backup → Inteligência artificial).'], 400);
    $txt = trim(mb_substr((string)($in['texto'] ?? ''), 0, 4000)); if (mb_strlen($txt) < 5) out(['erro' => 'Escreva o laudo primeiro; a IA melhora o texto que o técnico escreveu.'], 400);
    $ctx = trim(mb_substr('Aparelho: ' . (string)($in['aparelho'] ?? '') . "\nDefeito relatado pelo cliente: " . (string)($in['defeito'] ?? ''), 0, 1000));
    $sys = 'Você revisa laudos técnicos de uma assistência técnica de celulares (PS Celular). Reescreva o laudo escrito pelo técnico para ser entregue ao cliente: português correto, tom profissional, claro e educado, fácil de entender por quem não é técnico. '
      . 'Regras: mantenha TODOS os fatos, defeitos, peças, testes e conclusões do texto original; NÃO invente defeitos, causas, valores, prazos, garantias ou procedimentos que não estejam no texto; se houver valores ou prazos, mantenha exatamente. '
      . 'Organize em: diagnóstico (o que foi constatado) e, se o texto tiver, solução recomendada e observações. Pode usar listas com "- ". Sem markdown (nada de #, ** ou tabelas), sem saudação nem assinatura. Seja conciso. Responda somente com o laudo reescrito.';
    $body = ['model' => 'claude-haiku-5-5', 'max_tokens' => 1200, 'system' => $sys, 'messages' => [['role' => 'user', 'content' => $ctx . "\n\nLaudo escrito pelo técnico:\n" . $txt]]];
    $call = function (array $b) use ($key) { $h = curl_init('https://api.anthropic.com/v1/messages');
      curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2023-06-01'], CURLOPT_POSTFIELDS => json_encode($b, JSON_UNESCAPED_UNICODE)]);
      $r = curl_exec($h); $c = (int)curl_getinfo($h, CURLINFO_HTTP_CODE); $e = curl_error($h); curl_close($h); return [$c, json_decode((string)$r, true), $e]; };
    [$c, $j, $e] = $call($body);
    if ($c === 404 || ($c === 400 && stripos(json_encode($j), 'model') !== false)) { $body['model'] = 'claude-sonnet-5-5'; [$c, $j, $e] = $call($body); }
    if ($c !== 200) { $m = (string)($j['error']['message'] ?? $e ?: ('HTTP ' . $c));
      if ($c === 401) $m = 'A chave da IA não foi aceita. Confira em Empresa e backup → Inteligência artificial.'; elseif (stripos($m, 'credit') !== false) $m = 'Sem créditos na conta da Anthropic. Adicione créditos em console.anthropic.com.';
      out(['erro' => 'IA: ' . $m], 502); }
    $out = ''; foreach (($j['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $out .= $b['text'];
    $out = trim(preg_replace('/\*\*|^#+\s*/m', '', $out)); if ($out === '') out(['erro' => 'A IA não devolveu texto. Tente de novo.'], 502);
    out(['ok' => true, 'texto' => $out]);
  }
  case 'ig_info': {
    if (!function_exists('igKv')) out(['erro' => 'Atualize o sistema'], 500);
    $on = igKv($pdo, 'ig_tok') !== ''; $r = ['ok' => true, 'on' => $on, 'usuario' => igKv($pdo, 'ig_user'), 'tokdt' => (int)igKv($pdo, 'ig_tokdt'), 'tick' => (int)igKv($pdo, 'ig_tick'), 'tokexp' => (int)igKv($pdo, 'ig_tokexp'), 'fb' => igKv($pdo, 'fb_page_nome'), 'socTick' => (int)igKv($pdo, 'soc_tick'), 'socErro' => igKv($pdo, 'soc_erro'),
      'tt' => igKv($pdo, 'tt_tok') !== '', 'ttUser' => igKv($pdo, 'tt_user'), 'ttChaves' => igKv($pdo, 'tt_ck') !== '' && igKv($pdo, 'tt_cs') !== '', 'ttAuto' => igKv($pdo, 'tt_auto') === '1', 'ttVerif' => igKv($pdo, 'tt_verif'), 'ttMidia' => igKv($pdo, 'tt_midia'), 'fbSecret' => igKv($pdo, 'fb_app_secret') !== '', 'ia' => kvGet($pdo, 'ia_key') !== ''];
    if ($isAdmin) { $k = igKv($pdo, 'ig_cronk'); if ($k === '') { $k = bin2hex(random_bytes(12)); igKvSet($pdo, 'ig_cronk', $k); }
      $r['cronCli'] = 'php -q ' . __DIR__ . '/ig-cron.php'; $r['cronUrl'] = rtrim(igKv($pdo, 'ig_base') ?: ('https://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/')), '/') . '/ig-cron.php?k=' . $k; }
    out($r);
  }
  case 'ig_conectar': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    if (!empty($in['remover'])) { foreach (['ig_tok', 'ig_uid', 'ig_user', 'ig_tokdt', 'ig_tokexp', 'fb_page_id', 'fb_page_nome', 'fb_page_tok'] as $k) igKvSet($pdo, $k, ''); out(['ok' => true, 'on' => false]); }
    $t = trim((string)($in['token'] ?? '')); if (!preg_match('/^[A-Za-z0-9_\-\.|]{40,600}$/', $t)) out(['erro' => 'Token inválido. Copie o token de acesso completo gerado no painel da Meta.'], 400);
    $host = (string)($_SERVER['HTTP_HOST'] ?? ''); if (!preg_match('/^[a-z0-9.\-]+$/i', $host)) out(['erro' => 'Endereço do sistema inválido'], 400);
    $r = igConectar($pdo, $t, (string)($in['igid'] ?? ''), 'https://' . $host . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/'));
    if (!empty($r['erro'])) out($r, 400); out($r);
  }
  case 'ig_publicar': {
    if (!can('marketing')) out(['erro' => 'Você não tem permissão para publicar'], 403);
    $id = (string)($in['id'] ?? ''); if (!preg_match(ID_RE, $id)) out(['erro' => 'Post inválido'], 400);
    $d = igGetDoc($pdo, 'igposts', $id); if (!$d) out(['erro' => 'Post não encontrado'], 404);
    if (($d['st'] ?? '') === 'publicado') out(['erro' => 'Este post já foi publicado'], 400);
    @set_time_limit(120); $d['aprovadoPor'] = $me['nome']; $d['aprovadoEm'] = gmdate('Y-m-d\TH:i:s\Z');
    [$ok, $m] = igPublicarDoc($pdo, $id, $d);
    if (!$ok) out(['erro' => $m], 502);
    out(['ok' => true]);
  }
  case 'ml_info': {
    if (!function_exists('mlKv')) out(['erro' => 'Atualize o sistema'], 500);
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    out(['ok' => true, 'on' => mlKv($pdo, 'ml_tok') !== '', 'user' => mlKv($pdo, 'ml_user'), 'chaves' => mlKv($pdo, 'ml_app') !== '' && mlKv($pdo, 'ml_seg') !== '', 'app' => mlKv($pdo, 'ml_app'), 'erro' => mlKv($pdo, 'ml_erro'), 'sync' => (int)mlKv($pdo, 'ml_sync'),
      'redir' => 'https://' . (preg_match('/^[a-z0-9.\-]+$/i', $host) ? $host : '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/ml.php']);
  }
  case 'ml_chaves': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    if (!function_exists('mlKv')) out(['erro' => 'Atualize o sistema'], 500);
    if (!empty($in['remover'])) { foreach (['ml_tok', 'ml_rtok', 'ml_exp', 'ml_uid', 'ml_user', 'ml_erro'] as $k) mlKvSet($pdo, $k, ''); if (!empty($in['tudo'])) { mlKvSet($pdo, 'ml_app', ''); mlKvSet($pdo, 'ml_seg', ''); } out(['ok' => true]); }
    $a = trim((string)($in['app'] ?? '')); $sg = trim((string)($in['segredo'] ?? ''));
    if (!preg_match('/^\d{6,25}$/', $a)) out(['erro' => 'ID do aplicativo inválido: é só números (aparece como "ID do aplicativo" / "App ID").'], 400);
    if (!preg_match('/^[A-Za-z0-9_\-]{16,128}$/', $sg)) out(['erro' => 'Chave secreta inválida: copie a "Chave secreta" (Secret Key) completa.'], 400);
    mlKvSet($pdo, 'ml_app', $a); mlKvSet($pdo, 'ml_seg', $sg); out(['ok' => true]);
  }
  case 'ml_auth': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    if (!function_exists('mlKv') || mlKv($pdo, 'ml_app') === '' || mlKv($pdo, 'ml_seg') === '') out(['erro' => 'Salve primeiro o ID e a chave secreta do aplicativo'], 400);
    $host = (string)($_SERVER['HTTP_HOST'] ?? ''); if (!preg_match('/^[a-z0-9.\-]+$/i', $host)) out(['erro' => 'Endereço inválido'], 400);
    $red = 'https://' . $host . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/ml.php'; $st = bin2hex(random_bytes(16)); $ver = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    mlKvSet($pdo, 'ml_state', $st . '|' . (time() + 900) . '|' . $ver); mlKvSet($pdo, 'ml_redir', $red);
    out(['ok' => true, 'url' => ML_AUTH . '?' . http_build_query(['response_type' => 'code', 'client_id' => mlKv($pdo, 'ml_app'), 'redirect_uri' => $red, 'state' => $st, 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $ver, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256'])]);
  }
  case 'ml_sync': {
    if (!function_exists('mlSync')) out(['erro' => 'Atualize o sistema'], 500);
    if (mlKv($pdo, 'ml_tok') === '') out(['erro' => 'Conecte o Mercado Livre primeiro'], 400);
    @set_time_limit(120); session_write_close(); $r = mlSync($pdo); mlKvSet($pdo, 'ml_tick', (string)time());
    if (!empty($r['erro'])) out($r, 502); out(['ok' => true] + $r);
  }
  case 'fb_segredo': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    if (!empty($in['remover'])) { igKvSet($pdo, 'fb_app_secret', ''); out(['ok' => true]); }
    $sg = trim((string)($in['segredo'] ?? '')); if (!preg_match('/^[a-f0-9]{32}$/i', $sg)) out(['erro' => 'Chave secreta inválida: ela tem 32 letras e números (Configurações do app → Básico → Chave secreta do app).'], 400);
    igKvSet($pdo, 'fb_app_secret', $sg); out(['ok' => true]);
  }
  case 'fb_auth': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    if (igKv($pdo, 'fb_app_secret') === '') out(['erro' => 'Cole primeiro a chave secreta do app'], 400);
    $host = (string)($_SERVER['HTTP_HOST'] ?? ''); if (!preg_match('/^[a-z0-9.\-]+$/i', $host)) out(['erro' => 'Endereço inválido'], 400);
    $red = 'https://' . $host . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/fb.php'; $st = bin2hex(random_bytes(16));
    igKvSet($pdo, 'fb_state', $st . '|' . (time() + 900)); igKvSet($pdo, 'fb_redir', $red);
    out(['ok' => true, 'url' => 'https://www.facebook.com/v26.0/dialog/oauth?' . http_build_query(['client_id' => FB_APP_ID, 'config_id' => FB_CONFIG_ID, 'redirect_uri' => $red, 'response_type' => 'code', 'override_default_response_type' => 'true', 'state' => $st])]);
  }
  case 'bkp_info': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $d = bkDir(); $L = [];
    foreach (($d !== '' ? (glob($d . '/backup-*.{zip,json.gz}', GLOB_BRACE) ?: []) : []) as $f) $L[] = ['nome' => basename($f), 'tam' => filesize($f)];
    usort($L, fn($a, $b) => strcmp($b['nome'], $a['nome']));
    out(['ok' => true, 'last' => bkKv($pdo, 'bkp_last'), 'tam' => (int)bkKv($pdo, 'bkp_tam'), 'n' => (int)bkKv($pdo, 'bkp_n'), 'email' => bkKv($pdo, 'bkp_email'), 'mail' => bkKv($pdo, 'bkp_mail'), 'erro' => bkKv($pdo, 'bkp_erro'), 'pasta' => $d !== '' ? (strpos($d, __DIR__) === 0 ? 'dentro do sistema (protegida)' : 'fora da pasta pública') : '', 'lista' => $L]);
  }
  case 'bkp_cfg': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $e = trim((string)($in['email'] ?? '')); if ($e !== '' && !filter_var($e, FILTER_VALIDATE_EMAIL)) out(['erro' => 'E-mail inválido'], 400);
    bkKvSet($pdo, 'bkp_email', $e); out(['ok' => true]);
  }
  case 'bkp_agora': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    session_write_close(); [$ok, $m] = bkFazer($pdo, true); if (!$ok) out(['erro' => $m], 500); out(['ok' => true, 'msg' => $m]);
  }
  case 'bkp_baixar': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $nm = basename((string)($in['nome'] ?? '')); if (!preg_match('/^backup-\d{4}-\d{2}-\d{2}\.(zip|json\.gz)$/', $nm)) out(['erro' => 'Arquivo inválido'], 400);
    $f = bkDir() . '/' . $nm; if (!is_file($f)) out(['erro' => 'Arquivo não encontrado'], 404);
    if (substr($nm, -4) === '.zip') { $z = new ZipArchive(); if ($z->open($f) !== true) out(['erro' => 'Arquivo corrompido'], 500); $j = $z->getFromIndex(0); $z->close(); }
    else $j = gzdecode((string)file_get_contents($f));
    header('Content-Type: application/json; charset=utf-8'); header('Content-Disposition: attachment; filename="' . substr($nm, 0, 17) . '.json"'); echo $j; exit;
  }
  case 'soc_sync': {
    if (igKv($pdo, 'ig_tok') === '') out(['erro' => 'Conecte o Instagram/Facebook primeiro'], 400);
    @set_time_limit(120); session_write_close(); $r = socSync($pdo, false); out(['ok' => true] + $r);
  }
  case 'soc_responder': {
    if (!can('marketing')) out(['erro' => 'Você não tem permissão para responder comentários'], 403);
    $id = (string)($in['id'] ?? ''); $t = trim(mb_substr((string)($in['texto'] ?? ''), 0, 2000));
    if (!preg_match(ID_RE, $id) || $t === '') out(['erro' => 'Escreva a resposta'], 400);
    [$ok, $m] = socResponder($pdo, $id, $t, $me['nome']); if (!$ok) out(['erro' => $m], 502); out(['ok' => true]);
  }
  case 'tt_chaves': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    if (!empty($in['remover'])) { foreach (['tt_ck', 'tt_cs', 'tt_tok', 'tt_rtok', 'tt_exp', 'tt_user', 'tt_open'] as $k) igKvSet($pdo, $k, ''); out(['ok' => true]); }
    $ck = trim((string)($in['ck'] ?? '')); $cs = trim((string)($in['cs'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9]{8,64}$/', $ck) || !preg_match('/^[A-Za-z0-9_\-]{16,128}$/', $cs)) out(['erro' => 'Client Key ou Client Secret inválido'], 400);
    igKvSet($pdo, 'tt_ck', $ck); igKvSet($pdo, 'tt_cs', $cs); out(['ok' => true]);
  }
  case 'tt_auth': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $ck = igKv($pdo, 'tt_ck'); if ($ck === '') out(['erro' => 'Cadastre primeiro o Client Key e o Client Secret'], 400);
    $host = (string)($_SERVER['HTTP_HOST'] ?? ''); if (!preg_match('/^[a-z0-9.\-]+$/i', $host)) out(['erro' => 'Endereço inválido'], 400);
    $red = 'https://' . $host . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/tiktok.php'; $st = bin2hex(random_bytes(16));
    igKvSet($pdo, 'tt_state', $st . '|' . (time() + 900)); igKvSet($pdo, 'tt_redir', $red); igKvSet($pdo, 'tt_base', 'https://' . $host . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/'));
    out(['ok' => true, 'url' => 'https://www.tiktok.com/v2/auth/authorize/?' . http_build_query(['client_key' => $ck, 'scope' => 'user.info.basic,video.upload', 'response_type' => 'code', 'redirect_uri' => $red, 'state' => $st])]);
  }
  case 'tt_cfg': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    if (array_key_exists('midia', $in)) { $m = rtrim(trim((string)$in['midia']), '/'); if ($m !== '' && !preg_match('#^https://[a-z0-9.-]+\.pscelular\.com\.br(/[A-Za-z0-9._/-]*)?$#i', $m)) out(['erro' => 'Endereço inválido (ex.: https://midia.pscelular.com.br)'], 400); igKvSet($pdo, 'tt_midia', $m); out(['ok' => true]); }
    igKvSet($pdo, 'tt_auto', !empty($in['auto']) ? '1' : ''); out(['ok' => true]);
  }
  case 'tt_verif': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $n = trim((string)($in['nome'] ?? '')); $c = trim((string)($in['conteudo'] ?? ''));
    if (!preg_match('/^tiktok[A-Za-z0-9_\-]{4,80}\.txt$/', $n)) out(['erro' => 'Nome do arquivo inválido (deve começar com "tiktok" e terminar com ".txt")'], 400);
    if (!preg_match('/^tiktok-developers-site-verification=[A-Za-z0-9_\-]{8,120}$/', $c)) out(['erro' => 'Conteúdo inválido (deve começar com "tiktok-developers-site-verification=")'], 400);
    if (@file_put_contents(__DIR__ . '/' . $n, $c) === false) out(['erro' => 'Não consegui gravar o arquivo no servidor'], 500);
    igKvSet($pdo, 'tt_verif', $n); out(['ok' => true, 'url' => 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/' . $n]);
  }
  case 'tt_enviar': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $id = (string)($in['id'] ?? ''); if (!preg_match(ID_RE, $id)) out(['erro' => 'Post inválido'], 400);
    $d = igGetDoc($pdo, 'igposts', $id); if (!$d) out(['erro' => 'Post não encontrado'], 404);
    [$ok, $m] = ttEnviar($pdo, $id, $d); if (!$ok) out(['erro' => $m], 502); out(['ok' => true]);
  }
  case 'diag_ua': {
    if (!$isMaster) out(['erro' => 'Somente o master'], 403);
    $u = (string)($in['url'] ?? ''); if (!preg_match('#^https://[a-z0-9.-]*pscelular\.com\.br/#', $u)) out(['erro' => 'URL inválida'], 400);
    $h = curl_init($u); curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => (string)($in['ua'] ?? 'Go-http-client/1.1'), CURLOPT_NOBODY => false]);
    $b = curl_exec($h); $c = (int)curl_getinfo($h, CURLINFO_HTTP_CODE); curl_close($h); out(['ok' => true, 'http' => $c, 'len' => strlen((string)$b)]);
  }
  case 'diag_log': {
    if (!$isMaster) out(['erro' => 'Somente o master'], 403);
    $q = preg_replace('/[^A-Za-z0-9._\/-]/', '', (string)($in['q'] ?? 'fotos/')); $L = []; $arqs = [];
    foreach ([dirname(__DIR__) . '/access-logs', dirname(__DIR__) . '/logs'] as $dd) foreach ((glob($dd . '/*') ?: []) as $f) { $arqs[] = $f; if (!is_file($f) || !is_readable($f)) continue;
      if (substr($f, -3) === '.gz') { $c = @gzdecode((string)@file_get_contents($f)); } else { $sz = filesize($f); $h = fopen($f, 'rb'); fseek($h, max(0, $sz - 3000000)); $c = (string)fread($h, 3000000); fclose($h); }
      foreach (explode("\n", (string)$c) as $ln) if ($q === '' || strpos($ln, $q) !== false) $L[] = basename($f) . ' | ' . $ln; }
    out(['ok' => true, 'arquivos' => $arqs, 'linhas' => array_slice($L, -40)]);
  }
  case 'tt_status': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $id = (string)($in['id'] ?? ''); $d = preg_match(ID_RE, $id) ? igGetDoc($pdo, 'igposts', $id) : null; if (!$d || empty($d['ttPub'])) out(['erro' => 'Post sem envio ao TikTok'], 404);
    $tok = ttToken($pdo); if ($tok === '') out(['erro' => 'TikTok não conectado'], 400);
    [$c, $j, $e] = ttHttp('https://open.tiktokapis.com/v2/post/publish/status/fetch/', ['publish_id' => (string)$d['ttPub']], $tok);
    out(['ok' => true, 'http' => $c, 'status' => $j['data']['status'] ?? '', 'motivo' => $j['data']['fail_reason'] ?? '', 'erro_tt' => $j['error'] ?? null]);
  }
  case 'ia_orcped': {
    $key = kvGet($pdo, 'ia_key'); if ($key === '') out(['erro' => 'A IA ainda não está configurada (chave em Empresa e backup). Os campos foram preenchidos pelo próprio sistema.'], 400);
    $t = mb_substr(trim((string)($in['texto'] ?? '')), 0, 3000); if ($t === '') out(['erro' => 'Mensagem vazia'], 400);
    $body = ['model' => 'claude-haiku-5-5', 'max_tokens' => 300, 'system' => 'Você extrai dados de mensagens de clientes de uma assistência técnica de celulares no Brasil. Responda SOMENTE com JSON com as chaves "nome" (nome do cliente, ou ""), "tel" (só dígitos com DDD, sem 55, ou ""), "aparelho" (marca e modelo em maiúsculas, ex. "IPHONE 12", "SAMSUNG A54", ou ""), "problema" (resumo curto do defeito ou pedido, até 40 caracteres, ou ""). Não invente: se não estiver na mensagem, deixe "".', 'messages' => [['role' => 'user', 'content' => $t]]];
    $h = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2023-06-01'], CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE)]);
    $r = curl_exec($h); $c = (int)curl_getinfo($h, CURLINFO_HTTP_CODE); curl_close($h); $j = json_decode((string)$r, true);
    if ($c !== 200) out(['erro' => 'IA: ' . (string)($j['error']['message'] ?? ('HTTP ' . $c))], 502);
    $x = ''; foreach (($j['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $x .= $b['text'];
    if (preg_match('/\{.*\}/s', $x, $mm)) $x = $mm[0]; $o = json_decode($x, true); if (!is_array($o)) out(['erro' => 'A IA não entendeu a mensagem'], 502);
    out(['ok' => true, 'nome' => mb_substr(trim((string)($o['nome'] ?? '')), 0, 60), 'tel' => substr(preg_replace('/\D/', '', (string)($o['tel'] ?? '')), 0, 11), 'aparelho' => mb_substr(trim((string)($o['aparelho'] ?? '')), 0, 60), 'problema' => mb_substr(trim((string)($o['problema'] ?? '')), 0, 60)]);
  }
  case 'ig_legenda': {
    $key = kvGet($pdo, 'ia_key'); if ($key === '') out(['erro' => 'IA não configurada'], 400);
    $tema = (string)($in['tema'] ?? ''); if (!in_array($tema, ['dica', 'produto', 'reparo', 'loja'], true)) out(['erro' => 'Tema inválido'], 400);
    $dados = mb_substr((string)($in['dados'] ?? ''), 0, 1500); $rec = mb_substr((string)($in['recentes'] ?? ''), 0, 1500);
    $sys = 'Você é o social media da PS Celular, assistência técnica e loja de acessórios para celular em São José do Rio Preto/SP, desde 2002. Endereço: Rua José Bonifácio, 469 - Vila Ercília. WhatsApp (17) 3353-0880. Horário: seg a sex 8h às 18h, sábado 9h às 12h. Instagram @pscelular. '
      . 'Escreva posts para o Instagram em português do Brasil, tom próximo, confiável e simples. '
      . 'Regras obrigatórias: use SOMENTE as informações fornecidas; NÃO invente preços, descontos, promoções, prazos, garantias, brindes, condições de pagamento, avaliações ou números; não prometa resultados; não cite concorrentes; não diga que é "o melhor" ou "o mais barato". '
      . 'Responda SOMENTE com um objeto JSON válido, sem texto fora dele, com as chaves: "titulo" (frase curta para ir escrita na imagem, até 55 caracteres, sem emoji, sem ponto final), "texto" (só para dicas: 1 ou 2 frases curtas para a imagem, até 150 caracteres, sem emoji; para outros temas, string vazia) e "legenda" (legenda do post: 3 a 6 linhas curtas, pode usar alguns emojis, termina com uma chamada para falar no WhatsApp (17) 3353-0880 ou visitar a loja, e uma última linha com 6 a 10 hashtags relevantes incluindo #pscelular #riopreto #sjrp).';
    $pedidos = ['dica' => 'Post de DICA útil sobre cuidados com celular. Use o assunto indicado; o "titulo" deve ser o gancho e o "texto" a dica em si, correta e prática.',
      'produto' => 'Post de PRODUTO disponível na loja. Use exatamente o nome e o preço fornecidos (o preço já vai escrito na imagem; na legenda pode repetir o mesmo valor). Se houver cores, cite-as.',
      'reparo' => 'Post de SERVIÇO de conserto, com uma foto real de reparo feito na loja. Use a descrição da foto. Convide a pedir orçamento. Não cite preço nem prazo.',
      'loja' => 'Post institucional sobre a loja física (foto da loja). Fale da experiência desde 2002, do atendimento e do endereço. Sem números inventados.'];
    $u = $pedidos[$tema] . "\nInformações: " . $dados . ($rec !== '' ? "\nNão repita estes títulos recentes: " . $rec : '');
    $body = ['model' => 'claude-haiku-5-5', 'max_tokens' => 900, 'system' => $sys, 'messages' => [['role' => 'user', 'content' => $u]]];
    $call = function (array $b) use ($key) { $h = curl_init('https://api.anthropic.com/v1/messages');
      curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2023-06-01'], CURLOPT_POSTFIELDS => json_encode($b, JSON_UNESCAPED_UNICODE)]);
      $r = curl_exec($h); $c = (int)curl_getinfo($h, CURLINFO_HTTP_CODE); $e = curl_error($h); curl_close($h); return [$c, json_decode((string)$r, true), $e]; };
    [$c, $j, $e] = $call($body);
    if ($c === 404 || ($c === 400 && stripos(json_encode($j), 'model') !== false)) { $body['model'] = 'claude-sonnet-5-5'; [$c, $j, $e] = $call($body); }
    if ($c !== 200) { $m = (string)($j['error']['message'] ?? $e ?: ('HTTP ' . $c)); if ($c === 401) $m = 'chave não aceita'; elseif (stripos($m, 'credit') !== false) $m = 'sem créditos na conta da Anthropic'; out(['erro' => 'IA: ' . $m], 502); }
    $t = ''; foreach (($j['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $t .= $b['text'];
    if (preg_match('/\{.*\}/s', $t, $mm)) $t = $mm[0]; $o = json_decode($t, true);
    if (!is_array($o) || empty($o['legenda'])) out(['erro' => 'A IA não devolveu o post. Tente de novo.'], 502);
    out(['ok' => true, 'titulo' => mb_substr(trim((string)($o['titulo'] ?? '')), 0, 70), 'texto' => mb_substr(trim((string)($o['texto'] ?? '')), 0, 200), 'legenda' => mb_substr(trim((string)$o['legenda']), 0, 2100)]);
  }
  case 'site_publicar':
  case 'site_desfazer': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    if (empty($in['confirmar'])) out(['erro' => 'Confirmação necessária'], 400);
    $base = dirname(__DIR__); $alvos = [];
    foreach (['public_html', 'pscelular.com.br'] as $n) { $d = $base . '/' . $n; if (is_dir($d) && is_file($d . '/index.html') && is_writable($d)) $alvos[] = $d; }
    if (!$alvos) out(['erro' => 'Pasta do site não encontrada'], 500);
    $arqs = ['site-logo.webp', 'site-tour.mp4', 'site-tour.jpg', 'site-hero.webp', 'site-tec.webp', 'site-banc.webp'];
    $res = [];
    if ($a === 'site_publicar') {
      $novo = (string)@file_get_contents(__DIR__ . '/site-prod.html'); if (strpos($novo, 'GF-SITEPROD') === false) out(['erro' => 'Arquivo do site novo não encontrado. Atualize o sistema.'], 500);
      foreach ($alvos as $d) {
        $cur = (string)file_get_contents($d . '/index.html');
        if (strpos($cur, 'GF-SITEPROD') === false) { $bk = $d . '/_site_antigo_' . date('Ymd_His'); if (!@mkdir($bk, 0755)) out(['erro' => 'Não consegui criar o backup em ' . $d], 500);
          if (!@copy($d . '/index.html', $bk . '/index.html')) out(['erro' => 'Falha no backup de ' . $d], 500); if (is_file($d . '/.htaccess')) @copy($d . '/.htaccess', $bk . '/htaccess.txt'); @file_put_contents($bk . '/.htaccess', "Require all denied\n"); }
        foreach ($arqs as $f) if (is_file(__DIR__ . '/' . $f) && !@copy(__DIR__ . '/' . $f, $d . '/' . $f)) out(['erro' => 'Falha ao copiar ' . $f], 500);
        if (file_put_contents($d . '/index.html.tmp', $novo) === false || !rename($d . '/index.html.tmp', $d . '/index.html')) out(['erro' => 'Falha ao gravar o site em ' . $d], 500);
        $res[] = basename($d);
      }
      out(['ok' => true, 'publicado' => $res]);
    }
    foreach ($alvos as $d) { $bks = glob($d . '/_site_antigo_*', GLOB_ONLYDIR) ?: []; sort($bks); $bk = end($bks); if (!$bk || !is_file($bk . '/index.html')) continue; if (!@copy($bk . '/index.html', $d . '/index.html')) out(['erro' => 'Falha ao restaurar ' . $d], 500); $res[] = basename($d) . ' ← ' . basename($bk); }
    out(['ok' => true, 'restaurado' => $res]);
  }
  case 'site_info': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $cand = []; $d = __DIR__;
    foreach ([dirname($d), dirname($d) . '/public_html', dirname($d) . '/pscelular.com.br', dirname($d) . '/www.pscelular.com.br', dirname($d) . '/www', (string)($_SERVER['DOCUMENT_ROOT'] ?? '')] as $c) { $r = realpath($c); if ($r && is_dir($r) && $r !== realpath($d) && !in_array($r, $cand, true)) $cand[] = $r; }
    $info = [];
    $h = curl_init('https://pscelular.com.br/?gfchk=' . time()); curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => true]); $live = (string)curl_exec($h); curl_close($h); $liveMd5 = md5($live);
    foreach ($cand as $c) { $l = @scandir($c) ?: []; $idx = []; foreach (['index.html', 'index.htm', 'index.php'] as $f) if (is_file($c . '/' . $f)) $idx[$f] = md5_file($c . '/' . $f) === $liveMd5 ? 'IGUAL AO SITE NO AR' : filesize($c . '/' . $f) . ' bytes';
      $info[] = ['dir' => $c, 'link' => is_link($c) ? readlink($c) : '', 'gravavel' => is_writable($c), 'index' => $idx, 'n' => count($l), 'itens' => array_slice(array_values(array_diff($l, ['.', '..'])), 0, 40)]; }
    $info[] = ['liveTam' => strlen($live), 'liveTitulo' => preg_match('#<title>(.*?)</title>#si', $live, $m) ? trim($m[1]) : ''];
    out(['ok' => true, 'aqui' => $d, 'host' => $_SERVER['HTTP_HOST'] ?? '', 'candidatos' => $info, 'htaccess' => array_map(fn($c) => is_file($c . '/.htaccess') ? substr((string)file_get_contents($c . '/.htaccess'), 0, 1500) : null, $cand)]);
  }
  case 'totem_buscas': {
    if (!can('estoque')) out(['erro' => 'Sem permissão'], 403);
    if (($in['op'] ?? '') === 'limpar') { if (!empty($in['t'])) { $B = json_decode(kvGet($pdo, 'totem_buscas'), true) ?: []; unset($B[(string)$in['t']]); kvSet($pdo, 'totem_buscas', json_encode($B, JSON_UNESCAPED_UNICODE)); } else kvSet($pdo, 'totem_buscas', '{}'); }
    $B = json_decode(kvGet($pdo, 'totem_buscas'), true); if (!is_array($B)) $B = []; $L = [];
    foreach ($B as $t => $x) $L[] = ['t' => (string)$t, 'n' => (int)($x['n'] ?? 0), 'u' => (string)($x['u'] ?? '')];
    usort($L, fn($a, $b) => ($b['n'] <=> $a['n']) ?: strcmp($b['u'], $a['u'])); $tc = json_decode(kvGet($pdo, 'totem_cfg'), true); if (!is_array($tc)) $tc = []; out(['ok' => true, 'buscas' => $L, 'ocultar' => array_values((array)($tc['ocultar'] ?? [])), 'semEstoque' => !empty($tc['semEstoque'])]);
  }
  case 'totem_cfg': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $op = (string)($in['op'] ?? '');
    if ($op === 'ligar' || $op === 'novo') kvSet($pdo, 'totem_key', bin2hex(random_bytes(12)));
    if ($op === 'desligar') kvSet($pdo, 'totem_key', '');
    if ($op === 'salvar') { $oc = array_values(array_unique(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 60), (array)($in['ocultar'] ?? []))))); kvSet($pdo, 'totem_cfg', json_encode(['ocultar' => array_slice($oc, 0, 100), 'semEstoque' => !empty($in['semEstoque'])], JSON_UNESCAPED_UNICODE)); }
    $c = json_decode(kvGet($pdo, 'totem_cfg'), true); if (!is_array($c)) $c = [];
    out(['ok' => true, 'key' => kvGet($pdo, 'totem_key'), 'ocultar' => $c['ocultar'] ?? [], 'semEstoque' => !empty($c['semEstoque']), 'arquivo' => is_file(__DIR__ . '/totem.php')]);
  }
  case 'nfe_ligar': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $on = !empty($in['ligar']); if ($on && !is_file(certDir() . '/certificado.bin')) out(['erro' => 'Instale o certificado antes'], 400);
    kvSet($pdo, 'nfe_prod', $on ? '1' : ''); kvSet($pdo, 'nfe_prod_log', json_encode(['on' => $on, 'por' => $me['id'], 'em' => date('c')]));
    out(['ok' => true, 'prod' => $on]);
  }
  case 'cnpj_dados': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $c = preg_replace('/\D/', '', (string)($in['cnpj'] ?? '')); if (strlen($c) !== 14) out(['erro' => 'CNPJ inválido'], 400);
    $h = curl_init('https://brasilapi.com.br/api/cnpj/v1/' . $c); curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'PSCelular-Gerenciador']);
    $r = curl_exec($h); $code = (int)curl_getinfo($h, CURLINFO_HTTP_CODE); curl_close($h); $j = json_decode((string)$r, true);
    if ($code !== 200 || !is_array($j)) out(['erro' => $code === 404 ? 'CNPJ não encontrado na Receita' : 'Consulta do CNPJ indisponível agora (' . $code . '). Preencha à mão.'], 502);
    $cad = null; $cadErro = '';
    if (function_exists('nfeConsCad') && strtoupper((string)($j['uf'] ?? '')) === 'SP' && is_file(certDir() . '/certificado.bin')) { try { $cad = nfeConsCad($pdo, $c, 'SP'); } catch (Throwable $e) { $cadErro = $e->getMessage(); } }
    out(['ok' => true, 'ie' => $cad['ie'] ?? '', 'ieSit' => $cad['sit'] ?? '', 'cadConsultado' => $cad !== null, 'cadErro' => $cadErro, 'nome' => (string)($j['razao_social'] ?? ''), 'xLgr' => (function ($t, $l) { return ($t !== '' && stripos($l, $t) !== 0) ? trim($t . ' ' . $l) : $l; })(trim((string)($j['descricao_tipo_de_logradouro'] ?? '')), trim((string)($j['logradouro'] ?? ''))), 'nro' => (string)($j['numero'] ?? ''),
      'xCpl' => (string)($j['complemento'] ?? ''), 'xBairro' => (string)($j['bairro'] ?? ''), 'cMun' => (string)($j['codigo_municipio_ibge'] ?? ''), 'xMun' => (string)($j['municipio'] ?? ''), 'UF' => (string)($j['uf'] ?? ''),
      'CEP' => preg_replace('/\D/', '', (string)($j['cep'] ?? '')), 'fone' => preg_replace('/\D/', '', (string)($j['ddd_telefone_1'] ?? '')), 'email' => (string)($j['email'] ?? ''), 'situacao' => (string)($j['descricao_situacao_cadastral'] ?? '')]);
  }
  case 'nfce_config': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $csc = trim((string)($in['csc'] ?? '')); $id = preg_replace('/\D/', '', (string)($in['cscId'] ?? ''));
    if ($csc !== '') { if (strlen($csc) < 16 || strlen($csc) > 36 || preg_match('/\s/', $csc)) out(['erro' => 'CSC inválido (confira o código de 16 a 36 caracteres)'], 400); kvSet($pdo, 'nfce_csc', $csc); }
    if ($id !== '') kvSet($pdo, 'nfce_cscid', (string)(int)$id);
    $on = !empty($in['ligar']);
    if ($on && (kvGet($pdo, 'nfce_csc') === '' || kvGet($pdo, 'nfce_cscid') === '')) out(['erro' => 'Informe o CSC e o ID do CSC antes de ligar a NFC-e de verdade'], 400);
    if ($on && !is_file(certDir() . '/certificado.bin')) out(['erro' => 'Instale o certificado antes'], 400);
    kvSet($pdo, 'nfce_prod', $on ? '1' : ''); kvSet($pdo, 'nfce_prod_log', json_encode(['on' => $on, 'por' => $me['id'], 'em' => date('c')]));
    out(['ok' => true, 'prod' => $on]);
  }
  case 'nfse_liberar': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $on = !empty($in['ligar']);
    if ($on) { $info = json_decode(kvGet($pdo, 'cert_info'), true); if (!is_array($info) || !is_file(certDir() . '/certificado.bin')) out(['erro' => 'Instale o certificado antes'], 400); }
    kvSet($pdo, 'nfse_prod', $on ? '1' : ''); kvSet($pdo, 'nfse_prod_log', json_encode(['on' => $on, 'por' => $me['id'], 'em' => date('c')]));
    out(['ok' => true, 'prod' => $on]);
  }
  case 'cert_remover': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    $f = certDir() . '/certificado.bin'; if (is_file($f)) @unlink($f);
    kvSet($pdo, 'cert_info', ''); out(['ok' => true]);
  }
  case 'forn_busca': {
    $q = trim(preg_replace('/\s+/', ' ', (string)($in['q'] ?? '')));
    if (mb_strlen($q) < 2 || mb_strlen($q) > 80) out(['erro' => 'Digite de 2 a 80 letras'], 400);
    if (!function_exists('curl_init')) out(['erro' => 'Servidor sem cURL'], 500);
    $busca = function (string $t) {
      $c = curl_init('https://zakkacell.com/wp-json/wc/store/v1/products?' . http_build_query(['search' => $t, 'per_page' => 100]));
      curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => true, CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => 'Mozilla/5.0 (PS Celular Gerenciador)']);
      $r = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
      $j = json_decode((string)$r, true); return [$code, is_array($j) ? $j : null];
    };
    [$code, $j] = $busca($q); $usado = $q;
    if (is_array($j) && !$j && preg_match('/\b(display|tela|lcd)\b/iu', $q)) { $usado = trim(preg_replace('/\b(display|tela|lcd)\b/iu', 'frontal', $q)); [$code, $j] = $busca($usado); }
    if (!is_array($j)) out(['erro' => 'Zakka não respondeu (' . $code . ')'], 502);
    if (!$j) {
      $nz = function ($t) { $t = mb_strtolower($t, 'UTF-8'); $t = strtr($t, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c']); return $t; };
      $tk = array_values(array_filter(explode(' ', $nz(preg_replace('/\b(display|tela|lcd)\b/iu', 'frontal', $q))), fn($w) => $w !== ''));
      $cand = $tk; usort($cand, fn($a, $b) => (preg_match('/\d/', $b) <=> preg_match('/\d/', $a)) ?: (mb_strlen($b) <=> mb_strlen($a)));
      foreach (array_slice($cand, 0, 2) as $w) {
        [$code, $k] = $busca($w); if (!is_array($k)) continue;
        $f = array_values(array_filter($k, function ($p) use ($tk, $nz) { $n = $nz(html_entity_decode((string)($p['name'] ?? ''), ENT_QUOTES, 'UTF-8')); foreach ($tk as $x) if (mb_strpos($n, $x) === false) return false; return true; }));
        if ($f) { $j = $f; $usado = implode(' ', $tk); break; }
      }
    }
    $res = [];
    foreach ($j as $p) {
      $m = (int)($p['prices']['currency_minor_unit'] ?? 2); $div = $m > 0 ? 10 ** $m : 1;
      $res[] = ['nome' => html_entity_decode(strip_tags((string)($p['name'] ?? '')), ENT_QUOTES, 'UTF-8'), 'preco' => ((int)($p['prices']['price'] ?? 0)) / $div,
        'de' => ((int)($p['prices']['regular_price'] ?? 0)) / $div, 'estoque' => !empty($p['is_in_stock']), 'link' => (string)($p['permalink'] ?? ''),
        'foto' => (string)($p['images'][0]['thumbnail'] ?? $p['images'][0]['src'] ?? ''), 'sku' => (string)($p['sku'] ?? '')];
    }
    out(['ok' => true, 'fornecedor' => 'Zakka Cell', 'busca' => $usado, 'itens' => $res]);
  }
  case 'rastreio_chave': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    if (array_key_exists('chave', $in)) { $k = trim((string)$in['chave']); if (strlen($k) > 200 || preg_match('/\s/', $k)) out(['erro' => 'Chave inválida'], 400); kvSet($pdo, 'r17_key', $k); }
    $k = kvGet($pdo, 'r17_key'); $cfgk = defined('RASTREIO_17TRACK_KEY') && RASTREIO_17TRACK_KEY !== '';
    out(['ok' => true, 'ligado' => ($k !== '' || $cfgk), 'final' => $k !== '' ? substr($k, -4) : '']);
  }
  case 'rastreio': {
    $cod = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['codigo'] ?? '')));
    if ($cod === '' || strlen($cod) > 40) out(['erro' => 'Código inválido'], 400);
    $k17 = kvGet($pdo, 'r17_key'); if ($k17 === '' && defined('RASTREIO_17TRACK_KEY')) $k17 = (string)RASTREIO_17TRACK_KEY;
    if ($k17 === '') out(['ok' => true, 'semChave' => true]);
    if (!function_exists('curl_init')) out(['erro' => 'Servidor sem cURL'], 500);
    $t17 = function (string $ep, array $body) use ($k17) {
      $c = curl_init('https://api.17track.net/track/v2.4/' . $ep);
      curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', '17token: ' . $k17]]);
      $r = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
      $j = json_decode((string)$r, true); return is_array($j) ? $j + ['_http' => $code] : ['_http' => $code];
    };
    $reg = kvGet($pdo, 'r17_' . $cod);
    if ($reg === '') { $rr = $t17('register', [['number' => $cod, 'lang' => 'pt']]); kvSet($pdo, 'r17_' . $cod, '1'); }
    $j = null; $rt = false; $rtErro = '';
    if (!empty($in['tempoReal'])) {
      $jr = $t17('getRealTimeTrackInfo', [['number' => $cod, 'cacheLevel' => 2]]);
      if (!empty($jr['data']['accepted'][0]['track_info'])) { $j = $jr; $rt = true; }
      else $rtErro = (string)($jr['data']['rejected'][0]['error']['message'] ?? $jr['data']['errors'][0]['message'] ?? ('HTTP ' . ($jr['_http'] ?? 0) . ' ' . substr(json_encode(array_diff_key($jr, ['_http' => 1])), 0, 300)));
    }
    if (!$j) $j = $t17('gettrackinfo', [['number' => $cod]]);
    $acc = $j['data']['accepted'][0] ?? null;
    if (!$acc) {
      $e = $j['data']['rejected'][0]['error'] ?? null;
      if ($e && (int)($e['code'] ?? 0) === -18019902) kvSet($pdo, 'r17_' . $cod, '');
      out(['ok' => true, 'pendente' => true, 'msg' => $e['message'] ?? ('Sem resposta do rastreador (' . ($j['_http'] ?? 0) . ')')]);
    }
    $ti = $acc['track_info'] ?? [];
    $ev = [];
    foreach (($ti['tracking']['providers'] ?? []) as $pv) foreach (($pv['events'] ?? []) as $x) {
      $ev[] = ['em' => (string)($x['time_iso'] ?? $x['time_utc'] ?? ''), 'desc' => (string)($x['description'] ?? ''), 'local' => (string)($x['location'] ?? '')];
      if (count($ev) >= 30) break 2;
    }
    out(['ok' => true, 'status' => (string)($ti['latest_status']['status'] ?? ''), 'sub' => (string)($ti['latest_status']['sub_status'] ?? ''), 'eventos' => $ev, 'tempoReal' => $rt, 'rtErro' => $rtErro]);
  }
  case 'wa_desconectar': {
    if (!$isAdmin) out(['erro' => 'Somente o administrador'], 403);
    foreach (['wa_token', 'wa_phone_id', 'wa_waba_id', 'wa_numero', 'wa_nome', 'wa_desde'] as $k) kvSet($pdo, $k, '');
    out(['ok' => true]);
  }
  case 'wa_send': {
    $wc = waCfg($pdo);
    if ($wc['token'] === '' || $wc['phone'] === '') out(['erro' => 'WhatsApp não configurado'], 400);
    $to = preg_replace('/\D/', '', (string)($in['to'] ?? ''));
    if (strlen($to) >= 10 && strlen($to) <= 11) $to = '55' . $to;
    $tpl = (string)($in['tpl'] ?? ''); $lang = (string)($in['lang'] ?? 'pt_BR');
    $params = is_array($in['params'] ?? null) ? array_slice($in['params'], 0, 10) : [];
    $ref = substr((string)($in['ref'] ?? ''), 0, 80);
    if (strlen($to) < 12 || strlen($to) > 15) out(['erro' => 'Telefone do cliente inválido'], 400);
    if (!preg_match('/^[a-z0-9_]{1,80}$/', $tpl) || !preg_match('/^[a-zA-Z_]{2,8}$/', $lang)) out(['erro' => 'Modelo de mensagem inválido'], 400);
    $tp = ['name' => $tpl, 'language' => ['code' => $lang]];
    if ($params) $tp['components'] = [['type' => 'body', 'parameters' => array_map(function ($p) {
      $t = trim(preg_replace('/\s{4,}/', '   ', str_replace(["\r", "\n", "\t"], ' ', (string)$p)));
      return ['type' => 'text', 'text' => $t === '' ? '-' : mb_substr($t, 0, 900)]; }, $params)]];
    $body = json_encode(['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => $tp], JSON_UNESCAPED_UNICODE);
    $ver = defined('WA_API_VER') ? WA_API_VER : 'v25.0';
    $c = curl_init((defined('WA_API_BASE') ? WA_API_BASE : 'https://graph.facebook.com') . '/' . $ver . '/' . rawurlencode($wc['phone']) . '/messages');
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25,
      CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $wc['token'], 'Content-Type: application/json']]);
    $res = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    $j = json_decode((string)$res, true);
    $okSend = $code >= 200 && $code < 300 && !empty($j['messages'][0]['id']);
    $err = $okSend ? '' : (string)($j['error']['error_data']['details'] ?? $j['error']['error_user_msg'] ?? $j['error']['message'] ?? ('Falha de comunicação (' . $code . ')'));
    $log = ['em' => date('c'), 'por' => $me['id'], 'to' => $to, 'tpl' => $tpl, 'ref' => $ref, 'ok' => $okSend, 'erro' => $err, 'msgId' => $okSend ? $j['messages'][0]['id'] : ''];
    try { $pdo->prepare('INSERT INTO gf_docs (col, id, data, rev, deleted) VALUES (?, ?, ?, ?, 0)')->execute(['walog', 'w' . str_replace('.', '', (string)microtime(true)) . mt_rand(10, 99), json_encode($log, JSON_UNESCAPED_UNICODE), nextRev($pdo)]); } catch (Throwable $e) {}
    if (!$okSend) out(['erro' => $err], 502);
    out(['ok' => true, 'id' => $log['msgId']]);
  }

  case 'users': {
    $rows = $pdo->query('SELECT * FROM gf_users ORDER BY nome')->fetchAll();
    out(['ok' => true, 'users' => array_map(function ($r) use ($isMaster) { $u = userRow($r); return $isMaster ? $u : ['id' => $u['id'], 'nome' => $u['nome'], 'usuario' => $u['usuario'], 'admin' => $u['admin'], 'master' => $u['master'], 'ativo' => $u['ativo']]; }, $rows)]);
  }

  case 'user_save': {
    if (!$isMaster) out(['erro' => 'Só o usuário master cria usuários e muda permissões'], 403);
    $id = (int)($in['id'] ?? 0); $nome = trim((string)($in['nome'] ?? '')); $usuario = trim((string)($in['usuario'] ?? ''));
    $senha = (string)($in['senha'] ?? ''); $admin = !empty($in['admin']) ? 1 : 0; $ativo = array_key_exists('ativo', $in) ? (!empty($in['ativo']) ? 1 : 0) : 1;
    if ($nome === '' || !preg_match('/^[\w.@-]{3,40}$/', $usuario)) out(['erro' => 'Informe nome e um usuário de 3 a 40 letras/números (sem espaços)'], 400);
    if ($senha !== '' && strlen($senha) < 6) out(['erro' => 'A senha precisa ter pelo menos 6 caracteres'], 400);
    if ($id === $me['id'] && (!$admin || !$ativo)) out(['erro' => 'Você não pode tirar o seu próprio acesso total nem se bloquear'], 400);
    $perms = json_encode(array_values(array_intersect(PERMS, array_map('strval', (array)($in['perms'] ?? [])))));
    try {
      if ($id) {
        $pdo->prepare('UPDATE gf_users SET nome = ?, usuario = ?, admin = ?, ativo = ?, perms = ? WHERE id = ?')->execute([$nome, $usuario, $admin, $ativo, $perms, $id]);
        if ($senha !== '') $pdo->prepare('UPDATE gf_users SET senha = ? WHERE id = ?')->execute([password_hash($senha, PASSWORD_DEFAULT), $id]);
      } else {
        if ($senha === '') out(['erro' => 'Defina uma senha para o novo usuário'], 400);
        $pdo->prepare('INSERT INTO gf_users (nome, usuario, senha, admin, ativo, perms) VALUES (?, ?, ?, ?, 1, ?)')->execute([$nome, $usuario, password_hash($senha, PASSWORD_DEFAULT), $admin, $perms]);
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
