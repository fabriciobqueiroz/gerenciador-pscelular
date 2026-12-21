<?php
/* GF-ACOMP — Página pública de acompanhamento da O.S. (link exclusivo enviado ao cliente). Não precisa editar. */
declare(strict_types=1);
require __DIR__ . '/config.php';
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; script-src 'self' 'unsafe-inline'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

function falha(int $code, string $msg): void {
  http_response_code($code);
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['erro' => $msg], JSON_UNESCAPED_UNICODE); exit; }
  header('Content-Type: text/html; charset=utf-8');
  echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A//www.w3.org/2000/svg%22%20viewBox%3D%220%200%2064%2064%22%3E%3Cdefs%3E%3CclipPath%20id%3D%22c%22%3E%3Ccircle%20cx%3D%2232%22%20cy%3D%2232%22%20r%3D%2231%22/%3E%3C/clipPath%3E%3C/defs%3E%3Ccircle%20cx%3D%2232%22%20cy%3D%2232%22%20r%3D%2231%22%20fill%3D%22%23d61820%22/%3E%3Cg%20clip-path%3D%22url%28%23c%29%22%20fill%3D%22%23fff%22%3E%3Crect%20x%3D%2223.7%22%20y%3D%220%22%20width%3D%2216.6%22%20height%3D%2264%22/%3E%3Crect%20x%3D%220%22%20y%3D%2223.7%22%20width%3D%2264%22%20height%3D%2216.6%22/%3E%3C/g%3E%3C/svg%3E"><title>Acompanhamento</title></head><body style="font-family:system-ui,Arial;padding:40px 20px;text-align:center;color:#334"><h2>' . htmlspecialchars($msg) . '</h2><p>Em caso de dúvida, fale com a loja.</p></body></html>';
  exit;
}

$t = (string)($_GET['t'] ?? '');
if (!preg_match('/^[A-Za-z0-9]{20,64}$/', $t)) falha(404, 'Link de acompanhamento inválido.');

