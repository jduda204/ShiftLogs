/* CCDF RHU Roster page. Config: window.CCDF_RR */
(() => {
  'use strict';
  const CFG = window.CCDF_RR || {};
  const ROOT = document.getElementById('ccdf-rr');
  if (!ROOT) return;
  const $ = (id) => document.getElementById(id);
  const pad2 = (n) => String(n).padStart(2, '0');
  const TIME_RE = /^([01]\d|2[0-3])[0-5]\d$/;
  let roster = [], cellColors = {}, today = '', nowHHMM = '', canEdit = !!CFG.canEdit, current = null;

  // one background color for the whole page (same as the logbook)
  (function syncBg() {
    const bg = getComputedStyle(ROOT).backgroundColor;
    if (!bg) return;
    document.documentElement.style.setProperty('--ccdf-page-bg', bg);
    for (let el = ROOT.parentElement; el; el = el.parentElement) el.classList.add('ccdf-bg-host');
  })();

  // ---------- notice bar ----------
  let timer = null;
  function notify(msg, type = 'error') {
    // Once signed out, keep the sign-in message on screen (other errors would only repeat it).
    if (CFG.signedOut && type !== 'success' && !String(msg).startsWith('You have been signed out')) return;
    const bar = $('rr-notice');
    clearTimeout(timer);
    bar.classList.remove('hidden', 'is-success', 'is-error');
    bar.classList.add(type === 'success' ? 'is-success' : 'is-error');
    bar.querySelector('.ccdf-notice-icon').textContent = type === 'success' ? '✅' : '⚠️';
    bar.querySelector('.ccdf-notice-text').textContent = msg;
    bar.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    if (type === 'success') timer = setTimeout(() => bar.classList.add('hidden'), 6000);
  }
  $('rr-notice').querySelector('.ccdf-notice-close').addEventListener('click', () => $('rr-notice').classList.add('hidden'));

  // ---------- REST ----------
  // ---------- staying signed in ----------
  // The REST token (nonce) expires after 12-24 hours. A page left open on a locked or sleeping computer
  // gets a fresh one from the sign-in cookie: every 30 minutes, when the computer is unlocked, and once
  // automatically when a request is refused for it.
  let nonceRefreshing = null;
  function refreshNonce() {
    if (!CFG.ajaxUrl) return Promise.resolve(false);
    if (!nonceRefreshing) {
      nonceRefreshing = fetch(CFG.ajaxUrl + '?action=ccdf_nonce&_ts=' + Date.now(), { credentials: 'same-origin', cache: 'no-store' })
        .then((r) => r.json().catch(() => null).then((d) => {
          if (d && d.success && d.nonce) { CFG.nonce = d.nonce; CFG.signedOut = false; return true; }
          if (d && d.loggedOut) signedOut();
          return false;
        }))
        .catch(() => false)
        .finally(() => { setTimeout(() => { nonceRefreshing = null; }, 0); });
    }
    return nonceRefreshing;
  }
  function signedOut() {
    if (CFG.signedOut) return;
    CFG.signedOut = true;
    notify('You have been signed out. Log in again to keep working.');
    const t = $('rr-notice').querySelector('.ccdf-notice-text');
    if (t && CFG.loginUrl) {
      const a = document.createElement('a');
      a.href = CFG.loginUrl; a.textContent = 'Log in'; a.style.fontWeight = '700'; a.style.marginLeft = '8px';
      t.appendChild(a);
    }
  }
  setInterval(() => { refreshNonce(); }, 30 * 60 * 1000);
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') refreshNonce(); });
  window.addEventListener('focus', () => refreshNonce());
  window.addEventListener('online', () => refreshNonce());

  async function api(path, body = null) {
    try { return await apiOnce(path, body); } catch (err) {
      if (err.code === 'rest_cookie_invalid_nonce' && await refreshNonce()) return apiOnce(path, body);
      if (err.status === 401 || err.code === 'ccdf_session') refreshNonce();
      throw err;
    }
  }

  async function apiOnce(path, body = null) {
    const opts = { method: body ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'X-WP-Nonce': CFG.nonce } };
    if (body) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
    let res;
    const url = body ? CFG.restUrl + path : CFG.restUrl + path + (path.includes('?') ? '&' : '?') + '_ts=' + Date.now();   // never from a cache
    try { res = await fetch(url, opts); } catch (e) { throw new Error('Network error: check the connection and try again.'); }
    let data = null;
    try { data = await res.json(); } catch (e) { /* not JSON */ }
    if (!res.ok || !data || data.success === false) {
      let msg = (data && (data.error || data.message)) || `Request failed (${res.status}).`;
      if (data && (data.code === 'rest_cookie_invalid_nonce' || data.code === 'ccdf_session')) msg = 'Your session has expired. Reload the page (log in again if asked).';
      const e = new Error(msg);
      e.code = (data && data.code) || ''; e.status = res.status;
      throw e;
    }
    return data;
  }

  // ---------- helpers ----------
  const fmtDb = (d) => { const p = String(d || '').split('-'); return p.length === 3 ? `${p[1]}/${p[2]}/${p[0]}` : String(d || ''); };
  const mdyToIso = (v) => { const m = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(v || ''); return m ? `${m[3]}-${m[1]}-${m[2]}` : ''; };
  const isoToMdy = (v) => (/^\d{4}-\d{2}-\d{2}$/.test(v) ? `${v.slice(5, 7)}/${v.slice(8, 10)}/${v.slice(0, 4)}` : v);
  function td(text, cls = '') {
    const c = document.createElement('td');
    if (cls) c.className = cls;
    c.textContent = text == null ? '' : String(text);
    return c;
  }
  function msgRow(text, err = false) {
    const tr = document.createElement('tr');
    const c = td(text);
    c.colSpan = 11;
    c.style.textAlign = 'center';
    c.style.color = err ? 'var(--late-strong)' : 'var(--text-muted)';
    tr.appendChild(c);
    $('rr-body').replaceChildren(tr);
  }

  /** Black text on light colors, white text on dark colors. */
  function textOn(hex) {
    const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || '').trim());
    if (!m) return '';
    const c = [0, 2, 4].map((i) => parseInt(m[1].slice(i, i + 2), 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)));
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2] > 0.30 ? '#000000' : '#ffffff';
  }
  /** Edit dialog: the Cell # dropdown (when the Admin Panel has a cell list) shows the record's cell, even one no longer listed. */
  let allCellOpts = null;   // every shown cell from the Admin Panel list (the dropdown is rebuilt per inmate)
  function setCell(v, r) {
    const s = $('rr-cell');
    if (s.tagName !== 'SELECT') { s.value = v; return; }
    if (!allCellOpts) allCellOpts = [...s.options].map((o) => o.cloneNode(true));
    // One inmate per cell: leave out cells (and Home Cells) held by anyone else on the roster.
    const held = new Set();
    roster.forEach((x) => { if (!r || x.key !== r.key) [x.cell, x.home].forEach((c) => { if (c) held.add(String(c).trim().toLowerCase()); }); });
    s.replaceChildren(...allCellOpts.filter((o) => !held.has(o.value.toLowerCase())).map((o) => o.cloneNode(true)));
    const hit = [...s.options].find((o) => o.value.toLowerCase() === String(v || '').trim().toLowerCase());
    if (hit) s.value = hit.value;
    else {
      const o = document.createElement('option');
      o.value = v; o.textContent = v ? `${v} (not in the list)` : '— Choose the cell —'; o.className = 'rr-cell-old';
      s.prepend(o); s.value = v;
    }
    s.dataset.start = s.value;
    paintCell();
  }
  const TEMP_WHY = 'Temporary Assignment', BACK_WHY = 'Returned from Temporary Assignment';
  /** Moving into (or back from) a Temporary location fills in the Reason for Change. */
  function cellWhy() {
    const s = $('rr-cell');
    if (!s || s.tagName !== 'SELECT') return;
    const opt = (v) => [...s.options].find((o) => o.value === v);
    const was = opt(s.dataset.start || ''), now = s.selectedOptions[0];
    const isTemp = (o) => !!(o && o.dataset.temp);
    let fill = '';
    if (now && s.value !== s.dataset.start) fill = isTemp(now) ? TEMP_WHY : (isTemp(was) || (current && current.home) ? BACK_WHY : '');
    setAutoWhy(fill);
  }
  /** Reason for Change: the dropdown, locked to the automatic reason while a Temporary move is chosen. */
  function setAutoWhy(fill) {
    const w = $('rr-why');
    w.querySelectorAll('option.rr-why-auto').forEach((o) => o.remove());
    if (fill) {
      const o = document.createElement('option');
      o.value = fill; o.textContent = fill; o.className = 'rr-why-auto';
      w.prepend(o);
      w.value = fill; w.disabled = true;
    } else if (w.disabled) {
      w.disabled = false; w.value = '';
    }
    paintWhyOther();
  }
  function paintWhyOther() {
    const other = $('rr-why').value === 'Other' && !$('rr-why').disabled;
    $('rr-why-other').classList.toggle('hidden', !other);
    if (!other) $('rr-why-other').value = '';
  }
  /** The Reason for Change sent to the server ('' if none chosen). */
  function whyValue() {
    const w = $('rr-why');
    if (w.value === 'Other' && !w.disabled) { const t = $('rr-why-other').value.trim(); return t ? `Other - ${t}` : ''; }
    return w.value;
  }
  function paintCell() {
    const s = $('rr-cell');
    if (!s || s.tagName !== 'SELECT') return;
    const o = s.selectedOptions[0], color = o ? o.dataset.color || '' : '';
    s.classList.toggle('rhu-cell-colored', !!color);
    s.style.setProperty('--rhu-cell-bg', color || 'transparent');
    s.style.setProperty('--rhu-cell-fg', textOn(color) || 'inherit');
  }

  // ---------- roster ----------
  async function load() {
    try {
      const r = await api('rhu-roster');
      roster = Array.isArray(r.roster) ? r.roster : [];
      loaded = true;
      today = r.today || '';
      nowHHMM = r.now || '';
      canEdit = !!r.canEdit && !!$('rr-edit');
      $('rr-count').textContent = String(roster.length);
      $('rr-summary').textContent = `${roster.length} inmate${roster.length === 1 ? '' : 's'} in RHU · as of ${fmtDb(r.today)} ${r.now || ''}`;
      cellColors = {};
      (Array.isArray(r.cells) ? r.cells : []).forEach((c) => { if (c.color) cellColors[String(c.name).toLowerCase()] = c.color; });
      render();
    } catch (err) {
      msgRow('Could not load the RHU roster: ' + err.message, true);
    }
  }
  /** Recommendation for Review / Outcome of Review: both choices printed, to be circled by hand. */
  function choicesCell() {
    const c = td('', 'rr-choices-cell');
    const box = document.createElement('div');
    box.className = 'rr-choices';
    ['Release', 'Retain'].forEach((w) => { const sp = document.createElement('span'); sp.textContent = w; box.appendChild(sp); });
    c.appendChild(box);
    return c;
  }

  // ---------- sort: by cell (the server's order: the Admin Panel cell list) or by inmate name ----------
  let sortBy = 'cell', loaded = false;
  try { if (localStorage.getItem('ccdf_rr_sort') === 'name') sortBy = 'name'; } catch (e) { /* storage off */ }
  function setSort(v) {
    sortBy = v === 'name' ? 'name' : 'cell';
    try { localStorage.setItem('ccdf_rr_sort', sortBy); } catch (e) { /* storage off */ }
    $('rr-sort').value = sortBy;
    ROOT.querySelectorAll('.rr-sort-head').forEach((b) => {
      const on = b.dataset.sort === sortBy;
      b.classList.toggle('is-sorted', on);
      b.closest('th').setAttribute('aria-sort', on ? 'ascending' : 'none');
      b.querySelector('.rr-sort-mark').textContent = on ? ' ▲' : '';
    });
    if (loaded) render();
  }
  const byName = (a, b) => String(a.name || '').localeCompare(String(b.name || ''), undefined, { sensitivity: 'base', numeric: true })
    || String(a.booking || '').localeCompare(String(b.booking || ''), undefined, { numeric: true });

  function render() {
    const q = ($('rr-filter').value || '').trim().toLowerCase();
    let list = q ? roster.filter((r) => [r.name, r.booking, r.cell].join(' ').toLowerCase().includes(q)) : roster.slice();
    if (sortBy === 'name') list = list.slice().sort(byName);
    if (!roster.length) { msgRow('No inmates are on the RHU roster.'); return; }
    if (!list.length) { msgRow('No inmates match the filter.'); return; }
    $('rr-body').replaceChildren(...list.map((r) => {
      const tr = document.createElement('tr');
      const cell = td(r.cell);
      if (r.home) { const h = document.createElement('span'); h.className = 'rr-home'; h.textContent = `Home: ${r.home}`; cell.appendChild(h); }
      const cc = cellColors[String(r.cell || '').trim().toLowerCase()];
      if (cc) { cell.classList.add('rr-cell-colored'); cell.style.setProperty('--rr-cell-bg', cc); cell.style.setProperty('--rr-cell-fg', textOn(cc)); }
      const name = td(r.name);
      if (r.updated_by) {
        const u = document.createElement('span');
        u.className = 'rr-updated';
        u.textContent = `Updated ${r.updated_at} by ${r.updated_by}`;
        name.appendChild(u);
      }
      tr.append(cell, name, td(r.booking), td(fmtDb(r.placed_date)), td(r.days, 'rr-c rr-days'), td(r.reason), td(r.type || ''), td(r.release || 'TBD'), choicesCell(), choicesCell());
      if (canEdit) {
        const act = td('', 'no-print');
        const box = document.createElement('div');
        box.className = 'rr-actions';
        const e = document.createElement('button');
        e.type = 'button'; e.className = 'btn-secondary btn-small'; e.textContent = '✏️ Edit';
        e.addEventListener('click', () => openEdit(r));
        const x = document.createElement('button');
        x.type = 'button'; x.className = 'btn-small rr-release-btn'; x.textContent = 'Release';
        x.addEventListener('click', () => openRelease(r));
        box.append(e, x);
        act.appendChild(box);
        tr.appendChild(act);
      }
      return tr;
    }));
  }

  // ---------- modals ----------
  function openModal(m) { m.classList.remove('hidden'); const f = m.querySelector('input:not([type=checkbox]), textarea'); if (f) f.focus(); }
  ROOT.querySelectorAll('.modal-overlay').forEach((m) => m.addEventListener('click', (e) => {
    if (e.target === m || e.target.closest('[data-close]')) m.classList.add('hidden');
  }));
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') ROOT.querySelectorAll('.modal-overlay').forEach((m) => m.classList.add('hidden')); });

  function paintTbd() {
    const tbd = $('rr-release-tbd').checked;
    $('rr-release').disabled = tbd;
    if (tbd) $('rr-release').value = '';
  }
  function openEdit(r) {
    current = r;
    $('rr-edit-sub').textContent = `${r.name} — Booking # ${r.booking} — placed ${fmtDb(r.placed_date)} ${r.placed_time}`;
    $('rr-name').value = r.name;
    setCell(r.cell, r);
    $('rr-reason').value = r.reason;
    $('rr-needs').value = r.needs;
    $('rr-why').value = '';
    setAutoWhy('');
    const parts = String(r.type || '').split(',').map((s) => s.trim()).filter(Boolean);
    let other = '';
    ROOT.querySelectorAll('.rr-type').forEach((c) => {
      if (c.value === 'Other') {
        const o = parts.find((p) => /^Other\b/.test(p));
        c.checked = !!o;
        other = o ? o.replace(/^Other\s*-\s*/, '') : '';
      } else c.checked = parts.includes(c.value);
    });
    $('rr-other').value = other;
    $('rr-other').classList.toggle('hidden', !other && !ROOT.querySelector('.rr-type[value="Other"]').checked);
    $('rr-release-tbd').checked = r.release === 'TBD';
    $('rr-release').value = r.release === 'TBD' ? '' : mdyToIso(r.release);
    $('rr-release').min = r.placed_date;
    paintTbd();
    openModal($('rr-edit'));
  }
  function openRelease(r) {
    current = r;
    $('rr-rel-sub').textContent = `${r.name} — Booking # ${r.booking} — Cell ${r.cell} — placed ${fmtDb(r.placed_date)}`;
    const d = new Date();
    $('rr-rel-date').value = today || `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
    $('rr-rel-date').max = $('rr-rel-date').value;
    $('rr-rel-date').min = r.placed_date;
    $('rr-rel-time').value = '';
    $('rr-rel-to').value = '';
    $('rr-rel-by').value = CFG.userName || '';
    $('rr-rel-remarks').value = '';
    $('rr-rel-reason').value = '';
    openModal($('rr-release-modal'));
    $('rr-rel-time').focus();
  }

  if ($('rr-edit')) {
    $('rr-cell').addEventListener('change', () => { paintCell(); cellWhy(); });
    $('rr-why').addEventListener('change', () => { paintWhyOther(); if ($('rr-why').value === 'Other') $('rr-why-other').focus(); });
    $('rr-release-tbd').addEventListener('change', () => { paintTbd(); if (!$('rr-release-tbd').checked) $('rr-release').focus(); });
    ROOT.querySelector('.rr-type[value="Other"]').addEventListener('change', (e) => {
      $('rr-other').classList.toggle('hidden', !e.target.checked);
      if (e.target.checked) $('rr-other').focus(); else $('rr-other').value = '';
    });
    $('rr-edit-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!current) return;
      const types = [...ROOT.querySelectorAll('.rr-type')].filter((c) => c.checked).map((c) => c.value);
      const release = $('rr-release-tbd').checked ? 'TBD' : isoToMdy($('rr-release').value);
      if (!types.length) { notify('Check at least one Placement Type.'); return; }
      if (!$('rr-release-tbd').checked && !$('rr-release').value) { notify('Pick the EOS Date or check TBD.'); $('rr-release').focus(); return; }
      if (!$('rr-why').value) { notify('Choose a Reason for Change.'); $('rr-why').focus(); return; }
      if ($('rr-why').value === 'Other' && !$('rr-why').disabled && $('rr-why-other').value.trim().length < 3) { notify('Describe the "Other" Reason for Change.'); $('rr-why-other').focus(); return; }
      const btn = $('rr-edit-save');
      btn.disabled = true;
      try {
        await api('rhu-roster/update', {
          key: current.key, rev: current.rev, name: $('rr-name').value, cell: $('rr-cell').value, types, other: $('rr-other').value,
          reason: $('rr-reason').value, release, needs: $('rr-needs').value,
          why: whyValue(),
        });
        $('rr-edit').classList.add('hidden');
        notify(`Record updated for ${$('rr-name').value.trim()} — the change was added to the RHU log.`, 'success');
        load();
      } catch (err) {
        notify('Not saved: ' + err.message);
      } finally { btn.disabled = false; }
    });
    $('rr-rel-time').addEventListener('input', (e) => { e.target.value = e.target.value.replace(/\D/g, '').slice(0, 4); });
    $('rr-rel-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!current) return;
      const time = $('rr-rel-time').value.trim();
      if (!$('rr-rel-date').value) { notify('Enter the Date of Release.'); return; }
      if (!TIME_RE.test(time)) { notify('Time of Release must be 4 digits, 0000-2359 (HHMM).'); $('rr-rel-time').focus(); return; }
      if (!$('rr-rel-to').value.trim()) { notify('Enter where the inmate was Released To.'); $('rr-rel-to').focus(); return; }
      if (!$('rr-rel-by').value.trim()) { notify('Enter who Authorized the release.'); $('rr-rel-by').focus(); return; }
      if ($('rr-rel-reason').value.trim().length < 3) { notify('Enter the Reason for Release.'); $('rr-rel-reason').focus(); return; }
      if (!window.confirm(`Release ${current.name} (Booking # ${current.booking}) from RHU?`)) return;
      const btn = $('rr-rel-save');
      btn.disabled = true;
      try {
        await api('rhu-roster/release', {
          key: current.key, rev: current.rev, date: isoToMdy($('rr-rel-date').value), time, to: $('rr-rel-to').value,
          authorized: $('rr-rel-by').value, reason: $('rr-rel-reason').value, remarks: $('rr-rel-remarks').value,
        });
        $('rr-release-modal').classList.add('hidden');
        notify(`${current.name} was released from RHU — the release was added to the RHU log.`, 'success');
        load();
      } catch (err) {
        notify('Not released: ' + err.message);
      } finally { btn.disabled = false; }
    });
  }

  // ---------- toolbar ----------
  $('rr-refresh').addEventListener('click', load);
  $('rr-filter').addEventListener('input', render);
  $('rr-sort').addEventListener('change', () => setSort($('rr-sort').value));
  ROOT.querySelectorAll('.rr-sort-head').forEach((b) => b.addEventListener('click', () => setSort(b.dataset.sort)));
  setSort(sortBy);
  $('rr-print').addEventListener('click', async () => {
    $('rr-filter').value = '';
    await load();
    // Facility date/time of printing (from the server) at the top of the page.
    $('rr-print-date').textContent = fmtDb(today);
    $('rr-print-time').textContent = nowHHMM;
    $('rr-print-meta').textContent = `${roster.length} inmate${roster.length === 1 ? '' : 's'} in RHU`;
    const old = document.title;
    document.title = `RHU Roster - ${today}`;
    const restore = () => { document.title = old; window.removeEventListener('afterprint', restore); };
    window.addEventListener('afterprint', restore);
    window.print();
  });

  load();
  setInterval(() => { if (document.visibilityState === 'visible' && !ROOT.querySelector('.modal-overlay:not(.hidden)')) load(); }, 120000);
})();
