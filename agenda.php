<?php
/* GF-AGENDA — agendamento público de avaliação para o site pscelular.com.br.
   POST JSON {acao:'horarios'} → dias e horários livres
   POST JSON {acao:'agendar', nome, tel, aparelho, problema, data, hora} → cria o agendamento
   GET ?t=TOKEN → página do cliente para ver/cancelar o agendamento */
declare(strict_types=1);
require __DIR__ . '/config.php';
date_default_timezone_set('America/Sao_Paulo');
$orig = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if (preg_match('#^https://(www\.)?pscelular\.com\.br$#', $orig)) { header('Access-Control-Allow-Origin: ' . $orig); header('Vary: Origin'); header('Access-Control-Allow-Methods: POST, OPTIONS'); header('Access-Control-Allow-Headers: Content-Type'); }
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
header('X-Content-Type-Options: nosniff'); header('Cache-Control: no-store');

const AG_DEF = ['on' => true, 'dur' => 30, 'cap' => 1, 'antec' => 60, 'frente' => 14, 'almoco' => ['', ''], 'bloq' => [],
  'dias' => ['1' => ['08:00', '18:00'], '2' => ['08:00', '18:00'], '3' => ['08:00', '18:00'], '4' => ['08:00', '18:00'], '5' => ['08:00', '18:00'], '6' => ['09:00', '12:00'], '0' => null]];
const DOW = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];

