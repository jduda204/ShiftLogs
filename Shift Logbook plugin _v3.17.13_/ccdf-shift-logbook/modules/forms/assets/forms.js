/* CCDF Forms: the "📑 Forms" tab on the Shift Log.
   - Forms index: the forms this user can fill in, sorted into sections (Shift, Supervisor, Central Control ...,
     set in Admin Panel > 📑 Forms); a form can be in several sections.
   - A form on screen: 📄 On the form (the boxes to fill sit on the form itself) or ☰ As a list. 👁️ Live preview shows
     the filled form and changes as the user types.
   - What the user types is kept as a draft on their account (any PC) until 🗑️ Clear and start again, or 7 days.
   - 🖨️ Print, ⬇️ Download (the user picks where) and ✉️ Email (to an A/S, S/S or SCO). Filled forms are not kept.
   The PDF is filled and drawn by forms-pdf.js (window.CCDF_FM_PDF).
   Server: GET forms, GET forms/{id}, POST forms/{id}/draft, POST forms/{id}/draft/clear, GET forms/recipients,
   POST forms/{id}/email, POST forms/{id}/done (window.CCDF_APP.api). */
(() => {
  'use strict';
  const APP = window.CCDF_APP, FM = window.CCDF_FM || {}, P = window.CCDF_FM_PDF;
  const root = document.getElementById('fm-root');
  if (!APP || !root || !P) return;
  const R = { js: FM.pdfJs, worker: FM.pdfWorker };
  let idx = null, cur = null, secPick = '';

  function h(tag, attrs = {}, ...kids) {
    const e = document.createElement(tag);
    Object.entries(attrs || {}).forEach(([k, v]) => {
      if (v == null || v === false) return;
      if (k === 'class') e.className = v;
      else if (k === 'text') e.textContent = v;
      else if (k === 'style') e.style.cssText = v;
      else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
      else e.setAttribute(k, v === true ? '' : v);
    });
    kids.flat().forEach((k) => { if (k != null && k !== false && k !== '') e.append(k.nodeType ? k : String(k)); });
    return e;
  }
  const errBox = (msg, retry) => h('div', {}, h('div', { class: 'alert alert-error', role: 'alert', text: msg }),
    retry ? h('button', { type: 'button', class: 'btn-secondary', onclick: retry }, '🔄 Try again') : '');
  const store = { get: (k) => { try { return localStorage.getItem(k); } catch (e) { return null; } }, set: (k, v) => { try { localStorage.setItem(k, v); } catch (e) { /* not kept */ } } };

  // ---------- forms index, by section ----------
  async function showIndex() {
    await flushDraft();
    cur = null;
    root.replaceChildren(h('p', { class: 'muted', text: 'Loading the forms…' }));
    try { idx = await APP.api('forms'); } catch (err) { root.replaceChildren(errBox('Could not load the forms: ' + err.message, showIndex)); return; }
    const all = idx.sections || [];
    const known = new Set(all.map((x) => x.id));
    const tops = all.filter((x) => !x.parent).concat([{ id: 0, name: 'Other', parent: 0 }]);
    const kids = (t) => (t.id === 0 ? [] : all.filter((x) => x.parent === t.id));
    const direct = (f, s) => (s.id === 0 ? !(f.sections || []).some((id) => known.has(id)) : (f.sections || []).includes(s.id));
    const under = (f, t) => direct(f, t) || kids(t).some((k) => direct(f, k));
    const used = tops.filter((t) => idx.forms.some((f) => under(f, t)));
    const canAll = !!idx.all;
    // The section shown first: the user's default, else "All sections" (when allowed), else the first section.
    let def = String(idx.default || '');
    const valid = (v) => (v === 'all' ? canAll : used.some((t) => String(t.id) === v));
    if (!valid(secPick)) secPick = valid(def) ? def : (canAll ? 'all' : (used[0] ? String(used[0].id) : 'all'));
    let subPick = '';
    const list = h('div', { class: 'fm-sections' });
    const search = h('input', { type: 'search', class: 'fm-search', placeholder: 'Search forms by number or title', 'aria-label': 'Search forms', autocomplete: 'off' });
    const chips = h('div', { class: 'fm-chips', role: 'group', 'aria-label': 'Sections' });
    const subChips = h('div', { class: 'fm-chips fm-subchips', role: 'group', 'aria-label': 'Subsections' });
    const defBtn = h('button', { type: 'button', class: 'btn-secondary btn-small fm-def-btn', onclick: async () => {
      const want = secPick;
      defBtn.disabled = true;
      try { await APP.api('forms/prefs', { method: 'POST', body: { default: want } }); def = want; APP.notify && APP.notify('⭐ Default section saved.'); } catch (err) { APP.notify && APP.notify('Could not save the default section: ' + err.message); }
      defBtn.disabled = false; paintDef();
    } });
    const paintDef = () => {
      const on = def === secPick;
      defBtn.textContent = on ? '⭐ Your default section' : '☆ Make this my default section';
      defBtn.classList.toggle('is-on', on);
      defBtn.setAttribute('aria-pressed', String(on));
    };
    const chipBtn = (val, name, cur, onPick, star) => h('button', {
      type: 'button', class: 'fm-chip' + (cur === val ? ' on' : ''), 'aria-pressed': String(cur === val), onclick: () => onPick(val),
    }, name, star ? ' ⭐' : '');
    const paintChips = () => {
      const items = (canAll ? [{ v: 'all', n: 'All sections' }] : []).concat(used.map((t) => ({ v: String(t.id), n: t.name })));
      chips.replaceChildren(...items.map((it) => chipBtn(it.v, it.n, secPick, (v) => { secPick = v; subPick = ''; paintChips(); paint(); }, def === it.v)));
      const t = used.find((x) => String(x.id) === secPick);
      const ks = t ? kids(t).filter((k) => idx.forms.some((f) => direct(f, k))) : [];
      subChips.hidden = !ks.length;
      subChips.replaceChildren(...(ks.length ? [chipBtn('', 'All in ' + t.name, subPick, (v) => { subPick = v; paintChips(); paint(); })]
        .concat(ks.map((k) => chipBtn(String(k.id), k.name, subPick, (v) => { subPick = v; paintChips(); paint(); }))) : []));
      paintDef();
    };
    const item = (f) => h('div', { class: 'fm-item' + (f.active ? '' : ' is-off') },
      h('div', { class: 'fm-item-main' },
        f.code ? h('span', { class: 'fm-code', text: f.code }) : null,
        h('strong', { class: 'fm-item-title', text: f.title }),
        f.active ? null : h('span', { class: 'badge', text: 'Not in the index (admins only)' }),
        f.desc ? h('div', { class: 'muted fm-item-desc', text: f.desc }) : null),
      h('button', { type: 'button', onclick: () => openForm(f.id) }, '✏️ Fill out'));
    const cmp = (x, y) => x.localeCompare(y, undefined, { sensitivity: 'base', numeric: true });
    const byTitle = (a, b) => cmp(`${a.title} ${a.code}`, `${b.title} ${b.code}`);
    // 🔃 Sort: by title (A–Z or Z–A) or by form number; remembered on this computer.
    const SORTS = { az: ['Title A–Z', byTitle], za: ['Title Z–A', (a, b) => byTitle(b, a)], code: ['Form number', (a, b) => cmp(a.code || '\uffff', b.code || '\uffff') || byTitle(a, b)] };
    let sortKey = SORTS[store.get('ccdf_fm_sort')] ? store.get('ccdf_fm_sort') : 'az';
    const sortSel = h('select', { class: 'fm-sort', 'aria-label': 'Sort forms by', onchange: () => { sortKey = sortSel.value; store.set('ccdf_fm_sort', sortKey); paint(); } },
      Object.keys(SORTS).map((k) => h('option', { value: k, selected: k === sortKey ? 'selected' : null }, SORTS[k][0])));
    sortSel.value = sortKey;
    const paint = () => {
      const q = search.value.trim().toLowerCase();
      const match = (f) => !q || `${f.code} ${f.title} ${f.desc}`.toLowerCase().includes(q);
      const pick = (fs) => fs.filter(match).sort(SORTS[sortKey][1]);
      const blocks = [];
      const showTop = (t) => {
        const own = subPick ? [] : pick(idx.forms.filter((f) => direct(f, t)));
        const subs = kids(t).filter((k) => !subPick || String(k.id) === subPick)
          .map((k) => [k, pick(idx.forms.filter((f) => direct(f, k)))]).filter(([, fs]) => fs.length);
        if (!own.length && !subs.length) return;
        const count = own.length + subs.reduce((n, [, fs]) => n + fs.length, 0);
        blocks.push(h('section', { class: 'fm-section' },
          h('h4', { class: 'fm-section-title' }, t.name, h('span', { class: 'fm-count', text: String(count) })),
          own.length ? h('div', { class: 'fm-list' }, own.map(item)) : '',
          subs.map(([k, fs]) => h('div', { class: 'fm-subsection' },
            h('h5', { class: 'fm-subsection-title' }, t.name + ' › ' + k.name, h('span', { class: 'fm-count', text: String(fs.length) })),
            h('div', { class: 'fm-list' }, fs.map(item))))));
      };
      (secPick === 'all' ? used : used.filter((t) => String(t.id) === secPick)).forEach(showTop);
      list.replaceChildren(...(blocks.length ? blocks : [h('p', { class: 'muted', text: q ? 'No form matches.' : 'No forms are available to you yet.' })]));
    };
    search.addEventListener('input', paint);
    paintChips(); paint();
    root.replaceChildren(
      h('div', { class: 'fm-head' }, h('h3', { class: 'fm-title' }, '📑 Forms')),
      h('p', { class: 'muted', text: 'Choose a form to fill in on screen, then print, download or email it. What you type is kept on your account until you clear it (7 days at most), even if you log out.' }),
      h('div', { class: 'fm-tools' }, search, h('label', { class: 'fm-sort-l' }, '🔃 Sort: ', sortSel)),
      (used.length > 1 || canAll) ? h('div', { class: 'fm-chipbar' }, chips, defBtn) : '', subChips, list);
    search.focus();
  }

  // ---------- one form ----------
  async function openForm(id) {
    root.replaceChildren(h('p', { class: 'muted', text: 'Opening the form…' }));
    let d;
    try { d = await APP.api('forms/' + id); } catch (err) { root.replaceChildren(errBox('Could not open the form: ' + err.message, () => openForm(id))); return; }
    const narrow = window.matchMedia && window.matchMedia('(max-width: 700px)').matches;
    cur = { id, form: d.form, auto: d.auto, template: d.template, values: {}, bytes: null, draftTimer: null, draftDirty: false, draftAt: '', days: d.draft_days || 7,
      mode: store.get('ccdf_fm_mode') || (narrow ? 'list' : 'form'), live: store.get('ccdf_fm_live') === '1', liveTimer: null, bg: null,
      cont: new Set((d.draft && d.draft.cont) || []), full: new Set(), fullTimer: null,
      k: d.cont || null, pages: [], kBg: null, meas: null, pending: '' };
    const F = cur.form;
    F.fields.forEach((f) => {
      let v = f.auto ? (d.auto[f.auto] || '') : f.value;
      if (f.auto === 'today' && f.type !== 'date') v = P.fmtDate(d.auto.today, f.datefmt);
      if (d.draft && f.type !== 'fixed' && Object.prototype.hasOwnProperty.call(d.draft.values, f.id)) v = d.draft.values[f.id];
      cur.values[f.id] = f.type === 'checkbox' ? (v === '1' || v === true ? '1' : '') : String(v == null ? '' : v);
    });
    if (d.draft) cur.draftAt = d.draft.at;
    // Fields with the same PDF name are one field (as in Acrobat): they all hold the same answer.
    const groups = {};
    F.fields.forEach((f) => { if (f.type !== 'fixed') (groups[f.name] = groups[f.name] || []).push(f); });
    Object.values(groups).forEach((g) => {
      if (g.length < 2) return;
      const v = (g.find((f) => String(cur.values[f.id] || '') !== '') || g[0]);
      g.forEach((f) => { cur.values[f.id] = cur.values[v.id]; });
    });
    if (cur.k) {
      cur.pages = ((d.draft && d.draft.pages) || []).map((pv) => newPage(pv));
      const c = cur;
      P.measurer(FM.pdfLib).then((m) => { if (cur === c) { c.meas = m; for (let i = 0; i <= c.pages.length; i++) enforce(i); paintFull(); } }).catch(() => {});
    }
    const modeBtn = (m, label) => h('button', { type: 'button', class: 'fm-mode-btn' + (cur.mode === m ? ' on' : ''), 'aria-pressed': String(cur.mode === m), 'data-mode': m,
      onclick: () => { if (cur.mode === m) return; cur.mode = m; store.set('ccdf_fm_mode', m); root.querySelectorAll('.fm-mode-btn').forEach((b) => { const on = b.dataset.mode === m; b.classList.toggle('on', on); b.setAttribute('aria-pressed', String(on)); }); paintFields(); } }, label);
    const liveBtn = h('button', { type: 'button', class: 'btn-secondary fm-live-btn', 'aria-pressed': String(cur.live), onclick: () => toggleLive() }, cur.live ? '👁️ Hide live preview' : '👁️ Live preview');
    const form = h('form', { class: 'fm-form', novalidate: true, onsubmit: (e) => e.preventDefault() },
      h('div', { class: 'fm-work' + (cur.live ? ' has-live' : ''), id: 'fm-work' },
        h('div', { class: 'fm-area', id: 'fm-area' }),
        h('div', { class: 'fm-live', id: 'fm-live', hidden: cur.live ? null : true },
          h('div', { class: 'fm-live-head' }, h('strong', { text: '👁️ Live preview' }), h('span', { class: 'muted', id: 'fm-live-state', text: '' })),
          h('div', { class: 'fm-pages', id: 'fm-live-pages' }))),
      h('div', { class: 'fm-cont', id: 'fm-cont', 'aria-live': 'polite' }));
    const bar = h('div', { class: 'row-actions fm-actions' },
      h('button', { type: 'button', onclick: printIt }, '🖨️ Print'),
      h('button', { type: 'button', class: 'btn-secondary', onclick: download }, '⬇️ Download PDF'),
      h('button', { type: 'button', class: 'btn-secondary', onclick: emailBox }, '✉️ Email'),
      liveBtn,
      h('button', { type: 'button', class: 'btn-danger', onclick: clearForm }, '🗑️ Clear and start again'));
    root.replaceChildren(
      h('div', { class: 'fm-head' },
        h('h3', { class: 'fm-title' }, '📑 ', F.code ? h('span', { class: 'fm-code', text: F.code }) : '', ' ', F.title),
        h('button', { type: 'button', class: 'btn-secondary', onclick: showIndex }, '⬅ Back to Forms')),
      d.draft ? h('div', { class: 'alert alert-info fm-draft-note', text: `Your draft from ${d.draft.at} was restored. It is kept until you clear it (or until ${d.draft.expires} if it is not changed).` }) : '',
      h('div', { class: 'fm-toolbar' },
        h('div', { class: 'fm-modes', role: 'group', 'aria-label': 'How to show the form' }, modeBtn('form', '📄 On the form'), modeBtn('list', '☰ As a list')),
        h('span', { class: 'muted fm-hint', text: 'Fields marked * are required. Your answers are kept as you type, on your account only.' })),
      form,
      h('div', { class: 'fm-status muted', id: 'fm-status', role: 'status' }), bar, h('div', { id: 'fm-email-box' }));
    const changed = () => { cur.bytes = null; queueDraft(); queueLive(); queueFull(); };
    form.addEventListener('input', changed);
    form.addEventListener('change', changed);
    paintStatus();
    await paintFields();
    if (cur && cur.live) queueLive(0);
    queueFull(0);
  }

  async function paintFields() {
    const area = document.getElementById('fm-area');
    if (!area || !cur) return;
    document.getElementById('fm-work').classList.toggle('is-form', cur.mode === 'form');
    if (cur.mode === 'list') {
      const grid = h('div', { class: 'fm-fields' });
      // ☰ As a list: a field that has the same name as one above is the same answer, so it is listed once.
      const listed = new Set();
      cur.form.fields.filter((f) => f.show).forEach((f) => {
        if (f.type !== 'fixed' && listed.has(f.name)) return;
        listed.add(f.name);
        grid.append(listField(f));
      });
      area.replaceChildren(grid, ...cur.pages.map((pv, pi) => listPage(pi)));
    } else {
      area.replaceChildren(h('p', { class: 'muted', text: 'Drawing the form…' }));
      try { area.replaceChildren(...(await overlay()), ...(await overlayPages())); } catch (err) {
        area.replaceChildren(h('div', { class: 'alert alert-error', text: 'The form could not be drawn (' + err.message + '). Showing it as a list.' }));
        cur.mode = 'list'; return paintFields();
      }
    }
    paintCont();
    paintFull();
    const first = area.querySelector('input:not([readonly]):not([type=checkbox]), textarea, select');
    if (first) first.focus({ preventScroll: true });
  }

  /** The input for one field (shared by the list and the overlay). */
  function input(f, extraIn = {}) {
    const { get, set: setIn, idp, box, ...extra } = extraIn;
    const id = (idp || 'fm-f-') + f.id, v = get ? get() : cur.values[f.id];
    const set = setIn || ((val) => { cur.values[f.id] = val; mirror(f); sameName(f, val); });
    const base = Object.assign({ id, name: (idp || '') + f.id, autocomplete: 'off', required: f.required && f.type !== 'fixed' && !idp ? true : null }, extra);
    const isWriteBox = box != null || (cur.k && !idp && f.id === cur.k.from);
    // A one-line field drawn as a tall box in the PDF is written like a box of several lines: from its top line.
    const tall = f.type === 'text' && (f.rect || [])[3] >= 30;
    switch (isWriteBox || tall ? 'textarea' : f.type) {
      case 'textarea': {
        const fixedBox = isWriteBox;
        const el = h('textarea', Object.assign({}, base, { rows: String(Math.max(3, Math.min(14, Math.round(f.rect[3] / 13)))), maxlength: cur.cont.has(f.id) || fixedBox ? 6000 : (f.maxlen || 6000),
          oninput: (e) => {
            const t = e.target, bi = box != null ? box : 0;
            // The last page's box is full: typing at its end does not go in (➕ Open the next page).
            if (fixedBox && cur.blocked && bi === cur.pages.length && t._prev != null && t.value.length > t._prev.length && t.selectionStart >= t.value.length - 1 && t.value.startsWith(t._prev)) {
              t.value = t._prev; t.setSelectionRange(t.value.length, t.value.length);
              const n = document.getElementById('fm-full-note'); if (n) { n.classList.remove('flash'); void n.offsetWidth; n.classList.add('flash'); }
              return;
            }
            set(t.value);
            if (fixedBox) { cur.blocked = false; enforce(bi, t); }
            t._prev = t.value;
          } }));
        if (cur.cont.has(f.id)) el.classList.add('fm-has-cont');
        if (fixedBox) {
          el.classList.add('fm-fixedbox'); el.dataset.box = String(box != null ? box : 0);
          // ☰ As a list: the box grows with the writing instead of scrolling.
          if (!String(extra.class || '').includes('fm-ov')) {
            const grow = () => { el.style.height = 'auto'; el.style.height = (el.scrollHeight + 2) + 'px'; };
            el.addEventListener('input', grow);
            requestAnimationFrame(grow);
          }
        }
        el.value = v;
        return el;
      }
      case 'select':
        return h('select', Object.assign({}, base, { onchange: (e) => set(e.target.value) }), h('option', { value: '', text: extra.title ? '' : '— choose —' }),
          f.options.map((o) => h('option', { value: o, text: o, selected: o === v ? true : null })));
      case 'checkbox':
        return h('input', Object.assign({}, base, { type: 'checkbox', checked: v === '1' ? true : null, onchange: (e) => set(e.target.checked ? '1' : '') }));
      case 'date': {
        // An empty date shows nothing (the browser's "mm/dd/yyyy" hint appears only while choosing a date).
        const el = h('input', Object.assign({}, base, { type: v ? 'date' : 'text', value: v, placeholder: '', class: ((base.class || '') + ' fm-date').trim(), oninput: (e) => set(e.target.value), onchange: (e) => set(e.target.value) }));
        el.addEventListener('focus', () => { if (el.type !== 'date') { el.type = 'date'; try { el.showPicker && el.showPicker(); } catch (x) { /* picker opens on click */ } } });
        el.addEventListener('blur', () => { if (!el.value) el.type = 'text'; });
        return el;
      }
      case 'time':
        return h('input', Object.assign({}, base, { type: 'text', inputmode: 'numeric', maxlength: '4', placeholder: 'HHMM', class: ((base.class || '') + ' mono fm-time').trim(), value: v,
          oninput: (e) => { e.target.value = e.target.value.replace(/\D/g, '').slice(0, 4); set(e.target.value); } }));
      case 'number':
        return h('input', Object.assign({}, base, { type: 'text', inputmode: 'decimal', maxlength: f.maxlen || 20, value: v, oninput: (e) => { e.target.value = e.target.value.replace(/[^\d.\-]/g, ''); set(e.target.value); } }));
      case 'fixed':
        return h('input', { id, type: 'text', value: v, readonly: true, tabindex: '-1', class: ((extra.class || '') + ' fm-fixed').trim(), title: extra.title || null, style: extra.style || null });
      default:
        return h('input', Object.assign({}, base, { type: 'text', maxlength: f.maxlen || 500, value: v, oninput: (e) => set(e.target.value) }));
    }
  }

  /** ☰ As a list: label above each input. */
  function listField(f) {
    const id = 'fm-f-' + f.id;
    const req = f.required && f.type !== 'fixed' ? h('span', { class: 'fm-req', 'aria-hidden': 'true', text: ' *' }) : null;
    const help = f.help ? h('small', { class: 'muted', id: id + '-h', text: f.help }) : null;
    const el = input(f, { 'aria-describedby': f.help ? id + '-h' : null });
    if (f.type === 'checkbox') return h('div', { class: 'form-group fm-f fm-t-checkbox' }, h('label', { class: 'check', for: id }, el, ' ', f.label, req), help);
    return h('div', { class: 'form-group fm-f fm-t-' + f.type + (f.type === 'textarea' ? ' fm-wide' : '') }, h('label', { for: id }, f.label, req), el, help,
      f.type === 'textarea' ? h('div', { class: 'fm-cont-slot', 'data-for': f.id }) : null,
      cur.k && f.id === cur.k.from ? h('div', { class: 'fm-full-slot', 'data-box': '0' }) : null);
  }

  /** 📄 On the form: each page drawn as the blank form, with the boxes to fill placed where they print. */
  async function overlay() {
    if (!cur.bg) {
      const bytes = await P.fill({ lib: FM.pdfLib, template: await P.template(cur.template), fields: cur.form.fields, values: cur.values,
        draw: (f) => f.type === 'fixed' || !f.show });                     // fixed text and hidden defaults are part of the page
      cur.bg = await P.render(bytes, 2, R);
    }
    const sheets = [];
    cur.bg.forEach((pg, i) => {
      const img = h('img', { class: 'fm-sheet-img', alt: `Page ${i + 1} of the form`, src: pg.canvas.toDataURL('image/png') });
      const layer = h('div', { class: 'fm-layer' });
      const sheet = h('div', { class: 'fm-sheet', style: `aspect-ratio:${pg.w} / ${pg.h}` }, img, layer);
      cur.form.fields.filter((f) => f.page === i && f.show && f.type !== 'fixed').forEach((f) => {
        const [x, y, w, hh] = f.rect;
        const pl = pg.place ? pg.place(f.rect) : [x / pg.w, (pg.h - y - hh) / pg.h, w / pg.w, hh / pg.h];
        const pos = `left:${pl[0] * 100}%;top:${pl[1] * 100}%;width:${pl[2] * 100}%;height:${pl[3] * 100}%;`;
        const ft = (cur.k && f.id === cur.k.from) || (f.type === 'text' && hh >= 30) ? 'textarea' : f.type;
        let fs = Math.min(f.size || 10, ft === 'textarea' ? 10 : hh * 0.75, 11);
        let lh = '';
        if (ft === 'textarea' && (f.rules || []).length >= 2) {
          const r = [y + hh].concat(f.rules, [y]).sort((a, b) => b - a), gaps = [];
          for (let k = 0; k + 1 < r.length; k++) if (r[k] - r[k + 1] >= 6) gaps.push(r[k] - r[k + 1]);
          gaps.sort((a, b) => a - b);
          const row = gaps[Math.floor(gaps.length / 2)] || 12;
          if (gaps.length >= 2 && row <= 30) { fs = Math.min(fs, row * 0.8); lh = `line-height:calc(var(--s) * ${row}px);`; } else lh = `line-height:calc(var(--s) * ${fs * 1.18}px);`;
        } else if (ft === 'textarea') lh = `line-height:calc(var(--s) * ${fs * 1.18}px);`;
        const el = input(f, { class: 'fm-ov fm-ov-' + f.type + (f.required ? ' fm-ov-req' : ''), title: f.label + (f.required ? ' (required)' : '') + (f.help ? ' — ' + f.help : ''),
          'aria-label': f.label + (f.required ? ', required' : ''), style: pos + `font-size:calc(var(--s) * ${fs}px);` + lh });
        layer.append(el);
      });
      sheets.push(sheet);
      // --s: screen pixels per PDF point, so text keeps its size on the form at any width.
      const fit = () => sheet.style.setProperty('--s', String(sheet.clientWidth / pg.w || 1));
      if (window.ResizeObserver) new ResizeObserver(fit).observe(sheet); else window.addEventListener('resize', fit);
      requestAnimationFrame(fit);
    });
    return [h('div', { class: 'fm-sheets' }, sheets), cur.k ? h('div', { class: 'fm-full-slot', 'data-box': '0' }) : ''];
  }

  // ---------- 👁️ Live preview: the filled form, redrawn as the user types ----------
  function toggleLive() {
    cur.live = !cur.live;
    store.set('ccdf_fm_live', cur.live ? '1' : '0');
    const btn = root.querySelector('.fm-live-btn');
    btn.textContent = cur.live ? '👁️ Hide live preview' : '👁️ Live preview';
    btn.setAttribute('aria-pressed', String(cur.live));
    document.getElementById('fm-live').hidden = !cur.live;
    document.getElementById('fm-work').classList.toggle('has-live', cur.live);
    if (cur.live) queueLive(0);
  }
  function queueLive(ms = 600) {
    if (!cur || !cur.live) return;
    clearTimeout(cur.liveTimer);
    const st = document.getElementById('fm-live-state');
    if (st) st.textContent = 'updating…';
    cur.liveTimer = setTimeout(drawLive, ms);
  }
  async function drawLive() {
    const c = cur;
    if (!c || !c.live) return;
    if (c.liveBusy) { c.liveAgain = true; return; }
    c.liveBusy = true;
    try {
      const pages = await P.render(await pdfBytes(), Math.min(2.5, Math.max(1.25, (window.devicePixelRatio || 1) * 1.25)), R);
      const box = document.getElementById('fm-live-pages');
      if (box && cur === c) {
        box.replaceChildren(...pages.map((p, i) => { p.canvas.className = 'fm-page'; p.canvas.setAttribute('role', 'img'); p.canvas.setAttribute('aria-label', `Live preview, page ${i + 1}`); return p.canvas; }));
        const st = document.getElementById('fm-live-state');
        if (st) st.textContent = 'up to date';
      }
    } catch (err) {
      const st = document.getElementById('fm-live-state');
      if (st) st.textContent = '⚠️ ' + err.message;
    } finally {
      c.liveBusy = false;
      if (c.liveAgain) { c.liveAgain = false; queueLive(0); }
    }
  }

  // ---------- the draft: kept on the user's account while they type ----------
  function paintStatus(msg) {
    const s = document.getElementById('fm-status');
    if (!s || !cur) return;
    s.textContent = msg || (cur.draftDirty ? 'Keeping your answers…' : (cur.draftAt ? `✔ Draft kept ${cur.draftAt} (on your account until you clear it, ${cur.days} days at most).` : 'Nothing typed yet.'));
  }
  function queueDraft() {
    if (!cur) return;
    cur.draftDirty = true;
    paintStatus();
    clearTimeout(cur.draftTimer);
    cur.draftTimer = setTimeout(() => sendDraft(), 1500);
  }
  async function sendDraft() {
    if (!cur || !cur.draftDirty) return;
    const c = cur;
    clearTimeout(c.draftTimer);
    c.draftDirty = false;
    try {
      const r = await APP.api(`forms/${c.id}/draft`, { method: 'POST', body: { values: c.values, cont: [...c.cont], pages: c.pages } });
      c.draftAt = r.at;
    } catch (err) {
      c.draftDirty = true;
      if (cur === c) paintStatus('⚠️ Your answers could not be kept just now (' + err.message + '). They will be kept when the connection is back.');
      c.draftTimer = setTimeout(() => sendDraft(), 15000);
      return;
    }
    if (cur === c) paintStatus();
  }
  const flushDraft = () => (cur && cur.draftDirty ? sendDraft() : Promise.resolve());
  /** Page closing or hidden (locked, logged out): keep the draft even if the page goes away. */
  function beaconDraft() {
    if (!cur || !cur.draftDirty) return;
    const cfg = APP.cfg || {};
    try {
      fetch(cfg.restUrl + `forms/${cur.id}/draft`, { method: 'POST', keepalive: true, credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce }, body: JSON.stringify({ values: cur.values, cont: [...cur.cont], pages: cur.pages }) });
      cur.draftDirty = false;
    } catch (e) { /* the timer keeps trying */ }
  }

  async function clearForm() {
    if (!window.confirm('Clear this form and start again? Everything typed on it is removed.')) return;
    clearTimeout(cur.draftTimer);
    cur.draftDirty = false;
    try { await APP.api(`forms/${cur.id}/draft/clear`, { method: 'POST', body: {} }); } catch (err) { APP.notify('Could not clear the draft: ' + err.message); return; }
    openForm(cur.id);
  }

  // ---------- Continuation pages (e.g. "5-1C Page 2"): the box keeps its size; the writing carries on ----------
  const kName = () => [cur.k.form.code, cur.k.form.title].filter(Boolean).join(' ');
  const kField = (id) => cur.k.form.fields.find((g) => g.id === id);
  const mainBox = () => cur.form.fields.find((f) => f.id === cur.k.from);
  /** The field of page 1 a continuation-page field is copied from (same PDF name), or null. */
  function mirrorOf(g) {
    if (!cur.k || g.id === cur.k.to || g.type === 'fixed') return null;
    return cur.form.fields.find((f) => f.name === g.name && f.type !== 'fixed') || null;
  }
  function newPage(pv = {}) {
    const out = {};
    cur.k.form.fields.forEach((g) => {
      if (g.type === 'fixed') {       // printed text: as on page 1 when page 1 has it, else the sheet's own
        const same = cur.form.fields.find((f) => f.name === g.name);
        out[g.id] = String(same ? (cur.values[same.id] || '') : (g.auto ? (cur.auto[g.auto] || '') : (g.value || '')));
        return;
      }
      if (mirrorOf(g)) return;
      let v = Object.prototype.hasOwnProperty.call(pv, g.id) ? pv[g.id] : (g.id === cur.k.to ? '' : (g.auto ? (cur.auto[g.auto] || '') : g.value));
      if (!Object.prototype.hasOwnProperty.call(pv, g.id) && g.auto === 'today' && g.type !== 'date') v = P.fmtDate(cur.auto.today, g.datefmt);
      out[g.id] = g.type === 'checkbox' ? (v === '1' || v === true ? '1' : '') : String(v == null ? '' : v);
    });
    return out;
  }
  /** What one continuation page prints. */
  function pageValues(pi) {
    const out = Object.assign({}, cur.pages[pi]);
    cur.k.form.fields.forEach((g) => { const m = mirrorOf(g); if (m) out[g.id] = cur.values[m.id]; });
    return out;
  }
  /** A field changed: every other field with the same PDF name gets the same answer at once (as in Acrobat). */
  function sameName(f, val) {
    if (!cur || f.type === 'fixed') return;
    cur.form.fields.forEach((g) => {
      if (g.id === f.id || g.name !== f.name || g.type === 'fixed') return;
      cur.values[g.id] = val;
      const el = document.getElementById('fm-f-' + g.id);
      if (el && el !== document.activeElement) {
        if (el.type === 'checkbox') el.checked = val === '1';
        else {
          if (el.classList.contains('fm-date') && val && el.type !== 'date') el.type = 'date';
          el.value = val;
        }
      }
      mirror(g);
    });
  }

  /** Page 1 changed: the copies on the continuation pages follow. */
  function mirror(f) {
    if (!cur.k) return;
    root.querySelectorAll(`[data-mirror="${CSS.escape(f.id)}"]`).forEach((el) => {
      if (el.type === 'checkbox') el.checked = cur.values[f.id] === '1'; else el.value = cur.values[f.id];
    });
  }
  const boxField = (i) => (i === 0 ? mainBox() : kField(cur.k.to));
  const boxLimit = (i) => +(i === 0 ? cur.k.chars_from : cur.k.chars_to) || 0;   // blank on the continuation page = as many as fit there
  const boxText = (i) => (i === 0 ? String(cur.values[cur.k.from] || '') : String(cur.pages[i - 1][cur.k.to] || ''));
  const boxEl = (i) => root.querySelector(`textarea.fm-fixedbox[data-box="${i}"]`);
  function setBox(i, t) {
    if (i === 0) cur.values[cur.k.from] = t; else cur.pages[i - 1][cur.k.to] = t;
    const el = boxEl(i);
    if (el && el.value !== t) el.value = t;
  }
  /** A box that is over full gives its overflow to the next page (or keeps it waiting until that page is opened). */
  /** A hidden copy of a box on the form, to try text in it without touching what the user is typing. */
  function probe(el) {
    let p = document.getElementById('fm-probe');
    if (!p) { p = document.createElement('textarea'); p.id = 'fm-probe'; p.setAttribute('aria-hidden', 'true'); p.tabIndex = -1; document.body.appendChild(p); }
    const cs = getComputedStyle(el);
    p.style.cssText = 'position:absolute;left:-9999px;top:0;visibility:hidden;overflow:hidden;resize:none;white-space:pre-wrap;'
      + ['width', 'height', 'fontSize', 'fontFamily', 'fontWeight', 'lineHeight', 'letterSpacing', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft',
        'borderTopWidth', 'borderRightWidth', 'borderBottomWidth', 'borderLeftWidth', 'boxSizing', 'wordSpacing'].map((k) => k.replace(/[A-Z]/g, (c) => '-' + c.toLowerCase()) + ':' + cs[k]).join(';')
      + ';border-style:solid;';
    return p;
  }
  const overflows = (p, text) => { p.value = text; return p.scrollHeight > p.clientHeight + 2; };
  /** On the form, the box must also look full the way the browser draws it: give back words until it fits. */
  function screenSplit(i, fit) {
    const el = boxEl(i);
    if (!el || !el.classList.contains('fm-ov') || !el.offsetParent) return [fit, ''];
    const p = probe(el);
    let keep = fit, guard = 400;
    while (overflows(p, keep) && guard-- > 0) {
      const cut = keep.replace(/\s+$/, '').search(/\s\S*$/);
      if (cut <= 0) break;
      keep = keep.slice(0, cut);
    }
    return [keep.replace(/\s+$/, ''), fit.slice(keep.length).replace(/^[ \t]+/, '')];
  }
  /**
   * A box that is too full gives its overflow to the next page. With no next page yet: typing at the end stops
   * (the box is full: ➕ Open the next page); a paste or an insertion keeps the rest waiting for that page.
   */
  function enforce(i, typing) {
    if (!cur || !cur.k || !cur.meas || i > cur.pages.length) return;
    const t = boxText(i);
    const caret = typing && typing.selectionStart != null ? typing.selectionStart : -1;
    let [fit, rest] = cur.meas.split(boxField(i), t);
    // Characters that fit (set on the form's page, e.g. 1834): stop there, at the end of a word.
    const lim = boxLimit(i);
    if (lim && fit.length > lim) {
      let cut = lim;
      if (/\S/.test(fit[cut] || '') && /\S/.test(fit[cut - 1] || '')) { const ws = fit.slice(0, cut).search(/\s\S*$/); if (ws > 0) cut = ws; }
      rest = (fit.slice(cut).replace(/^[ \t]+/, '') + (rest ? ' ' + rest : '')).trim();
      fit = fit.slice(0, cut).replace(/\s+$/, '');
    }
    const [shown, back] = screenSplit(i, fit);
    if (back) { fit = shown; rest = (back + (rest ? ' ' + rest : '')).trim(); }
    if (rest) {
      const atEnd = caret >= t.length - 1;
      setBox(i, fit);
      if (i < cur.pages.length) {
        const next = boxText(i + 1);
        setBox(i + 1, rest + (next ? (/\n$/.test(rest) ? '' : ' ') + next : ''));
        enforce(i + 1);
        if (caret > fit.length) { const el = boxEl(i + 1); if (el) { el.focus(); const at = Math.min(el.value.length, Math.max(0, caret - fit.length)); el.setSelectionRange(at, at); } }
      } else if (typing && atEnd && rest.length <= 40) {
        // Typing past the end: nothing more goes in this box.
        cur.blocked = true;
        typing.setSelectionRange(fit.length, fit.length);
      } else {
        cur.pending = (rest + (cur.pending ? ' ' + cur.pending : '')).trim();
        if (typing && caret > fit.length) typing.setSelectionRange(fit.length, fit.length);
      }
      cur.bytes = null;
    }
    const el = boxEl(i);
    if (el) { el.scrollTop = 0; el._prev = el.value; }
    paintFull();
  }
  /** "The box is full" with ➕ Open the next page, right under the last page's box. */
  function paintFull() {
    if (!cur || !cur.k) return;
    const old = document.getElementById('fm-full-note');
    if (old) old.remove();
    const last = cur.pages.length, f = boxField(last);
    const m = cur.meas ? cur.meas.measure(f, boxText(last)) : null;
    const el = boxEl(last);
    const looksFull = !!(el && el.classList.contains('fm-ov') && el.offsetParent && overflows(probe(el), el.value + ' Wy'));
    const lim = boxLimit(last);
    const isFull = !!cur.pending || cur.blocked || (m && m.used >= m.cap) || looksFull || (lim && boxText(last).length >= lim - 2);
    if (!isFull) return;
    const pg = cur.pages.length + 2;
    const note = h('div', { class: 'fm-cont-note fm-full', id: 'fm-full-note', role: 'status' },
      h('span', { text: `⚠️ The box “${f.label}” is full.` + (cur.pending ? ` The rest of your writing (${cur.pending.length} characters) carries on on page ${pg}.` : ` Continue on page ${pg}.`) }),
      h('button', { type: 'button', onclick: openPage }, `➕ Open ${kName()} (page ${pg})`));
    const slot = root.querySelector(`.fm-full-slot[data-box="${last}"]`) || document.getElementById('fm-cont');
    if (slot) slot.append(note);
  }
  async function openPage() {
    cur.pages.push(newPage());
    const i = cur.pages.length;
    cur.pages[i - 1][cur.k.to] = cur.pending;
    cur.pending = '';
    cur.blocked = false;
    cur.bytes = null;
    await paintFields();
    enforce(i);
    const el = boxEl(i);
    const head = root.querySelectorAll('.fm-page-head')[i - 1];
    if (el) { el.focus({ preventScroll: true }); el.setSelectionRange(el.value.length, el.value.length); el.scrollTop = 0; }
    if (head) head.scrollIntoView({ block: 'start', behavior: 'smooth' });
    queueDraft(); queueLive(0);
  }
  async function removePage() {
    const i = cur.pages.length;
    if (!i) return;
    if (boxText(i).trim() && !window.confirm(`Remove page ${i + 1}? What is written on it is removed.`)) return;
    cur.pages.pop();
    cur.bytes = null;
    await paintFields();
    queueDraft(); queueLive(0);
  }
  const pageHead = (pi) => h('div', { class: 'fm-page-head' }, h('h4', { text: `📄 Page ${pi + 2} (${kName()})` }),
    h('span', { class: 'muted', text: 'Fields with the same name as on page 1 are copied from page 1.' }),
    pi === cur.pages.length - 1 ? h('button', { type: 'button', class: 'btn-secondary btn-small', onclick: removePage }, `✖ Remove page ${pi + 2}`) : null);
  /** ☰ As a list: a continuation page (its writing box and its own fields). */
  function listPage(pi) {
    const grid = h('div', { class: 'fm-fields' });
    const own = cur.k.form.fields.filter((g) => g.show && g.type !== 'fixed' && !mirrorOf(g));
    own.sort((a, b) => (a.id === cur.k.to ? -1 : b.id === cur.k.to ? 1 : 0)).forEach((g) => {
      const id = `fm-p${pi}-` + g.id;
      const el = input(g, { idp: `fm-p${pi}-`, get: () => cur.pages[pi][g.id], set: (val) => { cur.pages[pi][g.id] = val; }, box: g.id === cur.k.to ? pi + 1 : null });
      if (g.type === 'checkbox') grid.append(h('div', { class: 'form-group fm-f fm-t-checkbox' }, h('label', { class: 'check', for: id }, el, ' ', g.label)));
      else grid.append(h('div', { class: 'form-group fm-f fm-t-' + g.type }, h('label', { for: id }, g.label), el,
        g.id === cur.k.to ? h('div', { class: 'fm-full-slot', 'data-box': String(pi + 1) }) : null));
    });
    return h('section', { class: 'fm-contpage' }, pageHead(pi), grid);
  }
  /** 📄 On the form: the continuation pages, drawn like page 1. */
  async function overlayPages() {
    if (!cur.k || !cur.pages.length) return [];
    if (!cur.kBg) {
      const bytes = await P.fill({ lib: FM.pdfLib, template: await P.template(cur.k.template), fields: cur.k.form.fields, values: newPage(), draw: (g) => g.type === 'fixed' || !g.show });
      cur.kBg = await P.render(bytes, 2, R);
    }
    const out = [];
    cur.pages.forEach((pv, pi) => {
      const sheets = [];
      cur.kBg.forEach((pg, i) => {
        const img = h('img', { class: 'fm-sheet-img', alt: `Page ${pi + 2} of the form`, src: pg.canvas.toDataURL('image/png') });
        const layer = h('div', { class: 'fm-layer' });
        const sheet = h('div', { class: 'fm-sheet', style: `aspect-ratio:${pg.w} / ${pg.h}` }, img, layer);
        cur.k.form.fields.filter((g) => g.page === i && g.show && g.type !== 'fixed').forEach((g) => {
          const [x, y, w, hh] = g.rect;
          const pl = pg.place ? pg.place(g.rect) : [x / pg.w, (pg.h - y - hh) / pg.h, w / pg.w, hh / pg.h];
          const pos = `left:${pl[0] * 100}%;top:${pl[1] * 100}%;width:${pl[2] * 100}%;height:${pl[3] * 100}%;`;
          const gt = g.id === cur.k.to || (g.type === 'text' && hh >= 30) ? 'textarea' : g.type;
          let fs = Math.min(g.size || 10, gt === 'textarea' ? 10 : hh * 0.75, 11), lh = '';
          if (gt === 'textarea' && (g.rules || []).length >= 2) {
            const rr = [y + hh].concat(g.rules, [y]).sort((a, b) => b - a), gaps = [];
            for (let k = 0; k + 1 < rr.length; k++) if (rr[k] - rr[k + 1] >= 6) gaps.push(rr[k] - rr[k + 1]);
            gaps.sort((a, b) => a - b);
            const row = gaps[Math.floor(gaps.length / 2)] || 12;
            if (gaps.length >= 2 && row <= 30) { fs = Math.min(fs, row * 0.8); lh = `line-height:calc(var(--s) * ${row}px);`; } else lh = `line-height:calc(var(--s) * ${fs * 1.18}px);`;
          } else if (gt === 'textarea') lh = `line-height:calc(var(--s) * ${fs * 1.18}px);`;
          const m = mirrorOf(g);
          const style = pos + `font-size:calc(var(--s) * ${fs}px);` + lh;
          let el;
          if (m) {
            el = g.type === 'checkbox'
              ? h('input', { type: 'checkbox', class: 'fm-ov fm-ov-locked', disabled: true, checked: cur.values[m.id] === '1' ? true : null, style, 'data-mirror': m.id, title: g.label + ' (copied from page 1)' })
              : h('input', { type: 'text', class: 'fm-ov fm-ov-locked', readonly: true, tabindex: '-1', value: g.type === 'date' ? P.fmtDate(cur.values[m.id], g.datefmt) : cur.values[m.id], style, 'data-mirror': m.id, title: g.label + ' (copied from page 1)' });
          } else {
            el = input(g, { idp: `fm-p${pi}-`, get: () => cur.pages[pi][g.id], set: (val) => { cur.pages[pi][g.id] = val; }, box: g.id === cur.k.to ? pi + 1 : null,
              class: 'fm-ov fm-ov-' + g.type, title: g.label, 'aria-label': g.label + `, page ${pi + 2}`, style });
          }
          layer.append(el);
        });
        sheets.push(sheet);
        const fit = () => sheet.style.setProperty('--s', String(sheet.clientWidth / pg.w || 1));
        if (window.ResizeObserver) new ResizeObserver(fit).observe(sheet); else window.addEventListener('resize', fit);
        requestAnimationFrame(fit);
      });
      out.push(pageHead(pi), h('div', { class: 'fm-sheets' }, sheets), h('div', { class: 'fm-full-slot', 'data-box': String(pi + 1) }));
    });
    return out;
  }

  // ---------- ➕ Add page: a full box continues on a continuation page ----------
  function queueFull(ms = 700) {
    if (!cur || !cur.form.fields.some((f) => f.type === 'textarea' && f.show)) return;
    clearTimeout(cur.fullTimer);
    const c = cur;
    cur.fullTimer = setTimeout(async () => {
      try { const ids = (await P.full({ lib: FM.pdfLib, fields: c.form.fields, values: c.values })).filter((id) => !(c.k && id === c.k.from)); if (cur === c) { c.full = new Set(ids); paintCont(); } } catch (e) { /* checked again on the next change */ }
    }, ms);
  }
  const contPage = (id) => {
    const base = (cur.form.pages || []).length || 1;
    const order = cur.form.fields.filter((f) => cur.cont.has(f.id)).map((f) => f.id);
    return base + 1 + Math.max(0, order.indexOf(id));   // about right; the printed page says exactly
  };
  function paintCont() {
    if (!cur) return;
    const F = cur.form, code = F.code || F.title;
    const area = document.getElementById('fm-cont');
    const general = [];
    root.querySelectorAll('.fm-cont-slot').forEach((el) => el.replaceChildren());
    F.fields.filter((f) => f.type === 'textarea' && f.show && (cur.cont.has(f.id) || cur.full.has(f.id))).forEach((f) => {
      const on = cur.cont.has(f.id);
      const box = on
        ? h('div', { class: 'fm-cont-note is-on' }, h('span', { text: `📄 Page added: the rest of “${f.label}” continues on ${code} Page ${contPage(f.id)}.` }),
          h('button', { type: 'button', class: 'btn-secondary btn-small', onclick: () => setCont(f, false) }, '✖ Remove page'))
        : h('div', { class: 'fm-cont-note' }, h('span', { text: `⚠️ “${f.label}” is full.` }),
          h('button', { type: 'button', class: 'btn-small', onclick: () => setCont(f, true) }, '➕ Add page'));
      const slot = root.querySelector(`.fm-cont-slot[data-for="${CSS.escape(f.id)}"]`);
      if (slot && cur.mode === 'list') slot.append(box); else general.push(box);
    });
    if (area) area.replaceChildren(...general);
    paintFull();
  }
  function setCont(f, on) {
    if (on) cur.cont.add(f.id); else cur.cont.delete(f.id);
    const el = document.getElementById('fm-f-' + f.id);
    if (el) { el.maxLength = on ? 6000 : (f.maxlen || 6000); el.classList.toggle('fm-has-cont', on); if (on) el.focus(); }
    cur.bytes = null;
    queueDraft(); queueLive(0); paintCont();
  }

  // ---------- the filled PDF ----------
  async function pdfBytes() {
    if (cur.bytes) return cur.bytes;
    const c = cur;
    const title = [c.form.code, c.form.title].filter(Boolean).join(' ');
    const main = { template: await P.template(c.template), fields: c.form.fields, values: c.values, cont: [...c.cont], fixed: c.k ? [c.k.from] : [] };
    const pages = [];
    if (c.k) { const tpl = await P.template(c.k.template); c.pages.forEach((pv, pi) => pages.push({ template: tpl, fields: c.k.form.fields, values: pageValues(pi), fixed: [c.k.to] })); }
    const bytes = await P.fillSet({ lib: FM.pdfLib, title, main, pages });
    if (cur === c) c.bytes = bytes;
    return bytes;
  }

  // ---------- Print, Download, Email ----------
  function missing() {
    return cur.form.fields.filter((f) => f.show && f.required && f.type !== 'fixed' && !String(cur.values[f.id] || '').trim());
  }
  function complete() {
    const miss = missing();
    if (!miss.length) return true;
    APP.notify('Fill in the required fields: ' + miss.map((f) => f.label).join(', ') + '.');
    const el = document.getElementById('fm-f-' + miss[0].id); if (el) el.focus();
    return false;
  }
  const done = (what) => APP.api(`forms/${cur.id}/done`, { method: 'POST', body: { what } }).catch(() => {});

  /** 🖨️ Print: the pages as pictures on their own paper size, printed from a hidden frame (no PDF viewer needed). */
  async function printIt() {
    if (!complete()) return;
    try {
      const pages = await P.render(await pdfBytes(), 2.5, R);
      const p0 = pages[0];
      const imgs = pages.map((p) => `<img src="${p.canvas.toDataURL('image/png')}" alt="">`).join('');
      const html = `<!DOCTYPE html><html><head><meta charset="utf-8"><title>${fileName().replace(/\.pdf$/, '').replace(/[<>&"]/g, '')}</title><style>
        @page { size: ${p0.w}pt ${p0.h}pt; margin: 0; }
        html, body { margin: 0; padding: 0; background: #fff; }
        img { display: block; width: ${p0.w}pt; height: ${p0.h}pt; page-break-after: always; break-after: page; }
        img:last-child { page-break-after: auto; break-after: auto; }
      </style></head><body>${imgs}</body></html>`;
      const fr = h('iframe', { class: 'fm-print-frame', title: 'Print' });
      document.body.appendChild(fr);
      const d = fr.contentWindow.document;
      d.open(); d.write(html); d.close();
      const go = () => { try { fr.contentWindow.focus(); fr.contentWindow.print(); } catch (e) { APP.notify('Could not print: ' + e.message); } setTimeout(() => fr.remove(), 60000); };
      Promise.all([...d.images].map((im) => (im.complete ? 0 : new Promise((r) => { im.onload = r; im.onerror = r; })))).then(go);
      done('print');
    } catch (err) { APP.notify('Could not print: ' + err.message); }
  }
  /** ⬇️ Download: a "Save As" window where the browser has one (Chrome, Edge), so the user picks the PC or network folder. */
  async function download() {
    if (!complete()) return;
    let bytes;
    try { bytes = await pdfBytes(); } catch (err) { APP.notify('Could not make the PDF: ' + err.message); return; }
    const name = fileName();
    if (window.showSaveFilePicker && window.isSecureContext) {
      try {
        const handle = await window.showSaveFilePicker({ suggestedName: name, types: [{ description: 'PDF document', accept: { 'application/pdf': ['.pdf'] } }] });
        const w = await handle.createWritable();
        await w.write(new Blob([bytes], { type: 'application/pdf' }));
        await w.close();
        APP.notify(`⬇️ Saved as ${handle.name}.`, 'success');
        done('download');
        return;
      } catch (err) {
        if (err && err.name === 'AbortError') return;          // the user closed the Save As window
      }
    }
    const url = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }));
    const a = h('a', { href: url, download: name });
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 60000);
    done('download');
  }
  const fileName = () => `${[cur.form.code, cur.form.title].filter(Boolean).join(' ')} (${P.fmtDate(cur.auto.today, 'mm-dd-yyyy')}).pdf`.replace(/[\\/:*?"<>|]/g, '');

  /** ✉️ Email: choose one A/S, S/S or SCO, add a message, send. Nothing is kept. */
  async function emailBox() {
    if (!complete()) return;
    const box = document.getElementById('fm-email-box');
    box.replaceChildren(h('p', { class: 'muted', text: 'Loading the list…' }));
    let r;
    try { r = await APP.api('forms/recipients'); } catch (err) { box.replaceChildren(errBox('Could not load who to email: ' + err.message)); return; }
    if (!r.recipients.length) {
      box.replaceChildren(h('div', { class: 'alert alert-error', text: 'No one can be chosen yet: no active account has an A/S, S/S or SCO rank. An administrator can check Admin Panel > 📑 Forms.' }));
      return;
    }
    const to = h('select', { id: 'fm-email-to', 'aria-label': 'Email to' }, h('option', { value: '', text: '— choose who to email —' }), r.recipients.map((x) => h('option', { value: String(x.id), text: x.name })));
    const msg = h('textarea', { rows: '2', maxlength: '2000', placeholder: 'Message (optional)', 'aria-label': 'Message with the email' });
    const send = h('button', { type: 'button' }, '✉️ Send');
    send.addEventListener('click', async () => {
      if (!to.value) { APP.notify('Choose who to email the form to.'); to.focus(); return; }
      if (!complete()) return;
      send.disabled = true;
      try {
        const bytes = await pdfBytes();
        const res = await APP.api(`forms/${cur.id}/email`, { method: 'POST', timeoutMs: 60000, body: { to: +to.value, values: cur.values, pdf: P.b64(bytes), message: msg.value } });
        APP.notify('✉️ The form was emailed to ' + res.to + '.', 'success');
        box.replaceChildren();
      } catch (err) { APP.notify('Not emailed: ' + err.message); } finally { send.disabled = false; }
    });
    box.replaceChildren(h('div', { class: 'fm-email' }, h('strong', { text: '✉️ Email this form' }),
      h('label', { for: 'fm-email-to', text: 'To (A/S, S/S or SCO)' }), to, msg,
      h('small', { class: 'muted', text: 'Sent from your account email. The form is not kept on the site.' }),
      h('div', { class: 'row-actions' }, send, h('button', { type: 'button', class: 'btn-secondary', onclick: () => box.replaceChildren() }, '✖️ Cancel'))));
    to.focus();
  }

  // ---------- when the tab opens; keep the draft when the page goes away ----------
  const appRoot = APP.root || document;
  appRoot.addEventListener('ccdf:tab', (e) => { if (e.detail && e.detail.name === 'forms' && !cur) showIndex(); });
  window.addEventListener('pagehide', beaconDraft);
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') beaconDraft(); });
})();
