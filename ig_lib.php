<?php
// GF-IGLIB — publicação agendada no Instagram (API oficial, Instagram Login)
if (!defined('IG_API')) define('IG_API', 'https://graph.instagram.com/v26.0');
if (!defined('IG_FB')) define('IG_FB', 'https://graph.facebook.com/v26.0');
if (!defined('FB_APP_ID')) define('FB_APP_ID', '1184597783906176');
if (!defined('FB_CONFIG_ID')) define('FB_CONFIG_ID', '2279817072595955');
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
function igNotif(PDO $pdo, string $titulo, string $txt, string $tipo = 'ig'): void {
  try { igSaveDoc($pdo, 'notif', 'n' . time() . bin2hex(random_bytes(3)), ['tipo' => $tipo, 'titulo' => $titulo, 'txt' => $txt, 'em' => gmdate('Y-m-d\TH:i:s\Z'), 'lido' => false]); } catch (Throwable $e) {}
}
// Publica um post (doc de igposts). Retorna [ok, mensagem]
function igPublicarDoc(PDO $pdo, string $id, array $d): array {
  $tok = igKv($pdo, 'ig_tok'); $uid = igKv($pdo, 'ig_uid'); $base = rtrim(igKv($pdo, 'ig_base'), '/');
  if ($tok === '' || $uid === '') return [false, 'Instagram não conectado'];
  $img = (string)($d['img'] ?? ''); if (!preg_match('#^fotos/[a-f0-9]{24}\.jpg$#', $img)) return [false, 'Imagem do post inválida'];
  $cap = mb_substr((string)($d['legenda'] ?? ''), 0, 2200);
  $agora = gmdate('Y-m-d\TH:i:s\Z');
  if (($d['fbSt'] ?? '') !== 'publicado' && ($d['fb'] ?? true) !== false && igKv($pdo, 'fb_page_id') !== '') { igFbPublicar($pdo, $d); igSaveDoc($pdo, 'igposts', $id, $d); }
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
  if (igKv($pdo, 'tt_auto') === '1' && igKv($pdo, 'tt_tok') !== '' && empty($d['ttPub']) && ($d['tt'] ?? true) !== false) {
    [$tok2, $tm] = ttEnviar($pdo, $id, $d);
    igNotif($pdo, $tok2 ? 'TikTok: post nos rascunhos' : 'TikTok: não enviado', $tok2 ? 'Abra o TikTok da loja, escolha uma música e publique: ' . mb_substr((string)($d['titulo'] ?? ''), 0, 60) : $tm);
  }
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
    if ($now - (int)igKv($pdo, 'soc_tick') >= 600) socSync($pdo);
    $pdo->query("SELECT RELEASE_LOCK('gf_ig_tick')");
  } catch (Throwable $e) { try { $pdo->query("SELECT RELEASE_LOCK('gf_ig_tick')"); } catch (Throwable $e2) {} }
}

// ---------- Facebook (página da loja) ----------
function igFbPublicar(PDO $pdo, array &$d): void {
  $pg = igKv($pdo, 'fb_page_id'); $pt = igKv($pdo, 'fb_page_tok'); $base = rtrim(igKv($pdo, 'ig_base'), '/');
  if ($pg === '' || $pt === '' || ($d['fb'] ?? true) === false || ($d['fbSt'] ?? '') === 'publicado') return;
  [$ok, $j, $m] = igHttp('POST', IG_FB . '/' . rawurlencode($pg) . '/photos', $pt, ['url' => $base . '/' . (string)($d['img'] ?? ''), 'message' => mb_substr((string)($d['legenda'] ?? ''), 0, 5000), 'published' => 'true']);
  if ($ok && (!empty($j['post_id']) || !empty($j['id']))) { $d['fbSt'] = 'publicado'; $d['fbId'] = (string)($j['post_id'] ?? $j['id']); $d['fbErro'] = ''; }
  else { $d['fbSt'] = 'erro'; $d['fbErro'] = 'Facebook: ' . $m; }
}

