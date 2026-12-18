<?php
// GF-MLLIB — Mercado Livre: acompanha as COMPRAS da loja (peças a caminho), inclusive as despachadas pelo Full.
// Cada envio vira um registro em "Peças a caminho" (coleção rastreios, transp "Mercado Livre").
if (!defined('ML_API')) define('ML_API', 'https://api.mercadolibre.com');
if (!defined('ML_AUTH')) define('ML_AUTH', 'https://auth.mercadolivre.com.br/authorization');

function mlKv(PDO $pdo, string $k): string {
  try { $s = $pdo->prepare('SELECT v FROM gf_kv WHERE k = ?'); $s->execute([$k]); $r = $s->fetch(PDO::FETCH_ASSOC); return $r ? (string)$r['v'] : ''; } catch (Throwable $e) { return ''; }
}
function mlKvSet(PDO $pdo, string $k, string $v): void {
  $pdo->exec('CREATE TABLE IF NOT EXISTS gf_kv (k VARCHAR(64) PRIMARY KEY, v TEXT NOT NULL) DEFAULT CHARSET=utf8mb4');
  $pdo->prepare('INSERT INTO gf_kv (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]);
}
function mlDocGet(PDO $pdo, string $id): ?array {
  $s = $pdo->prepare("SELECT data, deleted FROM gf_docs WHERE col = 'rastreios' AND id = ?"); $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC);
  if (!$r) return null; if ((int)$r['deleted']) return ['_apagado' => true]; $d = json_decode($r['data'], true); return is_array($d) ? $d : null;
}
function mlDocSave(PDO $pdo, string $id, array $d): void {
  $pdo->exec('INSERT INTO gf_rev () VALUES ()'); $rev = (int)$pdo->lastInsertId(); unset($d['id']);
  $pdo->prepare('INSERT INTO gf_docs (col, id, data, rev, deleted) VALUES (?, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE data = VALUES(data), rev = VALUES(rev), deleted = 0')
    ->execute(['rastreios', $id, json_encode($d, JSON_UNESCAPED_UNICODE), $rev]);
}
function mlNotif(PDO $pdo, string $titulo, string $txt): void {
  try {
    $pdo->exec('INSERT INTO gf_rev () VALUES ()'); $rev = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO gf_docs (col, id, data, rev, deleted) VALUES (?, ?, ?, ?, 0)')
      ->execute(['notif', 'n' . time() . bin2hex(random_bytes(3)), json_encode(['tipo' => 'ras', 'titulo' => $titulo, 'txt' => $txt, 'em' => gmdate('Y-m-d\TH:i:s\Z'), 'lido' => false], JSON_UNESCAPED_UNICODE), $rev]);
  } catch (Throwable $e) {}
}
// Chamada HTTP. Retorna [http, json]
function mlHttp(string $method, string $url, string $tok = '', array $form = [], array $hdr = []): array {
  $h = curl_init($url); $H = array_merge(['Accept: application/json'], $hdr);
  if ($tok !== '') $H[] = 'Authorization: Bearer ' . $tok;
  $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $H];
  if ($method === 'POST') { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($form); $H[] = 'Content-Type: application/x-www-form-urlencoded'; $o[CURLOPT_HTTPHEADER] = $H; }
  curl_setopt_array($h, $o); $r = curl_exec($h); $c = (int)curl_getinfo($h, CURLINFO_HTTP_CODE); curl_close($h);
  $j = json_decode((string)$r, true); return [$c, is_array($j) ? $j : []];
}
function mlErro(array $j, int $c): string { return (string)($j['message'] ?? $j['error_description'] ?? $j['error'] ?? ('HTTP ' . $c)); }

