/*!
 * barcode128.js — Banam Khata offline Code 128 (B/C) SVG encoder. No dependencies, no CDN.
 * Usage: Barcode128.svg('2001000123459', {height: 48, module: 1.6, text: true})  → SVG markup string
 *        Barcode128.render(element, value, opts)                                → replaces innerHTML
 *        Barcode128.encode(value) → array of symbol values (start … checksum, stop)
 */
(function (root) {
  'use strict';
  // Code 128 bar/space width patterns, symbol values 0..106 (106 = STOP, 7 elements / 13 modules)
  var P = ['212222','222122','222221','121223','121322','131222','122213','122312','132212','221213',
    '221312','231212','112232','122132','122231','113222','123122','123221','223211','221132',
    '221231','213212','223112','312131','311222','321122','321221','312212','322112','322211',
    '212123','212321','232121','111323','131123','131321','112313','132113','132311','211313',
    '231113','231311','112133','112331','132131','113123','113321','133121','313121','211331',
    '231131','213113','213311','213131','311123','311321','331121','312113','312311','332111',
    '314111','221411','431111','111224','111422','121124','121421','141122','141221','112214',
    '112412','122114','122411','142112','142211','241211','221114','413111','241112','134111',
    '111242','121142','121241','114212','124112','124211','411212','421112','421211','212141',
    '214121','412121','111143','111341','131141','114113','114311','411113','411311','113141',
    '114131','311141','411131','211412','211214','211232','2331112'];
  var START_B = 104, START_C = 105, CODE_B = 100, CODE_C = 99, STOP = 106;

  function isDigits(s) { return /^[0-9]+$/.test(s); }

  /** Symbol values (incl. start, checksum and stop). Code C for digit runs, Code B otherwise. */
  function encode(value) {
    var s = String(value == null ? '' : value);
    if (!s.length) throw new Error('Barcode128: empty value');
    for (var k = 0; k < s.length; k++) {
      var cc = s.charCodeAt(k);
      if (cc < 32 || cc > 126) throw new Error('Barcode128: unsupported character');
    }
    var out = [], i = 0, set;
    var runC = function (from) { var j = from; while (j < s.length && /[0-9]/.test(s[j])) j++; return j - from; };
    if (runC(0) >= 4 && (runC(0) === s.length || runC(0) >= 4)) {
      set = 'C'; out.push(START_C);
      if (runC(0) % 2 === 1) { set = 'B'; out[0] = START_B; }   // odd leading run: one digit in B first
    } else { set = 'B'; out.push(START_B); }
    while (i < s.length) {
      var r = runC(i);
      if (set === 'B' && r >= 4 && (r % 2 === 0)) { out.push(CODE_C); set = 'C'; }
      if (set === 'C') {
        if (r >= 2) { out.push(parseInt(s.substr(i, 2), 10)); i += 2; continue; }
        out.push(CODE_B); set = 'B';
      }
      out.push(s.charCodeAt(i) - 32); i++;
    }
    var sum = out[0];
    for (var p = 1; p < out.length; p++) sum += out[p] * p;
    out.push(sum % 103);
    out.push(STOP);
    return out;
  }

  /** Module widths (bar, space, bar, …) for the whole symbol. */
  function widths(value) {
    var w = [];
    encode(value).forEach(function (v) { P[v].split('').forEach(function (d) { w.push(+d); }); });
    return w;
  }

  function esc(t) { return String(t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  function svg(value, opts) {
    opts = opts || {};
    var m = opts.module || 1.6, h = opts.height || 50, quiet = 10 * m, showText = opts.text !== false;
    var fs = opts.fontSize || 11, w = widths(value), x = quiet, rects = '';
    for (var i = 0; i < w.length; i++) {
      var ww = w[i] * m;
      if (i % 2 === 0) rects += '<rect x="' + x.toFixed(2) + '" y="0" width="' + ww.toFixed(2) + '" height="' + h + '"/>';
      x += ww;
    }
    var total = x + quiet, th = showText ? fs + 4 : 0;
    return '<svg xmlns="http://www.w3.org/2000/svg" class="code128" viewBox="0 0 ' + total.toFixed(2) + ' ' + (h + th) +
      '" width="' + total.toFixed(2) + '" height="' + (h + th) + '" role="img" aria-label="Barcode ' + esc(value) + '" shape-rendering="crispEdges">' +
      '<rect width="100%" height="100%" fill="#fff"/><g fill="#000">' + rects + '</g>' +
      (showText ? '<text x="' + (total / 2).toFixed(2) + '" y="' + (h + fs + 1) + '" text-anchor="middle" font-family="monospace" font-size="' + fs + '" fill="#000">' + esc(value) + '</text>' : '') +
      '</svg>';
  }

  function render(el, value, opts) {
    if (!el) return false;
    try { el.innerHTML = value ? svg(value, opts) : ''; return true; }
    catch (e) { el.innerHTML = '<span class="text-danger small">' + esc(e.message) + '</span>'; return false; }
  }

  root.Barcode128 = { encode: encode, widths: widths, svg: svg, render: render, patterns: P };
})(typeof window !== 'undefined' ? window : globalThis);
