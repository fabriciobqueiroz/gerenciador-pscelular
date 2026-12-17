<?php
// GF-IGLIB — publicação agendada no Instagram (API oficial, Instagram Login)
if (!defined('IG_API')) define('IG_API', 'https://graph.instagram.com/v26.0');
if (!defined('IG_FB')) define('IG_FB', 'https://graph.facebook.com/v26.0');
// Token "IG..." (login do Instagram) usa graph.instagram.com; token "EAA..." (login do Facebook) usa graph.facebook.com
function igApi(string $tok): string { return strncmp($tok, 'EAA', 3) === 0 ? IG_FB : IG_API; }

function igKv(PDO $pdo, string $k): string {
  try { $s = $pdo->prepare('SELECT v FROM gf_kv WHERE k = ?'); $s->execute([$k]); $r = $s->fetch(PDO::FETCH_ASSOC); return $r ? (string)$r['v'] : ''; } catch (Throwable $e) { return ''; }
}
function igKvSet(PDO $pdo, string $k, string $v): void {
  $pdo->exec('CREATE TABLE IF NOT EXISTS gf_kv (k VARCHAR(64) PRIMARY KEY, v TEXT NOT NULL) DEFAULT CHARSET=utf8mb4');
  $pdo->prepare('INSERT INTO gf_kv (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]);
}
function igSaveDoc(PDO $pdo, string $col, string $id, array $d): void {
  $pdo->exec('INSERT INTO gf_rev () VALUES ()'); $rev = (int)$pdo->lastInsertId(); unset($d['id']);
  $pdo->prepare('INSERT INTO gf_docs (col, id, data, rev, deleted) VALUES (?, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE data = VALUES(data), rev = VALUES(rev), deleted = 0')
    ->execute([$col, $id, json_encode($d, JSON_UNESCAPED_UNICODE), $rev]);
}
function igGetDoc(PDO $pdo, string $col, string $id): ?array {
  $s = $pdo->prepare('SELECT data FROM gf_docs WHERE col = ? AND id = ? AND deleted = 0'); $s->execute([$col, $id]); $r = $s->fetch(PDO::FETCH_ASSOC);
  if (!$r) return null; $d = json_decode($r['data'], true); return is_array($d) ? $d : null;
}
function igHttp(string $method, string $url, string $tok, array $form = []): array {
  $url .= (strpos($url, '?') === false ? '?' : '&') . 'access_token=' . rawurlencode($tok);
  $h = curl_init($url);
  $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok]];
  if ($method === 'POST') { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($form); }
  curl_setopt_array($h, $o); $r = curl_exec($h); $c = (int)curl_getinfo($h, CURLINFO_HTTP_CODE); $e = curl_error($h); curl_close($h);
  $j = json_decode((string)$r, true); if (!is_array($j)) $j = [];
  if ($c < 200 || $c >= 300 || isset($j['error'])) {
    $m = (string)($j['error']['error_user_msg'] ?? $j['error']['message'] ?? ($e ?: 'HTTP ' . $c));
    $code = (int)($j['error']['code'] ?? 0);
    if ($code === 190 || $c === 401) $m = 'O acesso ao Instagram expirou ou foi revogado. Conecte de novo em Instagram → Conexão.';
    return [false, $j, $m];
  }
  return [true, $j, ''];
}
function igNotif(PDO $pdo, string $titulo, string $txt): void {
  try { igSaveDoc($pdo, 'notif', 'n' . time() . bin2hex(random_bytes(3)), ['tipo' => 'ig', 'titulo' => $titulo, 'txt' => $txt, 'em' => gmdate('Y-m-d\TH:i:s\Z'), 'lido' => false]); } catch (Throwable $e) {}
}
// Publica um post (doc de igposts). Retorna [ok, mensagem]
function igPublicarDoc(PDO $pdo, string $id, array $d): array {
  $tok = igKv($pdo, 'ig_tok'); $uid = igKv($pdo, 'ig_uid'); $base = rtrim(igKv($pdo, 'ig_base'), '/');
  if ($tok === '' || $uid === '') return [false, 'Instagram não conectado'];
  $img = (string)($d['img'] ?? ''); if (!preg_match('#^fotos/[a-f0-9]{24}\.jpg$#', $img)) return [false, 'Imagem do post inválida'];
  $cap = mb_substr((string)($d['legenda'] ?? ''), 0, 2200);
  $agora = gmdate('Y-m-d\TH:i:s\Z');
  $cid = (string)($d['container'] ?? '');
  if ($cid === '') {
    [$ok, $j, $m] = igHttp('POST', igApi($tok) . '/' . rawurlencode($uid) . '/media', $tok, ['image_url' => $base . '/' . $img, 'caption' => $cap]);
    if (!$ok || empty($j['id'])) { $d['st'] = 'erro'; $d['erro'] = 'Instagram recusou a imagem: ' . $m; $d['tentEm'] = $agora; igSaveDoc($pdo, 'igposts', $id, $d); return [false, $d['erro']]; }
    $cid = (string)$j['id']; $d['container'] = $cid; $d['st'] = 'publicando'; igSaveDoc($pdo, 'igposts', $id, $d);
  }
  $st = '';
  for ($i = 0; $i < 6; $i++) {
    [$ok, $j] = igHttp('GET', igApi($tok) . '/' . rawurlencode($cid) . '?fields=status_code', $tok);
    $st = (string)($j['status_code'] ?? ''); if ($st === 'FINISHED' || $st === 'ERROR' || $st === 'EXPIRED' || $st === 'PUBLISHED') break; sleep(2);
  }
  if ($st === 'ERROR' || $st === 'EXPIRED') { $d['st'] = 'erro'; $d['erro'] = 'O Instagram não conseguiu processar a imagem (' . $st . '). Tente publicar de novo.'; $d['container'] = ''; igSaveDoc($pdo, 'igposts', $id, $d); return [false, $d['erro']]; }
  if ($st !== 'FINISHED' && $st !== 'PUBLISHED') return [false, 'Imagem ainda processando no Instagram; será publicada em instantes.'];
  [$ok, $j, $m] = igHttp('POST', igApi($tok) . '/' . rawurlencode($uid) . '/media_publish', $tok, ['creation_id' => $cid]);
  if (!$ok || empty($j['id'])) { $d['st'] = 'erro'; $d['erro'] = 'Falha ao publicar: ' . $m; igSaveDoc($pdo, 'igposts', $id, $d); return [false, $d['erro']]; }
  $d['st'] = 'publicado'; $d['igMedia'] = (string)$j['id']; $d['pubEm'] = $agora; $d['erro'] = '';
  [$ok2, $j2] = igHttp('GET', igApi($tok) . '/' . rawurlencode((string)$j['id']) . '?fields=permalink', $tok);
  if ($ok2 && !empty($j2['permalink'])) $d['permalink'] = (string)$j2['permalink'];
  igSaveDoc($pdo, 'igposts', $id, $d);
  return [true, 'Publicado'];
}
// Roda no máximo 1x por minuto: publica posts aprovados no horário, renova o token e avisa sobre aprovações
function igTick(PDO $pdo, bool $forcar = false): void {
  try {
    if (igKv($pdo, 'ig_tok') === '') return;
    $now = time();
    if (!$forcar && $now - (int)igKv($pdo, 'ig_tick') < 60) return;
    $l = $pdo->query("SELECT GET_LOCK('gf_ig_tick', 0) AS l")->fetch(PDO::FETCH_ASSOC); if (!$l || (int)$l['l'] !== 1) return;
    igKvSet($pdo, 'ig_tick', (string)$now);
    @set_time_limit(120); @ignore_user_abort(true);
    // renova o token de longa duração a cada ~20 dias
    $dt = (int)igKv($pdo, 'ig_tokdt');
    if ($dt && $now - $dt > 20 * 86400 && strncmp(igKv($pdo, 'ig_tok'), 'EAA', 3) !== 0) {
      $tok = igKv($pdo, 'ig_tok'); $h = curl_init('https://graph.instagram.com/refresh_access_token?grant_type=ig_refresh_token&access_token=' . rawurlencode($tok));
      curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]); $r = json_decode((string)curl_exec($h), true); curl_close($h);
      if (!empty($r['access_token'])) { igKvSet($pdo, 'ig_tok', (string)$r['access_token']); igKvSet($pdo, 'ig_tokdt', (string)$now); }
      elseif ($now - $dt > 55 * 86400 && igKv($pdo, 'ig_avisoTok') !== gmdate('Y-m-d')) { igKvSet($pdo, 'ig_avisoTok', gmdate('Y-m-d')); igNotif($pdo, 'Instagram: reconecte a conta', 'O acesso está perto de expirar. Gere um novo token em Instagram → Conexão.'); }
    }
    $exp = (int)igKv($pdo, 'ig_tokexp');
    if ($exp && $exp - $now < 5 * 86400 && igKv($pdo, 'ig_avisoTok') !== gmdate('Y-m-d')) { igKvSet($pdo, 'ig_avisoTok', gmdate('Y-m-d')); igNotif($pdo, 'Instagram: reconecte a conta', 'O token de acesso vence em poucos dias. Gere um novo no painel da Meta e cole em Marketing → Instagram → Conexão.'); }
    $s = $pdo->prepare("SELECT id, data FROM gf_docs WHERE col = 'igposts' AND deleted = 0"); $s->execute();
    $pend = 0; $prox = 0; $pub = 0;
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
      $d = json_decode($r['data'], true); if (!is_array($d)) continue; $ts = (int)($d['ts'] ?? 0); $st = (string)($d['st'] ?? '');
      if (($st === 'aprovado' || $st === 'publicando') && $ts <= $now) {
        if ($now - $ts > 6 * 3600 && $st === 'aprovado') { $d['st'] = 'perdido'; $d['erro'] = 'O sistema ficou sem acesso no horário. Use "Publicar agora" se ainda quiser postar.'; igSaveDoc($pdo, 'igposts', $r['id'], $d); continue; }
        if ($pub >= 2) continue; $pub++;
        [$ok, $m] = igPublicarDoc($pdo, (string)$r['id'], $d);
        if (!$ok && strpos($m, 'processando') === false) igNotif($pdo, 'Instagram: post não publicado', $m);
      }
      if ($st === 'rascunho' && $ts > $now && $ts - $now < 24 * 3600) $pend++;
      if ($ts > $now && $ts - $now < 24 * 3600 && in_array($st, ['rascunho', 'aprovado'], true)) $prox++;
    }
    // aviso diário (a partir das 18h) para aprovar ou planejar os posts do dia seguinte
    $dl = new DateTime('now', new DateTimeZone('America/Sao_Paulo')); $hoje = $dl->format('Y-m-d');
    if ((int)$dl->format('G') >= 18 && igKv($pdo, 'ig_aviso') !== $hoje) {
      if ($pend > 0) { igKvSet($pdo, 'ig_aviso', $hoje); igNotif($pdo, 'Instagram: ' . $pend . ' post(s) aguardando aprovação', 'Aprove os posts das próximas 24 horas para que sejam publicados no horário.'); }
      elseif ($prox < 3) { igKvSet($pdo, 'ig_aviso', $hoje); igNotif($pdo, 'Instagram: planeje os posts de amanhã', 'Abra Marketing → Instagram para gerar e aprovar os próximos posts.'); }
    }
    $pdo->query("SELECT RELEASE_LOCK('gf_ig_tick')");
  } catch (Throwable $e) { try { $pdo->query("SELECT RELEASE_LOCK('gf_ig_tick')"); } catch (Throwable $e2) {} }
}
