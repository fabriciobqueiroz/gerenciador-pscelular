<?php
// GF-BKPLIB — backup automático diário: cópia compactada fora da pasta pública (14 dias + 1 por mês) e envio por e-mail.

function bkKv(PDO $pdo, string $k): string {
  try { $s = $pdo->prepare('SELECT v FROM gf_kv WHERE k = ?'); $s->execute([$k]); $r = $s->fetch(PDO::FETCH_ASSOC); return $r ? (string)$r['v'] : ''; } catch (Throwable $e) { return ''; }
}
function bkKvSet(PDO $pdo, string $k, string $v): void {
  $pdo->exec('CREATE TABLE IF NOT EXISTS gf_kv (k VARCHAR(64) PRIMARY KEY, v TEXT NOT NULL) DEFAULT CHARSET=utf8mb4');
  $pdo->prepare('INSERT INTO gf_kv (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]);
}
function bkDir(): string {
  foreach ([dirname(__DIR__) . '/gf_backups', __DIR__ . '/_backups'] as $d) {
    if (!is_dir($d)) @mkdir($d, 0700, true);
    if (is_dir($d) && is_writable($d)) {
      if (strpos($d, __DIR__) === 0 && !is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n");
      return $d;
    }
  }
  return '';
}
function bkAgora(): DateTime { return new DateTime('now', new DateTimeZone('America/Sao_Paulo')); }

// Monta o mesmo formato do botão "Baixar backup" do sistema (restaura pela tela Empresa e backup)
function bkJson(PDO $pdo): array {
  $out = ['app' => 'gerenciador', 'data' => gmdate('Y-m-d\TH:i:s\Z'), 'cfg' => new stdClass()]; $n = 0;
  $s = $pdo->query('SELECT col, id, data FROM gf_docs WHERE deleted = 0');
  while ($r = $s->fetch(PDO::FETCH_ASSOC)) {
    $d = json_decode($r['data'], true); if (!is_array($d)) continue;
    if ($r['col'] === 'config') { if ($r['id'] === 'empresa') $out['cfg'] = $d; continue; }
    $out[$r['col']][] = ['id' => $r['id']] + $d; $n++;
  }
  return [json_encode($out, JSON_UNESCAPED_UNICODE), $n];
}

function bkFazer(PDO $pdo, bool $enviar = true): array {
  @set_time_limit(180); @ini_set('memory_limit', '512M');
  $dir = bkDir(); if ($dir === '') { bkKvSet($pdo, 'bkp_erro', 'Sem pasta com permissão de escrita no servidor'); return [false, 'Sem pasta para salvar o backup']; }
  [$json, $n] = bkJson($pdo);
  $dia = bkAgora()->format('Y-m-d'); $base = 'backup-' . $dia;
  if (class_exists('ZipArchive')) {
    $arq = $dir . '/' . $base . '.zip'; $z = new ZipArchive();
    if ($z->open($arq, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) return [false, 'Não consegui criar o arquivo'];
    $z->addFromString($base . '.json', $json); $z->close(); $mime = 'application/zip';
  } else { $arq = $dir . '/' . $base . '.json.gz'; file_put_contents($arq, gzencode($json, 9)); $mime = 'application/gzip'; }
  @chmod($arq, 0600);
  // rotação: 14 mais recentes + o primeiro de cada mês nos últimos 6 meses
  $fs = glob($dir . '/backup-*.{zip,json.gz}', GLOB_BRACE) ?: []; rsort($fs); $manter = array_slice($fs, 0, 14); $mes = [];
  foreach ($fs as $f) { if (preg_match('/backup-(\d{4}-\d{2})-\d{2}/', basename($f), $m) && count($mes) < 6) $mes[$m[1]] = $f; }
  foreach ($fs as $f) if (!in_array($f, $manter, true) && !in_array($f, $mes, true)) @unlink($f);
  $tam = filesize($arq);
  bkKvSet($pdo, 'bkp_dia', $dia); bkKvSet($pdo, 'bkp_last', gmdate('Y-m-d\TH:i:s\Z')); bkKvSet($pdo, 'bkp_tam', (string)$tam); bkKvSet($pdo, 'bkp_n', (string)$n); bkKvSet($pdo, 'bkp_erro', '');
  $mail = '';
  $para = bkKv($pdo, 'bkp_email');
  if ($enviar && $para !== '' && filter_var($para, FILTER_VALIDATE_EMAIL)) {
    if ($tam > 18 * 1024 * 1024) $mail = 'Arquivo grande demais para e-mail (' . round($tam / 1048576, 1) . ' MB); ficou só no servidor.';
    else {
      $host = preg_replace('/^www\./', '', (string)($_SERVER['HTTP_HOST'] ?? 'pscelular.com.br')); if (!preg_match('/^[a-z0-9.\-]+$/i', $host) || strpos($host, '.') === false) $host = 'pscelular.com.br';
      $dom = preg_replace('/^sistema\./', '', $host);
      $b = 'gf' . bin2hex(random_bytes(8)); $dd = bkAgora()->format('d/m/Y');
      $assunto = '=?UTF-8?B?' . base64_encode('Backup do sistema PS Celular - ' . $dd) . '?=';
      $h = "From: Sistema PS Celular <sistema@{$dom}>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"{$b}\"";
      $corpo = "--{$b}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n"
        . "Backup automático do sistema da loja em {$dd}.\r\n{$n} registros (clientes, O.S., vendas, estoque, financeiro...).\r\n\r\n"
        . "Guarde este e-mail. Para restaurar: Empresa e backup > Importar arquivo (descompacte o .zip antes e escolha o .json).\r\n"
        . "Este arquivo tem dados de clientes: não encaminhe para outras pessoas.\r\n\r\n"
        . "--{$b}\r\nContent-Type: {$mime}; name=\"" . basename($arq) . "\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"" . basename($arq) . "\"\r\n\r\n"
        . chunk_split(base64_encode(file_get_contents($arq))) . "--{$b}--";
      $ok = @mail($para, $assunto, $corpo, $h, '-fsistema@' . $dom);
      $mail = $ok ? 'Enviado para ' . $para : 'O servidor não conseguiu enviar o e-mail';
    }
  }
  bkKvSet($pdo, 'bkp_mail', $mail);
  return [true, 'Backup de ' . $n . ' registros salvo (' . round($tam / 1024) . ' KB)' . ($mail !== '' ? '. ' . $mail : '')];
}

// Roda 1x por dia, na primeira atividade do sistema depois das 7h (ou quando forçado)
function bkpTick(PDO $pdo, bool $forcar = false): void {
  try {
    $a = bkAgora(); if (!$forcar && ((int)$a->format('G') < 7 || bkKv($pdo, 'bkp_dia') === $a->format('Y-m-d'))) return;
    $l = $pdo->query("SELECT GET_LOCK('gf_bkp', 0) AS l")->fetch(PDO::FETCH_ASSOC); if (!$l || (int)$l['l'] !== 1) return;
    if ($forcar || bkKv($pdo, 'bkp_dia') !== $a->format('Y-m-d')) {
      try { bkFazer($pdo); } catch (Throwable $e) { bkKvSet($pdo, 'bkp_dia', $a->format('Y-m-d')); bkKvSet($pdo, 'bkp_erro', $e->getMessage()); }
    }
    $pdo->query("SELECT RELEASE_LOCK('gf_bkp')");
  } catch (Throwable $e) {}
}
