<?php
// GF-FBLOGIN — retorno do login do Facebook (Página + Instagram). Troca o código por um token que nunca expira e conecta.
require __DIR__ . '/config.php';
require __DIR__ . '/ig_lib.php';
header('Content-Type: text/html; charset=utf-8');
function fim(string $msg, bool $ok): void {
  echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Facebook e Instagram</title><body style="font-family:system-ui,sans-serif;max-width:560px;margin:12vh auto;padding:0 20px;text-align:center">'
    . '<h2>' . ($ok ? '✅ Conectado' : 'Não foi possível conectar') . '</h2><p>' . htmlspecialchars($msg) . '</p><p><a href="./#instagram" style="display:inline-block;background:#E3001B;color:#fff;padding:12px 20px;border-radius:10px;text-decoration:none">Voltar ao sistema</a></p></body>';
  exit;
}
try { $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
catch (Throwable $e) { fim('Erro no banco de dados.', false); }
$st = explode('|', igKv($pdo, 'fb_state')); igKvSet($pdo, 'fb_state', '');
if (count($st) !== 2 || (int)$st[1] < time() || !hash_equals($st[0], (string)($_GET['state'] ?? ''))) fim('O link de conexão expirou. Volte ao sistema e clique em "Conectar Facebook e Instagram" de novo.', false);
if (!empty($_GET['error'])) fim('O Facebook recusou: ' . (string)($_GET['error_description'] ?? $_GET['error_reason'] ?? $_GET['error']), false);
$code = (string)($_GET['code'] ?? ''); if ($code === '') fim('Código ausente.', false);
$h = curl_init(IG_FB . '/oauth/access_token?' . http_build_query(['client_id' => FB_APP_ID, 'client_secret' => igKv($pdo, 'fb_app_secret'), 'redirect_uri' => igKv($pdo, 'fb_redir'), 'code' => $code]));
curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]); $j = json_decode((string)curl_exec($h), true); curl_close($h);
if (empty($j['access_token'])) fim('O Facebook não liberou o acesso: ' . (string)($j['error']['message'] ?? 'resposta inválida') . '. Confira a chave secreta do app.', false);
$tok = (string)$j['access_token'];
$h = curl_init(IG_FB . '/oauth/access_token?' . http_build_query(['grant_type' => 'fb_exchange_token', 'client_id' => FB_APP_ID, 'client_secret' => igKv($pdo, 'fb_app_secret'), 'fb_exchange_token' => $tok]));
curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]); $jl = json_decode((string)curl_exec($h), true); curl_close($h);
if (!empty($jl['access_token'])) $tok = (string)$jl['access_token'];
$j['access_token'] = $tok;
$base = rtrim(dirname(igKv($pdo, 'fb_redir')), '/');
$r = igConectar($pdo, (string)$j['access_token'], '', $base);
if (!empty($r['erro'])) fim($r['erro'], false);
fim('Instagram @' . $r['usuario'] . ($r['fb'] !== '' ? ' e Página do Facebook "' . $r['fb'] . '"' : ' (a Página do Facebook não veio: na tela do Facebook, marque a Página PS Celular)') . ' conectados. O acesso não expira.', true);