// Guarda os tokens recebidos (login ou renovação)
function mlGuardaTok(PDO $pdo, array $j): void {
  mlKvSet($pdo, 'ml_tok', (string)$j['access_token']);
  if (!empty($j['refresh_token'])) mlKvSet($pdo, 'ml_rtok', (string)$j['refresh_token']);
  mlKvSet($pdo, 'ml_exp', (string)(time() + (int)($j['expires_in'] ?? 21600) - 300));
  if (!empty($j['user_id'])) mlKvSet($pdo, 'ml_uid', (string)$j['user_id']);
}
// Token válido (renova sozinho a cada ~6 h). '' = sem conexão
function mlToken(PDO $pdo): string {
  $t = mlKv($pdo, 'ml_tok'); if ($t === '') return '';
  if ((int)mlKv($pdo, 'ml_exp') > time()) return $t;
  $rt = mlKv($pdo, 'ml_rtok');
  if ($rt === '') { mlKvSet($pdo, 'ml_erro', 'O acesso ao Mercado Livre expirou. Conecte de novo em Peças a caminho → Mercado Livre.'); return ''; }
  [$c, $j] = mlHttp('POST', ML_API . '/oauth/token', '', ['grant_type' => 'refresh_token', 'client_id' => mlKv($pdo, 'ml_app'), 'client_secret' => mlKv($pdo, 'ml_seg'), 'refresh_token' => $rt]);
  if (empty($j['access_token'])) {
    mlKvSet($pdo, 'ml_erro', 'Não foi possível renovar o acesso ao Mercado Livre (' . mlErro($j, $c) . '). Conecte de novo.');
    if ($c === 400 || $c === 401) { mlKvSet($pdo, 'ml_tok', ''); mlKvSet($pdo, 'ml_rtok', ''); }
    return '';
  }
  mlGuardaTok($pdo, $j); return (string)$j['access_token'];
}

// Status do envio do Mercado Livre → status de "Peças a caminho"
function mlStatus(string $st, string $sub): string {
  if ($st === 'delivered') return 'Delivered';
  if ($st === 'cancelled') return 'MLCancel';
  if ($st === 'not_delivered') return in_array($sub, ['returning_to_sender', 'returned', 'returned_to_warehouse'], true) ? 'MLVolta' : 'DeliveryFailure';
  if ($st === 'shipped') {
    if (in_array($sub, ['out_for_delivery', 'receiver_absent', 'soon_deliver'], true)) return $sub === 'receiver_absent' ? 'DeliveryFailure' : 'OutForDelivery';
    if (in_array($sub, ['waiting_for_withdrawal', 'at_customs'], true)) return 'AvailableForPickup';
    return 'InTransit';
  }
  if ($st === 'ready_to_ship') return 'MLPronto';
  if ($st === 'handling') return 'MLPrep';
  return 'MLAguard';
}
function mlSubTxt(string $sub): string {
  $m = ['out_for_delivery' => 'Saiu para entrega', 'soon_deliver' => 'Chega em breve', 'receiver_absent' => 'Ninguém para receber', 'waiting_for_withdrawal' => 'Aguardando retirada', 'delayed' => 'Atrasado',
    'in_hub' => 'No centro de distribuição', 'in_packing_list' => 'Separado para envio', 'picked_up' => 'Coletado', 'ready_to_print' => 'Etiqueta pronta', 'printed' => 'Etiqueta impressa',
    'in_warehouse' => 'No armazém do Mercado Livre', 'ready_to_pack' => 'Sendo embalado', 'packed' => 'Embalado', 'dropped_off' => 'Entregue à transportadora', 'returning_to_sender' => 'Voltando ao vendedor',
    'returned' => 'Devolvido ao vendedor', 'damaged' => 'Avariado', 'lost' => 'Extraviado', 'stolen' => 'Roubado', 'bad_address' => 'Endereço com problema', 'buyer_rescheduled' => 'Entrega reagendada', 'claimed_me' => 'Reclamação aberta'];
  return $m[$sub] ?? '';
}
function mlData($v): string { $v = (string)$v; if ($v === '') return ''; $t = strtotime($v); return $t ? gmdate('Y-m-d\TH:i:s\Z', $t) : ''; }

