<?php
/* GF-NFCE · Gerenciador PS Celular: NFC-e modelo 65 (Sefaz-SP), carregado pelo api.php. */
if (!defined('NFE_NS')) {
define('NFE_NS', 'http://www.portalfiscal.inf.br/nfe');

function nfceUrls(string $amb): array {
  return $amb === 'producao'
    ? ['aut' => 'https://nfce.fazenda.sp.gov.br/ws/NFeAutorizacao4.asmx', 'status' => 'https://nfce.fazenda.sp.gov.br/ws/NFeStatusServico4.asmx',
       'cons' => 'https://nfce.fazenda.sp.gov.br/ws/NFeConsultaProtocolo4.asmx', 'qr' => 'https://www.nfce.fazenda.sp.gov.br/qrcode', 'urlChave' => 'https://www.nfce.fazenda.sp.gov.br/NFCeConsultaPublica', 'qrv' => 200]
    : ['aut' => 'https://homologacao.nfce.fazenda.sp.gov.br/ws/NFeAutorizacao4.asmx', 'status' => 'https://homologacao.nfce.fazenda.sp.gov.br/ws/NFeStatusServico4.asmx',
       'cons' => 'https://homologacao.nfce.fazenda.sp.gov.br/ws/NFeConsultaProtocolo4.asmx', 'qr' => 'https://www.homologacao.nfce.fazenda.sp.gov.br/qrcode', 'urlChave' => 'https://www.homologacao.nfce.fazenda.sp.gov.br/NFCeConsultaPublica', 'qrv' => 300];
}

/* NF-e modelo 55 (Sefaz-SP) */
function nfeUrls(string $amb): array {
  $b = $amb === 'producao' ? 'https://nfe.fazenda.sp.gov.br/ws/' : 'https://homologacao.nfe.fazenda.sp.gov.br/ws/';
  return ['aut' => $b . 'nfeautorizacao4.asmx', 'status' => $b . 'nfestatusservico4.asmx', 'cons' => $b . 'nfeconsultaprotocolo4.asmx', 'cad' => $b . 'cadconsultacadastro4.asmx'];
}

/* Consulta o cadastro de contribuintes do ICMS (Sefaz-SP) pelo CNPJ. Devolve ['ie'=>..., 'sit'=>..., 'nome'=>...] ou [] se não for contribuinte. */
function nfeConsCad(PDO $pdo, string $cnpj, string $uf = 'SP'): array {
  $corpo = '<ConsCad xmlns="http://www.portalfiscal.inf.br/nfe" versao="2.00"><infCons><xServ>CONS-CAD</xServ><UF>' . $uf . '</UF><CNPJ>' . $cnpj . '</CNPJ></infCons></ConsCad>';
  [$code, $r] = nfceSoap($pdo, nfeUrls('producao')['cad'], 'CadConsultaCadastro4', 'consultaCadastro', $corpo);
  $d = new DOMDocument(); if (!@$d->loadXML($r)) throw new RuntimeException('Resposta inválida do cadastro da Sefaz (HTTP ' . $code . ')');
  $cs = ($q = $d->getElementsByTagName('cStat')->item(0)) ? trim($q->textContent) : '';
  if ($cs === '259') return [];
  if ($cs !== '111' && $cs !== '112') { $mo = ($q = $d->getElementsByTagName('xMotivo')->item(0)) ? trim($q->textContent) : ''; throw new RuntimeException('Cadastro da Sefaz: ' . $cs . ' ' . $mo); }
  $best = null;
  foreach ($d->getElementsByTagName('infCad') as $ic) { $g = fn($t) => ($e = $ic->getElementsByTagName($t)->item(0)) ? trim($e->textContent) : '';
    $it = ['ie' => $g('IE'), 'sit' => $g('cSit'), 'nome' => $g('xNome')]; if ($it['ie'] === '' ) continue; if (!$best || ($it['sit'] === '1' && $best['sit'] !== '1')) $best = $it; }
  return $best ?: [];
}

function nfceDV(string $c43): string {
  $s = 0; $p = 2;
  for ($i = strlen($c43) - 1; $i >= 0; $i--) { $s += (int)$c43[$i] * $p; $p = $p === 9 ? 2 : $p + 1; }
  $r = $s % 11; return (string)(($r === 0 || $r === 1) ? 0 : 11 - $r);
}

/* Cadeia ICP-Brasil: a Sefaz-SP usa certificado de servidor ICP-Brasil, que não vem no pacote padrão do servidor.
   Baixa uma vez o pacote oficial do ITI (por HTTPS verificado) e junta com as autoridades padrão. */
function icpCaFile(): string {
  $f = certDir() . '/cacert-icp.pem';
  if (is_file($f) && filesize($f) > 5000 && filemtime($f) > time() - 180 * 86400) return $f;
  if (!class_exists('ZipArchive')) throw new RuntimeException('O servidor não tem a extensão Zip do PHP para baixar a cadeia ICP-Brasil.');
  $url = 'https://acraiz.icpbrasil.gov.br/credenciadas/CertificadosAC-ICP-Brasil/ACcompactado.zip';
  $c = curl_init($url); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'Mozilla/5.0 (PS Celular Gerenciador)']);
  $zip = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); $err = curl_error($c); curl_close($c);
  if ($zip === false || $code !== 200 || substr($zip, 0, 2) !== 'PK') throw new RuntimeException('Não consegui baixar a cadeia ICP-Brasil do ITI (' . ($err ?: 'HTTP ' . $code) . ').');
  $tmp = tempnam(certDir(), 'z'); file_put_contents($tmp, $zip); $pem = ''; $n = 0;
  $z = new ZipArchive(); if ($z->open($tmp) === true) {
    for ($i = 0; $i < $z->numFiles; $i++) { $b = $z->getFromIndex($i); if (!$b) continue;
      if (strpos($b, '-----BEGIN CERTIFICATE-----') !== false) { if (preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $b, $m)) foreach ($m[0] as $one) { $pem .= $one . "\n"; $n++; } }
      else { $p = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($b), 64, "\n") . "-----END CERTIFICATE-----\n"; if (@openssl_x509_read($p)) { $pem .= $p; $n++; } } }
    $z->close(); }
  @unlink($tmp);
  if ($n < 3) throw new RuntimeException('O pacote da cadeia ICP-Brasil veio vazio.');
  $sys = ''; $loc = function_exists('openssl_get_cert_locations') ? openssl_get_cert_locations() : [];
  foreach ([ini_get('curl.cainfo'), ini_get('openssl.cafile'), $loc['default_cert_file'] ?? '', '/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt'] as $cand) if ($cand && is_readable($cand)) { $sys = (string)file_get_contents($cand); break; }
  file_put_contents($f, $sys . "\n" . $pem); @chmod($f, 0644);
  return $f;
}

