/* GF-ORCPDF — gera o PDF do orçamento (usado no sistema e no link do cliente). Depende de jspdf.min.js. */
(function () {
  'use strict';
  var BASE = (document.currentScript && document.currentScript.src) ? document.currentScript.src.replace(/[^\/]*$/, '') : '/';
  function carregaLib() {
    if (window.jspdf && window.jspdf.jsPDF) return Promise.resolve(window.jspdf.jsPDF);
    return new Promise(function (ok, erro) {
      var s = document.createElement('script'); s.src = BASE + 'jspdf.min.js?v=252';
      s.onload = function () { window.jspdf ? ok(window.jspdf.jsPDF) : erro(new Error('PDF indisponível')); };
      s.onerror = function () { erro(new Error('Não foi possível carregar o gerador de PDF')); };
      document.head.appendChild(s);
    });
  }
  // converte qualquer imagem (webp, svg, png) para PNG em data URL, com o tamanho natural
  function imgPng(src) {
    return new Promise(function (ok) {
      if (!src) return ok(null);
      var im = new Image(); im.crossOrigin = 'anonymous';
      im.onload = function () {
        try {
          var w = im.naturalWidth || 600, h = im.naturalHeight || 150, k = Math.min(1, 900 / w), c = document.createElement('canvas');
          c.width = Math.round(w * k); c.height = Math.round(h * k);
          var x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(im, 0, 0, c.width, c.height);
          ok({ url: c.toDataURL('image/jpeg', 0.92), w: c.width, h: c.height });
        } catch (e) { ok(null); }
      };
      im.onerror = function () { ok(null); };
      im.src = src;
    });
  }
  var money = function (v) { return 'R$ ' + (Math.round((+v || 0) * 100) / 100).toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.'); };
  var fdate = function (s) { s = String(s || '').slice(0, 10); return /^\d{4}-\d{2}-\d{2}$/.test(s) ? s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + s.slice(0, 4) : ''; };
  var RED = [227, 0, 27], INK = [29, 29, 31], MUTE = [110, 116, 126], LINE = [222, 225, 230], SOFT = [246, 247, 249];

  /* d = { emp:{nome,razao,cnpj,endereco,cidade,telefone,email}, logo, num, data, validade, cliente:{nome,doc,telefone},
          aparelho, imei, defeito, laudo, linhas:[{desc,qtd,preco,tipo}], desconto, total, garantia, prazo, obs, link } */
  async function gerar(d) {
    var jsPDF = await carregaLib(), logo = await imgPng(d.logo);
    var doc = new jsPDF({ unit: 'mm', format: 'a4' }), W = 210, M = 16, y = 16, R = W - M;
    doc.setProperties({ title: 'Orçamento ' + (d.num || ''), author: (d.emp && d.emp.nome) || '' });
    var txt = function (t, x, yy, o) { doc.text(String(t == null ? '' : t), x, yy, o || {}); };
    var cor = function (c) { doc.setTextColor(c[0], c[1], c[2]); };
    var fonte = function (st, sz) { doc.setFont('helvetica', st); doc.setFontSize(sz); };
    var quebra = function (need) { if (y + need > 280) { rodape(); doc.addPage(); y = 18; } };
    function rodape() {
      var e = d.emp || {}; doc.setDrawColor(LINE[0], LINE[1], LINE[2]); doc.setLineWidth(0.3); doc.line(M, 284, R, 284);
      fonte('normal', 7.5); cor(MUTE);
      txt([e.razao || e.nome, e.cnpj ? 'CNPJ ' + e.cnpj : ''].filter(Boolean).join(' · '), M, 289);
      txt([[e.endereco, e.cidade].filter(Boolean).join(' – '), e.telefone].filter(Boolean).join(' · '), M, 293);
      txt('Página ' + doc.getNumberOfPages(), R, 293, { align: 'right' });
    }
    // cabeçalho
    if (logo) { var lh = 15, lw = Math.min(70, lh * logo.w / logo.h); doc.addImage(logo.url, 'JPEG', M, y - 2, lw, lw * logo.h / logo.w); }
    else { fonte('bold', 16); cor(INK); txt((d.emp && d.emp.nome) || 'Orçamento', M, y + 6); }
    fonte('bold', 20); cor(INK); txt('ORÇAMENTO', R, y + 3, { align: 'right' });
    fonte('normal', 9.5); cor(MUTE);
    txt('Nº ' + (d.num || '—') + '   ·   Emitido em ' + (fdate(d.data) || '—'), R, y + 9, { align: 'right' });
    if (d.validade) { fonte('bold', 9.5); cor(RED); txt('Válido até ' + fdate(d.validade), R, y + 14, { align: 'right' }); }
    y += 20; doc.setFillColor(RED[0], RED[1], RED[2]); doc.rect(M, y, R - M, 1.1, 'F'); y += 7;
    // cliente e aparelho
    var col = (R - M - 6) / 2, bx = function (x, t, rows) {
      var h = 9 + rows.length * 5.2; doc.setFillColor(SOFT[0], SOFT[1], SOFT[2]); doc.roundedRect(x, y, col, h, 2, 2, 'F');
      fonte('bold', 8); cor(MUTE); txt(t.toUpperCase(), x + 4, y + 5.5);
      rows.forEach(function (r, i) { fonte(i ? 'normal' : 'bold', i ? 9 : 10.5); cor(i ? MUTE : INK); txt(doc.splitTextToSize(r, col - 8)[0], x + 4, y + 11 + i * 5.2); });
      return h;
    };
    var c = d.cliente || {};
    var h1 = bx(M, 'Cliente', [c.nome || 'Cliente', c.telefone ? 'Telefone ' + c.telefone : '', c.doc ? 'CPF/CNPJ ' + c.doc : ''].filter(Boolean));
    var h2 = bx(M + col + 6, 'Aparelho', [d.aparelho || '—', d.imei ? 'IMEI/série ' + d.imei : ''].filter(Boolean));
    y += Math.max(h1, h2) + 6;
    // defeito / diagnóstico
    [['Defeito relatado', d.defeito], ['Diagnóstico', d.laudo]].forEach(function (p) {
      if (!p[1]) return; var L = doc.splitTextToSize(String(p[1]), R - M); quebra(8 + L.length * 4.6);
      fonte('bold', 8); cor(MUTE); txt(p[0].toUpperCase(), M, y); y += 4.8; fonte('normal', 10); cor(INK); doc.text(L, M, y); y += L.length * 4.6 + 3;
    });
    // itens
    y += 2; quebra(20);
    var cQ = R - 58, cU = R - 30;
    doc.setFillColor(INK[0], INK[1], INK[2]); doc.rect(M, y, R - M, 8, 'F'); fonte('bold', 8.5); doc.setTextColor(255, 255, 255);
    txt('DESCRIÇÃO', M + 3, y + 5.3); txt('QTD', cQ, y + 5.3, { align: 'right' }); txt('VALOR UN.', cU, y + 5.3, { align: 'right' }); txt('TOTAL', R - 3, y + 5.3, { align: 'right' }); y += 8;
    var sub = 0;
    (d.linhas || []).forEach(function (l, i) {
      var q = +l.qtd || 1, p = +l.preco || 0, t = q * p; sub += t;
      var D = doc.splitTextToSize(String(l.desc || ''), cQ - M - 18), h = Math.max(8, D.length * 4.4 + 3.6); quebra(h);
      if (i % 2) { doc.setFillColor(SOFT[0], SOFT[1], SOFT[2]); doc.rect(M, y, R - M, h, 'F'); }
      fonte('normal', 9.5); cor(INK); doc.text(D, M + 3, y + 5.2);
      if (l.tipo) { fonte('normal', 7); cor(MUTE); }
      fonte('normal', 9.5); cor(INK); txt(String(q).replace('.', ','), cQ, y + 5.2, { align: 'right' }); txt(money(p), cU, y + 5.2, { align: 'right' });
      fonte('bold', 9.5); txt(money(t), R - 3, y + 5.2, { align: 'right' }); y += h;
    });
    doc.setDrawColor(LINE[0], LINE[1], LINE[2]); doc.line(M, y, R, y); y += 6;
    // totais
    quebra(26); var tx = R - 70;
    var desc = +d.desconto || 0, tot = d.total != null ? +d.total : Math.max(0, sub - desc);
    if (desc > 0) { fonte('normal', 9.5); cor(MUTE); txt('Subtotal', tx, y); txt(money(sub), R - 3, y, { align: 'right' }); y += 5.5; txt('Desconto', tx, y); txt('- ' + money(desc), R - 3, y, { align: 'right' }); y += 4; }
    doc.setFillColor(RED[0], RED[1], RED[2]); doc.roundedRect(tx - 4, y, R - tx + 4, 12, 2, 2, 'F');
    fonte('bold', 10); doc.setTextColor(255, 255, 255); txt('TOTAL', tx, y + 7.8); fonte('bold', 14); txt(money(tot), R - 3, y + 8.2, { align: 'right' }); y += 20;
    // condições
    var cond = [];
    if (d.garantia) cond.push('Garantia: ' + d.garantia + ' dias para o serviço e as peças trocadas.');
    if (d.prazo) cond.push('Previsão de entrega: ' + fdate(d.prazo) + ' (após a aprovação).');
    if (d.validade) cond.push('Este orçamento é válido até ' + fdate(d.validade) + '.');
    if (d.obs) cond = cond.concat(String(d.obs).split(/\n+/));
    if (cond.length) {
      quebra(10 + cond.length * 5); fonte('bold', 8); cor(MUTE); txt('CONDIÇÕES', M, y); y += 5;
      fonte('normal', 9.5); cor(INK); cond.forEach(function (t) { var L = doc.splitTextToSize('•  ' + t, R - M); quebra(L.length * 4.6); doc.text(L, M, y); y += L.length * 4.6 + 0.8; });
      y += 3;
    }
    // aprovação online
    if (d.link) {
      quebra(22); doc.setDrawColor(RED[0], RED[1], RED[2]); doc.setLineWidth(0.5); doc.roundedRect(M, y, R - M, 18, 2, 2, 'S');
      fonte('bold', 10.5); cor(INK); txt('Aprove pelo celular', M + 5, y + 7);
      fonte('normal', 9); cor(MUTE); txt('Abra o link para ver o orçamento, aprovar com sua assinatura e acompanhar o conserto:', M + 5, y + 12);
      fonte('bold', 9); cor(RED); doc.textWithLink(d.link, M + 5, y + 16, { url: d.link }); y += 24;
    }
    rodape();
    return doc;
  }
  window.gfOrcPdf = {
    gerar: gerar,
    baixar: async function (d) { var doc = await gerar(d); doc.save('Orcamento-' + String(d.num || '').replace(/[^\w-]/g, '') + '.pdf'); return doc; },
    blob: async function (d) { var doc = await gerar(d); return doc.output('blob'); }
  };
})();
