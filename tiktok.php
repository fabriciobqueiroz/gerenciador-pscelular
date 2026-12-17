<?php
// GF-TIKTOK — retorno do login do TikTok (OAuth). Guarda o acesso no servidor e volta para o sistema.
require __DIR__ . '/config.php';
require __DIR__ . '/ig_lib.php';
header('Content-Type: text/html; charset=utf-8');
function fim(string $msg, bool $ok): void {
  echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>TikTok</title><body style="font-family:system-ui,sans-serif;max-width:520px;margin:12vh auto;padding:0 20px;text-align:center">'
    . '<h2>' . ($ok ? '✅ TikTok conectado' : 'Não foi possível conectar') . '</h2><p>' . htmlspecialchars($msg) . '</p><p><a href="./#instagram" style="display:inline-block;background:#E3001B;color:#fff;padding:12px 20px;border-radius:10px;text-decoration:none">Voltar ao sistema</a></p></body>';
  exit;
}
try { $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
catch (Throwable $e) { fim('Erro no banco de dados.', false); }
$st = explode('|', igKv($pdo, 'tt_state')); igKvSet($pdo, 'tt_state', '');
if (count($st) !== 2 || (int)$st[1] < time() || !hash_equals($st[0], (string)($_GET['state'] ?? ''))) fim('O link de conexão expirou. Volte ao sistema e clique em "Conectar TikTok" de novo.', false);
if (!empty($_GET['error'])) fim('O TikTok recusou: ' . (string)($_GET['error_description'] ?? $_GET['error']), false);
$code = (string)($_GET['code'] ?? ''); if ($code === '') fim('Código ausente.', false);
[$c, $j] = ttHttp('https://open.tiktokapis.com/v2/oauth/token/', ['client_key' => igKv($pdo, 'tt_ck'), 'client_secret' => igKv($pdo, 'tt_cs'), 'code' => $code, 'grant_type' => 'authorization_code', 'redirect_uri' => igKv($pdo, 'tt_redir')], '', true);
if (empty($j['access_token'])) fim('O TikTok não liberou o acesso: ' . (string)($j['error_description'] ?? $j['error'] ?? ('HTTP ' . $c)) . '. Confira o Client Key, o Client Secret e o Redirect URI.', false);
igKvSet($pdo, 'tt_tok', (string)$j['access_token']); igKvSet($pdo, 'tt_rtok', (string)($j['refresh_token'] ?? '')); igKvSet($pdo, 'tt_exp', (string)(time() + (int)($j['expires_in'] ?? 86400))); igKvSet($pdo, 'tt_open', (string)($j['open_id'] ?? ''));
$h = curl_init('https://open.tiktokapis.com/v2/user/info/?fields=display_name,username'); curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $j['access_token']]]);
$u = json_decode((string)curl_exec($h), true); curl_close($h);
$nome = (string)($u['data']['user']['username'] ?? $u['data']['user']['display_name'] ?? ''); igKvSet($pdo, 'tt_user', $nome);
fim('Conta ' . ($nome !== '' ? '@' . $nome . ' ' : '') . 'conectada. Os posts aprovados podem ser enviados aos rascunhos do TikTok.', true);
