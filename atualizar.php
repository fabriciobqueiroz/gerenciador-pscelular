<?php
/* GF-UPD — Atualizador automático do Gerenciador (baixa a versão nova do GitHub).
   Só o administrador logado consegue usar. Não precisa editar este arquivo. */
declare(strict_types=1);
require __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (!defined('GH_REPO')) define('GH_REPO', 'fabriciobqueiroz/gerenciador-pscelular');
if (!defined('GH_BRANCH')) define('GH_BRANCH', 'main');
if (!defined('GH_API')) define('GH_API', 'https://api.github.com');
const PERMITIDOS = ['index.html' => '<!DOCTYPE html', 'api.php' => 'GF-API', 'atualizar.php' => 'GF-UPD', 'webhook.php' => 'GF-WH', 'privacidade.html' => 'GF-PRIV', 'acompanhar.php' => 'GF-ACOMP', 'nfse_lib.php' => 'GF-NFSE', 'nfce_lib.php' => 'GF-NFCE', 'totem.php' => 'GF-TOTEM', 'ig_lib.php' => 'GF-IGLIB', 'ig-cron.php' => 'GF-IGCRON', 'tiktok.php' => 'GF-TIKTOK', 'fb.php' => 'GF-FBLOGIN', 'bkp_lib.php' => 'GF-BKPLIB', 'agenda.php' => 'GF-AGENDA', 'ml_lib.php' => 'GF-MLLIB', 'orc-pdf.js' => 'GF-ORCPDF', 'jspdf.min.js' => '', 'ml.php' => 'GF-MLLOGIN', 'ig-figtree.woff2' => '', 'site-novo.html' => 'GF-SITE', 'site-logo.webp' => '', 'site-tour.mp4' => '', 'site-tour.jpg' => '', 'site-lab.webp' => '', 'site-lab2.webp' => '', 'site-atendimento.webp' => '', 'site-loja.webp' => '', 'site-vitrine.webp' => '', 'site-espera.webp' => '', 'site-hero.webp' => '', 'site-tec.webp' => '', 'site-banc.webp' => '', 'site-prod.html' => 'GF-SITEPROD', 'os-status.php' => 'GF-OSST'];

function out(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
if (($_SERVER['HTTP_X_GF'] ?? '') !== '1' || $_SERVER['REQUEST_METHOD'] !== 'POST') out(['erro' => 'Requisição inválida'], 400);

$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('gfsess');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['uid'])) out(['erro' => 'login'], 401);
try {
  $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $s = $pdo->prepare('SELECT admin FROM gf_users WHERE id = ? AND ativo = 1'); $s->execute([$_SESSION['uid']]);
  if ((int)$s->fetchColumn() !== 1) out(['erro' => 'Só o administrador pode atualizar o sistema'], 403);
} catch (Throwable $e) { out(['erro' => 'Falha ao conectar no banco'], 500); }
session_write_close();

function gh(string $path): array {
  [$code, $body] = ghReq(GH_API . '/repos/' . GH_REPO . '/contents/' . rawurlencode($path) . '?ref=' . rawurlencode(GH_BRANCH), true);
  if ($code === 403 || $code === 429 || $code === 0) [$code, $body] = ghReq('https://raw.githubusercontent.com/' . GH_REPO . '/' . rawurlencode(GH_BRANCH) . '/' . rawurlencode($path) . '?t=' . time(), false);
  return [$code, $body];
}
function ghReq(string $url, bool $api): array {
  $h = ['User-Agent: gerenciador-updater', 'Accept: application/vnd.github.raw'];
  if ($api && defined('GH_TOKEN') && GH_TOKEN !== '') $h[] = 'Authorization: Bearer ' . GH_TOKEN;
  if (function_exists('curl_init')) {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => true]);
    $body = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$code, $body === false ? '' : (string)$body];
  }
  $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $h), 'timeout' => 30, 'ignore_errors' => true]]);
  $body = @file_get_contents($url, false, $ctx); $code = 0;
  foreach (($http_response_header ?? []) as $l) if (preg_match('#^HTTP/\S+\s+(\d+)#', $l, $m)) $code = (int)$m[1];
  return [$code, $body === false ? '' : (string)$body];
}
function versaoLocal(): array { $f = __DIR__ . '/versao.json'; $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null; return is_array($j) ? $j : ['versao' => '0']; }
function versaoRemota(): array {
  [$code, $body] = gh('versao.json');
  if ($code !== 200) out(['erro' => 'Não foi possível consultar as atualizações (GitHub respondeu ' . $code . ')'], 502);
  $j = json_decode($body, true);
  if (!is_array($j) || empty($j['versao'])) out(['erro' => 'Arquivo de versão inválido no GitHub'], 502);
  return $j;
}

$acao = (string)($_GET['acao'] ?? '');
if ($acao === 'checar') {
  $l = versaoLocal(); $r = versaoRemota();
  out(['ok' => true, 'local' => $l['versao'], 'remota' => $r['versao'], 'novidades' => $r['novidades'] ?? [], 'disponivel' => version_compare((string)$r['versao'], (string)$l['versao'], '>')]);
}
if ($acao === 'aplicar') {
  $r = versaoRemota();
  $lista = array_values(array_intersect(array_keys(PERMITIDOS), (array)($r['arquivos'] ?? [])));
  if (!$lista) out(['erro' => 'Nenhum arquivo para atualizar'], 400);
  $novos = [];
  foreach ($lista as $arq) {
    [$code, $body] = gh($arq);
    if ($code !== 200 || strlen($body) < 200 || (PERMITIDOS[$arq] !== '' && strpos($body, PERMITIDOS[$arq]) === false)) out(['erro' => 'Download inválido de ' . $arq . ' — nada foi alterado'], 502);
    $novos[$arq] = $body;
  }
  foreach ($novos as $arq => $body) {
    $dest = __DIR__ . '/' . $arq;
    if (is_file($dest)) @copy($dest, $dest . '.bak');
    $tmp = $dest . '.tmp';
    if (file_put_contents($tmp, $body) === false || !rename($tmp, $dest)) out(['erro' => 'Sem permissão para gravar ' . $arq . ' no servidor'], 500);
  }
  file_put_contents(__DIR__ . '/versao.json', json_encode(['versao' => $r['versao'], 'data' => date('c'), 'arquivos' => $lista], JSON_UNESCAPED_UNICODE));
  out(['ok' => true, 'versao' => $r['versao'], 'arquivos' => $lista]);
}
if ($acao === 'reverter') {
  $n = 0;
  foreach (array_keys(PERMITIDOS) as $arq) { $b = __DIR__ . '/' . $arq . '.bak'; if (is_file($b) && @copy($b, __DIR__ . '/' . $arq)) $n++; }
  @unlink(__DIR__ . '/versao.json');
  out(['ok' => true, 'restaurados' => $n]);
}
out(['erro' => 'Ação desconhecida'], 404);