// ---------- TikTok (envio para rascunhos) ----------
function ttHttp(string $url, array $body, string $tok = '', bool $form = false): array {
  $h = curl_init($url); $hd = [$form ? 'Content-Type: application/x-www-form-urlencoded' : 'Content-Type: application/json; charset=UTF-8']; if ($tok !== '') $hd[] = 'Authorization: Bearer ' . $tok;
  curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => $hd, CURLOPT_POSTFIELDS => $form ? http_build_query($body) : json_encode($body, JSON_UNESCAPED_UNICODE)]);
  $r = curl_exec($h); $c = (int)curl_getinfo($h, CURLINFO_HTTP_CODE); $e = curl_error($h); curl_close($h); $j = json_decode((string)$r, true); if (!is_array($j)) $j = [];
  return [$c, $j, $e];
}
function ttToken(PDO $pdo): string {
  $tok = igKv($pdo, 'tt_tok'); if ($tok === '') return '';
  if ((int)igKv($pdo, 'tt_exp') - time() > 300) return $tok;
  $rt = igKv($pdo, 'tt_rtok'); if ($rt === '') return '';
  [$c, $j] = ttHttp('https://open.tiktokapis.com/v2/oauth/token/', ['client_key' => igKv($pdo, 'tt_ck'), 'client_secret' => igKv($pdo, 'tt_cs'), 'grant_type' => 'refresh_token', 'refresh_token' => $rt], '', true);
  if (empty($j['access_token'])) return '';
  igKvSet($pdo, 'tt_tok', (string)$j['access_token']); igKvSet($pdo, 'tt_exp', (string)(time() + (int)($j['expires_in'] ?? 86400)));
  if (!empty($j['refresh_token'])) igKvSet($pdo, 'tt_rtok', (string)$j['refresh_token']);
  return (string)$j['access_token'];
}
function ttEnviar(PDO $pdo, string $id, array $d): array {
  $tok = ttToken($pdo); if ($tok === '') return [false, 'TikTok não conectado (ou acesso expirado). Conecte de novo em Conexão e ajustes.'];
  $img = (string)($d['img'] ?? ''); if (!preg_match('#^fotos/[a-f0-9]{24}\.jpg$#', $img)) return [false, 'Imagem do post inválida'];
  $base = rtrim(igKv($pdo, 'ig_base'), '/'); if ($base === '') $base = rtrim(igKv($pdo, 'tt_base'), '/');
  $leg = (string)($d['legenda'] ?? ''); $tit = mb_substr(trim((string)($d['titulo'] ?? 'PS Celular')), 0, 90);
  [$c, $j, $e] = ttHttp('https://open.tiktokapis.com/v2/post/publish/content/init/', ['post_info' => ['title' => $tit, 'description' => mb_substr($leg, 0, 4000)], 'source_info' => ['source' => 'PULL_FROM_URL', 'photo_cover_index' => 0, 'photo_images' => [(igKv($pdo, 'tt_midia') !== '' ? igKv($pdo, 'tt_midia') . '/' . basename($img) : $base . '/' . $img)]], 'post_mode' => 'MEDIA_UPLOAD', 'media_type' => 'PHOTO'], $tok);
  $code = (string)($j['error']['code'] ?? ''); $pid = (string)($j['data']['publish_id'] ?? '');
  if ($pid === '' || ($code !== '' && $code !== 'ok')) {
    $m = (string)($j['error']['message'] ?? ($e ?: 'HTTP ' . $c));
    if ($code === 'url_ownership_unverified') $m = 'O domínio do sistema ainda não foi verificado no TikTok (Conexão e ajustes → TikTok → Verificação do domínio).';
    elseif ($code === 'spam_risk_too_many_pending_share') $m = 'Há rascunhos demais esperando no TikTok. Publique ou apague alguns no app e tente de novo.';
    $d['ttSt'] = 'erro'; $d['ttErro'] = 'TikTok: ' . $m; igSaveDoc($pdo, 'igposts', $id, $d); return [false, $d['ttErro']];
  }
  $d['ttSt'] = 'enviado'; $d['ttPub'] = $pid; $d['ttEm'] = gmdate('Y-m-d\TH:i:s\Z'); $d['ttErro'] = ''; igSaveDoc($pdo, 'igposts', $id, $d);
  return [true, 'Enviado aos rascunhos do TikTok'];
}

