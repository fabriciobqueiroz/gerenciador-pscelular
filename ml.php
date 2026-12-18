<?php
// GF-MLLOGIN — retorno do login do Mercado Livre. Troca o código pelo acesso (renovado sozinho) e busca as compras.
require __DIR__ . '/config.php';
require __DIR__ . '/ml_lib.php';
header('Content-Type: text/html; charset=utf-8');
function fim(string $msg, bool $ok): void {
  echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Mercado Livre</title><body style="font-family:system-ui,sans-serif;max-width:560px;margin:12vh auto;padding:0 20px;text-align:center">'
    . '<h2>' . ($ok ? '✅ Mercado Livre conectado' : 'Não foi possível conectar') . '</h2><p>' . htmlspecialchars($msg) . '</p><p><a href="./#rastreios" style="display:inline-block;background:#E3001B;color:#fff;padding:12px 20px;border-radius:10px;text-decoration:none">Voltar ao sistema</a></p></body>';
  exit;
}
try { $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
catch (Throwable $e) { fim('Erro no banco de dados.', false); }
$st = explode('|', mlKv($pdo, 'ml_state')); mlKvSet($pdo, 'ml_state', '');
if (count($st) !== 3 || (int)$st[1] < time() || !hash_equals($st[0], (string)($_GET['state'] ?? ''))) fim('O link de conexão expirou. Volte ao sistema e clique em "Conectar Mercado Livre" de novo.', false);
if (!empty($_GET['error'])) fim('O Mercado Livre recusou: ' . (string)($_GET['error_description'] ?? $_GET['error']), false);
$code = (string)($_GET['code'] ?? ''); if ($code === '') fim('Código ausente.', false);
[$c, $j] = mlHttp('POST', ML_API . '/oauth/token', '', ['grant_type' => 'authorization_code', 'client_id' => mlKv($pdo, 'ml_app'), 'client_secret' => mlKv($pdo, 'ml_seg'), 'code' => $code, 'redirect_uri' => mlKv($pdo, 'ml_redir'), 'code_verifier' => $st[2]]);
if (empty($j['access_token'])) fim('O Mercado Livre não liberou o acesso: ' . mlErro($j, $c) . '. Confira o ID e a chave secreta do aplicativo.', false);
mlGuardaTok($pdo, $j); mlKvSet($pdo, 'ml_erro', '');
if (empty($j['refresh_token'])) mlKvSet($pdo, 'ml_erro', 'Conectado, mas sem renovação automática: no aplicativo do Mercado Livre, ligue a permissão "offline_access" (acesso offline) e conecte de novo.');
[$c, $u] = mlHttp('GET', ML_API . '/users/me', (string)$j['access_token']);
if (!empty($u['id'])) { mlKvSet($pdo, 'ml_uid', (string)$u['id']); mlKvSet($pdo, 'ml_user', (string)($u['nickname'] ?? '')); }
$r = mlSync($pdo);
if (!empty($r['erro'])) fim('Conta ' . mlKv($pdo, 'ml_user') . ' conectada, mas a busca das compras falhou: ' . $r['erro'], false);
fim('Conta ' . mlKv($pdo, 'ml_user') . ' conectada. ' . ($r['novos'] ? $r['novos'] . ' compra(s) a caminho foram adicionadas em Peças a caminho.' : 'Nenhuma compra a caminho agora; as próximas aparecem sozinhas.') . ' O status é atualizado a cada 30 minutos.', true);