try {
  $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (Throwable $e) { falha(503, 'Sistema indisponível no momento. Tente de novo em alguns minutos.'); }

function acharOS(PDO $pdo, string $t, bool $lock = false): ?array {
  $s = $pdo->prepare("SELECT id, data FROM gf_docs WHERE col = 'os' AND deleted = 0 AND data LIKE ? LIMIT 5" . ($lock ? ' FOR UPDATE' : ''));
  $s->execute(['%' . $t . '%']);
  foreach ($s as $r) { $d = json_decode($r['data'], true); if (is_array($d) && ($d['trk'] ?? '') === $t) { $d['id'] = $r['id']; return $d; } }
  return null;
}
function doc(PDO $pdo, string $col, string $id): array {
  $s = $pdo->prepare('SELECT data FROM gf_docs WHERE col = ? AND id = ? AND deleted = 0'); $s->execute([$col, $id]);
  $r = $s->fetch(); $d = $r ? json_decode($r['data'], true) : null; return is_array($d) ? $d : [];
}
function n($v): float { if (is_numeric($v)) return (float)$v; $v = str_replace(['R$', ' ', '.'], '', (string)$v); $v = str_replace(',', '.', $v); return is_numeric($v) ? (float)$v : 0.0; }
function totalOS(array $o): float { $s = 0.0; foreach (($o['linhas'] ?? []) as $l) $s += n($l['qtd'] ?? 0) * n($l['preco'] ?? 0); return max(0.0, $s - n($o['desconto'] ?? 0)); }
function pagoOS(array $o): float {
  if (is_array($o['parcelas'] ?? null)) { $s = 0.0; foreach ($o['parcelas'] as $p) if (!empty($p['pago'])) $s += n($p['valor'] ?? 0); return $s; }
  return !empty($o['pago']) ? totalOS($o) : 0.0;
}
const PODE_DECIDIR = ['Orçamento', 'Aguardando Cliente', 'Laudo Técnico'];

/* ---------- decisão do cliente (aprovar / não aprovar) ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
  header('Content-Type: application/json; charset=utf-8');
  $in = json_decode((string)file_get_contents('php://input', false, null, 0, 400000), true);
  if (!is_array($in)) falha(400, 'Dados inválidos.');
  $dec = (string)($in['decisao'] ?? '');
  if (!in_array($dec, ['aprovar', 'recusar'], true)) falha(400, 'Escolha aprovar ou não aprovar.');
  $nome = trim(mb_substr(preg_replace('/\s+/u', ' ', (string)($in['nome'] ?? '')), 0, 80));
  $obs = trim(mb_substr((string)($in['obs'] ?? ''), 0, 500));
  $ass = (string)($in['ass'] ?? '');
  if (mb_strlen($nome) < 3) falha(400, 'Digite seu nome completo.');
  if ($dec === 'aprovar') {
    if (!preg_match('#^data:image/png;base64,[A-Za-z0-9+/=]+$#', $ass) || strlen($ass) > 120000 || strlen($ass) < 400) falha(400, 'Faça sua assinatura no quadro para aprovar.');
  } else { $ass = ''; }
  try {
    $pdo->beginTransaction();
    $o = acharOS($pdo, $t, true);
    if (!$o) { $pdo->rollBack(); falha(404, 'O.S. não encontrada.'); }
    if (!in_array($o['status'] ?? '', PODE_DECIDIR, true)) { $pdo->rollBack(); falha(409, 'Este orçamento não está mais aguardando aprovação. Atualize a página.'); }
    $agora = gmdate('Y-m-d\TH:i:s.000\Z');
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $ant = (string)($o['status'] ?? '');
    $novo = $dec === 'aprovar' ? 'Aprovado' : 'Não Aprovado';
    $tot = totalOS($o);
    $o['status'] = $novo;
    $o['aprovCli'] = ['decisao' => $dec, 'em' => $agora, 'nome' => $nome, 'obs' => $obs, 'ass' => $ass, 'ip' => $ip, 'valor' => $tot];
    $h = is_array($o['historico'] ?? null) ? $o['historico'] : [];
    $h[] = ['em' => $agora, 'por' => 'cliente', 'txt' => ($dec === 'aprovar' ? 'Cliente APROVOU o orçamento' : 'Cliente NÃO aprovou o orçamento') . ' pelo link de acompanhamento (' . $nome . ')' . ($obs !== '' ? ' · Obs.: ' . $obs : '')];
    $h[] = ['em' => $agora, 'por' => 'cliente', 'txt' => 'Status: ' . $ant . ' → ' . $novo];
    $o['historico'] = $h;
    $id = $o['id']; unset($o['id']);
    $json = json_encode($o, JSON_UNESCAPED_UNICODE);
    if ($json === false || strlen($json) > 262144) { $pdo->rollBack(); falha(400, 'Não foi possível salvar. Fale com a loja.'); }
    $pdo->exec('INSERT INTO gf_rev () VALUES ()'); $rev = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE gf_docs SET data = ?, rev = ? WHERE col = 'os' AND id = ?")->execute([$json, $rev, $id]);
    $num = (string)($o['num'] ?? '');
    $notif = ['tipo' => $dec === 'aprovar' ? 'aprovado' : 'recusado', 'osId' => $id, 'num' => $num,
      'titulo' => 'OS #' . $num . ' — Cliente ' . ($dec === 'aprovar' ? 'APROVOU' : 'NÃO APROVOU') . ' o orçamento',
      'txt' => 'Via link de acompanhamento' . ($obs !== '' ? '. Observação do cliente: "' . $obs . '"' : '.'),
      'em' => $agora, 'lido' => false];
    $pdo->exec('INSERT INTO gf_rev () VALUES ()'); $rev2 = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO gf_docs (col, id, data, rev, deleted) VALUES ('notif', ?, ?, ?, 0)")->execute(['n' . time() . bin2hex(random_bytes(3)), json_encode($notif, JSON_UNESCAPED_UNICODE), $rev2]);
    $pdo->commit();
  } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); falha(500, 'Não foi possível salvar agora. Tente de novo.'); }
  echo json_encode(['ok' => true, 'status' => $novo], JSON_UNESCAPED_UNICODE); exit;
}

/* ---------- página ---------- */
$o = acharOS($pdo, $t);
if (!$o) falha(404, 'Link de acompanhamento não encontrado ou expirado.');
$e = doc($pdo, 'config', 'empresa');
$c = !empty($o['clienteId']) ? doc($pdo, 'clientes', (string)$o['clienteId']) : [];
header('Content-Type: text/html; charset=utf-8');

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function m(float $v): string { return 'R$ ' . number_format($v, 2, ',', '.'); }
function dt($iso, bool $hora = true): string {
  if (!$iso) return '';
  try { $d = new DateTime((string)$iso); $d->setTimezone(new DateTimeZone('America/Sao_Paulo')); return $d->format($hora && strlen((string)$iso) > 10 ? 'd/m/Y \à\s H:i' : 'd/m/Y'); } catch (Throwable $x) { return h($iso); }
}
$st = (string)($o['status'] ?? 'Aberto');
$ETAPA = ['Aberto' => 0, 'Orçamento' => 1, 'Aguardando Cliente' => 1, 'Laudo Técnico' => 1, 'Não Aprovado' => 1,
  'Aprovado' => 2, 'Em Andamento' => 2, 'Aguardando Peças' => 2, 'Retorno' => 2,
  'Aguardando Pagamento' => 3, 'Pronto' => 3, 'Aguardando Retirada' => 3, 'Sem Resultado' => 3,
  'Reparado Entregue' => 4, 'Entregue sem Reparo' => 4, 'Finalizado' => 4, 'Arquivo Morto' => 4, 'Cancelado' => -1];
$MSG = [
  'Aberto' => ['Equipamento recebido', 'Recebemos o seu aparelho. Em breve faremos a avaliação.'],
  'Orçamento' => ['Aguardando sua aprovação', 'O orçamento está pronto e aguarda a sua aprovação.'],
  'Aguardando Cliente' => ['Aguardando você', 'Precisamos de um retorno seu para continuar.'],
  'Laudo Técnico' => ['Laudo técnico pronto', 'O laudo técnico do seu aparelho está pronto.'],
  'Aprovado' => ['Aprovado pelo cliente', 'Orçamento aprovado. O reparo vai começar.'],
  'Não Aprovado' => ['Orçamento não aprovado', 'O orçamento não foi aprovado. Combine com a loja a retirada do aparelho.'],
  'Em Andamento' => ['Em reparo', 'Seu aparelho está em reparo na bancada.'],
  'Aguardando Peças' => ['Aguardando peças', 'Estamos aguardando a chegada da peça para continuar o reparo.'],
  'Retorno' => ['Retorno em análise', 'Seu aparelho voltou e está sendo analisado.'],
  'Aguardando Pagamento' => ['Pronto', 'Seu aparelho está pronto. Falta apenas o pagamento para a retirada.'],
  'Pronto' => ['Pronto', 'Seu aparelho está pronto: o serviço foi finalizado e ele já pode ser retirado na loja.'],
  'Aguardando Retirada' => ['Pronto', 'Seu aparelho está pronto: o serviço foi finalizado e ele já pode ser retirado na loja.'],
  'Sem Resultado' => ['Sem resultado', 'Não foi possível realizar o reparo. O aparelho pode ser retirado na loja.'],
  'Reparado Entregue' => ['Entregue', 'Aparelho reparado e entregue.'],
  'Entregue sem Reparo' => ['Entregue sem reparo', 'Aparelho entregue sem reparo.'],
  'Finalizado' => ['Finalizado', 'Ordem de serviço finalizada.'],
  'Arquivo Morto' => ['Finalizado', 'Ordem de serviço finalizada.'],
  'Cancelado' => ['Cancelada', 'Esta ordem de serviço foi cancelada.'],
];
$etapa = $ETAPA[$st] ?? 0;
[$titulo, $sub] = $MSG[$st] ?? [$st, ''];
if ($st === 'Reparado Entregue' && !empty($o['garantiaAte'])) $sub .= ' Garantia até ' . dt($o['garantiaAte'], false) . '.';
$fant = trim((string)($e['fantasia'] ?? '')) ?: 'PS Celular';
$equip = trim(implode(' ', array_filter([(string)($o['marca'] ?? ''), (string)($o['modelo'] ?? '')])));
$imei = (string)($o['imei'] ?? '');
$imeiM = $imei !== '' ? str_repeat('•', 6) . mb_substr($imei, -4) : '';
$tot = totalOS($o); $pago = pagoOS($o); $aberto = max(0.0, $tot - $pago);
$linhas = is_array($o['linhas'] ?? null) ? $o['linhas'] : [];
$pode = in_array($st, PODE_DECIDIR, true) && $tot > 0;
$ap = is_array($o['aprovCli'] ?? null) ? $o['aprovCli'] : null;

/* linha do tempo: só mudanças de status e decisões do cliente */
$tl = [];
foreach (($o['historico'] ?? []) as $hh) {
  $tx = (string)($hh['txt'] ?? ''); $em = $hh['em'] ?? '';
  if (preg_match('/^O\.S\. criada como (.+)$/u', $tx)) $tl[] = ['Equipamento recebido', 'O.S. aberta com entrada de: ' . ($equip ?: 'aparelho') . '.', $em, 'in'];
  elseif (preg_match('/^Status: .+ → (.+)$/u', $tx, $mm)) { $s2 = trim($mm[1]); if (isset($MSG[$s2])) $tl[] = [$MSG[$s2][0], $MSG[$s2][1], $em, 'st']; }
  elseif (preg_match('/^Cliente (APROVOU|NÃO aprovou) o orçamento/u', $tx, $mm)) $tl[] = [$mm[1] === 'APROVOU' ? 'Você aprovou o orçamento' : 'Você não aprovou o orçamento', (preg_match('/ · Obs\.: (.+)$/us', $tx, $mo) ? 'Observação: ' . $mo[1] : ''), $em, 'cli'];
  elseif (preg_match('/^O\.S\. encerrada como (.+?)( ·|$)/u', $tx, $mm)) $tl[] = ['Encerrada: ' . $mm[1], '', $em, 'st'];
}
if (!$tl) $tl[] = ['Equipamento recebido', 'O.S. aberta com entrada de: ' . ($equip ?: 'aparelho') . '.', $o['abertura'] ?? '', 'in'];
$tl = array_reverse($tl);
$tel = preg_replace('/\D/', '', (string)($e['telefone'] ?? ''));
$waNum = $tel ? (strlen($tel) <= 11 ? '55' . $tel : $tel) : '';
$prev = (string)($o['previsao'] ?? '');
$dias = '';
if ($prev && $etapa >= 0 && $etapa < 3) { try { $dd = (new DateTime('today', new DateTimeZone('America/Sao_Paulo')))->diff(new DateTime(substr($prev, 0, 10), new DateTimeZone('America/Sao_Paulo'))); $dias = $dd->invert ? '' : ($dd->days === 0 ? '(hoje)' : '(em ' . $dd->days . ' dia' . ($dd->days > 1 ? 's' : '') . ')'); } catch (Throwable $x) {} }
$ICON = ['in' => '📥', 'st' => '•', 'cli' => '✍️'];
?><!DOCTYPE html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title>O.S. <?= h($o['num'] ?? '') ?> · <?= h($fant) ?></title>
<meta name="theme-color" content="#14243d">
<style>
*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;background:#f2f4f8;color:#1c2433;-webkit-text-size-adjust:100%}
.hd{background:#14243d;color:#fff;padding:22px 18px 70px}.hd .in{max-width:640px;margin:0 auto;display:flex;gap:14px;align-items:center}
.hd img{height:46px;background:#fff;border-radius:10px;padding:5px 9px;flex:none}.hd b{font-size:18px;display:block}.hd span{opacity:.8;font-size:14px}
main{max-width:640px;margin:-52px auto 0;padding:0 14px 40px}
.card{background:#fff;border-radius:18px;box-shadow:0 2px 10px rgba(20,36,61,.07);margin-bottom:14px;overflow:hidden}
.pd{padding:20px}.lbl{font-size:12px;letter-spacing:.12em;color:#7a869a;font-weight:700;text-transform:uppercase}
h1{margin:6px 0 4px;font-size:28px;color:#d01f26;line-height:1.15}.sub{color:#4b5568;margin:0 0 14px;font-size:16px}
.chip{display:inline-flex;gap:8px;align-items:center;border:1px solid #e1e5ec;border-radius:12px;padding:8px 14px;font-weight:600;color:#2c3a52;font-size:15px}
.steps{display:grid;grid-template-columns:repeat(5,1fr);gap:6px;margin:18px 0 6px}.steps div{height:6px;border-radius:4px;background:#e5e8ee}.steps .ok{background:#d01f26}.steps .cur{background:linear-gradient(90deg,#d01f26 35%,#f1a5a8 35%)}
.sl{display:grid;grid-template-columns:repeat(5,1fr);gap:6px;text-align:center;font-size:12.5px;color:#9aa4b5}.sl .on{color:#d01f26;font-weight:700}.sl .dn{color:#2c3a52}
.info{border-top:1px dashed #d9dee6;margin-top:16px;padding-top:12px;font-size:15px;color:#4b5568}.info div{margin:6px 0}.info b{color:#1c2433}
h3{margin:0;font-size:17px}.hrow{display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid #eef0f4}.hrow small{color:#7a869a}
.tl{padding:6px 20px 14px}.ti{display:flex;gap:14px;padding:12px 0;position:relative}.ti .dot{width:34px;height:34px;border-radius:50%;background:#fbe9ea;display:flex;align-items:center;justify-content:center;flex:none;font-size:15px;color:#d01f26}
.ti:first-child .dot{background:#d01f26;color:#fff}.ti b{display:block}.ti p{margin:3px 0;color:#4b5568;font-size:14.5px}.ti time{font-size:12.5px;color:#8a95a8}
.box{background:#f6f7fa;border:1px solid #e6e9ef;border-radius:12px;padding:12px 14px;margin:12px 20px}.box .lbl{font-size:11.5px}.box p{margin:6px 0 0;font-size:15px}
table{width:100%;border-collapse:collapse;font-size:15px}th{font-size:11.5px;letter-spacing:.1em;color:#7a869a;text-align:left;padding:10px 20px;background:#f6f7fa}th.n,td.n{text-align:right}td{padding:12px 20px;border-top:1px solid #eef0f4;vertical-align:top}td small{display:block;color:#8a95a8;font-size:12.5px}
.tot td{background:#f9fafc}.tot.big td{font-size:20px;font-weight:800}
.kv{padding:4px 20px 10px}.kv div{display:flex;justify-content:space-between;gap:12px;padding:10px 0;border-bottom:1px solid #eef0f4;font-size:15px}.kv div:last-child{border:0}.kv span{color:#7a869a}.kv b{text-align:right;font-weight:600}
.dec{padding:18px 20px}.dec label{display:block;font-size:14px;color:#4b5568;margin:10px 0 4px;font-weight:600}
.dec input,.dec textarea{width:100%;font:inherit;font-size:16px;padding:11px 12px;border:1px solid #cfd5df;border-radius:10px;background:#fff}.dec textarea{min-height:70px}
canvas{width:100%;height:150px;border:1.5px dashed #9aa4b5;border-radius:12px;background:#fff;touch-action:none;display:block}
.btns{display:flex;gap:10px;margin-top:14px;flex-wrap:wrap}.btns button{flex:1;min-height:52px;border-radius:12px;font-size:16px;font-weight:700;border:0;cursor:pointer}
.ok{background:#1aa34a;color:#fff}.no{background:#fff;color:#c0262c;border:1.5px solid #e6b3b5 !important}.lnk{background:none;border:0;color:#5b6b85;text-decoration:underline;font-size:13.5px;cursor:pointer;padding:6px 0}
.msg{padding:12px 14px;border-radius:10px;margin-top:12px;font-size:15px;display:none}.msg.err{display:block;background:#fdecec;color:#a51d23}
.done{display:flex;gap:14px;align-items:flex-start;padding:18px 20px}.done .ic{width:52px;height:52px;border-radius:14px;background:#e3f6ea;display:flex;align-items:center;justify-content:center;font-size:26px;flex:none}.done.r .ic{background:#fdecec}
.ass{margin:0 20px 16px;padding:10px;border:1px solid #eef0f4;border-radius:12px;text-align:center}.ass img{max-width:100%;height:80px}
.wa{display:flex;align-items:center;gap:14px;background:#25d366;color:#fff;text-decoration:none;border-radius:14px;padding:16px 18px;margin:16px 20px}.wa b{display:block;font-size:17px}.wa span{font-size:14px;opacity:.95}
.ct{padding:0 20px 16px;font-size:15px;color:#3b4659}.ct div{padding:7px 0}

.gal{display:grid;grid-template-columns:repeat(auto-fill,minmax(90px,1fr));gap:8px;margin-top:10px}.gal img{width:100%;aspect-ratio:1;object-fit:cover;border-radius:10px;border:1px solid #e1e5ec;display:block}
footer{text-align:center;color:#8a95a8;font-size:13px;margin-top:18px}
</style></head><body>
<div class="hd"><div class="in"><img src="data:image/png;base64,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" alt="<?= h($fant) ?>"><div><b><?= h($fant) ?></b><span>Acompanhamento da ordem de serviço</span></div></div></div>
<main>
<section class="card"><div class="pd">
  <div class="lbl">Ordem de serviço #<?= h($o['num'] ?? '') ?></div>
  <h1><?= h($titulo) ?></h1><p class="sub"><?= h($sub) ?></p>
  <?php if ($equip): ?><span class="chip">📱 <?= h(mb_strtoupper($equip)) ?></span><?php endif; ?>
  <?php if ($etapa >= 0): ?>
  <div class="steps"><?php for ($i = 0; $i < 5; $i++) echo '<div class="' . ($i < $etapa ? 'ok' : ($i === $etapa ? ($etapa === 4 ? 'ok' : 'cur') : '')) . '"></div>'; ?></div>
  <div class="sl"><?php foreach (['Recebido', 'Orçamento', 'Reparo', 'Pronto', 'Entregue'] as $i => $nm) echo '<div class="' . ($i === $etapa ? 'on' : ($i < $etapa ? 'dn' : '')) . '">' . ($i < $etapa ? '✓ ' : '') . $nm . '</div>'; ?></div>
  <?php endif; ?>
  <div class="info">
    <?php if (!empty($o['abertura'])): ?><div>📅 Entrada <b><?= h(dt($o['abertura'])) ?></b></div><?php endif; ?>
    <?php if ($prev && $etapa < 3): ?><div>⏱ Previsão <b><?= h(dt($prev, false)) ?><?= preg_match('/^\d\d:\d\d$/', (string)($o['previsaoHora'] ?? '')) ? ' às ' . h($o['previsaoHora']) : '' ?></b> <?= h($dias) ?></div><?php endif; ?>
    <?php if (!empty($o['garantiaAte'])): ?><div>🛡 Garantia até <b><?= h(dt($o['garantiaAte'], false)) ?></b></div><?php endif; ?>
  </div>
</div></section>

<?php if ($pode): ?>
<section class="card" id="decisao">
  <div class="hrow"><h3>Aprovar o orçamento</h3><small><?= h(m($tot)) ?></small></div>
  <div class="dec">
    <p style="margin:0 0 6px;color:#4b5568">Confira o orçamento abaixo. Para aprovar, escreva seu nome e assine no quadro.</p>
    <label for="nome">Seu nome completo</label><input id="nome" autocomplete="name" value="<?= h($c['nome'] ?? '') ?>">
    <label for="obs">Observação (opcional)</label><textarea id="obs" maxlength="500" placeholder="Ex.: pode também fazer a limpeza"></textarea>
    <label>Assinatura</label><canvas id="cv"></canvas><button type="button" class="lnk" id="limpa">Limpar assinatura</button>
    <div class="btns"><button type="button" class="ok" id="bOk">✓ Aprovar orçamento</button><button type="button" class="no" id="bNo">Não aprovar</button></div>
    <div class="msg" id="msg"></div>
  </div>
</section>
<?php elseif ($ap): ?>
<section class="card"><div class="done<?= $ap['decisao'] === 'aprovar' ? '' : ' r' ?>"><div class="ic"><?= $ap['decisao'] === 'aprovar' ? '✅' : '✖️' ?></div><div><h3><?= $ap['decisao'] === 'aprovar' ? 'Orçamento aprovado por você' : 'Orçamento não aprovado' ?></h3><p style="margin:6px 0 0;color:#4b5568">Em <?= h(dt($ap['em'])) ?> por <?= h($ap['nome']) ?>. Nossa equipe já foi avisada.</p></div></div>
<?php if (!empty($ap['ass'])): ?><div class="ass"><img src="<?= h($ap['ass']) ?>" alt="Assinatura"><div style="font-size:12.5px;color:#8a95a8">Assinado em <?= h(dt($ap['em'])) ?></div></div><?php endif; ?></section>
<?php endif; ?>

<section class="card"><div class="hrow"><h3>Linha do tempo</h3><small><?= count($tl) ?> atualizaç<?= count($tl) > 1 ? 'ões' : 'ão' ?></small></div><div class="tl">
<?php foreach ($tl as $x): ?><div class="ti"><div class="dot"><?= $ICON[$x[3]] ?></div><div><b><?= h($x[0]) ?></b><?php if ($x[1] !== ''): ?><p><?= h($x[1]) ?></p><?php endif; ?><time><?= h(dt($x[2])) ?></time></div></div><?php endforeach; ?>
</div></section>

<?php if (!empty($o['defeito']) || !empty($o['laudo'])): ?>
<section class="card"><div class="hrow"><h3>Diagnóstico</h3></div>
<?php if (!empty($o['defeito'])): ?><div class="box"><div class="lbl">⚠️ Defeito relatado</div><p><?= nl2br(h($o['defeito'])) ?></p></div><?php endif; ?>
<?php if (!empty($o['laudo'])): ?><div class="box"><div class="lbl">📄 Laudo técnico</div><p><?= nl2br(h($o['laudo'])) ?></p></div><?php endif; ?>
<div style="height:8px"></div></section>
<?php endif; ?>

<?php
$FT = ['entrada' => ['Entrada do aparelho', 'detEntrada'], 'reparo' => ['Diagnóstico e reparo', 'detReparo'], 'saida' => ['Saída do aparelho', 'detSaida']];
$fotos = [];
foreach ((is_array($o['fotos'] ?? null) ? $o['fotos'] : []) as $fx) {
  $u = (string)($fx['url'] ?? ''); $et = (string)($fx['etapa'] ?? '');
  if (($fx['pub'] ?? true) === false || !isset($FT[$et]) || !preg_match('#^fotos/[a-f0-9]{16,64}\.(jpg|png|webp)$#', $u)) continue;
  $fotos[$et][] = $u;
}
$temReg = false; foreach ($FT as $k => $v) if (!empty($fotos[$k]) || trim((string)($o[$v[1]] ?? '')) !== '') $temReg = true;
if ($temReg): ?>
<section class="card"><div class="hrow"><h3>Registro do aparelho</h3><small>fotos</small></div>
<?php foreach ($FT as $k => $v): $txt = trim((string)($o[$v[1]] ?? '')); if (empty($fotos[$k]) && $txt === '') continue; ?>
<div class="box"><div class="lbl">📷 <?= h($v[0]) ?></div><?php if ($txt !== ''): ?><p><?= nl2br(h($txt)) ?></p><?php endif; ?>
<?php if (!empty($fotos[$k])): ?><div class="gal"><?php foreach ($fotos[$k] as $u): ?><a href="<?= h($u) ?>" target="_blank" rel="noopener"><img src="<?= h($u) ?>" alt="Foto" loading="lazy"></a><?php endforeach; ?></div><?php endif; ?></div>
<?php endforeach; ?><div style="height:8px"></div></section>
<?php endif; ?>

<?php if ($linhas): ?>
<section class="card"><div class="hrow"><h3>Orçamento</h3><small><?= count($linhas) ?> ite<?= count($linhas) > 1 ? 'ns' : 'm' ?></small></div>
<table><thead><tr><th>Item</th><th class="n">Qtd.</th><th class="n">Subtotal</th></tr></thead><tbody>
<?php foreach ($linhas as $l): ?><tr><td><small><?= ($l['tipo'] ?? '') === 'servico' ? 'Serviço' : 'Peça / produto' ?></small><?= h($l['desc'] ?? '') ?></td><td class="n"><?= h(rtrim(rtrim(number_format(n($l['qtd'] ?? 1), 2, ',', ''), '0'), ',')) ?></td><td class="n"><?= h(m(n($l['qtd'] ?? 0) * n($l['preco'] ?? 0))) ?></td></tr><?php endforeach; ?>
<?php if (n($o['desconto'] ?? 0) > 0): ?><tr class="tot"><td colspan="2">Desconto</td><td class="n">- <?= h(m(n($o['desconto']))) ?></td></tr><?php endif; ?>
<tr class="tot big"><td colspan="2">Total</td><td class="n"><?= h(m($tot)) ?></td></tr>
</tbody></table>
<?php if ($tot > 0):
  $pdfD = ['emp' => ['nome' => $fant, 'razao' => (string)($e['razao'] ?? ''), 'cnpj' => (string)($e['cnpj'] ?? ''), 'endereco' => (string)($e['endereco'] ?? ''), 'cidade' => (string)($e['cidade'] ?? ''), 'telefone' => (string)($e['telefone'] ?? ''), 'email' => (string)($e['email'] ?? '')],
    'logo' => 'site-logo.webp', 'num' => (string)($o['num'] ?? ''), 'data' => substr((string)($o['orcData'] ?? ($o['abertura'] ?? '')), 0, 10), 'validade' => substr((string)($o['orcValidade'] ?? ''), 0, 10),
    'cliente' => ['nome' => (string)($c['nome'] ?? '')], 'aparelho' => mb_strtoupper($equip), 'imei' => $imeiM, 'defeito' => (string)($o['defeito'] ?? ''), 'laudo' => (string)($o['laudo'] ?? ''),
    'linhas' => array_map(fn($l) => ['desc' => (string)($l['desc'] ?? ''), 'qtd' => n($l['qtd'] ?? 1), 'preco' => n($l['preco'] ?? 0)], $linhas), 'desconto' => n($o['desconto'] ?? 0), 'total' => $tot,
    'garantia' => (int)n($o['garantia'] ?? 0) ?: '', 'prazo' => (substr((string)($o['previsao'] ?? ''), 0, 10) >= date('Y-m-d') ? substr((string)($o['previsao'] ?? ''), 0, 10) : ''), 'obs' => (string)($e['orcObs'] ?? ''), 'link' => 'https://' . preg_replace('/[^a-z0-9.\-:]/i', '', (string)($_SERVER['HTTP_HOST'] ?? '')) . '/acompanhar.php?t=' . rawurlencode((string)($_GET['t'] ?? ''))]; ?>
<div style="padding:0 16px 14px"><button type="button" id="bPdf" style="width:100%;padding:12px;border-radius:12px;border:1.5px solid #d6dbe1;background:#fff;font:inherit;font-weight:700;cursor:pointer">📄 Baixar orçamento em PDF</button></div>
<script>window.GF_ORC=<?= json_encode($pdfD, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="orc-pdf.js?v=1" defer></script>
<script>document.getElementById('bPdf').onclick=function(){var b=this;b.disabled=true;b.textContent='Gerando PDF…';(window.gfOrcPdf?window.gfOrcPdf.baixar(window.GF_ORC):Promise.reject(new Error('x'))).then(function(){b.textContent='📄 Baixar orçamento em PDF';b.disabled=false}).catch(function(){b.textContent='Não foi possível gerar o PDF. Tente de novo.';b.disabled=false})};</script>
<?php endif; ?></section>
<?php endif; ?>

<section class="card"><div class="hrow"><h3>Equipamento</h3></div><div class="kv">
<?php if ($equip): ?><div><span>Modelo</span><b><?= h(mb_strtoupper($equip)) ?></b></div><?php endif; ?>
<?php if (!empty($o['cor'])): ?><div><span>Cor</span><b><?= h(mb_strtoupper((string)$o['cor'])) ?></b></div><?php endif; ?>
<?php if ($imeiM): ?><div><span>IMEI / Série</span><b><?= h($imeiM) ?></b></div><?php endif; ?>
<?php if (!empty($o['acessorios'])): ?><div><span>Acessórios</span><b><?= h($o['acessorios']) ?></b></div><?php endif; ?>
<?php if (!empty($c['nome'])): ?><div><span>Cliente</span><b><?= h(mb_strtoupper((string)$c['nome'])) ?></b></div><?php endif; ?>
</div></section>

<?php if ($tot > 0): ?>
<section class="card"><div class="hrow"><h3>Pagamento</h3></div><div class="pd" style="padding-top:12px">
<div style="color:#7a869a;font-size:15px"><?= $aberto > 0.004 ? 'Valor em aberto' : 'Pago' ?></div><div style="font-size:30px;font-weight:800;margin:4px 0 12px"><?= h(m($aberto > 0.004 ? $aberto : $tot)) ?></div>
<div style="height:8px;background:#e5e8ee;border-radius:5px;overflow:hidden"><div style="height:100%;width:<?= $tot > 0 ? min(100, round($pago / $tot * 100)) : 0 ?>%;background:#1aa34a"></div></div>
<div class="kv" style="padding:8px 0 0"><div><span>Total</span><b><?= h(m($tot)) ?></b></div><div><span>Pago</span><b><?= h(m($pago)) ?></b></div></div>
</div></section>
<?php endif; ?>

<section class="card"><div class="hrow"><h3>Fale com a gente</h3></div>
<?php if ($waNum): ?><a class="wa" href="https://wa.me/<?= h($waNum) ?>?text=<?= rawurlencode('Olá! Tenho uma dúvida sobre a O.S. ' . ($o['num'] ?? '')) ?>" target="_blank" rel="noopener"><span style="font-size:30px">💬</span><div><b>WhatsApp</b><span>Tire dúvidas sobre esta O.S.</span></div></a><?php endif; ?>
<div class="ct"><?php if (!empty($e['telefone'])): ?><div>📞 <?= h($e['telefone']) ?></div><?php endif; ?><?php if (!empty($e['email'])): ?><div>✉️ <?= h($e['email']) ?></div><?php endif; ?><?php if (!empty($e['endereco'])): ?><div>📍 <?= h(trim($e['endereco'] . (!empty($e['cidade']) ? ' · ' . $e['cidade'] : ''))) ?></div><?php endif; ?></div>
</section>
<footer>🔒 Link exclusivo desta O.S. · <?= h($fant) ?></footer>
</main>
<?php if ($pode): ?>
<script>
(function(){var cv=document.getElementById('cv'),cx=cv.getContext('2d'),drew=false,down=false,last=null;
function fit(){var r=cv.getBoundingClientRect(),d=window.devicePixelRatio||1;cv.width=Math.round(r.width*d);cv.height=Math.round(r.height*d);cx.setTransform(d,0,0,d,0,0);cx.lineWidth=2.4;cx.lineCap='round';cx.lineJoin='round';cx.strokeStyle='#111';drew=false}
fit();window.addEventListener('resize',function(){if(!drew)fit()});
function p(e){var r=cv.getBoundingClientRect();return {x:e.clientX-r.left,y:e.clientY-r.top}}
cv.addEventListener('pointerdown',function(e){down=true;last=p(e);cv.setPointerCapture(e.pointerId);e.preventDefault()});
cv.addEventListener('pointermove',function(e){if(!down)return;var q=p(e);cx.beginPath();cx.moveTo(last.x,last.y);cx.lineTo(q.x,q.y);cx.stroke();last=q;drew=true;e.preventDefault()});
['pointerup','pointercancel','pointerleave'].forEach(function(k){cv.addEventListener(k,function(){down=false})});
document.getElementById('limpa').onclick=function(){cx.clearRect(0,0,cv.width,cv.height);drew=false};
var msg=document.getElementById('msg');function err(t){msg.textContent=t;msg.className='msg err'}
function small(){var w=Math.min(600,cv.width),h=Math.round(cv.height*w/cv.width),c=document.createElement('canvas');c.width=w;c.height=h;var g=c.getContext('2d');g.fillStyle='#fff';g.fillRect(0,0,w,h);g.drawImage(cv,0,0,w,h);return c.toDataURL('image/png')}
function enviar(dec){var nome=document.getElementById('nome').value.trim(),obs=document.getElementById('obs').value.trim();
  if(nome.length<3){err('Digite seu nome completo.');return}
  if(dec==='aprovar'&&!drew){err('Faça sua assinatura no quadro para aprovar.');return}
  if(dec==='recusar'&&!confirm('Confirmar que você NÃO aprova o orçamento?'))return;
  var bs=document.querySelectorAll('.btns button');bs.forEach(function(b){b.disabled=true});msg.className='msg';
  fetch(location.href,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({decisao:dec,nome:nome,obs:obs,ass:dec==='aprovar'?small():''})})
  .then(function(r){return r.json().then(function(j){return {ok:r.ok,j:j}})}).then(function(x){if(x.ok&&x.j.ok){location.reload()}else{err(x.j.erro||'Não foi possível enviar. Tente de novo.');bs.forEach(function(b){b.disabled=false})}})
  .catch(function(){err('Sem conexão. Tente de novo.');bs.forEach(function(b){b.disabled=false})})}
document.getElementById('bOk').onclick=function(){enviar('aprovar')};document.getElementById('bNo').onclick=function(){enviar('recusar')};
})();
</script>
<?php endif; ?>
</body></html>