// Busca as compras recentes e atualiza "Peças a caminho". Retorna ['novos'=>n,'atualizados'=>n] ou ['erro'=>...]
function mlSync(PDO $pdo): array {
  $tok = mlToken($pdo); if ($tok === '') return ['erro' => mlKv($pdo, 'ml_erro') ?: 'Mercado Livre não conectado'];
  $uid = mlKv($pdo, 'ml_uid');
  if ($uid === '') { [$c, $j] = mlHttp('GET', ML_API . '/users/me', $tok); if (empty($j['id'])) return ['erro' => 'Mercado Livre: ' . mlErro($j, $c)]; $uid = (string)$j['id']; mlKvSet($pdo, 'ml_uid', $uid); }
  [$c, $j] = mlHttp('GET', ML_API . '/orders/search?' . http_build_query(['buyer' => $uid, 'sort' => 'date_desc', 'limit' => 30]), $tok);
  if ($c < 200 || $c >= 300 || !isset($j['results'])) { $e = 'Mercado Livre não liberou a lista de compras: ' . mlErro($j, $c); mlKvSet($pdo, 'ml_erro', $e); return ['erro' => $e]; }
  // agrupa pedidos pelo envio (carrinho = vários pedidos, um envio)
  $env = []; $limite = time() - 45 * 86400;
  foreach ($j['results'] as $o) {
    $sid = (string)($o['shipping']['id'] ?? ''); if ($sid === '' || !preg_match('/^\d{5,20}$/', $sid)) continue;
    if (strtotime((string)($o['date_created'] ?? '')) < $limite) continue;
    if (in_array((string)($o['status'] ?? ''), ['cancelled', 'invalid'], true)) continue;
    $tit = []; foreach ((array)($o['order_items'] ?? []) as $it) { $q = (int)($it['quantity'] ?? 1); $tit[] = ($q > 1 ? $q . '× ' : '') . (string)($it['item']['title'] ?? 'Item'); }
    $e = &$env[$sid]; $e = $e ?? ['tit' => [], 'valor' => 0, 'pedidos' => [], 'data' => (string)($o['date_created'] ?? ''), 'vend' => (string)($o['seller']['nickname'] ?? '')];
    $e['tit'] = array_merge($e['tit'], $tit); $e['valor'] += (float)($o['total_amount'] ?? 0); $e['pedidos'][] = (string)($o['pack_id'] ?? '') ?: (string)$o['id']; unset($e);
  }
  $vistos = json_decode(mlKv($pdo, 'ml_vistos'), true); if (!is_array($vistos)) $vistos = [];
  $nov = 0; $atu = 0; $agora = gmdate('Y-m-d\TH:i:s\Z');
  foreach ($env as $sid => $e) {
    $sid = (string)$sid; $id = 'ml' . $sid; $doc = mlDocGet($pdo, $id);
    if ($doc && (!empty($doc['_apagado']) || !empty($doc['recebido']))) continue; // apagado ou já recebido: não mexe
    [$c, $s] = mlHttp('GET', ML_API . '/shipments/' . $sid, $tok, [], ['x-format-new: true']);
    if (empty($s['id'])) continue;
    $st = (string)($s['status'] ?? ''); $sub = (string)($s['substatus'] ?? '');
    $novoSt = mlStatus($st, $sub);
    if (!$doc && in_array($novoSt, ['Delivered', 'MLCancel'], true) && in_array($sid, $vistos, true)) continue;
    if (!$doc && $novoSt === 'MLCancel') continue;
    if (!$doc && $novoSt === 'Delivered' && strtotime((string)($s['status_history']['date_delivered'] ?? $s['last_updated'] ?? '')) < time() - 3 * 86400) continue;
    $trk = (string)($s['tracking_number'] ?? ''); $tipo = (string)($s['logistic']['type'] ?? $s['logistic_type'] ?? '');
    $prev = (string)($s['lead_time']['estimated_delivery_time']['date'] ?? $s['shipping_option']['estimated_delivery_time']['date'] ?? $s['lead_time']['estimated_delivery_final']['date'] ?? '');
    $ent = (string)($s['status_history']['date_delivered'] ?? '');
    $desc = implode(' + ', array_unique($e['tit'])); if (mb_strlen($desc) > 160) $desc = mb_substr($desc, 0, 157) . '…';
    $n = $doc ?: ['criadoEm' => $agora, 'por' => 'Mercado Livre', 'osId' => '', 'osNum' => '', 'obs' => ''];
    $antes = (string)($n['st'] ?? '');
    $n['transp'] = 'Mercado Livre'; $n['origem'] = 'ml'; $n['mlEnvio'] = $sid; $n['mlPedidos'] = array_values(array_unique($e['pedidos']));
    $n['mlTipo'] = $tipo === 'fulfillment' ? 'Full' : ($tipo === 'self_service' ? 'Flex' : ($tipo !== '' ? 'Mercado Envios' : ''));
    $n['codigo'] = $trk !== '' ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $trk)) : 'ML' . $sid;
    $n['mlTrk'] = $trk !== ''; $n['mlMetodo'] = (string)($s['tracking_method'] ?? '');
    if (empty($n['descEd'])) $n['desc'] = $desc;
    if (($n['forn'] ?? '') === '') $n['forn'] = $e['vend'] !== '' ? 'Mercado Livre · ' . $e['vend'] : 'Mercado Livre';
    $n['valor'] = round($e['valor'], 2); $n['compradoEm'] = mlData($e['data']);
    if ($prev !== '') $n['prev'] = substr($prev, 0, 10);
    $n['st'] = $novoSt; $n['sub'] = mlSubTxt($sub);
    $n['ult'] = ['desc' => $n['sub'] ?: (string)(['MLAguard' => 'Aguardando o vendedor', 'MLPrep' => 'Vendedor preparando o envio', 'MLPronto' => 'Pronto para envio', 'InTransit' => 'A caminho', 'OutForDelivery' => 'Saiu para entrega', 'Delivered' => 'Entregue', 'MLCancel' => 'Envio cancelado', 'DeliveryFailure' => 'Problema na entrega', 'MLVolta' => 'Voltando ao vendedor', 'AvailableForPickup' => 'Aguardando retirada'][$novoSt] ?? $st), 'local' => '', 'em' => mlData($novoSt === 'Delivered' && $ent !== '' ? $ent : ($s['last_updated'] ?? $s['date_created'] ?? ''))];
    $n['atualizadoEm'] = $agora; $n['msg'] = '';
    mlDocSave($pdo, $id, $n);
    if (!$doc) { $nov++; $vistos[] = $sid; } else $atu++;
    if ($doc && $antes !== $novoSt) {
      if ($novoSt === 'Delivered') mlNotif($pdo, '📦 Compra do Mercado Livre entregue', $n['desc'] . ' — confirme o recebimento em Peças a caminho');
      elseif ($novoSt === 'OutForDelivery') mlNotif($pdo, 'Compra do Mercado Livre saiu para entrega', $n['desc']);
      elseif (in_array($novoSt, ['DeliveryFailure', 'MLVolta', 'MLCancel'], true)) mlNotif($pdo, 'Problema na entrega do Mercado Livre', $n['desc'] . ' — ' . $n['ult']['desc']);
    }
  }
  mlKvSet($pdo, 'ml_vistos', json_encode(array_slice(array_values(array_unique($vistos)), -400)));
  mlKvSet($pdo, 'ml_erro', ''); mlKvSet($pdo, 'ml_sync', (string)time());
  return ['novos' => $nov, 'atualizados' => $atu];
}
// Roda sozinho a cada 30 minutos (chamado junto com o agendador do Instagram/backup)
function mlTick(PDO $pdo): void {
  try {
    if (mlKv($pdo, 'ml_tok') === '' || time() - (int)mlKv($pdo, 'ml_tick') < 1800) return;
    $l = $pdo->query("SELECT GET_LOCK('gf_ml', 0) AS l")->fetch(PDO::FETCH_ASSOC); if (!$l || (int)$l['l'] !== 1) return;
    mlKvSet($pdo, 'ml_tick', (string)time());
    try { mlSync($pdo); } catch (Throwable $e) { mlKvSet($pdo, 'ml_erro', $e->getMessage()); }
    $pdo->query("SELECT RELEASE_LOCK('gf_ml')");
  } catch (Throwable $e) {}
}