function nfceSoap(PDO $pdo, string $url, string $op, string $metodo, string $corpo): array {
  $env = '<?xml version="1.0" encoding="utf-8"?><soap12:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:soap12="http://www.w3.org/2003/05/soap-envelope"><soap12:Body><nfeDadosMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/' . $op . '">' . $corpo . '</nfeDadosMsg></soap12:Body></soap12:Envelope>';
  $p = nfseCertPem($pdo); $d = certDir(); $fc = tempnam($d, 'c'); $fk = tempnam($d, 'k');
  try {
    file_put_contents($fc, $p['chain']); file_put_contents($fk, $p['key']); @chmod($fc, 0600); @chmod($fk, 0600);
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $env, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 20,
      CURLOPT_SSLCERT => $fc, CURLOPT_SSLCERTTYPE => 'PEM', CURLOPT_SSLKEY => $fk, CURLOPT_SSLKEYTYPE => 'PEM', CURLOPT_CAINFO => icpCaFile(),
      CURLOPT_HTTPHEADER => ['Content-Type: application/soap+xml; charset=utf-8; action="http://www.portalfiscal.inf.br/nfe/wsdl/' . $op . '/' . $metodo . '"']]);
    $r = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); $err = curl_error($c); curl_close($c);
    if ($r === false) throw new RuntimeException('Sem conexão com a Sefaz: ' . $err);
    return [$code, (string)$r];
  } finally { @unlink($fc); @unlink($fk); }
}

