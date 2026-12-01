<?php
/* GF-WH — Webhook do WhatsApp (Meta Cloud API): recebe mensagens e status de entrega. Não precisa editar. */
declare(strict_types=1);
require __DIR__ . '/config.php';
function gf_wh_verify(): string { return defined('WA_VERIFY_TOKEN') && WA_VERIFY_TOKEN !== '' ? (string)WA_VERIFY_TOKEN : substr(hash('sha256', DB_PASS . '|gf-webhook|' . DB_NAME), 0, 32); }

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  $mode = (string)($_GET['hub_mode'] ?? ''); $tok = (string)($_GET['hub_verify_token'] ?? '');
  if ($mode === 'subscribe' && hash_equals(gf_wh_verify(), $tok)) { header('Content-Type: text/plain'); echo preg_replace('/[^0-9A-Za-z_-]/', '', (string)($_GET['hub_challenge'] ?? '')); exit; }
  http_response_code(403); echo 'forbidden'; exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
$raw = (string)file_get_contents('php://input');
if (strlen($raw) > 2000000) { http_response_code(413); exit; }
if (defined('WA_APP_SECRET') && WA_APP_SECRET !== '') {
  $sig = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
  if (!hash_equals('sha256=' . hash_hmac('sha256', $raw, (string)WA_APP_SECRET), $sig)) { http_response_code(401); exit; }
}
$j = json_decode($raw, true);
if (!is_array($j)) { http_response_code(400); exit; }
try {
  $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $pdo->exec('CREATE TABLE IF NOT EXISTS gf_wa_in (id BIGINT AUTO_INCREMENT PRIMARY KEY, recebido DATETIME NOT NULL, tipo VARCHAR(40) NOT NULL, numero VARCHAR(32) NULL, payload MEDIUMTEXT NOT NULL, KEY (recebido)) DEFAULT CHARSET=utf8mb4');
  $st = $pdo->prepare('INSERT INTO gf_wa_in (recebido, tipo, numero, payload) VALUES (NOW(), ?, ?, ?)');
  foreach ((array)($j['entry'] ?? []) as $en) foreach ((array)($en['changes'] ?? []) as $ch) {
    $f = (string)($ch['field'] ?? 'desconhecido'); $v = (array)($ch['value'] ?? []);
    $num = (string)($v['messages'][0]['from'] ?? $v['statuses'][0]['recipient_id'] ?? '');
    $st->execute([substr($f, 0, 40), $num !== '' ? substr($num, 0, 32) : null, json_encode($ch, JSON_UNESCAPED_UNICODE)]);
  }
} catch (Throwable $e) { /* responde 200 mesmo assim para a Meta não reenviar sem parar */ }
http_response_code(200); echo 'ok';
