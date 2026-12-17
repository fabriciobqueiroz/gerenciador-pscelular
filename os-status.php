<?php
/* GF-OSST — consulta pública da situação da O.S. para o site pscelular.com.br (número da O.S. + 4 últimos dígitos do telefone). */
declare(strict_types=1);
require __DIR__ . '/config.php';
$orig = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if (preg_match('#^https://(www\.)?pscelular\.com\.br$#', $orig)) { header('Access-Control-Allow-Origin: ' . $orig); header('Vary: Origin'); header('Access-Control-Allow-Methods: POST, OPTIONS'); header('Access-Control-Allow-Headers: Content-Type'); }
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
header('Content-Type: application/json; charset=utf-8'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: no-store');
const ESTADOS = [
  'Aberto' => [0, 'Equipamento recebido', 'Recebemos o seu aparelho. Em breve faremos a avaliação.'],
  'Orçamento' => [1, 'Aguardando sua aprovação', 'O orçamento está pronto e aguarda a sua aprovação.'],
  'Aguardando Cliente' => [1, 'Aguardando você', 'Precisamos de um retorno seu para continuar. Fale com o atendente.'],
  'Laudo Técnico' => [1, 'Laudo técnico pronto', 'O laudo técnico do seu aparelho está pronto.'],
  'Aprovado' => [2, 'Aprovado', 'Orçamento aprovado. O reparo vai começar.'],
  'Não Aprovado' => [1, 'Orçamento não aprovado', 'Combine com o atendente a retirada do aparelho.'],
  'Em Andamento' => [2, 'Em reparo', 'Seu aparelho está em reparo na bancada.'],
  'Aguardando Peças' => [2, 'Aguardando peças', 'Estamos aguardando a chegada da peça para continuar o reparo.'],
  'Retorno' => [2, 'Retorno em análise', 'Seu aparelho voltou e está sendo analisado.'],
  'Aguardando Pagamento' => [3, 'Pronto', 'Seu aparelho está pronto. Falta apenas o pagamento para a retirada.'],
  'Pronto' => [3, 'Pronto para retirar', 'O serviço foi finalizado e o aparelho já pode ser retirado. Fale com o atendente.'],
  'Aguardando Retirada' => [3, 'Pronto para retirar', 'O serviço foi finalizado e o aparelho já pode ser retirado. Fale com o atendente.'],
  'Sem Resultado' => [3, 'Sem resultado', 'Não foi possível realizar o reparo. O aparelho pode ser retirado.'],
  'Reparado Entregue' => [4, 'Entregue', 'Aparelho reparado e entregue.'],
  'Entregue sem Reparo' => [4, 'Entregue sem reparo', 'Aparelho entregue sem reparo.'],
  'Finalizado' => [4, 'Finalizado', 'Ordem de serviço finalizada.'], 'Arquivo Morto' => [4, 'Finalizado', 'Ordem de serviço finalizada.'],
  'Cancelado' => [4, 'Cancelada', 'Esta ordem de serviço foi cancelada.'],
];
function falha(int $c, string $m): void { http_response_code($c); echo json_encode(['erro' => $m], JSON_UNESCAPED_UNICODE); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') falha(405, 'Use POST.');
try { $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
catch (Throwable $e) { falha(503, 'Consulta indisponível no momento.'); }
function kv(PDO $pdo, string $k): string { try { $s = $pdo->prepare('SELECT v FROM gf_kv WHERE k = ?'); $s->execute([$k]); $r = $s->fetch(); return $r ? (string)$r['v'] : ''; } catch (Throwable $e) { return ''; } }
function kvPut(PDO $pdo, string $k, string $v): void { $pdo->prepare('INSERT INTO gf_kv (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]); }
function n($v): float { if (is_numeric($v)) return (float)$v; $v = str_replace(['R$', ' ', '.'], '', (string)$v); $v = str_replace(',', '.', $v); return is_numeric($v) ? (float)$v : 0.0; }
function docs(PDO $pdo, string $col): iterable { $s = $pdo->prepare('SELECT id, data FROM gf_docs WHERE col = ? AND deleted = 0'); $s->execute([$col]); foreach ($s as $r) { $d = json_decode($r['data'], true); if (is_array($d)) { $d['id'] = $r['id']; yield $d; } } }
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 4000), true); if (!is_array($in)) falha(400, 'Dados inválidos.');
$acao = 'os';
{
    $ip = substr(preg_replace('/[^0-9a-f:.]/i', '', (string)($_SERVER['REMOTE_ADDR'] ?? '')), 0, 45); $rk = 'osst_rl_' . substr(sha1($ip), 0, 20);
    $rl = json_decode(kv($pdo, $rk), true); if (!is_array($rl) || ($rl['t'] ?? 0) < time() - 600) $rl = ['t' => time(), 'n' => 0];
    if ($rl['n'] >= 12) falha(429, 'Muitas tentativas. Aguarde alguns minutos ou fale com o atendente.');
    $num = preg_replace('/\D/', '', (string)($in['num'] ?? '')); $tel = preg_replace('/\D/', '', (string)($in['tel'] ?? ''));
    if ($num === '' || strlen($tel) !== 4) falha(400, 'Digite o número da O.S. e os 4 últimos números do seu telefone.');
    $achou = null;
    foreach (docs($pdo, 'os') as $o) if ((string)($o['num'] ?? '') === $num) { $achou = $o; break; }
    $cli = []; if ($achou && !empty($achou['clienteId'])) { $s = $pdo->prepare("SELECT data FROM gf_docs WHERE col = 'clientes' AND id = ? AND deleted = 0"); $s->execute([$achou['clienteId']]); $r = $s->fetch(); $cli = $r ? (json_decode($r['data'], true) ?: []) : []; }
    $tels = array_filter([preg_replace('/\D/', '', (string)($cli['telefone'] ?? '')), preg_replace('/\D/', '', (string)($cli['telefone2'] ?? ''))]);
    $bate = false; foreach ($tels as $t) if (strlen($t) >= 4 && substr($t, -4) === $tel) $bate = true;
    if (!$achou || !$bate) { $rl['n']++; kvPut($pdo, $rk, json_encode($rl)); falha(404, 'Não encontramos uma O.S. com esse número e telefone. Confira os dados ou fale com o atendente.'); }
    $st = (string)($achou['status'] ?? 'Aberto'); $E = ESTADOS[$st] ?? [2, $st, ''];
    $tot = 0.0; foreach (($achou['linhas'] ?? []) as $l) $tot += n($l['qtd'] ?? 0) * n($l['preco'] ?? 0); $tot = max(0.0, $tot - n($achou['desconto'] ?? 0));
    $pago = 0.0; if (is_array($achou['parcelas'] ?? null)) { foreach ($achou['parcelas'] as $p) if (!empty($p['pago'])) $pago += n($p['valor'] ?? 0); } elseif (!empty($achou['pago'])) $pago = $tot;
    $semCob = $st === 'Entregue sem Reparo' && empty($achou['cobrarSR']);
    $ap = trim(implode(' ', array_filter([($achou['tipoEq'] ?? '') !== 'Celular' ? ($achou['tipoEq'] ?? '') : '', $achou['marca'] ?? '', $achou['modelo'] ?? ($achou['equipamento'] ?? ''), $achou['cor'] ?? ''])));
    $nome = trim((string)($cli['nome'] ?? '')); $pn = $nome !== '' ? mb_convert_case(mb_strtolower(explode(' ', $nome)[0]), MB_CASE_TITLE) : '';
    $mostraValor = $E[0] >= 1 && $tot > 0 && !$semCob;
    $base = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . preg_replace('/[^a-z0-9.:-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    echo json_encode(['ok' => true, 'num' => $num, 'nome' => $pn, 'aparelho' => $ap, 'etapa' => $E[0], 'titulo' => $E[1], 'texto' => $E[2], 'entrada' => substr((string)($achou['abertura'] ?? ''), 0, 10),
      'previsao' => $E[0] < 3 ? substr((string)($achou['previsao'] ?? ''), 0, 10) : '', 'total' => $mostraValor ? round($tot, 2) : null, 'falta' => $mostraValor ? round(max(0, $tot - $pago), 2) : null,
      'link' => !empty($achou['trk']) && preg_match('/^[A-Za-z0-9]{20,64}$/', (string)$achou['trk']) ? $base . '/acompanhar.php?t=' . $achou['trk'] : ''], JSON_UNESCAPED_UNICODE); exit;
  }
falha(400, 'Ação inválida.');