function jfalha(int $c, string $m): void { http_response_code($c); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['erro' => $m], JSON_UNESCAPED_UNICODE); exit; }
try { $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
catch (Throwable $e) { jfalha(503, 'Agendamento indisponível no momento. Chame no WhatsApp (17) 3353-0880.'); }
function kv(PDO $pdo, string $k): string { try { $s = $pdo->prepare('SELECT v FROM gf_kv WHERE k = ?'); $s->execute([$k]); $r = $s->fetch(); return $r ? (string)$r['v'] : ''; } catch (Throwable $e) { return ''; } }
function kvPut(PDO $pdo, string $k, string $v): void { $pdo->exec('CREATE TABLE IF NOT EXISTS gf_kv (k VARCHAR(64) PRIMARY KEY, v TEXT NOT NULL) DEFAULT CHARSET=utf8mb4'); $pdo->prepare('INSERT INTO gf_kv (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]); }
function salvar(PDO $pdo, string $col, string $id, array $d): void {
  $pdo->exec('INSERT INTO gf_rev () VALUES ()'); $rev = (int)$pdo->lastInsertId();
  $pdo->prepare('INSERT INTO gf_docs (col, id, data, rev, deleted) VALUES (?, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE data = VALUES(data), rev = VALUES(rev), deleted = 0')->execute([$col, $id, json_encode($d, JSON_UNESCAPED_UNICODE), $rev]);
}
function cfgAg(PDO $pdo): array {
  $s = $pdo->prepare("SELECT data FROM gf_docs WHERE col = 'config' AND id = 'empresa' AND deleted = 0"); $s->execute(); $r = $s->fetch();
  $c = $r ? json_decode($r['data'], true) : []; $a = is_array($c['agenda'] ?? null) ? $c['agenda'] : [];
  $o = array_merge(AG_DEF, $a); if (!is_array($o['dias'])) $o['dias'] = AG_DEF['dias']; return $o;
}
function ocupados(PDO $pdo): array {
  $o = []; $s = $pdo->prepare("SELECT id, data FROM gf_docs WHERE col = 'agenda' AND deleted = 0"); $s->execute();
  foreach ($s as $r) { $d = json_decode($r['data'], true); if (!is_array($d) || in_array($d['st'] ?? '', ['cancelado'], true)) continue; $k = ($d['data'] ?? '') . ' ' . ($d['hora'] ?? ''); $o[$k] = ($o[$k] ?? 0) + 1; }
  return $o;
}
function horarios(PDO $pdo): array {
  $c = cfgAg($pdo); if (empty($c['on'])) return [];
  $dur = max(10, min(240, (int)$c['dur'])); $cap = max(1, (int)$c['cap']); $lim = time() + max(0, (int)$c['antec']) * 60; $oc = ocupados($pdo); $bloq = array_flip((array)$c['bloq']);
  [$a0, $a1] = array_pad((array)$c['almoco'], 2, ''); $out = [];
  for ($i = 0; $i <= max(1, min(60, (int)$c['frente'])) && count($out) < 7; $i++) {
    $d = new DateTime('today +' . $i . ' day'); $ds = $d->format('Y-m-d'); if (isset($bloq[$ds])) continue;
    $h = $c['dias'][(string)$d->format('w')] ?? null; if (!is_array($h) || count($h) < 2 || !$h[0] || !$h[1]) continue;
    $t = strtotime($ds . ' ' . $h[0]); $fim = strtotime($ds . ' ' . $h[1]); $L = [];
    for (; $t + $dur * 60 <= $fim; $t += $dur * 60) {
      $hh = date('H:i', $t); if ($t < $lim) continue;
      if ($a0 && $a1 && $hh >= $a0 && $hh < $a1) continue;
      if (($oc[$ds . ' ' . $hh] ?? 0) >= $cap) continue; $L[] = $hh;
    }
    if ($L) $out[] = ['data' => $ds, 'dow' => DOW[(int)$d->format('w')], 'dia' => $d->format('d'), 'mes' => $d->format('m'), 'horas' => $L];
  }
  return $out;
}
function base(): string { return 'https://' . preg_replace('/[^a-z0-9.:-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'sistema.pscelular.com.br')) . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/'); }
function achaToken(PDO $pdo, string $t): ?array {
  if (!preg_match('/^[a-f0-9]{24}$/', $t)) return null;
  $s = $pdo->prepare("SELECT id, data FROM gf_docs WHERE col = 'agenda' AND deleted = 0 AND data LIKE ?"); $s->execute(['%"tk":"' . $t . '"%']);
  foreach ($s as $r) { $d = json_decode($r['data'], true); if (is_array($d) && ($d['tk'] ?? '') === $t) return [$r['id'], $d]; }
  return null;
}
function fdata(string $d, string $h): string { $t = strtotime($d . ' ' . $h); return DOW[(int)date('w', $t)] . ', ' . date('d/m', $t) . ' às ' . $h; }

/* ---------- página do cliente (ver / cancelar) ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' || isset($_POST['t'])) {
  header('Content-Type: text/html; charset=utf-8');
  $t = (string)($_POST['t'] ?? $_GET['t'] ?? ''); $a = achaToken($pdo, $t); $msg = '';
  if ($a && isset($_POST['cancelar']) && ($a[1]['st'] ?? '') !== 'cancelado') {
    $a[1]['st'] = 'cancelado'; $a[1]['canceladoEm'] = gmdate('Y-m-d\TH:i:s\Z'); $a[1]['canceladoPor'] = 'cliente (link)'; salvar($pdo, 'agenda', $a[0], $a[1]);
    salvar($pdo, 'notif', 'n' . time() . bin2hex(random_bytes(3)), ['tipo' => 'agenda', 'titulo' => 'Agendamento cancelado pelo cliente: ' . ($a[1]['nome'] ?? '') . ' — ' . fdata($a[1]['data'], $a[1]['hora']), 'em' => gmdate('Y-m-d\TH:i:s\Z'), 'lido' => false]);
    $msg = 'Agendamento cancelado. Se quiser, marque outro horário no site.';
  }
  $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Seu agendamento · PS Celular</title><style>body{margin:0;font:16px/1.5 system-ui,sans-serif;color:#1d1d1f;background:#f5f5f7}main{max-width:480px;margin:6vh auto;padding:24px;background:#fff;border-radius:20px}h1{font-size:24px;margin:0 0 12px}.r{display:flex;justify-content:space-between;gap:10px;border-bottom:1px solid #eee;padding:8px 0}.r span{color:#666}button,a.b{display:block;width:100%;text-align:center;min-height:50px;border-radius:12px;font:inherit;font-weight:700;margin-top:14px;text-decoration:none;line-height:50px}button{border:1.5px solid #c62828;background:#fff;color:#c62828}a.b{background:#E3001B;color:#fff}.m{background:#e8f7ee;color:#1a7f3c;padding:10px 12px;border-radius:10px}</style></head><body><main>';
  if (!$a) { echo '<h1>Agendamento não encontrado</h1><p>O link pode estar incompleto. Fale com a loja pelo WhatsApp (17) 3353-0880.</p>'; }
  else { $d = $a[1]; $canc = ($d['st'] ?? '') === 'cancelado';
    echo '<h1>' . ($canc ? 'Agendamento cancelado' : 'Seu agendamento') . '</h1>' . ($msg ? '<p class="m">' . $h($msg) . '</p>' : '')
      . '<div class="r"><span>Quando</span><b>' . $h(fdata($d['data'], $d['hora'])) . '</b></div><div class="r"><span>Nome</span><b>' . $h($d['nome'] ?? '') . '</b></div><div class="r"><span>Aparelho</span><b>' . $h($d['aparelho'] ?? '') . '</b></div><div class="r"><span>Problema</span><b>' . $h($d['problema'] ?? '') . '</b></div><div class="r"><span>Endereço</span><b>Rua José Bonifácio, 469</b></div>';
    if (!$canc && strtotime($d['data'] . ' ' . $d['hora']) > time()) echo '<form method="post" onsubmit="return confirm(\'Cancelar este agendamento?\')"><input type="hidden" name="t" value="' . $h($t) . '"><button name="cancelar" value="1">Cancelar agendamento</button></form>';
    echo '<a class="b" href="https://pscelular.com.br/#agendar">Marcar outro horário</a>'; }
  echo '</main></body></html>'; exit;
}

/* ---------- API JSON para o site ---------- */
header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') jfalha(405, 'Use POST.');
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 4000), true); if (!is_array($in)) jfalha(400, 'Dados inválidos.');
$acao = (string)($in['acao'] ?? 'horarios');
if ($acao === 'horarios') { echo json_encode(['ok' => true, 'dias' => horarios($pdo)], JSON_UNESCAPED_UNICODE); exit; }
if ($acao !== 'agendar') jfalha(400, 'Ação inválida.');

$ip = substr(preg_replace('/[^0-9a-f:.]/i', '', (string)($_SERVER['REMOTE_ADDR'] ?? '')), 0, 45); $rk = 'ag_rl_' . substr(sha1($ip), 0, 20);
$rl = json_decode(kv($pdo, $rk), true); if (!is_array($rl) || ($rl['d'] ?? '') !== date('Y-m-d')) $rl = ['d' => date('Y-m-d'), 'n' => 0];
$tk0 = (string)($in['totem'] ?? ''); $doTotem = $tk0 !== '' && preg_match('/^[A-Za-z0-9]{16,64}$/', $tk0) && ($tkOk = kv($pdo, 'totem_key')) !== '' && hash_equals($tkOk, $tk0);
if (!$doTotem && $rl['n'] >= 4) jfalha(429, 'Muitos agendamentos hoje deste aparelho. Fale com a loja pelo WhatsApp (17) 3353-0880.');
$cl = fn($v, $n) => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string)$v))), 0, $n);
$nome = $cl($in['nome'] ?? '', 60); $tel = preg_replace('/\D/', '', (string)($in['tel'] ?? '')); $ap = $cl($in['aparelho'] ?? '', 60); $pb = $cl($in['problema'] ?? '', 40); $obs = $cl($in['obs'] ?? '', 300);
$data = (string)($in['data'] ?? ''); $hora = (string)($in['hora'] ?? '');
if (mb_strlen($nome) < 2) jfalha(400, 'Digite o seu nome.');
if (strlen($tel) === 13 && substr($tel, 0, 2) === '55') $tel = substr($tel, 2);
if (strlen($tel) < 10 || strlen($tel) > 11) jfalha(400, 'Digite o WhatsApp com DDD.');
if ($pb === '') jfalha(400, 'Escolha o problema do aparelho.');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) || !preg_match('/^\d{2}:\d{2}$/', $hora)) jfalha(400, 'Escolha o dia e o horário.');
$l = $pdo->query("SELECT GET_LOCK('gf_agenda', 5) AS l")->fetch(); if (!$l || (int)$l['l'] !== 1) jfalha(503, 'Tente de novo em instantes.');
try {
  $livre = false; foreach (horarios($pdo) as $d) if ($d['data'] === $data && in_array($hora, $d['horas'], true)) $livre = true;
  if (!$livre) jfalha(409, 'Esse horário acabou de ser ocupado. Escolha outro, por favor.');
  $s = $pdo->prepare("SELECT data FROM gf_docs WHERE col = 'agenda' AND deleted = 0 AND data LIKE ?"); $s->execute(['%"tel":"' . $tel . '"%']);
  foreach ($s as $r) { $d = json_decode($r['data'], true); if (is_array($d) && ($d['data'] ?? '') === $data && ($d['st'] ?? '') !== 'cancelado') jfalha(409, 'Você já tem um horário nesse dia (' . ($d['hora'] ?? '') . '). Para mudar, use o link da confirmação.'); }
  $id = 'ag' . bin2hex(random_bytes(8)); $tk = bin2hex(random_bytes(12)); $agora = gmdate('Y-m-d\TH:i:s\Z');
  salvar($pdo, 'agenda', $id, ['data' => $data, 'hora' => $hora, 'nome' => $nome, 'tel' => $tel, 'aparelho' => $ap, 'problema' => $pb, 'obs' => $obs, 'st' => 'novo', 'origem' => $doTotem ? 'totem' : 'site', 'criadoEm' => $agora, 'tk' => $tk]);
  salvar($pdo, 'notif', 'n' . time() . bin2hex(random_bytes(3)), ['tipo' => 'agenda', 'titulo' => '📅 Novo agendamento: ' . $nome . ' — ' . fdata($data, $hora), 'txt' => trim($ap . ' · ' . $pb, ' ·'), 'em' => $agora, 'lido' => false]);
  $rl['n']++; kvPut($pdo, $rk, json_encode($rl));
} finally { $pdo->query("SELECT RELEASE_LOCK('gf_agenda')"); }
echo json_encode(['ok' => true, 'quando' => fdata($data, $hora), 'link' => base() . '/agenda.php?t=' . $tk], JSON_UNESCAPED_UNICODE);
