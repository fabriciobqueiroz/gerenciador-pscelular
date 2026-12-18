<?php
// GF-IGCRON — agendador do Instagram. Use no cPanel → Cron Jobs (a cada 5 minutos):
//   php -q /caminho/do/sistema/ig-cron.php
// ou pela web: https://seu-sistema/ig-cron.php?k=CHAVE (a chave aparece em Marketing → Instagram → Conexão)
require __DIR__ . '/config.php';
require __DIR__ . '/ig_lib.php';
if (is_file(__DIR__ . '/bkp_lib.php')) require __DIR__ . '/bkp_lib.php';
header('Content-Type: text/plain; charset=utf-8');
try { $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
catch (Throwable $e) { http_response_code(500); exit("db\n"); }
if (PHP_SAPI !== 'cli') { $k = igKv($pdo, 'ig_cronk'); if ($k === '' || !hash_equals($k, (string)($_GET['k'] ?? ''))) { http_response_code(403); exit("chave\n"); } }
igTick($pdo, true);
if (function_exists('bkpTick')) bkpTick($pdo);
if (is_file(__DIR__ . '/ml_lib.php')) { require __DIR__ . '/ml_lib.php'; mlTick($pdo); }
echo "ok\n";
