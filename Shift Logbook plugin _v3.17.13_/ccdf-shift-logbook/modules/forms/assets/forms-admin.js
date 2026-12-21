/* CCDF Forms, Admin Panel > 📑 Forms.
   - Add / Replace: reads the chosen fillable PDF in the browser (pdf-lib) and sends its fields with the file.
   - Edit: field order by drag or ▲ ▼. */
(() => {
  'use strict';

  // ---------- pdf-lib, loaded when needed ----------
  let libLoading = null;
  function loadLib(url) {
    if (window.PDFLib) return Promise.resolve(window.PDFLib);
    if (!libLoading) {
      libLoading = new Promise((resolve, reject) => {
        const s = document.createElement('script');
        s.src = url; s.async = true;
        s.onload = () => (window.PDFLib ? resolve(window.PDFLib) : reject(new Error('PDF library did not load.')));
        s.onerror = () => { libLoading = null; reject(new Error('PDF library could not be loaded.')); };
        document.head.appendChild(s);
      });
    }
    return libLoading;
  }

  const txt = (o, L) => {
    if (!o) return '';
    try {
      if (o instanceof L.PDFString || o instanceof L.PDFHexString) return o.decodeText();
      if (o instanceof L.PDFRawStream) return new TextDecoder('latin1').decode(L.decodePDFRawStream(o).decode());
      if (o instanceof L.PDFName) return o.decodeText ? o.decodeText() : String(o).replace(/^\//, '');
    } catch (e) { /* unreadable */ }
    return '';
  };
  const slug = (s) => String(s || '').replace(/[^A-Za-z0-9_-]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 60) || 'field';
  const clean = (s) => String(s || '').replace(/_Row_\d+$/i, '').replace(/\s+/g, ' ').trim().replace(/:$/, '').trim();

  /** Field actions (format / keystroke JavaScript) of a field or its widget, as text. */
  function actions(dict, ctx, L) {
    let out = '';
    try {
      const aa = dict && dict.lookup(L.PDFName.of('AA'));
      if (aa instanceof L.PDFDict) {
        aa.entries().forEach(([, v]) => {
          const a = ctx.lookup(v);
          if (a instanceof L.PDFDict) out += ' ' + txt(ctx.lookup(a.get(L.PDFName.of('JS'))), L);
        });
      }
    } catch (e) { /* none */ }
    return out;
  }

  /**
   * Horizontal rules drawn on a page (thin rectangles and lines), as [y, x1, x2] in page space. Used to put the text
   * of a several-line field on the form's own ruled lines.
   */
  function pageRules(page, ctx, L) {
    const out = [];
    let src = '';
    try {
      const c = page.node.Contents();
      const parts = !c ? [] : (c instanceof L.PDFArray ? c.asArray().map((r) => ctx.lookup(r)) : [c]);
      parts.forEach((st) => { if (st instanceof L.PDFRawStream) src += new TextDecoder('latin1').decode(L.decodePDFRawStream(st).decode()) + '\n'; });
    } catch (e) { return out; }
    let ctm = [1, 0, 0, 1, 0, 0];
    const stack = [], nums = [];
    let pt = null;
    const mul = (m, n) => [m[0] * n[0] + m[1] * n[2], m[0] * n[1] + m[1] * n[3], m[2] * n[0] + m[3] * n[2], m[2] * n[1] + m[3] * n[3], m[4] * n[0] + m[5] * n[2] + n[4], m[4] * n[1] + m[5] * n[3] + n[5]];
    const tx = (x, y) => [ctm[0] * x + ctm[2] * y + ctm[4], ctm[1] * x + ctm[3] * y + ctm[5]];
    const re = /\((?:\\.|[^\\)])*\)|<[^<>]*>|<<|>>|\[|\]|\/[^\s\/\[\]()<>{}]+|-?\d*\.?\d+|[A-Za-z'"*]+/g;
    let m, depth = 0;
    while ((m = re.exec(src))) {
      const t = m[0];
      if (t[0] === '(') { depth += 0; nums.length = 0; continue; }
      if (/^-?\d*\.?\d+$/.test(t)) { nums.push(+t); continue; }
      switch (t) {
        case 'q': stack.push(ctm.slice()); break;
        case 'Q': ctm = stack.pop() || [1, 0, 0, 1, 0, 0]; break;
        case 'cm': if (nums.length >= 6) ctm = mul(nums.slice(-6), ctm); break;
        case 're': if (nums.length >= 4) {
          const [x, y, w, hh] = nums.slice(-4);
          const a = tx(x, y), b = tx(x + w, y + hh);
          const H = Math.abs(b[1] - a[1]), W = Math.abs(b[0] - a[0]);
          if (H <= 1.6 && W >= 20) out.push([(a[1] + b[1]) / 2, Math.min(a[0], b[0]), Math.max(a[0], b[0])]);
        } break;
        case 'm': if (nums.length >= 2) pt = tx(nums[nums.length - 2], nums[nums.length - 1]); break;
        case 'l': if (nums.length >= 2 && pt) {
          const q2 = tx(nums[nums.length - 2], nums[nums.length - 1]);
          if (Math.abs(q2[1] - pt[1]) <= 0.8 && Math.abs(q2[0] - pt[0]) >= 20) out.push([(pt[1] + q2[1]) / 2, Math.min(pt[0], q2[0]), Math.max(pt[0], q2[0])]);
          pt = q2;
        } break;
        case 'BI': { const end = src.indexOf('EI', re.lastIndex); if (end > 0) re.lastIndex = end + 2; } break;
        default: break;
      }
      if (!/^-?\d/.test(t)) nums.length = 0;
    }
    return out;
  }

  /** The ruled lines inside a field box (top to bottom), or [] when there are fewer than two. */
  function rulesIn(rect, rules) {
    const [x, y, w, hh] = rect;
    const ys = rules.filter(([ry, x1, x2]) => ry > y - 2 && ry < y + hh + 2 && (Math.min(x2, x + w) - Math.max(x1, x)) >= w * 0.6).map((r) => r[0]);
    ys.sort((a, b) => b - a);
    const uniq = [];
    ys.forEach((v) => { if (!uniq.length || uniq[uniq.length - 1] - v > 3) uniq.push(Math.round(v * 100) / 100); });
    return uniq.length >= 2 ? uniq : [];
  }

  /** Reads a fillable PDF: { title, code, pages:[{w,h}], fields:[...] }. */
  async function readPdf(file, libUrl) {
    const L = await loadLib(libUrl);
    const doc = await L.PDFDocument.load(await file.arrayBuffer(), { ignoreEncryption: true, updateMetadata: false });
    const ctx = doc.context;
    const pages = doc.getPages();
    const pageOf = new Map(), pageRef = new Map();
    pages.forEach((p, i) => {
      pageRef.set(p.ref, i);
      const annots = p.node.Annots();
      if (!annots) return;
      for (let k = 0; k < annots.size(); k++) pageOf.set(ctx.lookup(annots.get(k)), i);
    });
    // The page a widget is on: listed on the page, else its /P; null = not on any page (not shown).
    const widgetPage = (w) => {
      if (pageOf.has(w.dict)) return pageOf.get(w.dict);
      try { const pr = w.dict.get(L.PDFName.of('P')); if (pr && pageRef.has(pr)) return pageRef.get(pr); } catch (e) { /* none */ }
      return null;
    };
    // The visible page area (crop box) of each page.
    const box = pages.map((p) => { try { const c = p.getCropBox(); return { x: c.x, y: c.y, w: c.width, h: c.height }; } catch (e) { const s = p.getSize(); return { x: 0, y: 0, w: s.width, h: s.height }; } });
    /** Widgets that are really on the form: on a page, not hidden, with a real size, inside the page. */
    const shown = (w) => {
      const pg = widgetPage(w);
      if (pg == null) return false;
      let flags = 0;
      try { const fv = w.dict.lookup(L.PDFName.of('F')); flags = fv ? fv.asNumber() : 0; } catch (e) { flags = 0; }
      if (flags & 2 || flags & 32) return false;                 // Hidden / NoView
      const r = w.getRectangle(), b = box[pg];
      if (!(r.width >= 3 && r.height >= 3)) return false;      // zero-size helper widgets
      const ix = Math.min(r.x + r.width, b.x + b.w) - Math.max(r.x, b.x), iy = Math.min(r.y + r.height, b.y + b.h) - Math.max(r.y, b.y);
      return ix > r.width * 0.5 && iy > r.height * 0.5;          // mostly on the visible page
    };
    let fields = [];
    try { fields = doc.getForm().getFields(); } catch (e) { fields = []; }
    const out = [];
    const used = new Set();
    for (const f of fields) {
      if (f instanceof L.PDFButton || f instanceof L.PDFSignature) continue;     // Clear / Save / Print buttons, signatures
      const name = f.getName();
      const dict = f.acroField.dict;
      const tu = txt(dict.lookup(L.PDFName.of('TU')), L);
      let widgets = [];
      try { widgets = f.acroField.getWidgets(); } catch (e) { widgets = []; }
      widgets = widgets.filter(shown);
      if (!widgets.length) continue;
      const parts = tu.split(/\s{2,}/);
      let label = clean(parts[0]);
      const help = clean(parts.slice(1).join(' '));
      const short = name.split('.').pop();
      if (label.replace(/[^A-Za-z]/g, '').length <= 6) label = clean(short.replace(/[_]+/g, ' ')) || label;   // "Date:" -> the field's own name
      let type = 'text', options = [], value = '', datefmt = '', maxlen = 0, auto = '';
      const js = actions(dict, ctx, L) + widgets.map((w) => actions(w.dict, ctx, L)).join(' ');
      const readOnly = (() => { try { return f.isReadOnly(); } catch (e) { return false; } })();
      if (f instanceof L.PDFTextField) {
        try { value = f.getText() || ''; } catch (e) { value = ''; }
        try { maxlen = f.getMaxLength() || 0; } catch (e) { maxlen = 0; }
        const dm = js.match(/AFDate_(?:Format|Keystroke)(?:Ex)?\(\s*"([^"]+)"/);
        if (f.isMultiline()) type = 'textarea';
        else if (dm) { type = 'date'; datefmt = dm[1]; }
        else if (/AFTime_|\btime\b|military/i.test(js + ' ' + tu + ' ' + name)) type = 'time';
        else if (/AFNumber_/.test(js)) type = 'number';
        if (readOnly) type = 'fixed';
      } else if (f instanceof L.PDFCheckBox) {
        type = 'checkbox';
        try { value = f.isChecked() ? '1' : ''; } catch (e) { value = ''; }
      } else if (f instanceof L.PDFDropdown || f instanceof L.PDFOptionList) {
        type = 'select';
        try { options = f.getOptions(); } catch (e) { options = []; }
        try { value = (f.getSelected() || [])[0] || ''; } catch (e) { value = ''; }
      } else if (f instanceof L.PDFRadioGroup) {
        type = 'select';
        try { options = f.getOptions(); } catch (e) { options = []; }
        try { value = f.getSelected() || ''; } catch (e) { value = ''; }
      } else continue;
      // Sensible first guesses; all can be changed on the Edit page.
      if (/typed\s*by/i.test(name + ' ' + label)) auto = 'user';
      else if (/employee\s*(#|no\b|num|number|id)/i.test(name + ' ' + tu) && !/inmate|civilian/i.test(name + ' ' + tu)) auto = 'empno';
      else if (/typed\s*date/i.test(name) && type === 'date') auto = 'today';
      else if (type === 'fixed' && /\byear\b/i.test(name) && /^\d{4}$/.test(value)) auto = 'year';
      const q = (() => { try { const v = dict.lookup(L.PDFName.of('Q')); return v ? v.asNumber() : 0; } catch (e) { return 0; } })();
      const da = txt(dict.lookup(L.PDFName.of('DA')), L);
      const sm = da.match(/([\d.]+)\s+Tf/);
      const radio = f instanceof L.PDFRadioGroup;
      widgets.forEach((w, i) => {
        const r = w.getRectangle();
        const page = widgetPage(w);
        let id = slug(name) + (widgets.length > 1 && !radio ? '_' + (i + 1) : '');
        while (used.has(id)) id += '_';
        used.add(id);
        if (radio && i > 0) return;
        out.push({
          id, name, label: (widgets.length > 1 && !radio ? `${label} (${i + 1})` : label) || name, help,
          type, options, page, rect: [r.x, r.y, r.width, r.height], maxlen, value, datefmt: 'mm/dd/yyyy',
          align: q === 1 ? 'c' : (q === 2 ? 'r' : 'l'), size: sm ? +sm[1] : 0, auto, required: 0, show: 1,
        });
      });
    }
    // Order on screen: page, then top to bottom, then left to right.
    out.sort((a, b) => (a.page - b.page) || (Math.abs(b.rect[1] + b.rect[3] - a.rect[1] - a.rect[3]) > 6 ? (b.rect[1] + b.rect[3]) - (a.rect[1] + a.rect[3]) : a.rect[0] - b.rect[0]));
    // Several-line fields: the form's own ruled lines, so the text sits on them.
    const ruleCache = {};
    out.forEach((f) => {
      if (f.type !== 'textarea') return;
      if (!ruleCache[f.page]) ruleCache[f.page] = pageRules(pages[f.page], ctx, L);
      const r = rulesIn(f.rect, ruleCache[f.page]);
      if (r.length) f.rules = r;
    });
    // The same label twice (e.g. two witness lines): number them.
    const seen = {};
    out.forEach((f) => { const k = f.label.toLowerCase(); seen[k] = (seen[k] || 0) + 1; });
    const n = {};
    out.forEach((f) => { const k = f.label.toLowerCase(); if (seen[k] > 1 && !/\(\d+\)$/.test(f.label)) { n[k] = (n[k] || 0) + 1; f.label += ` (${n[k]})`; } });
    // A guess at the title and number from the file name, e.g. "05-01c_Incident_Statement.pdf" -> "5-1C", "Incident Statement".
    const base = file.name.replace(/\.pdf$/i, '');
    const m = base.match(/^(\d+)-(\d+)([a-z]?)[ _-]+(.+)$/i);
    let title = '';
    try { title = doc.getTitle() || ''; } catch (e) { title = ''; }
    return {
      title: m ? m[4].replace(/[_]+/g, ' ').trim() : (title || base.replace(/[_]+/g, ' ')),
      code: m ? `${+m[1]}-${+m[2]}${m[3].toUpperCase()}` : '',
      pages: pages.map((p, i) => ({ w: box[i].w, h: box[i].h, x: box[i].x, y: box[i].y })),
      fields: out,
    };
  }

  // ---------- Add a form / Replace the PDF ----------
  const addForm = document.getElementById('fm-add-form');
  if (addForm) {
    const input = addForm.querySelector('#fm-pdf'), status = addForm.querySelector('#fm-read-status');
    const btn = addForm.querySelector('#fm-add-btn'), hidden = addForm.querySelector('#fm-read');
    input.addEventListener('change', async () => {
      btn.disabled = true; hidden.value = '';
      const file = input.files && input.files[0];
      if (!file) { status.textContent = ''; return; }
      status.textContent = 'Reading the form…';
      try {
        const r = await readPdf(file, addForm.dataset.pdflib);
        if (!r.fields.length) {
          status.innerHTML = '';
          status.append(Object.assign(document.createElement('strong'), { textContent: '⚠️ This PDF has no fillable fields. ' }),
            'Only fillable PDFs can be added for now (open it in Adobe Acrobat > Prepare Form to add fields, then upload it again).');
          return;
        }
        hidden.value = JSON.stringify(r);
        const t = addForm.querySelector('#fm-title'), c = addForm.querySelector('#fm-code');
        if (t && !t.value) t.value = r.title;
        if (c && !c.value) c.value = r.code;
        const kinds = {};
        r.fields.forEach((f) => { kinds[f.type] = (kinds[f.type] || 0) + 1; });
        status.textContent = `✔ ${r.fields.length} fields found on ${r.pages.length} page(s): ` + Object.entries(kinds).map(([k, n]) => `${n} ${k}`).join(', ') + '.';
        btn.disabled = false;
      } catch (err) {
        status.textContent = '⚠️ The PDF could not be read: ' + err.message;
      }
    });
    addForm.addEventListener('submit', (e) => { if (!hidden.value) { e.preventDefault(); status.textContent = 'Choose a fillable PDF first.'; } });
  }

  // ---------- order (fields, sections): drag ⠿ or ▲ ▼ ----------
  function sortable(body) {
    if (!body) return;
    body.addEventListener('click', (e) => {
      const b = e.target.closest('.fm-up, .fm-down, .fm-remove');
      if (!b) return;
      const tr = b.closest('tr');
      if (b.classList.contains('fm-remove')) {
        const del = tr.querySelector('.fm-del');
        if (del && tr.querySelector('input[name$="[id]"]').value !== '0') { del.value = '1'; tr.hidden = true; } else tr.remove();
        return;
      }
      if (b.classList.contains('fm-up') && tr.previousElementSibling) tr.parentNode.insertBefore(tr, tr.previousElementSibling);
      if (b.classList.contains('fm-down') && tr.nextElementSibling) tr.parentNode.insertBefore(tr.nextElementSibling, tr);
      b.focus();
    });
    let drag = null;
    body.addEventListener('mousedown', (e) => { const hd = e.target.closest('.bi-col-drag'); if (hd) hd.closest('tr').draggable = true; });
    body.addEventListener('dragstart', (e) => { drag = e.target.closest('tr'); if (drag) drag.classList.add('dragging'); });
    body.addEventListener('dragend', () => { if (drag) { drag.classList.remove('dragging'); drag.draggable = false; } drag = null; });
    body.addEventListener('dragover', (e) => {
      const tr = e.target.closest('tr');
      if (!drag || !tr || drag === tr) return;
      e.preventDefault();
      const r = tr.getBoundingClientRect();
      tr.parentNode.insertBefore(drag, e.clientY < r.top + r.height / 2 ? tr : tr.nextSibling);
    });
  }
  sortable(document.getElementById('fm-field-rows'));

  // ---------- Fields: 🗑️ delete a field, and the dropdown choices as a real list ----------
  const fieldRows = document.getElementById('fm-field-rows');
  if (fieldRows) {
    const note = document.createElement('p');
    note.className = 'muted fm-del-note';
    note.hidden = true;
    fieldRows.closest('.table-wrap').after(note);
    let deleted = 0;
    fieldRows.addEventListener('click', (e) => {
      const b = e.target.closest('.fm-field-del');
      if (!b) return;
      const tr = b.closest('tr');
      const label = (tr.querySelector('input[name$="[label]"]') || {}).value || 'this field';
      if (!window.confirm(`Delete the field "${label}"? It is taken off the form when you click 💾 Save form.`)) return;
      tr.remove();
      deleted += 1;
      note.hidden = false;
      note.textContent = `🗑️ ${deleted} field${deleted === 1 ? '' : 's'} will be deleted when you click 💾 Save form. (To undo, reload the page without saving.)`;
    });

    /** One choices cell: a dropdown showing the choices, and ✏️ Edit choices opening a list to add, change, order or remove them. */
    const choices = (cell) => {
      const hidden = cell.querySelector('.fm-opts');
      const tr = cell.closest('tr');
      const type = tr.querySelector('select[name$="[type]"]');
      const list = () => hidden.value.split('|').map((x) => x.trim()).filter(Boolean);
      const preview = document.createElement('select');
      preview.className = 'fm-opts-preview';
      preview.setAttribute('aria-label', 'Dropdown choices');
      const edit = document.createElement('button');
      edit.type = 'button'; edit.className = 'btn-secondary btn-small'; edit.textContent = '✏️ Edit choices';
      const box = document.createElement('div');
      box.className = 'fm-opts-box'; box.hidden = true;
      const none = document.createElement('span');
      none.className = 'muted fm-opts-none'; none.textContent = '';   // not a dropdown: nothing to set here
      const paintPreview = () => {
        const l = list();
        preview.replaceChildren(...(l.length ? l : ['(no choices yet)']).map((o) => Object.assign(document.createElement('option'), { textContent: o })));
        edit.textContent = `✏️ Edit choices (${l.length})`;
      };
      const save = () => {
        hidden.value = [...box.querySelectorAll('.fm-opt input')].map((i) => i.value.replace(/\|/g, '/').trim()).filter(Boolean).join('|');
        paintPreview();
      };
      const row = (v) => {
        const d = document.createElement('div');
        d.className = 'fm-opt';
        const i = Object.assign(document.createElement('input'), { type: 'text', value: v, maxLength: 120 });
        i.setAttribute('aria-label', 'Choice');
        i.addEventListener('input', save);
        const mk = (t, cls, lab, fn) => { const x = Object.assign(document.createElement('button'), { type: 'button', className: 'btn-secondary btn-small ' + cls, textContent: t }); x.setAttribute('aria-label', lab); x.addEventListener('click', fn); return x; };
        d.append(i,
          mk('▲', '', 'Move up', () => { if (d.previousElementSibling && d.previousElementSibling.classList.contains('fm-opt')) { d.parentNode.insertBefore(d, d.previousElementSibling); save(); } }),
          mk('▼', '', 'Move down', () => { if (d.nextElementSibling && d.nextElementSibling.classList.contains('fm-opt')) { d.parentNode.insertBefore(d.nextElementSibling, d); save(); } }),
          mk('✖', 'fm-opt-x', 'Remove choice', () => { d.remove(); save(); }));
        return d;
      };
      const add = Object.assign(document.createElement('button'), { type: 'button', className: 'btn-small', textContent: '➕ Add choice' });
      add.addEventListener('click', () => { const d = row(''); box.insertBefore(d, add); d.querySelector('input').focus(); });
      list().forEach((v) => box.append(row(v)));
      box.append(add);
      edit.addEventListener('click', () => { box.hidden = !box.hidden; if (!box.hidden && !box.querySelector('.fm-opt')) add.click(); });
      const mode = () => {
        const on = type && type.value === 'select';
        preview.hidden = !on; edit.hidden = !on; none.hidden = on;
        if (!on) box.hidden = true;
      };
      if (type) type.addEventListener('change', () => { mode(); if (type.value === 'select' && !list().length) { box.hidden = false; if (!box.querySelector('.fm-opt')) add.click(); } });
      cell.append(preview, edit, none, box);
      paintPreview(); mode();
    };
    fieldRows.querySelectorAll('.fm-choices-cell').forEach(choices);
  }
  // ---------- Sections: drag ⠿ to order; drag to the right under a section to make a subsection ----------
  const secBody = document.getElementById('fm-sec-rows');
  if (secBody) {
    const rows = () => [...secBody.querySelectorAll('tr.fm-sec-row')].filter((tr) => !tr.hidden);
    const lvl = (tr) => (tr && tr.dataset.level === '1' ? 1 : 0);
    const setLvl = (tr, l) => { tr.dataset.level = String(l); tr.classList.toggle('is-sub', l === 1); const i = tr.querySelector('.fm-lvl'); if (i) i.value = String(l); };
    /** A section and the subsections under it move together. */
    const group = (tr) => {
      const g = [tr];
      if (lvl(tr) === 0) { let n = tr.nextElementSibling; while (n && lvl(n) === 1) { if (!n.hidden) g.push(n); n = n.nextElementSibling; } }
      return g;
    };
    const hasTopAbove = (tr) => { let p = tr.previousElementSibling; while (p) { if (!p.hidden && lvl(p) === 0) return true; p = p.previousElementSibling; } return false; };
    /** Subsections need a section above them; the first row is always a section. */
    const normalize = () => { let top = false; rows().forEach((tr) => { if (lvl(tr) === 1 && !top) setLvl(tr, 0); if (lvl(tr) === 0) top = true; }); };
    const indent = (tr, l) => {
      if (l === 1 && (group(tr).length > 1 || !hasTopAbove(tr))) {
        tr.title = group(tr).length > 1 ? 'A section with subsections cannot itself be a subsection: move its subsections first.' : 'There is no section above it.';
        return false;
      }
      setLvl(tr, l); normalize(); return true;
    };
    secBody.addEventListener('click', (e) => {
      const b = e.target.closest('.fm-up, .fm-down, .fm-remove, .fm-in, .fm-out');
      if (!b) return;
      const tr = b.closest('tr');
      if (b.classList.contains('fm-in')) { indent(tr, 1); b.focus(); return; }
      if (b.classList.contains('fm-out')) { indent(tr, 0); b.focus(); return; }
      if (b.classList.contains('fm-remove')) {
        const kids = group(tr).slice(1);
        kids.forEach((k) => setLvl(k, 0));            // its subsections become sections
        const del = tr.querySelector('.fm-del');
        if (del && tr.querySelector('input[name$="[id]"]').value !== '0') { del.value = '1'; tr.hidden = true; } else tr.remove();
        normalize();
        return;
      }
      const g = group(tr);
      if (b.classList.contains('fm-up')) {
        let p = tr.previousElementSibling; while (p && p.hidden) p = p.previousElementSibling;
        if (p) {
          // a section jumps over the whole section above (with its subsections); a subsection moves one row
          let target = p;
          if (lvl(tr) === 0) { while (target && (target.hidden || lvl(target) === 1)) target = target.previousElementSibling; }
          if (target) g.forEach((x) => secBody.insertBefore(x, target));
        }
      } else {
        const last = g[g.length - 1];
        let n = last.nextElementSibling; while (n && n.hidden) n = n.nextElementSibling;
        if (n) { const ng = lvl(tr) === 0 ? group(n) : [n]; const after = ng[ng.length - 1]; g.slice().reverse().forEach((x) => after.after(x)); }
      }
      normalize(); b.focus();
    });
    let drag = null, startX = 0, want = null;
    secBody.addEventListener('mousedown', (e) => { const hd = e.target.closest('.bi-col-drag'); if (hd) hd.closest('tr').draggable = true; });
    secBody.addEventListener('dragstart', (e) => {
      const tr = e.target.closest('tr');
      if (!tr) return;
      drag = group(tr); startX = e.clientX; want = null;
      drag.forEach((x) => x.classList.add('dragging'));
      try { e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', ''); } catch (x) { /* older browsers */ }
    });
    secBody.addEventListener('dragover', (e) => {
      if (!drag) return;
      e.preventDefault();
      // Left / right: section or subsection (only a section without subsections can become one).
      const dx = e.clientX - startX;
      if (drag.length === 1) {
        want = dx > 30 ? 1 : (dx < -30 ? 0 : null);
        drag[0].classList.toggle('drop-in', want === 1 || (want === null && lvl(drag[0]) === 1));
      }
      const tr = e.target.closest('tr');
      if (!tr || drag.includes(tr)) return;
      const r = tr.getBoundingClientRect();
      const before = e.clientY < r.top + r.height / 2;
      if (before) drag.forEach((x) => secBody.insertBefore(x, tr));
      else { const after = lvl(drag[0]) === 0 && lvl(tr) === 0 ? group(tr)[group(tr).length - 1] : tr; drag.slice().reverse().forEach((x) => after.after(x)); }
    });
    secBody.addEventListener('dragend', () => {
      if (!drag) return;
      drag.forEach((x) => { x.classList.remove('dragging', 'drop-in'); x.draggable = false; });
      if (drag.length === 1 && want !== null) indent(drag[0], want);
      normalize();
      drag = null; want = null;
    });
    secBody.addEventListener('drop', (e) => e.preventDefault());
    const secAdd = document.getElementById('fm-sec-add'), secTpl = document.getElementById('fm-sec-tpl');
    if (secAdd && secTpl) {
      let n = 1000;
      secAdd.addEventListener('click', () => {
        const wrap = document.createElement('tbody');
        wrap.innerHTML = secTpl.innerHTML.replace(/__I__/g, String(n++));
        const tr = wrap.firstElementChild;
        secBody.appendChild(tr);
        tr.querySelector('input[type=text]').focus();
      });
    }
    const az = document.getElementById('fm-sec-az');
    if (az) az.addEventListener('click', () => {
      // Sections A–Z, each with its subsections A–Z under it.
      const name = (tr) => (tr.querySelector('input[type=text]').value || '').trim();
      const by = (a, b) => name(a).localeCompare(name(b), undefined, { sensitivity: 'base', numeric: true });
      const all = [...secBody.querySelectorAll('tr.fm-sec-row')];
      const tops = all.filter((tr) => lvl(tr) === 0).map((tr) => ({ tr, kids: group(tr).slice(1).sort(by) }));
      const hidden = all.filter((tr) => tr.hidden);
      tops.sort((a, b) => by(a.tr, b.tr)).forEach((t) => { secBody.appendChild(t.tr); t.kids.forEach((k) => secBody.appendChild(k)); });
      hidden.forEach((tr) => secBody.appendChild(tr));
      az.textContent = '🔤 Sorted A–Z (save to keep)';
    });
    document.getElementById('fm-sec-form').addEventListener('submit', () => {
      normalize();
      [...secBody.querySelectorAll('tr')].forEach((tr, i) => { const o = tr.querySelector('.fm-ord'); if (o) o.value = String(i); });
    });
  }

  // ---------- 👁️ Preview on the form's page: what prints before anyone types ----------
  const edit = document.getElementById('fm-edit-form');
  const pvBtns = Array.from(document.querySelectorAll('.fm-preview-btn'));
  if (edit && pvBtns.length && window.CCDF_FM_PDF) {
    pvBtns.forEach((b) => b.addEventListener('click', async () => {
      const box = document.getElementById('fm-admin-preview-box');
      box.textContent = 'Making the preview…';
      // The top bar's button jumps down to where the preview appears.
      if (b.dataset.scroll) box.scrollIntoView({ behavior: 'smooth', block: 'start' });
      pvBtns.forEach((x) => { x.disabled = true; });
      try {
        const P = window.CCDF_FM_PDF;
        const auto = JSON.parse(edit.dataset.auto || '{}');
        // The fields with the settings on this page (also before they are saved).
        const fields = JSON.parse(edit.dataset.fields || '[]').filter((f) => edit.querySelector(`[name="fm_f[${f.id}][type]"]`)).map((f) => {
          const q = (k) => edit.querySelector(`[name="fm_f[${f.id}][${k}]"]`);
          const g = Object.assign({}, f);
          if (q('type')) g.type = q('type').value;
          if (q('auto')) g.auto = q('auto').value;
          if (q('value')) g.value = q('value').value;
          if (q('show')) g.show = q('show').checked ? 1 : 0;
          return g;
        });
        const values = {};
        fields.forEach((f) => {
          let v = f.auto ? (auto[f.auto] || '') : f.value;
          if (f.auto === 'today' && f.type !== 'date') v = P.fmtDate(auto.today, f.datefmt);
          values[f.id] = f.type === 'checkbox' ? (v === '1' ? '1' : '') : String(v || '');
        });
        const bytes = await P.fill({ lib: edit.dataset.pdflib, template: await P.template(edit.dataset.blank), fields, values });
        const pages = await P.render(bytes, 1.5, { js: edit.dataset.pdfjs, worker: edit.dataset.pdfworker });
        const wrap = document.createElement('div');
        wrap.className = 'fm-pages';
        pages.forEach((p, i) => { p.canvas.className = 'fm-page'; p.canvas.setAttribute('role', 'img'); p.canvas.setAttribute('aria-label', `Page ${i + 1}`); wrap.appendChild(p.canvas); });
        const close = document.createElement('button');
        close.type = 'button'; close.className = 'btn-secondary btn-small'; close.textContent = '✖️ Close preview';
        close.addEventListener('click', () => box.replaceChildren());
        box.replaceChildren(close, wrap);
      } catch (err) {
        box.textContent = '⚠️ The preview could not be made: ' + err.message;
      } finally { pvBtns.forEach((x) => { x.disabled = false; }); }
    }));
  }

  // ---------- Forms index: click a column heading to sort ----------
  const idx = document.getElementById('fm-index-table');
  if (idx) {
    const heads = Array.from(idx.querySelectorAll('th[data-sort]'));
    const all = Array.from(idx.tHead.rows[0].cells);
    const sortBy = (th) => {
      const col = all.indexOf(th);
      const dir = th.getAttribute('aria-sort') === 'ascending' ? -1 : 1;
      const num = th.dataset.sort === 'num';
      const key = (tr) => { const c = tr.cells[col]; const v = c.dataset.v != null ? c.dataset.v : c.textContent.trim(); return num ? parseFloat(v) || 0 : v.toLowerCase(); };
      const name = (tr) => tr.cells[0].dataset.v || tr.cells[0].textContent;
      const body = idx.tBodies[0];
      Array.from(body.rows).sort((a, b) => {
        const x = key(a), y = key(b);
        const r = num ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true, sensitivity: 'base' });
        return (r || name(a).localeCompare(name(b), undefined, { numeric: true })) * dir;
      }).forEach((tr) => body.appendChild(tr));
      heads.forEach((h) => h.removeAttribute('aria-sort'));
      th.setAttribute('aria-sort', dir === 1 ? 'ascending' : 'descending');
    };
    heads.forEach((th) => {
      th.title = 'Sort by this column';
      th.addEventListener('click', () => sortBy(th));
      th.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); sortBy(th); } });
    });
    if (heads[0]) heads[0].setAttribute('aria-sort', 'ascending');
  }
})();