// ---------- Comentários (Instagram + Facebook) ----------
function socSync(PDO $pdo, bool $avisar = true): array {
  $tok = igKv($pdo, 'ig_tok'); $uid = igKv($pdo, 'ig_uid'); $me = strtolower(igKv($pdo, 'ig_user')); $n = 0; $err = [];
  $ex = []; $s = $pdo->prepare("SELECT id, data FROM gf_docs WHERE col = 'soccom' AND deleted = 0"); $s->execute();
  foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) { $x = json_decode($r['data'], true); if (is_array($x)) $ex[$r['id']] = $x; }
  $primeira = igKv($pdo, 'soc_init') === ''; $novos = [];
  $upsert = function (array $c) use ($pdo, &$ex, &$n, &$novos, $primeira) {
    $id = $c['id']; $old = $ex[$id] ?? null;
    if ($old) { $c['respondido'] = !empty($old['respondido']) || !empty($c['respondido']); $c['resolvido'] = !empty($old['resolvido']); $c['nossas'] = $old['nossas'] ?? []; }
    else { $c['resolvido'] = false; $c['nossas'] = []; if ($primeira) $c['respondido'] = $c['respondido'] || (time() - strtotime($c['em'])) > 3 * 86400; }
    $cmp = function ($a) { return json_encode([$a['texto'] ?? '', $a['respondido'] ?? false, $a['respostas'] ?? [], $a['postTxt'] ?? '']); };
    if (!$old || $cmp($old) !== $cmp($c)) { igSaveDoc($pdo, 'soccom', $id, $c); $n++; if (!$old && empty($c['respondido'])) $novos[] = $c; }
  };
  if ($tok !== '' && $uid !== '') {
    $api = igApi($tok);
    [$ok, $j, $m] = igHttp('GET', $api . '/' . rawurlencode($uid) . '/media?fields=id,caption,permalink,timestamp,comments_count,media_url,thumbnail_url&limit=25', $tok);
    if (!$ok) $err[] = 'Instagram: ' . $m;
    else foreach (($j['data'] ?? []) as $md) {
      if ((int)($md['comments_count'] ?? 0) < 1) continue;
      [$ok2, $cj, $m2] = igHttp('GET', $api . '/' . rawurlencode((string)$md['id']) . '/comments?fields=id,text,username,timestamp,replies{id,text,username,timestamp}&limit=50', $tok);
      if (!$ok2) { $err[] = 'Instagram: ' . $m2; break; }
      foreach (($cj['data'] ?? []) as $cm) {
        if (strtolower((string)($cm['username'] ?? '')) === $me) continue;
        $reps = []; $resp = false;
        foreach (($cm['replies']['data'] ?? []) as $rp) { $nosso = strtolower((string)($rp['username'] ?? '')) === $me; if ($nosso) $resp = true; $reps[] = ['autor' => (string)($rp['username'] ?? ''), 'texto' => (string)($rp['text'] ?? ''), 'em' => (string)($rp['timestamp'] ?? ''), 'nosso' => $nosso]; }
        $upsert(['id' => 'ig_' . $cm['id'], 'rede' => 'ig', 'cid' => (string)$cm['id'], 'postId' => (string)$md['id'], 'postTxt' => mb_substr((string)($md['caption'] ?? ''), 0, 140), 'link' => (string)($md['permalink'] ?? ''), 'thumb' => (string)($md['thumbnail_url'] ?? $md['media_url'] ?? ''),
          'autor' => '@' . (string)($cm['username'] ?? ''), 'texto' => (string)($cm['text'] ?? ''), 'em' => (string)($cm['timestamp'] ?? ''), 'respostas' => $reps, 'respondido' => $resp]);
      }
    }
  }
  $pg = igKv($pdo, 'fb_page_id'); $pt = igKv($pdo, 'fb_page_tok');
  if ($pg !== '' && $pt !== '') {
    [$ok, $j, $m] = igHttp('GET', IG_FB . '/' . rawurlencode($pg) . '/feed?fields=id,message,permalink_url,full_picture,comments.limit(50){id,message,from,created_time,comments.limit(20){id,message,from,created_time}}&limit=20', $pt);
    if (!$ok) $err[] = 'Facebook: ' . $m;
    else foreach (($j['data'] ?? []) as $po) foreach (($po['comments']['data'] ?? []) as $cm) {
      if ((string)($cm['from']['id'] ?? '') === $pg) continue;
      $reps = []; $resp = false;
      foreach (($cm['comments']['data'] ?? []) as $rp) { $nosso = (string)($rp['from']['id'] ?? '') === $pg; if ($nosso) $resp = true; $reps[] = ['autor' => (string)($rp['from']['name'] ?? 'Alguém'), 'texto' => (string)($rp['message'] ?? ''), 'em' => (string)($rp['created_time'] ?? ''), 'nosso' => $nosso]; }
      $upsert(['id' => 'fb_' . $cm['id'], 'rede' => 'fb', 'cid' => (string)$cm['id'], 'postId' => (string)$po['id'], 'postTxt' => mb_substr((string)($po['message'] ?? ''), 0, 140), 'link' => (string)($po['permalink_url'] ?? ''), 'thumb' => (string)($po['full_picture'] ?? ''),
        'autor' => (string)($cm['from']['name'] ?? 'Cliente do Facebook'), 'texto' => (string)($cm['message'] ?? ''), 'em' => (string)($cm['created_time'] ?? ''), 'respostas' => $reps, 'respondido' => $resp]);
    }
  }
  igKvSet($pdo, 'soc_init', '1'); igKvSet($pdo, 'soc_tick', (string)time()); igKvSet($pdo, 'soc_erro', implode(' | ', $err));
  if ($avisar && $novos) { $c = $novos[0]; igNotif($pdo, (count($novos) > 1 ? count($novos) . ' comentários novos' : 'Novo comentário no ' . ($c['rede'] === 'ig' ? 'Instagram' : 'Facebook')), $c['autor'] . ': ' . mb_substr($c['texto'], 0, 120), 'soc'); }
  return ['n' => $n, 'novos' => count($novos), 'erro' => implode(' | ', $err)];
}
function socResponder(PDO $pdo, string $id, string $txt, string $quem): array {
  $d = igGetDoc($pdo, 'soccom', $id); if (!$d) return [false, 'Comentário não encontrado'];
  if ($d['rede'] === 'ig') { $tok = igKv($pdo, 'ig_tok'); [$ok, $j, $m] = igHttp('POST', igApi($tok) . '/' . rawurlencode((string)$d['cid']) . '/replies', $tok, ['message' => $txt]); }
  else { [$ok, $j, $m] = igHttp('POST', IG_FB . '/' . rawurlencode((string)$d['cid']) . '/comments', igKv($pdo, 'fb_page_tok'), ['message' => $txt]); }
  if (!$ok) return [false, ($d['rede'] === 'ig' ? 'Instagram' : 'Facebook') . ': ' . $m];
  $d['respondido'] = true; $d['nossas'] = array_merge($d['nossas'] ?? [], [['texto' => $txt, 'em' => gmdate('Y-m-d\TH:i:s\Z'), 'por' => $quem]]);
  igSaveDoc($pdo, 'soccom', $id, $d); return [true, 'Resposta publicada'];
}

