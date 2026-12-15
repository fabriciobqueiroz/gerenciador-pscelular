<?php
/* GF-NFSE · Gerenciador PS Celular: funções da NFS-e Nacional (carregado pelo api.php). */
if (!defined('NFSE_NS')) {
/* ---------- NFS-e Nacional (Sefin Nacional / ADN) ---------- */
define('NFSE_NS', 'http://www.sped.fazenda.gov.br/nfse');
function nfseUrls(string $amb): array {
  return $amb === 'producao'
    ? ['sefin' => 'https://sefin.nfse.gov.br/SefinNacional', 'adn' => 'https://adn.nfse.gov.br']
    : ['sefin' => 'https://sefin.producaorestrita.nfse.gov.br/SefinNacional', 'adn' => 'https://adn.producaorestrita.nfse.gov.br'];
}
function nfseCertPem(PDO $pdo): array {
  $c = certCarregar($pdo); if (!$c) throw new RuntimeException('Certificado digital não instalado. Envie em Notas fiscais.');
  $x = []; if (!openssl_pkcs12_read($c['pfx'], $x, $c['senha'])) throw new RuntimeException('Não consegui abrir o certificado instalado.');
  $key = openssl_pkey_get_private($x['pkey']); if (!$key) throw new RuntimeException('Chave do certificado inválida.');
  $chain = $x['cert']; foreach (($x['extracerts'] ?? []) as $e) $chain .= "\n" . $e;
  return ['cert' => $x['cert'], 'key' => $x['pkey'], 'chain' => $chain, 'pk' => $key, 'b64' => preg_replace('/-----[^-]+-----|\s+/', '', $x['cert'])];
}
function nfseHttp(PDO $pdo, string $metodo, string $url, ?array $body, string $accept = 'application/json'): array {
  $p = nfseCertPem($pdo); $d = certDir();
  $fc = tempnam($d, 'c'); $fk = tempnam($d, 'k');
  try {
    file_put_contents($fc, $p['chain']); file_put_contents($fk, $p['key']); @chmod($fc, 0600); @chmod($fk, 0600);
    $c = curl_init($url);
    $h = ['Accept: ' . $accept]; $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 20,
      CURLOPT_SSLCERT => $fc, CURLOPT_SSLCERTTYPE => 'PEM', CURLOPT_SSLKEY => $fk, CURLOPT_SSLKEYTYPE => 'PEM', CURLOPT_CUSTOMREQUEST => $metodo];
    if ($body !== null) { $o[CURLOPT_POSTFIELDS] = json_encode($body); $h[] = 'Content-Type: application/json'; }
    $o[CURLOPT_HTTPHEADER] = $h; curl_setopt_array($c, $o);
    $r = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); $err = curl_error($c); curl_close($c);
    if ($r === false) throw new RuntimeException('Sem conexão com o Sistema Nacional: ' . $err);
    return [$code, (string)$r];
  } finally { @unlink($fc); @unlink($fk); }
}
function nfseErros($j): string {
  $L = [];
  foreach ([$j['erros'] ?? null, $j['erro'] ?? null, $j['Erros'] ?? null] as $g) {
    if (!$g) continue; if (isset($g['Codigo']) || isset($g['codigo']) || isset($g['Descricao']) || isset($g['descricao'])) $g = [$g];
    foreach ((array)$g as $e) if (is_array($e)) $L[] = trim(($e['Codigo'] ?? $e['codigo'] ?? '') . ' ' . ($e['Descricao'] ?? $e['descricao'] ?? $e['mensagem'] ?? '') . (isset($e['Complemento']) ? ' (' . $e['Complemento'] . ')' : ''));
  }
  return $L ? implode(' | ', $L) : '';
}
function nfseDps(array $d): DOMDocument {
  $x = new DOMDocument('1.0', 'UTF-8'); $x->preserveWhiteSpace = false; $x->formatOutput = false;
  $root = $x->createElementNS(NFSE_NS, 'DPS'); $root->setAttribute('versao', $d['versao'] ?? '1.01'); $x->appendChild($root);
  $add = function (DOMElement $pai, string $n, $v = null) use ($x) { $e = $x->createElementNS(NFSE_NS, $n); if ($v !== null) $e->appendChild($x->createTextNode((string)$v)); $pai->appendChild($e); return $e; };
  $inf = $add($root, 'infDPS'); $inf->setAttribute('Id', $d['id']);
  foreach (['tpAmb', 'dhEmi', 'verAplic', 'serie', 'nDPS', 'dCompet', 'tpEmit'] as $k) $add($inf, $k, $d[$k]);
  $nova = version_compare($d['versao'] ?? '1.01', '1.02', '>=') || !empty($d['nt009']);
  if ($nova) $add($inf, 'finNFSe', '0'); $add($inf, 'cLocEmi', $d['cLocEmi']);
  $pr = $add($inf, 'prest'); $add($pr, 'CNPJ', $d['prestCNPJ']); if ($d['prestFone']) $add($pr, 'fone', $d['prestFone']); if ($d['prestEmail']) $add($pr, 'email', $d['prestEmail']);
  $rt = $add($pr, 'regTrib'); $add($rt, 'opSimpNac', '3'); $add($rt, 'regApTribSN', '1'); $add($rt, 'regEspTrib', '0');
  if ($d['tomaDoc'] !== '') { $to = $add($inf, 'toma'); $add($to, strlen($d['tomaDoc']) === 14 ? 'CNPJ' : 'CPF', $d['tomaDoc']); $add($to, 'xNome', $d['tomaNome']);
    if ($d['tomaFone']) $add($to, 'fone', $d['tomaFone']); if ($d['tomaEmail']) $add($to, 'email', $d['tomaEmail']); }
  if (version_compare($d['versao'] ?? '1.01', '1.02', '>=')) $add($inf, 'indDest', '0');
  $sv = $add($inf, 'serv'); $lp = $add($sv, 'locPrest'); $add($lp, 'cLocPrestacao', $d['cLocEmi']);
  $cs = $add($sv, 'cServ'); $add($cs, 'cTribNac', $d['cTribNac']);
  if ($nova) { if ($d['cNBS']) $add($cs, 'cNBS', $d['cNBS']); $add($cs, 'xDescServ', $d['desc']); }
  else { $add($cs, 'xDescServ', $d['desc']); if ($d['cNBS']) $add($cs, 'cNBS', $d['cNBS']); }
  $va = $add($inf, 'valores'); $vp = $add($va, 'vServPrest'); $add($vp, 'vServ', number_format($d['valor'], 2, '.', ''));
  $tr = $add($va, 'trib'); $tm = $add($tr, 'tribMun'); $add($tm, 'tribISSQN', '1'); $add($tm, 'tpRetISSQN', '1');
  $tt = $add($tr, 'totTrib'); $add($tt, 'pTotTribSN', number_format($d['pSN'], 2, '.', ''));
  return $x;
}
function nfseAssinar(DOMDocument $x, array $p): string {
  $DS = 'http://www.w3.org/2000/09/xmldsig#'; $C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';
  $inf = $x->getElementsByTagNameNS(NFSE_NS, 'infDPS')->item(0); $root = $x->documentElement;
  $dig = base64_encode(hash('sha1', $inf->C14N(false, false), true));
  $sig = $x->createElementNS($DS, 'Signature'); $root->appendChild($sig);
  $a = function (DOMElement $pai, string $n, ?string $v = null) use ($x, $DS) { $e = $x->createElementNS($DS, $n); if ($v !== null) $e->appendChild($x->createTextNode($v)); $pai->appendChild($e); return $e; };
  $si = $a($sig, 'SignedInfo'); $a($si, 'CanonicalizationMethod')->setAttribute('Algorithm', $C14N);
  $a($si, 'SignatureMethod')->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#rsa-sha1');
  $rf = $a($si, 'Reference'); $rf->setAttribute('URI', '#' . $inf->getAttribute('Id'));
  $ts = $a($rf, 'Transforms'); $a($ts, 'Transform')->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#enveloped-signature'); $a($ts, 'Transform')->setAttribute('Algorithm', $C14N);
  $a($rf, 'DigestMethod')->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#sha1'); $a($rf, 'DigestValue', $dig);
  if (!openssl_sign($si->C14N(false, false), $sv, $p['pk'], OPENSSL_ALGO_SHA1)) throw new RuntimeException('Falha ao assinar a DPS.');
  $a($sig, 'SignatureValue', base64_encode($sv)); $ki = $a($sig, 'KeyInfo'); $xd = $a($ki, 'X509Data'); $a($xd, 'X509Certificate', $p['b64']);
  return $x->saveXML();
}
}
