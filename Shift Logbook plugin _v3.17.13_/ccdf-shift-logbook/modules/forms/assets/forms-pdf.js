/* CCDF Forms: the filled PDF, shared by the 📑 Forms tab and Admin Panel > 📑 Forms.
   - fill(): writes the answers onto the form's own PDF (pdf-lib) and removes its fields, buttons and scripts.
   - render(): draws PDF pages as pictures (pdf.js), so preview and print work also where the browser's PDF viewer
     is turned off.
   window.CCDF_FM_PDF = { fill, fillSet, render, template, fmtDate, b64, full, measurer } */
(() => {
  'use strict';
  const loaders = {};
  function script(url, global) {
    if (window[global]) return Promise.resolve(window[global]);
    if (!loaders[url]) {
      loaders[url] = new Promise((resolve, reject) => {
        const s = document.createElement('script');
        s.src = url; s.async = true;
        s.onload = () => (window[global] ? resolve(window[global]) : reject(new Error('a PDF library did not load.')));
        s.onerror = () => { delete loaders[url]; reject(new Error('a PDF library could not be loaded. Check the connection.')); };
        document.head.appendChild(s);
      });
    }
    return loaders[url];
  }

  const tplCache = {};
  async function template(url) {
    if (!tplCache[url]) {
      tplCache[url] = fetch(url, { credentials: 'same-origin' }).then(async (r) => {
        if (!r.ok) throw new Error('the blank form could not be loaded (' + r.status + ')');
        return new Uint8Array(await r.arrayBuffer());
      }).catch((e) => { delete tplCache[url]; throw e; });
    }
    return tplCache[url];
  }

  function b64(bytes) {
    let bin = '';
    for (let i = 0; i < bytes.length; i += 0x8000) bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
    return btoa(bin);
  }
  /** Text the standard PDF font can print. */
  const safe = (s) => String(s || '').replace(/[\u2018\u2019]/g, "'").replace(/[\u201C\u201D]/g, '"').replace(/[\u2013\u2014]/g, '-').replace(/\u2026/g, '...')
    .replace(/\t/g, ' ').replace(/[^\n\x20-\x7E\xA0-\xFF]/g, '?');
  function fmtDate(ymd, fmt) {
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(ymd || '');
    if (!m) return ymd || '';
    const t = { yyyy: m[1], yy: m[1].slice(2), mm: m[2], m: String(+m[2]), dd: m[3], d: String(+m[3]) };
    return (fmt || 'mm/dd/yyyy').replace(/yyyy|yy|mm|m|dd|d/gi, (k) => t[k.toLowerCase()] ?? k);
  }
  /** What a field prints. */
  function printed(f, values) {
    const v = values[f.id];
    if (!f.show && f.type !== 'fixed') return f.value || '';
    if (f.type === 'date') return fmtDate(v, f.datefmt);
    return v == null ? '' : String(v);
  }

  const MIN_READ = 7.5;   // smaller than this, a box counts as full

  /** Lines of `text` at size s that fit in maxW (width(t, s) measures). Words longer than a line are broken. */
  function wrapText(text, s, maxW, width) {
    const out = [];
    out.ends = new Set();   // indexes of lines that end a paragraph
    String(text).split('\n').forEach((para) => {
      let line = '';
      para.split(/(\s+)/).forEach((word) => {
        if (!word) return;
        const tryL = line + word;
        if (width(tryL.trimEnd(), s) <= maxW || !line.trim()) {
          if (width(tryL.trim(), s) > maxW && !line.trim()) {
            let chunk = '';
            for (const ch of word) { if (width(chunk + ch, s) > maxW) { out.push(chunk); chunk = ''; } chunk += ch; }
            line = chunk;
          } else line = tryL;
        } else { out.push(line.trimEnd()); line = word.trimStart(); }
      });
      out.push(line.trimEnd());
      out.ends.add(out.length - 1);
    });
    while (out.length && !out[out.length - 1].trim()) out.pop();
    return out;
  }

  /** The rows of a box with ruled lines: [[top, bottom], ...] and the usual row height, or null. */
  function ruledSlots(f) {
    const [, y, , hgt] = f.rect;
    if ((f.rules || []).length < 2) return null;
    const b = [y + hgt].concat(f.rules, [y]).sort((p, q) => q - p);
    const edges = [];
    b.forEach((v) => { if (!edges.length || edges[edges.length - 1] - v > 3) edges.push(v); });
    let slots = [];
    for (let i = 0; i + 1 < edges.length; i++) if (edges[i] - edges[i + 1] >= 6) slots.push([edges[i], edges[i + 1]]);
    const hs = slots.map((sl) => sl[0] - sl[1]).sort((p, q) => p - q);
    const rowH = hs.length ? hs[Math.floor(hs.length / 2)] : 0;
    slots = slots.filter((sl) => sl[0] - sl[1] >= rowH * 0.6);
    // Lines found only at the box's own edges (no writing lines inside) make one tall "row": not a ruled box.
    if (slots.length < 2 || rowH > 30) return null;
    return { slots, rowH };
  }

  /** The text of lines[from...] again, with its paragraph breaks (to wrap it anew on a wider page). */
  const restOf = (lines, from) => lines.slice(from).map((ln, i) => ln + (lines.ends.has(from + i) ? '\n' : ' ')).join('').trim();

  /**
   * A box that keeps its print size (one that runs on to a continuation page): { size, cap (lines it holds),
   * lines, fits, rowY(i), x }.
   */
  function fixedPlan(f, text, width) {
    const [x, y, w, hgt] = f.rect, pad = 2, maxW = w - pad * 2;
    const base = Math.min(f.size || 10, 10);
    const r = ruledSlots(f);
    if (r) {
      const size = Math.min(base, r.rowH * 0.8);
      const lines = wrapText(text, size, maxW, width);
      return { size, cap: r.slots.length, lines, fits: lines.length <= r.slots.length, x: x + pad,
        rowY: (i) => r.slots[i][1] + Math.max(1.6, (r.slots[i][0] - r.slots[i][1] - size * 0.72) / 2) };
    }
    const size = base, lh = size * 1.18, cap = Math.max(1, Math.floor((hgt - pad) / lh));
    const lines = wrapText(text, size, maxW, width);
    return { size, cap, lines, fits: lines.length <= cap, x: x + pad, rowY: (i) => y + hgt - pad - size * 0.85 - i * lh };
  }

  /**
   * How a several-lines box is written. cont = the rest may go on a continuation page.
   * Returns { size, rows: [{ text, y }], rest: (text for the continuation page), fits }.
   */
  function areaPlan(f, text, width, cont) {
    const [x, y, w, hgt] = f.rect, pad = 2, maxW = w - pad * 2;
    const base = Math.min(f.size || 10, 10);
    const r = ruledSlots(f);
    if (r) {
      const top = Math.min(base, r.rowH * 0.8);
      const slotY = (i, s) => r.slots[i][1] + Math.max(1.6, (r.slots[i][0] - r.slots[i][1] - s * 0.72) / 2);
      const place = (lines, s) => lines.map((ln, i) => ({ text: ln, y: slotY(i, s) }));
      const atTop = wrapText(text, top, maxW, width);
      if (cont && atTop.length > r.slots.length) {
        const keep = Math.max(0, r.slots.length - 1);
        return { size: top, rows: place(atTop.slice(0, keep), top), note: [{ text: '(continued on page {P})', y: slotY(r.slots.length - 1, top) }], rest: restOf(atTop, keep), fits: false, x: x + pad };
      }
      for (let s = top; s >= 6; s -= 0.5) {
        const ls = s === top ? atTop : wrapText(text, s, maxW, width);
        if (ls.length <= r.slots.length) return { size: s, rows: place(ls, s), rest: '', fits: s >= Math.min(top, MIN_READ), x: x + pad };
      }
      // Does not fit even small: fall through to the box layout.
    }
    if (cont) {
      const lh = base * 1.18, cap = Math.max(1, Math.floor((hgt - pad) / lh));
      const ls = wrapText(text, base, maxW, width);
      if (ls.length > cap) {
        const keep = Math.max(0, cap - 1);
        const rowY = (i) => y + hgt - pad - base * 0.85 - i * lh;
        return { size: base, rows: ls.slice(0, keep).map((t, i) => ({ text: t, y: rowY(i) })), note: [{ text: '(continued on page {P})', y: rowY(keep) }], rest: restOf(ls, keep), fits: false, x: x + pad };
      }
    }
    let size = base, lines = [];
    for (; size >= 5; size -= 0.5) { lines = wrapText(text, size, maxW, width); if (lines.length * size * 1.18 <= hgt - pad) break; }
    if (size < 5) size = 5;
    const lh = size * 1.18, max = Math.max(1, Math.floor((hgt - pad) / lh));
    const fits = lines.length <= max && size >= Math.min(base, MIN_READ);
    if (lines.length > max) { lines = lines.slice(0, max); lines[max - 1] = lines[max - 1].replace(/.{0,3}$/, '...'); }
    return { size, rows: lines.map((t, i) => ({ text: t, y: y + hgt - pad - size * 0.85 - i * lh })), rest: '', fits, x: x + pad };
  }

  /**
   * The filled PDF. opts: { lib (pdf-lib URL), template (bytes), fields, values, title, cont (ids of boxes that go on
   * to a continuation page), draw (field => bool, optional: which fields to write; default all) }. Returns Uint8Array.
   */
  async function fill(opts) {
    const L = await script(opts.lib, 'PDFLib');
    const doc = await L.PDFDocument.load(opts.template, { ignoreEncryption: true, updateMetadata: false });
    const ctx = doc.context, N = (n) => L.PDFName.of(n);
    // A plain, printable page: no form fields, buttons or scripts.
    doc.catalog.delete(N('AcroForm'));
    doc.catalog.delete(N('OpenAction'));
    const names = doc.catalog.lookup(N('Names'));
    if (names instanceof L.PDFDict) names.delete(N('JavaScript'));
    const pages = doc.getPages();
    pages.forEach((p) => {
      p.node.delete(N('AA'));
      const annots = p.node.Annots();
      if (!annots) return;
      const keep = [];
      for (let k = 0; k < annots.size(); k++) {
        const ref = annots.get(k), d = ctx.lookup(ref);
        const st = d instanceof L.PDFDict ? d.get(N('Subtype')) : null;
        if (!(st && String(st) === '/Widget')) keep.push(ref);
      }
      if (keep.length) p.node.set(N('Annots'), ctx.obj(keep)); else p.node.delete(N('Annots'));
    });
    const font = await doc.embedFont(L.StandardFonts.Helvetica);
    const black = L.rgb(0, 0, 0);
    const width = (t, s) => font.widthOfTextAtSize(t, s);
    const cont = new Set(opts.cont || []);
    const fixed = new Set(opts.fixed || []);
    const more = [];   // { f, plan, page } boxes that continue on a later page
    opts.fields.forEach((f) => {
      if (opts.draw && !opts.draw(f)) return;
      const page = pages[f.page];
      if (!page) return;
      const [x, y, w, hgt] = f.rect;
      const text = safe(printed(f, opts.values));
      if (f.type === 'checkbox') {
        if (text === '1') {
          const s = Math.min(w, hgt) * 0.95;
          page.drawText('X', { x: x + (w - width('X', s)) / 2, y: y + (hgt - s * 0.72) / 2, size: s, font, color: black });
        }
        return;
      }
      if (!text.trim()) return;
      const pad = 2;
      if (fixed.has(f.id)) {
        const fp = fixedPlan(f, text, width);
        if (fp.fits) {
          fp.lines.forEach((ln, i) => page.drawText(ln, { x: fp.x, y: fp.rowY(i), size: fp.size, font, color: black }));
          return;
        }
        // More than the box holds at its print size (e.g. a character count set too high): never cut words off.
        const plan = areaPlan(f, text, width, false);
        plan.rows.forEach((rw) => page.drawText(rw.text, { x: plan.x, y: rw.y, size: plan.size, font, color: black }));
        return;
      }
      if (f.type === 'textarea' || text.includes('\n') || (f.type === 'text' && hgt >= 30)) {   // tall one-line fields too: from the top
        const plan = areaPlan(f, text, width, cont.has(f.id));
        plan.rows.forEach((r) => page.drawText(r.text, { x: plan.x, y: r.y, size: plan.size, font, color: black }));
        if (plan.rest) more.push({ f, plan, page });
        return;
      }
      let size = Math.min(f.size || 10, Math.max(5, hgt * 0.78), 11);
      while (size > 5 && width(text, size) > w - pad * 2) size -= 0.25;
      let t = text;
      while (t.length > 1 && width(t, size) > w - pad * 2) t = t.slice(0, -1);
      const tw = width(t, size);
      const tx = f.align === 'c' ? x + (w - tw) / 2 : (f.align === 'r' ? x + w - pad - tw : x + pad);
      page.drawText(t, { x: tx, y: y + (hgt - size * 0.7) / 2, size, font, color: black });
    });
    if (more.length) await continuation(doc, L, font, more, opts.title || '');
    if (opts.title) doc.setTitle(opts.title);
    doc.setProducer('CCDF Shift Logbook');
    return doc.save();
  }

  /** Continuation pages ("5-1C Incident Statement - Page 2"): the rest of each full box, on ruled lines. */
  async function continuation(doc, L, font, more, title) {
    const bold = await doc.embedFont(L.StandardFonts.HelveticaBold);
    const [pw, ph] = (() => { const s = doc.getPage(0).getSize(); return [s.width || 612, s.height || 792]; })();
    const black = L.rgb(0, 0, 0), grey = L.rgb(0.6, 0.6, 0.6);
    const M = 54, size = 11, lh = 20, maxW = pw - M * 2;
    const width = (t, s) => font.widthOfTextAtSize(t, s);
    let page = null, yy = 0, n = doc.getPageCount();
    const newPage = () => {
      page = doc.addPage([pw, ph]);
      n += 1;
      const head = safe(((title ? title + ' - ' : '') + 'Page ' + n));
      const hs = 14;
      page.drawText(head, { x: (pw - bold.widthOfTextAtSize(head, hs)) / 2, y: ph - M, size: hs, font: bold, color: black });
      page.drawText('Continuation page', { x: (pw - width('Continuation page', 9)) / 2, y: ph - M - 14, size: 9, font, color: grey });
      yy = ph - M - 44;
      return n;
    };
    more.forEach((m) => {
      if (!page || yy < M + lh * 3) newPage();
      const first = n;
      // The note left in the box points to this page.
      m.plan.note.forEach((r) => m.page.drawText(safe(r.text.replace('{P}', String(first))), { x: m.plan.x, y: r.y, size: m.plan.size, font, color: black }));
      const label = safe('Continued: ' + (m.f.label || m.f.name || ''));
      page.drawText(label, { x: M, y: yy, size: 11, font: bold, color: black });
      yy -= lh;
      const lines = wrapText(m.plan.rest, size, maxW, width);
      lines.forEach((ln) => {
        if (yy < M + 20) newPage();
        page.drawText(ln, { x: M, y: yy, size, font, color: black });
        page.drawLine({ start: { x: M, y: yy - 4 }, end: { x: pw - M, y: yy - 4 }, thickness: 0.5, color: grey });
        yy -= lh;
      });
      yy -= lh;
    });
  }

  /** Several-lines boxes whose text no longer fits at a readable size: [field ids]. */
  let measureFont = null;
  async function full(opts) {
    const L = await script(opts.lib, 'PDFLib');
    if (!measureFont) measureFont = (async () => { const d = await L.PDFDocument.create(); return d.embedFont(L.StandardFonts.Helvetica); })();
    const font = await measureFont;
    const width = (t, s) => font.widthOfTextAtSize(t, s);
    return opts.fields.filter((f) => f.type === 'textarea' && f.show).filter((f) => {
      const text = safe(printed(f, opts.values));
      if (!text.trim()) return false;
      if (f.maxlen > 0 && text.length >= f.maxlen) return true;
      return !areaPlan(f, text, width, false).fits;
    }).map((f) => f.id);
  }

  /**
   * For boxes that keep their size: measure(f, text) → { fits, cap, used } and split(f, text) → [what fits, the rest].
   * Resolves once the font is ready; then both answer at once (while the user types).
   */
  async function measurer(lib) {
    const L = await script(lib, 'PDFLib');
    if (!measureFont) measureFont = (async () => { const d = await L.PDFDocument.create(); return d.embedFont(L.StandardFonts.Helvetica); })();
    const font = await measureFont;
    const width = (t, s) => font.widthOfTextAtSize(t, s);
    return {
      measure(f, text) { const p = fixedPlan(f, safe(text), width); return { fits: p.fits, cap: p.cap, used: p.lines.length }; },
      split(f, text) {
        const t = String(text || '');
        if (fixedPlan(f, safe(t), width).fits) return [t, ''];
        // The longest start of the text that fits, ending at a word break when there is one.
        let lo = 0, hi = t.length;
        while (lo < hi) { const mid = Math.ceil((lo + hi) / 2); if (fixedPlan(f, safe(t.slice(0, mid)), width).fits) lo = mid; else hi = mid - 1; }
        let cut = lo;
        const ws = t.slice(0, lo).search(/\s\S*$/);
        if (ws > 0 && lo < t.length && !/\s/.test(t[lo])) cut = ws;
        return [t.slice(0, cut).replace(/\s+$/, ''), t.slice(cut).replace(/^[ \t]+/, '')];
      },
    };
  }

  /** The form and its continuation pages as one PDF. opts: { lib, title, main: {fill opts}, pages: [{fill opts}] }. */
  async function fillSet(opts) {
    const main = await fill(Object.assign({ lib: opts.lib, title: opts.title }, opts.main));
    if (!opts.pages || !opts.pages.length) return main;
    const L = await script(opts.lib, 'PDFLib');
    const doc = await L.PDFDocument.load(main, { updateMetadata: false });
    for (const pg of opts.pages) {
      const bytes = await fill(Object.assign({ lib: opts.lib }, pg));
      const src = await L.PDFDocument.load(bytes, { updateMetadata: false });
      const copied = await doc.copyPages(src, src.getPageIndices());
      copied.forEach((p) => doc.addPage(p));
    }
    if (opts.title) doc.setTitle(opts.title);
    doc.setProducer('CCDF Shift Logbook');
    return doc.save();
  }

  /** Each page as a canvas at `scale` (1 = 72 dpi): [{ canvas, w, h }] (w, h in PDF points). opts: { js, worker }. */
  async function render(bytes, scale, opts) {
    const lib = await script(opts.js, 'pdfjsLib');
    if (opts.worker && lib.GlobalWorkerOptions.workerSrc !== opts.worker) lib.GlobalWorkerOptions.workerSrc = opts.worker;
    const doc = await lib.getDocument({ data: bytes.slice(), isEvalSupported: false }).promise;
    const out = [];
    try {
      for (let i = 1; i <= doc.numPages; i++) {
        const page = await doc.getPage(i);
        const vp = page.getViewport({ scale });
        const c = document.createElement('canvas');
        c.width = Math.ceil(vp.width); c.height = Math.ceil(vp.height);
        await page.render({ canvasContext: c.getContext('2d'), viewport: vp, background: '#ffffff' }).promise;
        // place([x, y, w, h] in PDF points) → [left, top, width, height] as fractions of the drawn page. It allows for
        // the page's crop box (a page that does not start at 0,0) and rotation, so boxes sit where the PDF draws them.
        const place = (r) => {
          const q = vp.convertToViewportRectangle([r[0], r[1], r[0] + r[2], r[1] + r[3]]);
          const l = Math.min(q[0], q[2]), t = Math.min(q[1], q[3]);
          return [l / vp.width, t / vp.height, Math.abs(q[2] - q[0]) / vp.width, Math.abs(q[3] - q[1]) / vp.height];
        };
        out.push({ canvas: c, w: vp.width / scale, h: vp.height / scale, place });
      }
    } finally { doc.destroy(); }
    return out;
  }

  window.CCDF_FM_PDF = { fill, fillSet, render, template, fmtDate, b64, full, measurer };
})();