function nfceTag(DOMDocument $x, string $resp, string $tag): string {
  $d = new DOMDocument(); if (!@$d->loadXML($resp)) return ''; $e = $d->getElementsByTagName($tag)->item(0); return $e ? trim($e->textContent) : '';
}

/* Monta a NFC-e (sem assinatura). $d: dados já validados. */
function nfceMonta(array $d): DOMDocument {
  $x = new DOMDocument('1.0', 'UTF-8'); $x->preserveWhiteSpace = false; $x->formatOutput = false;
  $nfe = $x->createElementNS(NFE_NS, 'NFe'); $x->appendChild($nfe);
  $add = function (DOMElement $pai, string $n, $v = null) use ($x) { $e = $x->createElementNS(NFE_NS, $n); if ($v !== null) $e->appendChild($x->createTextNode((string)$v)); $pai->appendChild($e); return $e; };
  $m = fn($v) => number_format((float)$v, 2, '.', '');
  $inf = $add($nfe, 'infNFe'); $inf->setAttribute('versao', '4.00'); $inf->setAttribute('Id', 'NFe' . $d['chave']);
  $ide = $add($inf, 'ide');
  $mod = (string)($d['mod'] ?? '65'); $n55 = $mod === '55';
  foreach (['cUF' => '35', 'cNF' => $d['cNF'], 'natOp' => 'VENDA', 'mod' => $mod, 'serie' => $d['serie'], 'nNF' => $d['nNF'], 'dhEmi' => $d['dhEmi'], 'tpNF' => '1', 'idDest' => '1',
    'cMunFG' => $d['cMun'], 'tpImp' => $n55 ? '1' : '4', 'tpEmis' => '1', 'cDV' => substr($d['chave'], -1), 'tpAmb' => $d['tpAmb'], 'finNFe' => '1', 'indFinal' => '1', 'indPres' => '1', 'procEmi' => '0', 'verProc' => 'PSCelular-GF1'] as $k => $v) $add($ide, $k, $v);
  $em = $add($inf, 'emit'); $add($em, 'CNPJ', $d['cnpj']); $add($em, 'xNome', $d['xNome']); if ($d['xFant']) $add($em, 'xFant', $d['xFant']);
  $en = $add($em, 'enderEmit'); foreach (['xLgr' => $d['xLgr'], 'nro' => $d['nro'], 'xBairro' => $d['xBairro'], 'cMun' => $d['cMun'], 'xMun' => $d['xMun'], 'UF' => 'SP', 'CEP' => $d['cep'], 'cPais' => '1058', 'xPais' => 'BRASIL'] as $k => $v) $add($en, $k, $v);
  if ($d['fone']) $add($en, 'fone', $d['fone']);
  $add($em, 'IE', $d['ie']); $add($em, 'CRT', '1');
  if ($d['destDoc'] !== '') { $de = $add($inf, 'dest'); $add($de, strlen($d['destDoc']) === 14 ? 'CNPJ' : 'CPF', $d['destDoc']);
    $add($de, 'xNome', $d['tpAmb'] === '2' ? 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL' : $d['destNome']);
    if ($n55) { $ed = $add($de, 'enderDest'); $E = $d['destEnd'];
      $add($ed, 'xLgr', $E['xLgr']); $add($ed, 'nro', $E['nro']); if ($E['xCpl'] !== '') $add($ed, 'xCpl', $E['xCpl']);
      foreach (['xBairro' => $E['xBairro'], 'cMun' => $E['cMun'], 'xMun' => $E['xMun'], 'UF' => $E['UF'], 'CEP' => $E['CEP'], 'cPais' => '1058', 'xPais' => 'BRASIL'] as $k => $v) $add($ed, $k, $v);
      if ($E['fone'] !== '') $add($ed, 'fone', $E['fone']);
      $add($de, 'indIEDest', $d['destIndIE']); if ($d['destIndIE'] === '1') $add($de, 'IE', $d['destIE']);
      if (!empty($d['destEmail'])) $add($de, 'email', $d['destEmail']);
    } else $add($de, 'indIEDest', '9'); }
  $tot = 0.0; $desc = 0.0;
  foreach ($d['itens'] as $i => $it) {
    $det = $add($inf, 'det'); $det->setAttribute('nItem', (string)($i + 1));
    $pr = $add($det, 'prod'); $vp = round($it['qtd'] * $it['vUn'], 2); $tot += $vp; $desc += $it['desc'];
    $nome = ($i === 0 && $d['tpAmb'] === '2' && !$n55) ? 'NOTA FISCAL EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL' : $it['xProd'];
    foreach (['cProd' => $it['cProd'], 'cEAN' => $it['ean'] ?: 'SEM GTIN', 'xProd' => $nome, 'NCM' => $it['ncm']] as $k => $v) $add($pr, $k, $v);
    if (!empty($it['cest'])) $add($pr, 'CEST', $it['cest']);
    foreach (['CFOP' => $it['cfop'], 'uCom' => 'UN', 'qCom' => number_format($it['qtd'], 4, '.', ''), 'vUnCom' => number_format($it['vUn'], 2, '.', ''), 'vProd' => $m($vp),
      'cEANTrib' => $it['ean'] ?: 'SEM GTIN', 'uTrib' => 'UN', 'qTrib' => number_format($it['qtd'], 4, '.', ''), 'vUnTrib' => number_format($it['vUn'], 2, '.', '')] as $k => $v) $add($pr, $k, $v);
    if ($it['desc'] > 0) $add($pr, 'vDesc', $m($it['desc']));
    $add($pr, 'indTot', '1');
    $im = $add($det, 'imposto'); if ($d['pTrib'] > 0) $add($im, 'vTotTrib', $m(($vp - $it['desc']) * $d['pTrib'] / 100));
    $ic = $add($im, 'ICMS'); $sn = $add($ic, 'ICMSSN102'); $add($sn, 'orig', '0'); $add($sn, 'CSOSN', '102');
    $pi = $add($add($im, 'PIS'), 'PISOutr'); foreach (['CST' => '49', 'vBC' => '0.00', 'pPIS' => '0.0000', 'vPIS' => '0.00'] as $k => $v) $add($pi, $k, $v);
    $co = $add($add($im, 'COFINS'), 'COFINSOutr'); foreach (['CST' => '49', 'vBC' => '0.00', 'pCOFINS' => '0.0000', 'vCOFINS' => '0.00'] as $k => $v) $add($co, $k, $v);
  }
  $vNF = round($tot - $desc, 2);
  $t = $add($add($inf, 'total'), 'ICMSTot');
  foreach (['vBC' => 0, 'vICMS' => 0, 'vICMSDeson' => 0, 'vFCP' => 0, 'vBCST' => 0, 'vST' => 0, 'vFCPST' => 0, 'vFCPSTRet' => 0, 'vProd' => $tot, 'vFrete' => 0, 'vSeg' => 0, 'vDesc' => $desc,
    'vII' => 0, 'vIPI' => 0, 'vIPIDevol' => 0, 'vPIS' => 0, 'vCOFINS' => 0, 'vOutro' => 0, 'vNF' => $vNF] as $k => $v) $add($t, $k, $m($v));
  if ($d['pTrib'] > 0) $add($t, 'vTotTrib', $m($vNF * $d['pTrib'] / 100));
  $tr = $add($inf, 'transp'); $add($tr, 'modFrete', '9');
  $pg = $add($inf, 'pag'); $soma = 0.0;
  foreach ($d['pags'] as $p) { $dp = $add($pg, 'detPag'); $add($dp, 'indPag', '0'); $add($dp, 'tPag', $p['tPag']); $add($dp, 'vPag', $m($p['v'])); $soma += $p['v'];
    if (in_array($p['tPag'], ['03', '04', '17'], true)) { $cd = $add($dp, 'card'); $add($cd, 'tpIntegra', '2'); } }
  if ($soma - $vNF > 0.004) $add($pg, 'vTroco', $m($soma - $vNF));
  if ($d['infCpl']) { $ia = $add($inf, 'infAdic'); $add($ia, 'infCpl', $d['infCpl']); }
  $rt = $add($inf, 'infRespTec'); $add($rt, 'CNPJ', $d['cnpj']); $add($rt, 'xContato', $d['xNome']); $add($rt, 'email', $d['email'] ?: 'contato@pscelular.com.br'); $add($rt, 'fone', $d['fone'] ?: '1733530880');
  return $x;
}

/* Assina o infNFe e acrescenta o infNFeSupl (QR Code). */
function nfceAssina(DOMDocument $x, array $p, array $urls, string $tpAmb, string $csc = '', string $cscId = ''): string {
  $DS = 'http://www.w3.org/2000/09/xmldsig#'; $C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';
  $nfe = $x->documentElement; $inf = $x->getElementsByTagNameNS(NFE_NS, 'infNFe')->item(0); $chave = substr($inf->getAttribute('Id'), 3);
  if (empty($urls['qr'])) goto assinar;
  $url = $urls['qr'] . '?p=';
  if ($urls['qrv'] >= 300) $qr = $url . $chave . '|3|' . $tpAmb;
  else { if ($csc === '' || $cscId === '') throw new RuntimeException('Falta o CSC e o ID do CSC para a NFC-e de produção.'); $seq = $chave . '|2|' . $tpAmb . '|' . (int)$cscId; $qr = $url . $seq . '|' . strtoupper(sha1($seq . $csc)); }
  $sup = $x->createElementNS(NFE_NS, 'infNFeSupl'); $q = $x->createElementNS(NFE_NS, 'qrCode'); $q->appendChild($x->createTextNode($qr)); $sup->appendChild($q);
  $u = $x->createElementNS(NFE_NS, 'urlChave'); $u->appendChild($x->createTextNode($urls['urlChave'])); $sup->appendChild($u); $nfe->appendChild($sup);
  assinar:
  $dig = base64_encode(hash('sha1', $inf->C14N(false, false), true));
  $sig = $x->createElementNS($DS, 'Signature'); $nfe->appendChild($sig);
  $a = function (DOMElement $pai, string $n, ?string $v = null) use ($x, $DS) { $e = $x->createElementNS($DS, $n); if ($v !== null) $e->appendChild($x->createTextNode($v)); $pai->appendChild($e); return $e; };
  $si = $a($sig, 'SignedInfo'); $a($si, 'CanonicalizationMethod')->setAttribute('Algorithm', $C14N);
  $a($si, 'SignatureMethod')->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#rsa-sha1');
  $rf = $a($si, 'Reference'); $rf->setAttribute('URI', '#' . $inf->getAttribute('Id'));
  $ts = $a($rf, 'Transforms'); $a($ts, 'Transform')->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#enveloped-signature'); $a($ts, 'Transform')->setAttribute('Algorithm', $C14N);
  $a($rf, 'DigestMethod')->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#sha1'); $a($rf, 'DigestValue', $dig);
  if (!openssl_sign($si->C14N(false, false), $sv, $p['pk'], OPENSSL_ALGO_SHA1)) throw new RuntimeException('Falha ao assinar a NFC-e.');
  $a($sig, 'SignatureValue', base64_encode($sv)); $ki = $a($sig, 'KeyInfo'); $xd = $a($ki, 'X509Data'); $a($xd, 'X509Certificate', $p['b64']);
  $s = $x->saveXML($x->documentElement);
  return $s;
}
}