function igConectar(PDO $pdo, string $t, string $idInf, string $base): array {
  $idInf = preg_replace('/\D/', '', $idInf); if ($idInf === '') $idInf = igKv($pdo, 'ig_uid'); $exp = 0; $m = '';
    if (strncmp($t, 'EAA', 3) === 0) {
      $uid = ''; $user = '';
      $fbPg = null;
      [$ok, $jj] = igHttp('GET', IG_FB . '/me/accounts?fields=id,name,access_token,instagram_business_account{id,username}&limit=50', $t);
      if ($ok) foreach (($jj['data'] ?? []) as $pg) { $iba = $pg['instagram_business_account'] ?? null; if ($iba && ($idInf === '' || $iba['id'] === $idInf)) { $uid = (string)$iba['id']; $user = (string)($iba['username'] ?? ''); $fbPg = $pg; break; } }
      if (!$fbPg && $ok && count($jj['data'] ?? []) === 1) $fbPg = $jj['data'][0];
      if ($uid === '' && $idInf !== '') { [$ok, $jj, $m] = igHttp('GET', IG_FB . '/' . $idInf . '?fields=id,username', $t); if ($ok && !empty($jj['id'])) { $uid = (string)$jj['id']; $user = (string)($jj['username'] ?? ''); } }
      if ($uid === '' && $fbPg && !empty($fbPg['access_token']) && igKv($pdo, 'ig_tok') !== '') {
        igKvSet($pdo, 'fb_page_id', (string)$fbPg['id']); igKvSet($pdo, 'fb_page_nome', (string)($fbPg['name'] ?? '')); igKvSet($pdo, 'fb_page_tok', (string)$fbPg['access_token']); igKvSet($pdo, 'soc_init', '');
        return ['ok' => true, 'on' => true, 'usuario' => igKv($pdo, 'ig_user'), 'tipo' => 'BUSINESS', 'fb' => (string)($fbPg['name'] ?? '')];
      }
      if ($uid === '') return ['erro' => 'Token aceito, mas não encontrei a conta do Instagram. Preencha também o número da conta (aparece embaixo de "pscelular" no painel da Meta).' . (!empty($m) ? ' Detalhe: ' . $m : '')];
      $h = curl_init(IG_FB . '/debug_token?input_token=' . rawurlencode($t) . '&access_token=' . rawurlencode($t)); curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]); $dj = json_decode((string)curl_exec($h), true); curl_close($h);
      $exp = (int)($dj['data']['expires_at'] ?? $dj['data']['data_access_expires_at'] ?? 0);
      $j = ['user_id' => $uid, 'username' => $user, 'account_type' => 'BUSINESS'];
      if ($fbPg && !empty($fbPg['access_token'])) { $t = (string)$fbPg['access_token']; $exp = 0; } // token da Página: não expira e serve para o Instagram ligado a ela
      if ($fbPg && !empty($fbPg['access_token'])) { igKvSet($pdo, 'fb_page_id', (string)$fbPg['id']); igKvSet($pdo, 'fb_page_nome', (string)($fbPg['name'] ?? '')); igKvSet($pdo, 'fb_page_tok', (string)$fbPg['access_token']); }
      else { igKvSet($pdo, 'fb_page_id', ''); igKvSet($pdo, 'fb_page_nome', ''); igKvSet($pdo, 'fb_page_tok', ''); }
    } else {
      [$ok, $j, $m] = igHttp('GET', IG_API . '/me?fields=user_id,username,account_type', $t);
      if (!$ok || empty($j['user_id'])) return ['erro' => 'O Instagram não aceitou o token: ' . $m];
    }
    igKvSet($pdo, 'ig_tok', $t); igKvSet($pdo, 'ig_uid', (string)$j['user_id']); igKvSet($pdo, 'ig_user', (string)($j['username'] ?? '')); igKvSet($pdo, 'ig_tokdt', (string)time()); igKvSet($pdo, 'ig_tokexp', (string)$exp);
    igKvSet($pdo, 'ig_base', $base);
    igKvSet($pdo, 'soc_init', '');
  return ['ok' => true, 'on' => true, 'usuario' => (string)($j['username'] ?? ''), 'tipo' => (string)($j['account_type'] ?? ''), 'fb' => igKv($pdo, 'fb_page_nome')];
}
