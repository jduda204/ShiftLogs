/* CCDF End of Shift Report: the "📄 End of Shift Report" tab on the Shift Log.
   The report is entered in stages (one data-collection tab each, with Submit and Reset), shared by everyone
   allowed to use it on the same shift, shown on the End of Shift Report form and printed.
   Server: GET shift-report, POST shift-report/stage, POST shift-report/reset (window.CCDF_APP.api). */
(() => {
  'use strict';
  const APP = window.CCDF_APP, SR = window.CCDF_SR || {};
  const root = document.getElementById('sr-root');
  if (!APP || !root) return;
  const STAGES = SR.stages || {};
  const TIME_RE = /^([01]\d|2[0-3])[0-5]\d$/;
  const NOTES_MAX = 5000;            // hard cap; the real limit is what fits in the notes box on the one-page form
  const NOTES_PT = 8.5;              // the notes always print at this size (never smaller)
  let st = null, current = 'begin', loading = null, clockTimer = null;

  // ---------- small helpers ----------
  const esc = (v) => String(v == null ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  function h(tag, attrs = {}, ...kids) {
    const e = document.createElement(tag);
    Object.entries(attrs || {}).forEach(([k, v]) => {
      if (v == null || v === false) return;
      if (k === 'class') e.className = v;
      else if (k === 'text') e.textContent = v;
      else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
      else e.setAttribute(k, v === true ? '' : v);
    });
    kids.flat().forEach((k) => { if (k != null && k !== false) e.append(k.nodeType ? k : String(k)); });
    return e;
  }
  const saved = (stage) => (st && st.stages && st.stages[stage]) || null;
  /** A stage counts as done once submitted; Fence Check as soon as Central Control has logged a check this shift. */
  /** Fence Check is done when Central Control logged a check this shift, or "No Fence Check Conducted" has a reason. */
  const fenceNone = () => !!(saved('fence') && val('fence').none);
  const done = (stage) => (stage === 'fence' ? (fenceNone() || !!(st && (st.fences || []).length)) : !!saved(stage));
  const doneTitle = (stage) => (saved(stage) ? `Submitted by ${saved(stage).by} at ${saved(stage).at}` : (done(stage) ? 'Filled in from Central Control' : 'Not submitted yet'));
  const val = (stage) => (saved(stage) || {}).values || {};
  const digits = (e) => { e.target.value = e.target.value.replace(/\D/g, '').slice(0, e.target.maxLength > 0 ? e.target.maxLength : 5); };
  const numInput = (attrs) => h('input', Object.assign({ type: 'text', inputmode: 'numeric', maxlength: '5', autocomplete: 'off', class: 'sr-num', oninput: digits }, attrs));
  const timeInput = (attrs) => h('input', Object.assign({ type: 'text', inputmode: 'numeric', maxlength: '4', placeholder: 'HHMM', autocomplete: 'off', class: 'sr-time mono', oninput: digits }, attrs));
  const check = (attrs) => h('input', Object.assign({ type: 'checkbox' }, attrs));

  // ---------- load ----------
  async function load(keepStage = true) {
    if (loading) return loading;
    loading = (async () => {
      try {
        st = await APP.api('shift-report');
        st._skew = st.now * 1000 - Date.now();
        if (!keepStage || !STAGES[current]) current = 'begin';
        render();
      } catch (err) {
        root.replaceChildren(h('div', { class: 'alert alert-error', role: 'alert', text: 'Could not load the Shift Report: ' + err.message }),
          h('button', { type: 'button', class: 'btn-secondary', onclick: () => load() }, '🔄 Try again'));
      } finally { loading = null; }
    })();
    return loading;
  }

  async function send(path, body) {
    const r = await APP.api(path, { method: 'POST', body: Object.assign({ date: st.shift.date, card: st.shift.card }, body) });
    r._skew = r.now * 1000 - Date.now();
    st = r;
    return r;
  }

  // ---------- page ----------
  function render() {
    const s = st.shift;
    const head = h('div', { class: 'sr-head' },
      h('div', {},
        h('h3', { class: 'sr-title' }, '📝 ', st.title || 'END OF SHIFT REPORT'),
        h('div', { class: 'sr-shift' },
          h('span', { class: 'sr-chip' }, '📅 ', s.date_fmt),
          h('span', { class: 'sr-chip' }, '⏰ ', s.card),
          h('span', { class: 'sr-clear', id: 'sr-clear' }))),
      h('div', { class: 'sr-head-btns' },
        h('button', { type: 'button', class: 'btn-danger', onclick: resetAll }, '🗑️ Reset Entire Report')));
    const nav = h('div', { class: 'sr-steps', role: 'tablist', 'aria-label': 'Shift Report stages' });
    let n = 0;
    Object.entries(STAGES).forEach(([key, label]) => {
      n += 1;
      const isDone = done(key);
      nav.append(h('button', {
        type: 'button', role: 'tab', 'data-stage': key, class: 'sr-step' + (key === current ? ' active' : '') + (isDone ? ' done' : ''), 'aria-selected': key === current ? 'true' : 'false',
        title: doneTitle(key), onclick: () => show(key),
      }, h('span', { class: 'sr-step-n' }, isDone ? '✔' : String(n)), label));
    });
    nav.append(h('button', { type: 'button', role: 'tab', 'data-stage': 'form', class: 'sr-step sr-step-form' + (current === 'form' ? ' active' : ''), onclick: () => show('form') },
      h('span', { class: 'sr-step-n' }, '🖨️'), 'Report Form'));
    const body = h('div', { class: 'sr-body', id: 'sr-body' });
    Object.keys(STAGES).forEach((key) => body.append(stagePanel(key)));
    body.append(formPanel());
    root.replaceChildren(head, nav, body);
    show(current);
    paintClear();
    clearInterval(clockTimer);
    clockTimer = setInterval(paintClear, 30000);
  }

  function show(key) {
    current = key;
    if (key === 'booking') { const bp = root.querySelector('.sr-panel[data-stage="booking"]'); if (bp) matchBox(bp); }
    root.querySelectorAll('.sr-step').forEach((b) => {
      const on = b.dataset.stage === key;
      b.classList.toggle('active', on);
      b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    root.querySelectorAll('.sr-panel').forEach((p) => p.classList.toggle('hidden', p.dataset.stage !== key));
    if (key === 'form') refreshForm();
  }

  /** "Clears at ..." under the heading (the entries are deleted 30 minutes after the shift ends). */
  function paintClear() {
    const e = document.getElementById('sr-clear');
    if (!e || !st) return;
    const left = Math.round((st.shift.clears_ts * 1000 - (Date.now() + (st._skew || 0))) / 60000);
    e.textContent = left > 0
      ? `🕒 Entries clear at ${st.shift.clears} (${left >= 60 ? Math.floor(left / 60) + ' h ' + (left % 60) + ' min' : left + ' min'} from now) — print the report before then.`
      : '🕒 This shift\'s report has cleared.';
    e.classList.toggle('sr-clear-soon', left <= 60);
  }

  // ---------- one stage ----------
  function stagePanel(key) {
    const panel = h('form', { class: 'sr-panel hidden', 'data-stage': key, novalidate: true });
    const sv = saved(key);
    panel.append(h('h4', { class: 'sr-panel-title' }, STAGES[key]));
    panel.append(h('p', { class: 'muted sr-status' }, key === 'fence'
      ? (fenceNone() ? `✔ No fence check conducted — reason entered by ${sv.by} at ${sv.at}.`
        : (sv ? `✔ Check chosen by ${sv.by} at ${sv.at}.` : ((st.fences || []).length ? '✔ Filled in automatically from Central Control.' : '⚠️ No fence check from Central Control yet. Retrieve it, or record why no fence check was conducted.')))
      : (sv ? `✔ Submitted by ${sv.by} at ${sv.at}. Change anything and submit again to update it.` : 'Not submitted yet for this shift.')));
    panel.append(FIELDS[key](val(key)));
    if (key === 'notes') queueGauge((val('notes').notes) || '');
    // No browser suggestion bubbles (earlier entries) on the report's fields.
    panel.querySelectorAll('input:not([type=checkbox]):not([type=radio]), textarea').forEach((i) => { i.autocomplete = 'off'; });
    if (key === 'fence') panel.append(fenceButtons(panel));
    else panel.append(h('div', { class: 'row-actions sr-actions' },
      h('button', { type: 'submit' }, '✅ Submit ' + STAGES[key].replace(/^\S+\s/, '')),
      h('button', { type: 'button', class: 'btn-danger', onclick: () => resetStage(key) }, '🔄 Reset')));
    panel.addEventListener('submit', (e) => { e.preventDefault(); submitStage(key, panel); });
    return panel;
  }



  const FIELDS = {
    begin: (v) => countFields('begin', v),
    end: (v) => countFields('end', v),
    rounds: (v) => {
      const t = h('table', { class: 'sr-table' }, h('thead', {}, h('tr', {}, h('th', { text: 'Location' }), h('th', { class: 'sr-c', text: 'Checked' }), h('th', { text: 'Notes' }))));
      const tb = h('tbody');
      st.form.rounds.forEach((l) => {
        const r = v[l] || {};
        tb.append(h('tr', { 'data-key': l }, h('th', { scope: 'row', text: l }),
          h('td', { class: 'sr-c' }, check({ name: 'checked', checked: !!r.checked, 'aria-label': l + ' checked' })),
          h('td', {}, h('input', { type: 'text', name: 'notes', maxlength: '200', autocomplete: 'off', value: roundNotes(l), 'aria-label': l + ' notes' }))));
      });
      t.append(tb);
      return h('div', {}, h('div', { class: 'table-wrap' }, t),
        h('small', { class: 'muted', text: 'Notes start with each location\'s default notes (set by an administrator); change them as needed.' }));
    },
    areas: (v) => {
      const box = h('div');
      const t = h('table', { class: 'sr-table' }, h('thead', {}, h('tr', {}, h('th', { text: 'Area' }), h('th', { class: 'sr-c', text: 'Checked' }), h('th', { text: 'Notes' }))));
      const tb = h('tbody', { 'data-group': 'areas' });
      st.form.areas.forEach((l) => {
        const r = (v.areas || {})[l] || {};
        tb.append(h('tr', { 'data-key': l }, h('th', { scope: 'row', text: l }),
          h('td', { class: 'sr-c' }, check({ name: 'checked', checked: !!r.checked, 'aria-label': l + ' checked' })),
          h('td', {}, h('input', { type: 'text', name: 'notes', maxlength: '200', autocomplete: 'off', value: areaNotes(l), 'aria-label': l + ' notes' }))));
      });
      t.append(tb);
      box.append(h('div', { class: 'table-wrap' }, t));
      [['tools', 'Tool/Equipment Verifications'], ['detectors', 'Metal Detectors']].forEach(([g, title]) => {
        if (!st.form[g].length) return;
        const row = h('div', { class: 'sr-checks', 'data-group': g }, h('span', { class: 'field-label', text: title }));
        st.form[g].forEach((l) => row.append(h('label', { class: 'check sr-yn' }, h('span', { class: 'sr-yn-l', text: l }), check({ 'data-key': l, checked: !!(v[g] || {})[l] }), ' Y')));
        box.append(row);
      });
      box.append(h('small', { class: 'muted', text: 'Notes start with each area\'s default notes (set by an administrator); change them as needed. Checked = Y on the form, unchecked = N.' }));
      return box;
    },
    fence: (v) => {
      const list = st.fences || [];
      const box = h('div');
      box.append(h('p', { class: 'muted', text: 'Filled in from the Fence Checks logged by Central Control during this shift (FENCE CHECK STARTED / COMPLETED). Officer Inside Perimeter goes on the INNER PERIMETER line and Officer Outside Perimeter on the OUTER PERIMETER line.' }));
      const none = h('div', { class: 'sr-fence-none' + (v.none ? '' : ' hidden') },
        h('label', { for: 'sr-fence-reason', class: 'field-label', text: 'Reason no fence check was conducted (required)' }),
        h('textarea', { id: 'sr-fence-reason', name: 'fence_reason', rows: '2', maxlength: '300', text: v.reason || '' }));
      if (v.none) box.append(h('div', { class: 'alert alert-error', text: '🚫 NO FENCE CHECK CONDUCTED — this prints on the form with the reason below.' }));
      if (v.none) { box.append(none); return box; }   // "No fence check conducted": just the reason
      if (!list.length) {
        if (!v.none) box.append(h('div', { class: 'alert alert-error', text: 'No fence check has been logged by Central Control this shift. Click 🔄 Reset and Retrieve from Central Control after it is logged, or 🚫 No Fence Check Conducted and enter the reason. One of the two is required.' }));
        box.append(none);
        return box;
      }
      const cur = fenceCheck();
      const t = h('table', { class: 'sr-table' }, h('thead', {}, h('tr', {}, h('th', { class: 'sr-c', text: 'On the form' }), h('th', { text: 'Officer Inside (Inner)' }), h('th', { text: 'Officer Outside (Outer)' }), h('th', { text: 'Start' }), h('th', { text: 'End' }))));
      const tb = h('tbody');
      list.forEach((c) => tb.append(h('tr', {},
        h('td', { class: 'sr-c' }, h('input', { type: 'radio', name: 'check', value: String(c.id), checked: cur && cur.id === c.id, 'aria-label': `Use the fence check started ${c.start}` })),
        h('td', { text: c.inside }), h('td', { text: c.outside }), h('td', { text: c.start }), h('td', { text: c.end || 'still running' }))));
      t.append(tb);
      box.append(h('div', { class: 'table-wrap' }, t));
      if (list.length > 1) box.append(h('small', { class: 'muted', text: 'More than one check this shift: the latest is used unless you pick another and click Use the chosen check.' }));
      box.append(none);
      return box;
    },
    booking: (v) => {
      const box = h('div');
      const g = h('div', { class: 'grid-2 sr-booking' });
      const num = (id, name, label) => h('div', { class: 'form-group' }, h('label', { for: id, text: label }), numInput({ id, name, value: v[name] ?? '', placeholder: '0', oninput: (e) => { digits(e); matchBox(box); } }));
      const txt = (id, name, label) => h('div', { class: 'form-group' }, h('label', { for: id, text: label }), h('input', { type: 'text', id, name, maxlength: '300', value: v[name] || '' }));
      g.append(num('sr-intakes', 'intakes', 'Intakes'), num('sr-releases', 'releases', 'Releases'),
        num('sr-late', 'late', 'Intakes not completed within 8 hours'), txt('sr-late-reason', 'late_reason', 'Reason'),
        num('sr-over8', 'over8', 'Inmates Housed in Booking over 8 hours'), txt('sr-over8-reason', 'over8_reason', 'Reason'));
      box.append(g);
      box.append(h('div', { class: 'sr-match', id: 'sr-match', role: 'status' }));
      box.append(h('div', { class: 'form-group sr-diff-reason hidden' }, h('label', { for: 'sr-diff-reason', text: 'Reason the totals do not match (required)' }),
        h('input', { type: 'text', id: 'sr-diff-reason', name: 'diff_reason', maxlength: '300', value: v.diff_reason || '' })));
      setTimeout(() => matchBox(box), 0);
      return box;
    },
    monitor: (v) => {
      const box = h('div');
      for (let i = 0; i < (st.form.monitor || 2); i++) {
        const r = (v.monitor || [])[i] || {};
        box.append(h('div', { class: 'sr-monitor-line', 'data-i': String(i) },
          h('strong', { class: 'sr-monitor-n', text: `Count ${i + 1}` }),
          h('div', { class: 'form-group' }, h('label', { for: `sr-mt-${i}`, text: 'Count Time' }), timeInput({ id: `sr-mt-${i}`, name: 'time', value: r.time || '' })),
          h('div', { class: 'form-group' }, h('label', { for: `sr-mb-${i}`, text: 'Count Observed By' }), h('input', { type: 'text', id: `sr-mb-${i}`, name: 'by', maxlength: '100', autocomplete: 'off', value: r.by || '', placeholder: 'Rank and name' }))));
      }
      return box;
    },
    notes: (v) => h('div', {},
      h('div', { class: 'form-group' }, h('label', { for: 'sr-notes', text: 'All non-routine, extra posts and/or unusual activities' }),
        h('textarea', { id: 'sr-notes', name: 'notes', rows: '8', maxlength: String(NOTES_MAX), text: v.notes || '', 'aria-describedby': 'sr-notes-gauge', oninput: (e) => queueGauge(e.target.value) }),
        h('div', { class: 'sr-gauge', id: 'sr-notes-gauge', role: 'status', 'aria-live': 'polite' })),
      h('p', { class: 'sr-sup' }, 'Shift Supervisor printed name: ', h('strong', { text: st.user || '' }), h('span', { class: 'muted', text: ' (the rank and name of whoever is signed in when the report is printed, downloaded or emailed)' })),
      h('small', { class: 'muted', text: 'Signatures, dates and the ADO lines are completed by hand on the printed report.' })),
  };

  /**
   * Totals Match: Beginning Count Total Inmates + Intakes = Ending Count Total Inmates + Releases.
   * Returns { b, e, i, r, left, right, ok } (ok null until both counts are submitted).
   */
  function matchOf(intakes, releases) {
    const b = saved('begin') ? +saved('begin').total : null, e = saved('end') ? +saved('end').total : null;
    const i = +(intakes || 0), r = +(releases || 0);
    if (b === null || e === null) return { b, e, i, r, ok: null };
    return { b, e, i, r, left: b + i, right: e + r, ok: b + i === e + r };
  }
  /** The green / red Totals Match box on the Booking Numbers tab (live while typing). */
  function matchBox(box) {
    const out = box.querySelector('#sr-match'), why = box.querySelector('.sr-diff-reason');
    if (!out) return;
    const m = matchOf(box.querySelector('[name=intakes]').value, box.querySelector('[name=releases]').value);
    out.classList.remove('is-match', 'is-nomatch');
    if (m.ok === null) {
      out.textContent = 'Totals Match: waiting for ' + [m.b === null ? 'the Beginning Count' : '', m.e === null ? 'the Ending Count' : ''].filter(Boolean).join(' and ') + ' to be submitted.';
      why.classList.add('hidden');
      return;
    }
    out.classList.add(m.ok ? 'is-match' : 'is-nomatch');
    out.replaceChildren(h('strong', { text: m.ok ? '✔ Totals Match: YES' : '✖ Totals Match: NO' }),
      h('span', { text: `Beginning ${m.b} + Intakes ${m.i} = ${m.left}` }), h('span', { text: `Ending ${m.e} + Releases ${m.r} = ${m.right}` }));
    why.classList.toggle('hidden', m.ok);
  }

  /** An Area of Responsibility's notes: what was submitted, else its default notes. */
  function areaNotes(l) {
    const r = (val('areas').areas || {})[l];
    if (r && saved('areas')) return r.notes || '';
    return (st.form.area_notes || {})[l] || '';
  }
  /** A Housing Rounds location's notes: what was submitted, else its default narrative. */
  function roundNotes(l) {
    const r = val('rounds')[l];
    if (r && saved('rounds')) return r.notes || '';
    return (st.form.narratives || {})[l] || '';
  }
  /** The Central Control fence check on the form: the one chosen on the Fence Check tab, else the latest. */
  function fenceCheck() {
    const list = st.fences || [];
    if (!list.length) return null;
    const pick = +(val('fence').check || 0);
    return list.find((c) => c.id === pick) || list[list.length - 1];
  }
  const yn = (stage, g, l) => (saved(stage) ? (((val(stage)[g] || {})[l]) ? 'Y' : 'N') : '');

  function countFields(key, v) {
    const g = h('div', { class: 'sr-counts' });
    const totalOut = h('output', { class: 'sr-total-inmates', id: `sr-${key}-total`, 'aria-live': 'polite' });
    const recalc = () => {
      let t = 0;
      g.querySelectorAll('input[data-key]').forEach((i) => { if (i.dataset.total === '1') t += +(i.value || 0); });
      totalOut.textContent = String(t);
    };
    st.form.counts.forEach((c, i) => {
      const id = `sr-${key}-${i}`;
      g.append(h('div', { class: 'form-group' }, h('label', { for: id }, c.label, c.total ? '' : h('span', { class: 'muted', text: ' (not in total)' })),
        numInput({ id, 'data-key': c.label, 'data-total': c.total ? '1' : '0', 'data-zero': c.zero ? '1' : '0', value: v[c.label] ?? '', placeholder: c.zero ? '0' : null, oninput: (e) => { digits(e); recalc(); } })));
    });
    const tot = h('div', { class: 'form-group sr-total-row' }, h('label', { for: `sr-${key}-total`, text: 'Total Inmates' }), totalOut);
    recalc();
    return h('div', {}, g, tot, h('small', { class: 'muted', text: 'Lines showing a gray 0 can be left blank (they count as 0). Total Inmates adds up as you type.' }));
  }

  // ---------- read a stage's fields ----------
  function collect(key, panel) {
    const q = (s) => panel.querySelector(s);
    const rowsOf = (sel) => [...panel.querySelectorAll(sel)];
    switch (key) {
      case 'begin':
      case 'end': {
        const v = {};
        for (const i of rowsOf('input[data-key]')) {
          if (i.value.trim() === '' && i.dataset.zero !== '1') { i.focus(); return { error: `Enter the ${i.dataset.key} count.` }; }
          v[i.dataset.key] = i.value.trim() === '' ? '0' : i.value.trim();
        }
        return { values: v };
      }
      case 'rounds': {
        const v = {};
        rowsOf('tbody tr[data-key]').forEach((tr) => { v[tr.dataset.key] = { checked: tr.querySelector('[name=checked]').checked, notes: tr.querySelector('[name=notes]').value }; });
        return { values: v };
      }
      case 'areas': {
        const v = { areas: {}, tools: {}, detectors: {} };
        rowsOf('tbody[data-group=areas] tr[data-key]').forEach((tr) => { v.areas[tr.dataset.key] = { checked: tr.querySelector('[name=checked]').checked, notes: tr.querySelector('[name=notes]').value }; });
        ['tools', 'detectors'].forEach((g) => rowsOf(`[data-group=${g}] input[data-key]`).forEach((i) => { v[g][i.dataset.key] = i.checked; }));
        return { values: v };
      }
      case 'fence': {
        const box = panel.querySelector('.sr-fence-none');
        if (box && !box.classList.contains('hidden')) {
          const why = q('[name=fence_reason]').value.trim();
          if (why.length < 3) { q('[name=fence_reason]').focus(); return { error: 'Enter the reason no fence check was conducted.' }; }
          return { values: { none: true, reason: why } };
        }
        const r = panel.querySelector('input[name=check]:checked');
        if (!r) return { error: 'No fence check from Central Control: retrieve it, or click 🚫 No Fence Check Conducted and enter the reason.' };
        return { values: { check: +r.value } };
      }
      case 'monitor': {
        const v = { monitor: [] };
        for (const tr of rowsOf('.sr-monitor-line')) {
          const t = tr.querySelector('[name=time]');
          if (t.value && !TIME_RE.test(t.value)) { t.focus(); return { error: `Count ${+tr.dataset.i + 1}: Count Time must be 4 digits, 0000-2359 (HHMM).` }; }
          v.monitor.push({ time: t.value, by: tr.querySelector('[name=by]').value });
        }
        return { values: v };
      }
      case 'booking': {
        const v = {};
        ['intakes', 'releases', 'late', 'late_reason', 'over8', 'over8_reason', 'diff_reason'].forEach((n) => { v[n] = q(`[name=${n}]`).value; });
        if (+v.late > 0 && !v.late_reason.trim()) { q('[name=late_reason]').focus(); return { error: 'Enter the Reason for the intakes not completed within 8 hours.' }; }
        if (+v.over8 > 0 && !v.over8_reason.trim()) { q('[name=over8_reason]').focus(); return { error: 'Enter the Reason for the inmates housed in Booking over 8 hours.' }; }
        const m = matchOf(v.intakes, v.releases);
        if (m.ok === false && !v.diff_reason.trim()) { q('[name=diff_reason]').focus(); return { error: `The totals do not match (${m.left} vs ${m.right}). Enter the reason for the difference.` }; }
        if (m.ok !== false) v.diff_reason = '';
        return { values: v };
      }
      case 'notes':
        return { values: { notes: q('[name=notes]').value } };
      default:
        return { error: 'Unknown stage.' };
    }
  }

  async function submitStage(key, panel) {
    const c = collect(key, panel);
    if (c.error) { APP.notify(c.error); return; }
    if (key === 'notes') {
      let room = null;
      try { room = await notesRoom(c.values.notes || ''); } catch (e) { room = null; }
      if (room && room.used > room.cap) { APP.notify(`The notes are too long for the one-page report (${room.used - room.cap} line${room.used - room.cap === 1 ? '' : 's'} over). Shorten them, then submit.`); return; }
    }
    const btn = panel.querySelector('button[type=submit]');
    btn.disabled = true;
    try {
      await send('shift-report/stage', { stage: key, values: c.values });
      const total = (key === 'begin' || key === 'end') ? ` — TOTAL ${saved(key).total}` : '';
      APP.notify(`${STAGES[key].replace(/^\S+\s/, '')} submitted${total}.`, 'success');
      replacePanel(key);
    } catch (err) {
      APP.notify('Not saved: ' + err.message);
      if (err.status === 409) load();
    } finally { btn.disabled = false; }
  }

  /** Fence Check buttons: use a chosen check, Reset and Retrieve from Central Control, No Fence Check Conducted. */
  function fenceButtons(panel) {
    const has = (st.fences || []).length > 0;
    const row = h('div', { class: 'row-actions sr-actions' });
    const noneBox = () => panel.querySelector('.sr-fence-none');
    const save = h('button', { type: 'submit', class: fenceNone() ? '' : 'hidden', 'data-fence': 'save' }, '💾 Save — No Fence Check Conducted');
    if (has && !fenceNone()) row.append(h('button', { type: 'submit', 'data-fence': 'use' }, '✅ Use the chosen check'));
    row.append(h('button', { type: 'button', class: 'btn-secondary', onclick: retrieveFence }, '🔄 Reset and Retrieve from Central Control'));
    if (!fenceNone()) {
      row.append(h('button', { type: 'button', class: 'btn-danger', onclick: () => {
        const b = noneBox();
        if (!b) return;
        b.classList.remove('hidden');
        save.classList.remove('hidden');
        panel.querySelectorAll('[data-fence=use]').forEach((x) => x.classList.add('hidden'));
        b.querySelector('textarea').focus();
      } }, '🚫 No Fence Check Conducted'));
    }
    row.append(save);
    return row;
  }

  /** Clears the Fence Check tab (chosen check or "no fence check" reason) and reads Central Control's checks again. */
  async function retrieveFence() {
    try {
      await send('shift-report/reset', { stage: 'fence' });
      replacePanel('fence');
      const n = (st.fences || []).length;
      APP.notify(n ? `Retrieved ${n} fence check${n === 1 ? '' : 's'} from Central Control.` : 'Central Control has not logged a fence check this shift.', n ? 'success' : 'error');
    } catch (err) {
      APP.notify('Not retrieved: ' + err.message);
      if (err.status === 409) load();
    }
  }

  async function resetStage(key) {
    const name = STAGES[key].replace(/^\S+\s/, '');
    if (!window.confirm(`Reset the ${name}? Everything entered on this tab is cleared for this shift, for everyone using the Shift Report.`)) return;
    try {
      await send('shift-report/reset', { stage: key });
      APP.notify(`${name} was reset.`, 'success');
      replacePanel(key);
    } catch (err) {
      APP.notify('Not reset: ' + err.message);
      if (err.status === 409) load();
    }
  }

  /** Reset Entire Report: clears every tab of this shift's report (after a confirmation). */
  async function resetAll() {
    if (!window.confirm(`Reset the ENTIRE End of Shift Report for ${st.shift.date_fmt} ${st.shift.card}?\n\nEvery tab except Fence Check (filled from Central Control) is cleared for this shift, for everyone using the report. This cannot be undone.`)) return;
    try {
      await send('shift-report/reset', { stage: 'all' });
      current = 'begin';
      render();
      APP.notify('The entire End of Shift Report was reset.', 'success');
    } catch (err) {
      APP.notify('Not reset: ' + err.message);
      if (err.status === 409) load();
    }
  }

  /** After a save or reset: rebuild that tab (and the stage marks) but keep what is typed on the other tabs. */
  function replacePanel(key) {
    const old = root.querySelector(`.sr-panel[data-stage="${key}"]`);
    if (old) old.replaceWith(stagePanel(key));
    const bp = root.querySelector('.sr-panel[data-stage="booking"]');
    if (bp && key !== 'booking') matchBox(bp);   // a new Beginning / Ending Count total changes Totals Match
    root.querySelectorAll('.sr-step').forEach((b) => {
      const k = b.dataset.stage;
      if (!STAGES[k]) return;
      b.classList.toggle('done', done(k));
      b.querySelector('.sr-step-n').textContent = done(k) ? '✔' : String(Object.keys(STAGES).indexOf(k) + 1);
      b.title = doneTitle(k);
    });
    show(key);
  }

  // ---------- the End of Shift Report form ----------
  function formPanel() {
    const panel = h('div', { class: 'sr-panel hidden', 'data-stage': 'form' });
    panel.append(h('div', { class: 'row-actions sr-actions' },
      h('button', { type: 'button', onclick: printForm }, '🖨️ Print'),
      h('button', { type: 'button', class: 'btn-secondary', onclick: downloadPdf }, '⬇️ Download PDF'),
      h('button', { type: 'button', class: 'btn-secondary', id: 'sr-email-btn', onclick: emailPdf }, '✉️ Email Report')));
    panel.append(h('div', { class: 'sr-email-box' },
      h('div', { class: 'muted', id: 'sr-email-to' }),
      h('label', { for: 'sr-email-msg', class: 'field-label', text: 'Message with the email (optional)' }),
      h('textarea', { id: 'sr-email-msg', rows: '2', maxlength: '2000', placeholder: 'e.g. Count cleared at 1730.' })));
    panel.append(h('p', { class: 'muted', id: 'sr-missing' }));
    panel.append(h('iframe', { id: 'sr-frame', class: 'sr-frame', title: 'End of Shift Report form' }));
    return panel;
  }

  function refreshForm() {
    const f = document.getElementById('sr-frame');
    if (!f) return;
    f.srcdoc = reportDoc();
    const missing = Object.keys(STAGES).filter((k) => !done(k)).map((k) => STAGES[k].replace(/^\S+\s/, ''));
    const m = document.getElementById('sr-missing');
    if (m) m.textContent = missing.length ? '⚠️ Not submitted yet: ' + missing.join(', ') + ' (blank on the form).' : '✔ Every part has been submitted.';
    const to = document.getElementById('sr-email-to'), em = (st.email || {});
    if (to) to.textContent = (em.to || []).length ? `✉️ Email goes to: ${em.to.join(', ')} — from you (${em.from || 'your account email'}).` : '✉️ No email recipients are set yet (Admin Panel > Shift Report).';
    const eb = document.getElementById('sr-email-btn');
    if (eb) eb.disabled = !(em.to || []).length;
  }

  /** Fence Check must have Central Control times or a reason no check was conducted before the report goes out. */
  function fenceReady() {
    if (done('fence')) return true;
    APP.notify('Fence Check: there are no times from Central Control and no reason it was not conducted. Open the Fence Check tab and retrieve the check or click 🚫 No Fence Check Conducted.');
    return false;
  }

  function printForm() {
    if (!fenceReady()) return;
    const f = document.getElementById('sr-frame');
    if (!f || !f.contentWindow) return;
    try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) { APP.notify('Could not print: ' + e.message); }
  }

  /** Everything that goes on the form, worked out once for the screen/print copy and the PDF. */
  function model(notesText) {
    const b = val('begin'), e = val('end'), a = val('areas'), k = val('booking'), mo = val('monitor');
    const n = notesText == null ? val('notes') : Object.assign({}, val('notes'), { notes: notesText });
    const fc = fenceNone() ? null : fenceCheck();
    const fenceRow = (label, who) => ({ label, officer: fc ? fc[who] : '', start: fc ? fc.start : '', end: fc ? fc.end : '' });
    return {
      facility: st.facility, title: st.title, date: st.shift.date_fmt, card: st.shift.card, revision: st.revision || '',
      rounds: st.form.rounds.map((l) => ({ label: l, checked: !!((val('rounds')[l] || {}).checked), notes: roundNotes(l) })),
      areas: st.form.areas.map((l) => ({ label: l, checked: !!(((a.areas || {})[l] || {}).checked), notes: areaNotes(l) })),
      tools: st.form.tools.map((l) => ({ label: l, yn: yn('areas', 'tools', l) })),
      detectors: st.form.detectors.map((l) => ({ label: l, yn: yn('areas', 'detectors', l) })),
      fence: [fenceRow('INNER PERIMETER', 'inside'), fenceRow('OUTER PERIMETER', 'outside')],
      fenceNone: fenceNone() ? (val('fence').reason || '') : null,   // "No fence check conducted" and its reason
      counts: st.form.counts.map((c) => ({ label: c.label, begin: b[c.label] ?? '', end: e[c.label] ?? '' })),
      totals: { begin: saved('begin') ? saved('begin').total : '', end: saved('end') ? saved('end').total : '' },
      monitor: Array.from({ length: st.form.monitor || 2 }, (_, i) => (mo.monitor || [])[i] || { time: '', by: '' }),
      intakes: k.intakes ?? '', releases: k.releases ?? '', late: k.late ?? '', late_reason: k.late_reason || '', over8: k.over8 ?? '', over8_reason: k.over8_reason || '',
      notes: n.notes || '', supervisor: st.user || '',   // always the signed-in user's rank and name
    };
  }

  const FORM_CSS = `
    @page { size: letter portrait; margin: 0.4in; }
    * { box-sizing: border-box; }
    /* One letter page (8.5 x 11 in less the 0.4 in margins), always filled: the notes box takes whatever room is left. */
    html { background: #e5e7eb; }
    body { font-family: Arial, Helvetica, sans-serif; font-size: 9.5pt; color: #000; background: #fff; margin: 14px auto; width: 7.7in; height: 10.15in;
      display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 0 0 14px #fff, 0 2px 18px 14px rgba(0,0,0,.25); }
    body > * { flex: 0 0 auto; }
    @media print { html { background: #fff; } body { margin: 0 auto; box-shadow: none; } }
    .hd { text-align: center; line-height: var(--hl, 1.35); margin-bottom: var(--gp, 8px); }
    .hd .fac { font-weight: 700; font-size: 12pt; text-transform: uppercase; }
    .hd .ttl { font-weight: 700; font-size: 10pt; }
    .hd .dt, .hd .cd { font-size: 11.5pt; }
    .note { font-size: 8.5pt; margin: 4px 0 1px; }
    table { width: 100%; border-collapse: collapse; }
    td, th { border: 1px solid #000; padding: 1px 4px; height: var(--rh, 15px); font-size: var(--fs, 8.5pt); vertical-align: middle; line-height: 1.15; }
    th { font-weight: 700; }
    .bar { background: #d9d9d9; font-weight: 700; text-align: center; border: 2px solid #000; }
    .c { text-align: center; }
    .lbl { text-align: center; }
    .box { display: inline-block; width: 13px; height: 13px; border: 1px solid #555; text-align: center; line-height: 12px; font-size: 10pt; font-weight: 700; }
    .gap td { border-left: 0; border-right: 0; height: var(--gp, 8px); }
    .blue { color: #1d4ed8; text-align: center; }
    .yn { font-weight: 700; font-size: 10pt; }
    .fence-none { height: calc(var(--rh, 15px) * 2); padding: 2px 6px; }
    .ln { display: inline-block; min-width: 70px; border-bottom: 1px solid #000; padding: 0 4px; text-align: center; }
    .ln.w { min-width: 260px; text-align: left; }
    .line { display: grid; grid-template-columns: 1fr 1fr; gap: var(--lg, 6px) 24px; margin: var(--gp, 8px) 0; }
    .notes { flex: 1 1 auto !important; min-height: 0; overflow: hidden; border: 2px solid #000; border-top: 0; padding: 6px 8px; white-space: pre-wrap; font-size: 8.5pt !important; }
    .cnt th, .cnt td { white-space: nowrap; }
    .cnt .upline { white-space: nowrap; padding-left: 6px; }
    .cnt .ln.sm { min-width: 30px; }
    .cnt .ln.wr { min-width: 90px; }
    .sig { display: grid; grid-template-columns: 1fr 1fr; gap: var(--sg, 28px) 60px; margin-top: calc(var(--sg, 28px) + 6px); font-size: 8pt; font-weight: 700; }
    .sig .s { border-top: 1px solid #000; padding-top: 2px; display: flex; justify-content: space-between; position: relative; }
    .sig .v { position: absolute; bottom: 100%; left: 0; right: 0; text-align: center; font-weight: 400; font-size: 10.5pt; line-height: 1; padding-bottom: 1px; }
    .rev { text-align: right; font-size: 8pt; margin-top: 10px; }
  `;

  function reportDoc() {
    const m = model();
    const box = (on) => `<span class="box">${on ? '✓' : ''}</span>`;
    let html = `<div class="hd"><div class="fac">${esc(m.facility)}</div><div class="ttl">${esc(m.title)}</div>
      <div class="dt">${esc(m.date)}</div><div class="cd">${esc(m.card)}</div></div>
      <div class="note">These are visual inspections unless otherwise noted</div>`;
    html += '<table><tr><td class="bar" colspan="3">HOUSING ROUNDS</td></tr><tr><th style="width:13%">LOCATION</th><th style="width:7%">CHECKED</th><th>NOTES</th></tr>';
    m.rounds.forEach((x) => { html += `<tr><th class="lbl">${esc(x.label)}</th><td class="c">${box(x.checked)}</td><td>${esc(x.notes)}</td></tr>`; });
    html += '<tr class="gap"><td colspan="3"></td></tr>';
    html += '<tr><td class="bar" colspan="3">AREAS OF RESPONSIBILITY</td></tr></table><table><tr><th style="width:20%">AREA</th><th style="width:7%">CHECKED</th><th>NOTES</th></tr>';
    m.areas.forEach((x) => { html += `<tr><td class="lbl">${esc(x.label)}</td><td class="c">${box(x.checked)}</td><td>${esc(x.notes)}</td></tr>`; });
    html += '<tr class="gap"><td colspan="3"></td></tr></table>';
    const cols = Math.max(m.tools.length, m.detectors.length);
    if (cols) {
      html += '<table><tr><th style="width:27%"></th>' + Array.from({ length: cols }, () => '<th></th><th style="width:8%">CHECKED</th>').join('') + '</tr>';
      [['Tool/Equipment Verifications', m.tools], ['Metal Detectors', m.detectors]].forEach(([title, list]) => {
        if (!list.length) return;
        html += `<tr><td class="lbl">${esc(title)}</td>` + Array.from({ length: cols }, (_, i) => (list[i] ? `<td class="lbl">${esc(list[i].label)}</td><td class="c yn">${esc(list[i].yn)}</td>` : '<td></td><td></td>')).join('') + '</tr>';
      });
      html += '</table>';
    }
    html += '<table style="margin-top:8px"><tr><td class="bar" colspan="7">FENCE CHECK</td></tr>';
    if (m.fenceNone !== null) html += `<tr><td colspan="7" class="fence-none"><b>NO FENCE CHECK CONDUCTED</b> &nbsp; Reason: ${esc(m.fenceNone)}</td></tr>`;
    else m.fence.forEach((x) => { html += `<tr><td class="lbl" style="width:22%">${esc(x.label)}</td><td class="lbl" style="width:8%">OFFICER</td><td style="width:22%">${esc(x.officer)}</td><td class="lbl" style="width:10%">START TIME</td><td class="c" style="width:9%">${esc(x.start)}</td><td class="lbl" style="width:10%">END TIME</td><td class="c">${esc(x.end)}</td></tr>`; });
    html += '</table>';
    html += '<table style="margin-top:8px"><tr><td class="bar">COUNT and BOOKING</td></tr></table>';
    // Booking lines moved up to the right, under Count Monitoring, as far as there are free rows beside the counts.
    const upN = Math.min(3, Math.max(0, m.counts.length + 1 - m.monitor.length));
    const upLine = [
      `INTAKES: <span class="ln">${esc(m.intakes)}</span> &nbsp; RELEASES: <span class="ln">${esc(m.releases)}</span>`,
      `Intakes not completed within 8 hours: <span class="ln sm">${esc(m.late)}</span> &nbsp; Reason: <span class="ln wr">${esc(m.late_reason)}</span>`,
      `Inmates Housed in Booking over 8 hours: <span class="ln sm">${esc(m.over8)}</span> &nbsp; Reason: <span class="ln wr">${esc(m.over8_reason)}</span>`];
    const rows = Math.max(m.counts.length + 1, m.monitor.length);
    html += '<table class="cnt"><tr><th style="width:14%"></th><th style="width:15%">Beginning Count</th><th style="width:15%">Ending Count</th><td style="border:0;width:3%"></td><th colspan="4">Count Monitoring</th></tr>';
    for (let i = 0; i < rows; i++) {
      let left;
      if (i < m.counts.length) { const c = m.counts[i]; left = `<td style="text-align:right">${esc(c.label)}:</td><td class="blue">${esc(c.begin)}</td><td class="blue">${esc(c.end)}</td>`; }
      else if (i === m.counts.length) left = `<td style="text-align:right;font-weight:700;white-space:nowrap">TOTAL INMATES:</td><td class="blue"><b>${esc(m.totals.begin)}</b></td><td class="blue"><b>${esc(m.totals.end)}</b></td>`;
      else left = '<td style="border:0"></td><td style="border:0"></td><td style="border:0"></td>';
      const mo = m.monitor[i] || null;
      const right = mo ? `<td style="width:10%">Count Time:</td><td class="c" style="width:7%">${esc(mo.time)}</td><td style="width:16%">Count Observed By:</td><td>${esc(mo.by)}</td>`
        : (i - m.monitor.length < upN ? `<td style="border:0" colspan="4" class="upline">${upLine[i - m.monitor.length]}</td>` : '<td style="border:0" colspan="4"></td>');
      html += `<tr>${left}<td style="border:0"></td>${right}</tr>`;
    }
    html += '</table>';
    const below = (upN < 1 ? `<div>INTAKES: <span class="ln">${esc(m.intakes)}</span></div><div>RELEASES: <span class="ln">${esc(m.releases)}</span></div>` : '')
      + (upN < 2 ? `<div>Intakes not completed within 8 hours: <span class="ln">${esc(m.late)}</span></div><div>Reason: <span class="ln w">${esc(m.late_reason)}</span></div>` : '')
      + (upN < 3 ? `<div>Inmates Housed in Booking over 8 hours: <span class="ln">${esc(m.over8)}</span></div><div>Reason: <span class="ln w">${esc(m.over8_reason)}</span></div>` : '');
    html += below ? `<div class="line">${below}</div>` : '<div style="height:var(--gp, 8px)"></div>';
    // Totals Match is for the supervisors on screen only: not on the printed report.
    html += '<table><tr><td class="bar">ALL NON-ROUTINE, EXTRA POSTS AND/OR UNUSUAL ACTIVITIES SHOULD BE NOTATED BELOW</td></tr></table>';
    html += `<div class="notes">${esc(m.notes)}</div>`;
    html += `<div class="sig">
      <div class="s"><span class="v">${esc(m.supervisor)}</span><span>SHIFT SUPERVISOR Printed Name</span></div>
      <div class="s"><span>ADO Printed Name</span></div>
      <div class="s"><span class="v" style="left:55%;right:0">${esc(m.date)}</span><span>SHIFT SUPERVISOR Signature</span><span style="margin-right:20%">Date</span></div>
      <div class="s"><span>ADO Signature</span><span style="margin-right:12%">Date</span></div></div>`;
    html += `<div class="rev">${esc(m.revision)}</div>`;
    // One page: the form is shrunk to fit a letter page (10.2 in of printable height) when it runs longer.
    const fitScript = '<script>(function(){'
      + 'var L=[[15,8.5,8,6,28],[14,8.25,7,5,24],[13,8,6,4,20],[12,7.75,5,4,16],[11,7.5,4,3,16],[10,7,3,2,16],[9,6.75,2,1,14],[8.5,6.5,2,1,12]];'
      + 'function fit(){var b=document.body,n=document.querySelector(".notes"),r=document.documentElement.style;'
      + 'b.style.zoom=1;b.style.width="";b.style.height="";'
      // too tall = the notes box has no room for its text (or less than 70px), or the page itself overflows
      + 'function need(){return n.scrollHeight>n.clientHeight+1||n.clientHeight<70||b.scrollHeight>b.clientHeight+1;}'
      + 'for(var i=0;i<L.length;i++){r.setProperty("--rh",L[i][0]+"px");r.setProperty("--fs",L[i][1]+"pt");r.setProperty("--gp",L[i][2]+"px");r.setProperty("--lg",L[i][3]+"px");r.setProperty("--sg",L[i][4]+"px");r.setProperty("--hl",i>4?"1.15":"1.35");if(!need())return;}'
      // the notes keep their size (8.5 pt): only the rows above get shorter
      // last resort: scale everything, keeping the page full size
      + 'for(var z=0.97;z>0.5&&need();z-=0.03){b.style.zoom=z;b.style.width=(7.7/z)+"in";b.style.height=(10.15/z)+"in";}}'
      + 'window.addEventListener("load",fit);window.addEventListener("beforeprint",fit);})();<\/script>';
    return `<!DOCTYPE html><html><head><meta charset="utf-8"><title>${esc(fileName().replace(/\.pdf$/, ''))}</title><style>${FORM_CSS}</style></head><body>${html}${fitScript}</body></html>`;
  }

  // ---------- PDF (Download and Email), drawn with pdf-lib ----------
  const fileName = () => `End of Shift Report (${st.shift.date_fmt.replace(/\//g, '-')} ${st.shift.card.replace(/[\\/:*?"<>|]/g, '')}).pdf`;
  let pdfLibLoading = null;
  function loadPdfLib() {
    if (window.PDFLib) return Promise.resolve(window.PDFLib);
    if (!pdfLibLoading) {
      pdfLibLoading = new Promise((resolve, reject) => {
        const sc = document.createElement('script');
        sc.src = SR.pdfLib; sc.async = true;
        sc.onload = () => (window.PDFLib ? resolve(window.PDFLib) : reject(new Error('PDF library did not load.')));
        sc.onerror = () => { pdfLibLoading = null; reject(new Error('PDF library could not be loaded. Check the connection.')); };
        document.head.appendChild(sc);
      });
    }
    return pdfLibLoading;
  }

  /** The report always fits on one page: rows get shorter (and long notes smaller) until it does. */
  async function makePdf() {
    let last = null;
    for (const RH of [12, 11, 10, 9, 8]) {
      last = await buildPdf(RH);
      if (last.ok) break;
    }
    return last.doc.save();
  }

  /** Gauge under the notes box: how much of the notes box on the one-page form is used (the print size is fixed). */
  let gaugeTimer = null, gaugeRun = 0, notesOver = false;
  function queueGauge(text) {
    clearTimeout(gaugeTimer);
    const g = document.getElementById('sr-notes-gauge');
    if (g && !g.textContent) g.textContent = 'Checking the room left…';
    gaugeTimer = setTimeout(() => paintGauge(text), 400);
  }
  /** Lines the notes take and the lines the box holds, with the rows above as short as they go. */
  async function notesRoom(text) {
    const r = await buildPdf(8, text);                 // the most room the box can get (rows above at their shortest)
    return { used: r.notesLines, cap: r.notesCap };
  }
  async function paintGauge(text) {
    const g = document.getElementById('sr-notes-gauge');
    if (!g) return;
    const run = ++gaugeRun;
    let room = null;
    try { room = await notesRoom(text || ''); } catch (e) { room = null; }
    if (run !== gaugeRun) return;                       // a newer check is on its way
    const len = (text || '').length;
    const count = `${len.toLocaleString()} characters`;
    if (!room) { g.className = 'sr-gauge'; g.textContent = count; return; }
    notesOver = room.used > room.cap;
    const left = room.cap - room.used;
    const lvl = notesOver ? 'bad' : (left <= 2 ? 'warn' : 'ok');
    const msg = notesOver ? `⛔ Too long for the one-page report: ${room.used - room.cap} line${room.used - room.cap === 1 ? '' : 's'} over — shorten the notes`
      : `✔ ${room.used} of ${room.cap} lines used (${left} left) — prints at ${NOTES_PT} pt`;
    g.className = 'sr-gauge is-' + lvl;
    g.replaceChildren(h('strong', { text: msg }), h('span', { class: 'sr-gauge-count', text: count }));
  }

  async function buildPdf(RH, notesText) {
    const { PDFDocument, StandardFonts, rgb } = await loadPdfLib();
    let over = false;
    const m = model(notesText);
    const doc = await PDFDocument.create();
    doc.setTitle(fileName().replace(/\.pdf$/, ''));
    doc.setAuthor(st.user || '');
    const F = await doc.embedFont(StandardFonts.Helvetica), B = await doc.embedFont(StandardFonts.HelveticaBold);
    const W = 612, H = 792, M = 29, X0 = M, X1 = W - M, BOTTOM = M + 10;
    const black = rgb(0, 0, 0), gray = rgb(0.85, 0.85, 0.85), blue = rgb(0.11, 0.30, 0.85);
    let page = doc.addPage([W, H]), y = H - M;
    // Helvetica (WinAnsi) has no emoji or other symbols: anything it cannot print becomes '?'.
    const safe = (t) => String(t == null ? '' : t).replace(/[‘’]/g, "'").replace(/[“”]/g, '"').replace(/[–—]/g, '-').replace(/[^\x20-\x7E\xA0-\xFF\n]/g, '?');
    const tw = (t, f, sz) => f.widthOfTextAtSize(safe(t), sz);
    const fit = (t, f, sz, w) => { let s2 = safe(t); while (s2 && tw(s2, f, sz) > w) s2 = s2.slice(0, -1); return s2; };
    const text = (t, x, yy, { f = F, sz = 7.5, color = black } = {}) => { const s2 = safe(t); if (s2) page.drawText(s2, { x, y: yy, size: sz, font: f, color }); };
    const centered = (t, yy, f, sz) => text(t, (W - tw(t, f, sz)) / 2, yy, { f, sz });
    const rect = (x, yy, w, hh, fill = null, bw = 0.6) => page.drawRectangle({ x, y: yy, width: w, height: hh, borderColor: black, borderWidth: bw, color: fill || undefined });
    const need = (hh) => { if (y - hh < BOTTOM - 0.5) over = true; };   // one page only: too tall = try shorter rows
    const tick = (cx, cy) => {
      page.drawLine({ start: { x: cx - 3.2, y: cy }, end: { x: cx - 1, y: cy - 2.6 }, thickness: 1.2, color: black });
      page.drawLine({ start: { x: cx - 1, y: cy - 2.6 }, end: { x: cx + 3.6, y: cy + 3 }, thickness: 1.2, color: black });
    };
    /** One table row: cells [{w (fraction of the width), t, b(old), al(ign), box, color, fill}]. */
    const row = (cells, hh = RH, { fill = null } = {}) => {
      need(hh);
      let x = X0;
      const full = X1 - X0;
      cells.forEach((c) => {
        const w = c.w * full;
        if (!c.nb) rect(x, y - hh, w, hh, c.fill || fill);
        const f = c.b ? B : F, sz = Math.min(c.sz || 7.5, hh * 0.72);   // shorter rows, smaller text
        if (c.box) {
          const s2 = Math.min(9, hh - 2.5); rect(x + w / 2 - s2 / 2, y - hh / 2 - s2 / 2, s2, s2, null, 0.5);
          if (c.on) tick(x + w / 2, y - hh / 2);
        } else if (c.t !== undefined && c.t !== null && c.t !== '') {
          const s2 = fit(c.t, f, sz, w - 4);
          const xx = c.al === 'c' ? x + (w - tw(s2, f, sz)) / 2 : c.al === 'r' ? x + w - 2 - tw(s2, f, sz) : x + 2;
          text(s2, xx, y - hh / 2 - sz * 0.35, { f, sz, color: c.color || black });
        }
        x += w;
      });
      y -= hh;
    };
    const bar = (t) => row([{ w: 1, t, b: true, al: 'c', fill: gray, sz: 7.5 }], RH);
    const gap = (hh = 6) => { y -= hh * RH / 12; };

    // Heading
    centered(m.facility.toUpperCase(), y - 12, B, 11.5); y -= 15;
    centered(m.title, y - 10, B, 9.5); y -= 13;
    centered(m.date, y - 11, F, 11); y -= 14;
    centered(m.card, y - 11, F, 11); y -= 18;
    text('These are visual inspections unless otherwise noted', X0, y - 8, { sz: 7.5 }); y -= 10;
    // Housing rounds
    bar('HOUSING ROUNDS');
    row([{ w: 0.13, t: 'LOCATION', b: true, al: 'c' }, { w: 0.07, t: 'CHECKED', b: true, al: 'c', sz: 6.5 }, { w: 0.80, t: 'NOTES', b: true, al: 'c' }]);
    m.rounds.forEach((x) => row([{ w: 0.13, t: x.label, b: true, al: 'c' }, { w: 0.07, box: true, on: x.checked }, { w: 0.80, t: x.notes }]));
    gap();
    bar('AREAS OF RESPONSIBILITY');
    row([{ w: 0.20, t: 'AREA', b: true, al: 'c' }, { w: 0.07, t: 'CHECKED', b: true, al: 'c', sz: 6.5 }, { w: 0.73, t: 'NOTES', b: true, al: 'c' }]);
    m.areas.forEach((x) => row([{ w: 0.20, t: x.label, al: 'c' }, { w: 0.07, box: true, on: x.checked }, { w: 0.73, t: x.notes }]));
    gap();
    const cols = Math.max(m.tools.length, m.detectors.length);
    if (cols) {
      const lw = 0.27, cw = (1 - lw) / cols;
      row([{ w: lw, t: '' }].concat(...Array.from({ length: cols }, () => [{ w: cw * 0.62, t: '' }, { w: cw * 0.38, t: 'CHECKED', b: true, al: 'c', sz: 6.5 }])));
      [['Tool/Equipment Verifications', m.tools], ['Metal Detectors', m.detectors]].forEach(([title, list]) => {
        if (!list.length) return;
        row([{ w: lw, t: title, al: 'c' }].concat(...Array.from({ length: cols }, (_, i) => (list[i]
          ? [{ w: cw * 0.62, t: list[i].label, al: 'c' }, { w: cw * 0.38, t: list[i].yn, b: true, al: 'c', sz: 8.5 }]
          : [{ w: cw * 0.62, t: '' }, { w: cw * 0.38, t: '' }]))));
      });
      gap(8);
    }
    // Fence check
    bar('FENCE CHECK');
    if (m.fenceNone !== null) { row([{ w: 1, t: `NO FENCE CHECK CONDUCTED   Reason: ${m.fenceNone}`, b: true }], RH * 2); }
    else m.fence.forEach((x) => row([{ w: 0.22, t: x.label, al: 'c' }, { w: 0.08, t: 'OFFICER', al: 'c' }, { w: 0.24, t: x.officer }, { w: 0.11, t: 'START TIME', al: 'c' }, { w: 0.10, t: x.start, al: 'c' }, { w: 0.10, t: 'END TIME', al: 'c' }, { w: 0.15, t: x.end, al: 'c' }]));
    gap(8);
    // Count and booking
    bar('COUNT and BOOKING');
    // Counts on the left; Count Monitoring on the right, and INTAKES / RELEASES under it when there is room there.
    const leftN = m.counts.length + 2, rightN = m.monitor.length + 1;
    // Booking lines moved up to the right, under Count Monitoring, as far as there are free rows beside the counts.
    const upN = Math.min(3, Math.max(0, leftN - rightN));    // 0..3 of: INTAKES/RELEASES, late + reason, over 8 h + reason
    const lines = Math.max(leftN, rightN);
    need(lines * RH);
    const cntRows = [[{ w: 0.14, t: '' }, { w: 0.15, t: 'Beginning Count', b: true, al: 'c' }, { w: 0.15, t: 'Ending Count', b: true, al: 'c' }]]
      .concat(m.counts.map((c) => [{ w: 0.14, t: c.label + ':', al: 'r' }, { w: 0.15, t: c.begin, al: 'c', color: blue }, { w: 0.15, t: c.end, al: 'c', color: blue }]))
      .concat([[{ w: 0.14, t: 'TOTAL INMATES:', b: true, al: 'r', sz: 6.5 }, { w: 0.15, t: m.totals.begin, b: true, al: 'c', color: blue }, { w: 0.15, t: m.totals.end, b: true, al: 'c', color: blue }]]);
    const monRows = [[{ w: 0.53, t: 'Count Monitoring', b: true, al: 'c' }]]
      .concat(m.monitor.map((mo) => [{ w: 0.11, t: 'Count Time:' }, { w: 0.08, t: mo.time, al: 'c' }, { w: 0.15, t: 'Count Observed By:' }, { w: 0.19, t: mo.by }]));
    const lineField = (label, value, x, w) => {
      text(label, x, y - 9, { sz: 8 });
      const lx = x + tw(label, F, 8) + 4;
      page.drawLine({ start: { x: lx, y: y - 11 }, end: { x: lx + w, y: y - 11 }, thickness: 0.6, color: black });
      text(fit(value, F, 8.5, w - 4), lx + 4, y - 9, { sz: 8.5 });
    };
    const RX = X0 + (X1 - X0) * 0.47;                        // left edge of the right-hand block
    /** A booking line on the right, under Count Monitoring: a number, then a Reason line to the right edge. */
    const pair = (label, val, rlabel, rval) => {
      const x = RX + 4, nW = 26;
      lineField(label, val, x, nW);
      const rx = x + tw(label, F, 8) + 4 + nW + 10;
      lineField(rlabel, rval, rx, Math.max(30, X1 - 2 - (rx + tw(rlabel, F, 8) + 4)));
    };
    const rightLine = (k) => {
      if (k === 0) { lineField('INTAKES:', m.intakes, RX + 4, 50); lineField('RELEASES:', m.releases, RX + (X1 - RX) / 2 + 4, 50); }
      if (k === 1) pair('Intakes not completed within 8 hours:', m.late, 'Reason:', m.late_reason);
      if (k === 2) pair('Inmates Housed in Booking over 8 hours:', m.over8, 'Reason:', m.over8_reason);
    };
    for (let i = 0; i < lines; i++) {
      const left = cntRows[i] || [{ w: 0.44, t: '', nb: true }];
      const yRow = y;
      row(left.concat([{ w: 0.03, t: '', nb: true }], monRows[i] || [{ w: 0.53, t: '', nb: true }]));
      const k = i - rightN;                                    // free rows on the right: the booking lines
      if (k >= 0 && k < upN) {
        const keep = y; y = yRow - Math.max(0, (RH - 12) / 2) + 1;
        rightLine(k);
        y = keep;
      }
    }
    gap(upN >= 3 ? 6 : 10);
    const half = X0 + (X1 - X0) / 2;
    need((3 - upN) * 15);
    if (upN < 1) { lineField('INTAKES:', m.intakes, X0 + 10, 60); lineField('RELEASES:', m.releases, half, 60); y -= 15; }
    if (upN < 2) { lineField('Intakes not completed within 8 hours:', m.late, X0 + 10, 50); lineField('Reason:', m.late_reason, half, X1 - half - 40); y -= 15; }
    if (upN < 3) { lineField('Inmates Housed in Booking over 8 hours:', m.over8, X0 + 10, 50); lineField('Reason:', m.over8_reason, half, X1 - half - 40); y -= 15; }
    // Totals Match is for the supervisors on screen only: not on the PDF.
    // Notes box (continues on another page when long)
    bar('ALL NON-ROUTINE, EXTRA POSTS AND/OR UNUSUAL ACTIVITIES SHOULD BE NOTATED BELOW');
    const wrap = (t, w, sz) => {
      const out = [];
      safe(t).split('\n').forEach((para) => {
        let line = '';
        para.split(/(\s+)/).forEach((word) => {
          const tryL = line + word;
          if (tw(tryL, F, sz) <= w) { line = tryL; return; }
          if (line.trim()) out.push(line.trimEnd());
          line = word.trimStart();
          while (tw(line, F, sz) > w) { let cut = line.length; while (cut > 1 && tw(line.slice(0, cut), F, sz) > w) cut--; out.push(line.slice(0, cut)); line = line.slice(cut); }
        });
        out.push(line.trimEnd());
      });
      return out;
    };
    // The notes box takes the room left above the signatures; long notes get a smaller font to fit.
    const SIG = 74;
    const boxH = y - BOTTOM - SIG;
    if (boxH < 50) over = true;
    const nsz = NOTES_PT;                                    // fixed print size: long notes make the rows above shorter, never the text smaller
    let noteLines = m.notes.trim() ? wrap(m.notes, X1 - X0 - 12, nsz) : [];
    const lh = nsz * 1.22, maxLines = Math.max(1, Math.floor((boxH - 10) / lh));
    const usedLines = noteLines.length;
    if (noteLines.length > maxLines && RH > 8) over = true;   // first try shorter rows to make room for the notes
    if (noteLines.length > maxLines) {
      noteLines = noteLines.slice(0, maxLines);
      noteLines[maxLines - 1] = fit(noteLines[maxLines - 1] + ' ...', F, nsz, X1 - X0 - 20);
    }
    if (boxH > 0) {
      rect(X0, y - boxH, X1 - X0, boxH, null, 1.2);
      noteLines.forEach((l, i) => text(l, X0 + 6, y - 4 - nsz - i * lh, { sz: nsz }));
      y -= boxH;
    }
    // Signatures
    y -= 30;
    const colW = (X1 - X0 - 60) / 2, xs = [X0, X0 + colW + 60];
    const sigLine = (x, label, value, dateLabel, dateVal) => {
      page.drawLine({ start: { x, y }, end: { x: x + colW, y }, thickness: 0.7, color: black });
      if (value) text(fit(value, F, 10, colW), x + (colW - tw(fit(value, F, 10, colW), F, 10)) / 2, y + 1.5, { sz: 10 });
      text(label, x, y - 9, { f: B, sz: 7 });
      if (dateLabel) text(dateLabel, x + colW * 0.78, y - 9, { f: B, sz: 7 });
      if (dateVal) text(dateVal, x + colW * 0.62, y + 1.5, { sz: 10 });
    };
    sigLine(xs[0], 'SHIFT SUPERVISOR Printed Name', m.supervisor); sigLine(xs[1], 'ADO Printed Name', '');
    y -= 30;
    sigLine(xs[0], 'SHIFT SUPERVISOR Signature', '', 'Date', m.date); sigLine(xs[1], 'ADO Signature', '', 'Date', '');
    doc.getPages().forEach((pg, i, all) => {
      if (m.revision) pg.drawText(safe(m.revision), { x: X1 - tw(m.revision, F, 7), y: M - 6, size: 7, font: F, color: black });
    });
    return { doc, ok: !over, notesSize: nsz, notesLines: usedLines, notesCap: maxLines };
  }

  async function downloadPdf(e) {
    if (!fenceReady()) return;
    const btn = e && e.currentTarget;
    if (btn) btn.disabled = true;
    try {
      const bytes = await makePdf();
      const url = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }));
      const a = h('a', { href: url, download: fileName() });
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 60000);
    } catch (err) { APP.notify('Could not make the PDF: ' + err.message); }
    finally { if (btn) btn.disabled = false; }
  }

  async function emailPdf(e) {
    if (!fenceReady()) return;
    const em = st.email || {};
    if (!(em.to || []).length) { APP.notify('No email recipients are set. An administrator can add them in Admin Panel > Shift Report.'); return; }
    const missing = Object.keys(STAGES).filter((k) => !done(k)).length;
    if (!window.confirm(`Email the End of Shift Report (PDF) to:\n${em.to.join('\n')}\n\nIt is sent from you (${em.from}).` + (missing ? `\n\n${missing} part(s) are not submitted yet and will be blank.` : ''))) return;
    const btn = e && e.currentTarget;
    if (btn) btn.disabled = true;
    try {
      const bytes = await makePdf();
      let bin = '';
      for (let i = 0; i < bytes.length; i += 0x8000) bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
      const r = await APP.api('shift-report/email', { method: 'POST', timeoutMs: 60000, body: { date: st.shift.date, card: st.shift.card, pdf: btoa(bin), message: (document.getElementById('sr-email-msg') || {}).value || '' } });
      APP.notify(`✉️ The report was emailed to ${(r.to || em.to).join(', ')}.`, 'success');
      const msg = document.getElementById('sr-email-msg'); if (msg) msg.value = '';
    } catch (err) {
      APP.notify('Not emailed: ' + err.message);
      if (err.status === 409) load();
    } finally { if (btn) btn.disabled = !(em.to || []).length; }
  }

  // ---------- when the tab opens ----------
  const appRoot = APP.root || document;
  appRoot.addEventListener('ccdf:tab', (e) => { if (e.detail && e.detail.name === 'shiftreport') load(); });
  appRoot.addEventListener('ccdf:setup', () => { if (st) load(false); });   // a new shift card / post
})();
