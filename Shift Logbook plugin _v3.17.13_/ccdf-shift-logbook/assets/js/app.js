/* CCDF Shift Logbook - officer app (ported from index.php). Config: window.CCDF_CFG */
(() => {
  'use strict';

  const CFG = window.CCDF_CFG;
  const ROOT = document.getElementById('ccdf-app');
  if (!CFG || !ROOT) return;
  const $ = (id) => document.getElementById(id);
  // ---------- one background color for the whole page ----------
  // Paints every element that wraps the logbook (theme containers, wp-admin frame, body, html) with
  // the logbook's own background so the page is a single color in Light and Dark. Header/footer
  // areas of the site theme are not wrappers, so they keep their own look. Printing stays white.
  function syncPageBackground() {
    const bg = getComputedStyle(ROOT).backgroundColor;
    if (!bg) return;
    document.documentElement.style.setProperty('--ccdf-page-bg', bg);
    for (let el = ROOT.parentElement; el; el = el.parentElement) el.classList.add('ccdf-bg-host');
  }
  syncPageBackground();
  try { window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', syncPageBackground); } catch (e) { /* old browser */ }

  const on = (id, ev, fn) => { const el = $(id); if (el) el.addEventListener(ev, fn); };

  // ---------- acknowledgement bar (replaces pop-up alerts) ----------
  let noticeTimer = null;
  /** type: 'success' (auto-hides) or 'error' (stays until dismissed or replaced). */
  function notify(message, type = 'error') {
    // Once signed out, keep the sign-in message on screen (other errors would only repeat it).
    if (CFG.signedOut && type !== 'success' && !String(message).startsWith('You have been signed out')) return;
    const bar = $('ccdf-notice');
    if (!bar) { window.alert(message); return; }
    clearTimeout(noticeTimer);
    bar.classList.remove('hidden', 'is-success', 'is-error', 'flash');
    bar.classList.remove('is-warn');
    bar.classList.add(type === 'success' ? 'is-success' : (type === 'warn' ? 'is-warn' : 'is-error'));
    bar.querySelector('.ccdf-notice-icon').textContent = type === 'success' ? '\u2705' : (type === 'warn' ? '\u23F3' : '\u26A0\uFE0F');
    bar.querySelector('.ccdf-notice-text').textContent = message;
    bar.setAttribute('role', type === 'success' ? 'status' : 'alert');
    void bar.offsetWidth;            // restart the flash animation
    bar.classList.add('flash');
    const r = bar.getBoundingClientRect();
    if (r.top < 0 || r.bottom > window.innerHeight) bar.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    if (type === 'success') noticeTimer = setTimeout(hideNotice, 6000);
  }
  function hideNotice() { const bar = $('ccdf-notice'); if (bar) bar.classList.add('hidden'); }
  if ($('ccdf-notice')) $('ccdf-notice').querySelector('.ccdf-notice-close').addEventListener('click', hideNotice);
  const TIME_RE = /^([01]\d|2[0-3])[0-5]\d$/;
  const STORE_KEY = 'ccdf_setup_' + CFG.userId;
  const QUEUE_KEY = 'ccdf_queue_' + CFG.userId;          // entries waiting to be sent (see flushQueue)
  const FAILED_KEY = 'ccdf_queue_failed_' + CFG.userId;  // waiting entries the server rejected
  const STORE_TTL_MS = 16 * 3600 * 1000;   // a shift is 12h; expire stale setups

  let activeSetup = null;      // { date, dbDate, shiftId, shiftName, unit }
  let timeDirty = false;       // user typed in the log-time box
  let overviewRows = [];       // last overview result (CSV export uses this)

  // ---------- helpers ----------
  const pad2 = (n) => String(n).padStart(2, '0');

  function fmtMDY(d) { return `${pad2(d.getMonth() + 1)}/${pad2(d.getDate())}/${d.getFullYear()}`; }

  function toDbDate(mdy) {
    const m = /^(\d{1,2})\/(\d{1,2})\/(\d{4})$/.exec(String(mdy).trim());
    if (!m) return null;
    const mo = +m[1], d = +m[2], y = +m[3];
    const dt = new Date(y, mo - 1, d);
    if (dt.getFullYear() !== y || dt.getMonth() !== mo - 1 || dt.getDate() !== d) return null;
    return `${y}-${pad2(mo)}-${pad2(d)}`;
  }

  function fmtDb(dateStr) {
    const p = String(dateStr || '').split('-');
    return p.length === 3 ? `${p[1]}/${p[2]}/${p[0]}` : String(dateStr || '');
  }

  // Facility clock: server time (and its time-zone offset) so the PC clock cannot change the log time.
  let clockSkewMs = (typeof CFG.serverMs === 'number') ? CFG.serverMs - Date.now() : 0;
  let tzOffsetMin = (typeof CFG.tzOffsetMin === 'number') ? CFG.tzOffsetMin : -new Date().getTimezoneOffset();
  function nowHHMM() {
    const n = new Date(Date.now() + clockSkewMs + tzOffsetMin * 60000);
    return pad2(n.getUTCHours()) + pad2(n.getUTCMinutes());
  }
  // Digital clock (HHMM, facility time) at the right of the tab row.
  (function startClock() {
    const el = document.getElementById('facility-clock');
    if (!el) return;
    const tick = () => { const t = nowHHMM(); if (el.textContent !== t) el.textContent = t; };
    tick();
    setInterval(tick, 1000);
  })();

  // REST routes (replace the old api.php?action=...)
  const ROUTES = {
    ping: 'ping', set_theme: 'theme', insert_log: 'logs', get_logs: 'logs', get_facility_logs: 'facility-logs',
  };
  /**
   * Errors carry .transient (connection down, server busy/unavailable, or the login session ended):
   * a log entry that fails that way is kept on the device and sent later. Other errors (a field
   * the server rejects) are shown to the officer.
   */
  function apiError(msg, { status = 0, code = '', transient = false, session = false, data = null } = {}) {
    const e = new Error(msg);
    Object.assign(e, { status, code, transient, session, data });
    return e;
  }
  // ---------- staying signed in ----------
  // The page's REST token (nonce) expires after 12-24 hours. A page left open on a locked or sleeping
  // computer gets a fresh one from the sign-in cookie: every 30 minutes, when the computer is unlocked
  // (page visible / focused / back online), and once automatically when a request is refused for it.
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
    notify('You have been signed out. Log in again to keep working \u2014 nothing on this page was lost.', 'error');
    const bar = document.querySelector('.ccdf-notice-text');
    if (bar && CFG.loginUrl) {
      const a = document.createElement('a');
      a.href = CFG.loginUrl; a.textContent = ' Log in';
      a.style.fontWeight = '700'; a.style.marginLeft = '6px';
      bar.appendChild(a);
    }
  }
  setInterval(() => { refreshNonce(); }, 30 * 60 * 1000);
  ['visibilitychange', 'focus', 'online'].forEach((ev) => (ev === 'visibilitychange' ? document : window).addEventListener(ev, () => {
    if (document.visibilityState === 'visible') refreshNonce();
  }));

  async function api(action, opts2 = {}) {
    try { return await apiOnce(action, opts2); } catch (err) {
      // Token expired while the page sat open: get a new one and try once more.
      if (err && err.code === 'rest_cookie_invalid_nonce' && await refreshNonce()) return apiOnce(action, opts2);
      if (err && err.status === 401 && err.code !== 'rest_cookie_invalid_nonce') refreshNonce();
      throw err;
    }
  }

  async function apiOnce(action, { method = 'GET', params = {}, body = null, timeoutMs = 20000 } = {}) {
    const url = new URL(CFG.restUrl + (ROUTES[action] || action), window.location.href);   // add-ons pass their own route
    Object.entries(params).forEach(([k, v]) => url.searchParams.set(k, v));
    if (method === 'GET') url.searchParams.set('_ts', String(Date.now()));   // never served from a page / host cache
    const opts = { method, credentials: 'same-origin', headers: { 'X-WP-Nonce': CFG.nonce }, cache: 'no-store' };
    if (body) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    let timer = null;
    if (typeof AbortController === 'function') {
      const ac = new AbortController();
      opts.signal = ac.signal;
      timer = setTimeout(() => ac.abort(), timeoutMs);
    }
    let res;
    try { res = await fetch(url, opts); } catch (e) {
      throw apiError('Network error: check the connection and try again.', { transient: true });
    } finally { clearTimeout(timer); }
    let data = null;
    try { data = await res.json(); } catch (e) { /* non-JSON response (proxy / captive portal / PHP error) */ }
    if (!res.ok || (data && data.success === false) || (!data && res.ok)) {
      const code = (data && data.code) || '';
      let msg = (data && (data.error || data.message)) || `Request failed (${res.status}).`;
      const session = code === 'rest_cookie_invalid_nonce' || code === 'ccdf_session' || res.status === 401;
      if (session) msg = 'Your session has expired. Reload the page (log in again if asked) and try again.';
      const transient = session || !data || res.status >= 500 || res.status === 408 || res.status === 429;
      throw apiError(msg, { status: res.status, code, transient, session, data });
    }
    return data;
  }

  // ---------- keep awake + keep session alive ----------
  const AWAKE_KEY = 'ccdf_keep_awake';
  let awakeOn = true, wakeLock = null;
  try { awakeOn = localStorage.getItem(AWAKE_KEY) !== '0'; } catch (e) { /* default on */ }
  async function acquireWake() {
    if (!awakeOn || !('wakeLock' in navigator) || document.visibilityState !== 'visible' || wakeLock) return;
    try {
      wakeLock = await navigator.wakeLock.request('screen');
      wakeLock.addEventListener('release', () => { wakeLock = null; });
    } catch (e) { wakeLock = null; }
  }
  function releaseWake() { if (wakeLock) { wakeLock.release().catch(() => {}); wakeLock = null; } }
  async function pingServer() {
    if (!awakeOn || document.visibilityState !== 'visible') return;
    try {
      const r = await api('ping');
      if (r && r.nonce) CFG.nonce = r.nonce;
      if (r && typeof r.serverMs === 'number') clockSkewMs = r.serverMs - Date.now();
      if (r && typeof r.tzOffsetMin === 'number') tzOffsetMin = r.tzOffsetMin;
      if (queueList().length) flushQueue();
    } catch (e) { /* offline or session ended: the next real action will show the message */ }
  }
  function paintAwake() {
    const b = $('btn-awake');
    if (!b) return;
    const supported = 'wakeLock' in navigator;
    b.textContent = (awakeOn ? '\u{1F440} Keep awake: On' : '\u{1F634} Keep awake: Off');   // eyes when on, sleeping face when off
    b.title = supported ? 'Keeps the screen from sleeping and the session active while this page is open'
                        : 'Keeps the session active. (This browser cannot hold the screen awake; the page must be opened over HTTPS.)';
  }
  if ($('btn-awake')) {
    $('btn-awake').addEventListener('click', () => {
      awakeOn = !awakeOn;
      try { localStorage.setItem(AWAKE_KEY, awakeOn ? '1' : '0'); } catch (e) { /* ignore */ }
      paintAwake();
      if (awakeOn) { acquireWake(); pingServer(); } else { releaseWake(); }
    });
  }
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { acquireWake(); pingServer(); } });
  setInterval(pingServer, 4 * 60 * 1000);
  paintAwake();
  acquireWake();

  ROOT.querySelectorAll('[data-theme-opt]').forEach((b) => b.addEventListener('click', async () => {
    const t = b.dataset.themeOpt;
    ROOT.querySelectorAll('[data-theme-opt]').forEach((x) => {
      const on = x === b;
      x.classList.toggle('on', on);
      x.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    ROOT.setAttribute('data-theme', t);
    syncPageBackground();
    try { await api('set_theme', { method: 'POST', body: { theme: t } }); } catch (e) { /* choice still applies on this page */ }
  }));

  function cell(text, { strong = false, small = false, pre = false } = {}) {
    const td = document.createElement('td');
    let node = document.createTextNode(text == null ? '' : String(text));
    if (strong) { const s = document.createElement('strong'); s.appendChild(node); node = s; }
    else if (small) { const s = document.createElement('small'); s.appendChild(node); node = s; }
    if (pre) td.style.whiteSpace = 'pre-wrap';
    td.appendChild(node);
    return td;
  }

  // Voided entries stay on the record: struck through, with who/when/why underneath.
  function fmtUtc(dt) {
    const d = new Date(String(dt).replace(' ', 'T') + 'Z');
    return isNaN(d) ? String(dt) : d.toLocaleString();
  }

  // START OF SHIFT header entries render as a small shaded table.
  const SOS_LABELS = ['Date', 'Card', 'Shift Supervisor(s)', 'Asst. Shift Supervisor(s)', 'Floor Officer(s)', 'Tower Officer'];
  const SOS_OLD = { 2: ['Shift Supervisor', 'S/S'], 3: ['Asst. Shift Supervisor', 'A/S'], 4: ['Floor Officer'] };   // labels used by entries saved before the rename
  function parseSos(text) {
    const lines = text.split('\n');
    if (lines[0] !== 'START OF SHIFT HEADER' || lines.length < 7) return null;
    const rows = [];
    for (let i = 0; i < SOS_LABELS.length; i++) {
      let pre = SOS_LABELS[i] + ':';
      if (!lines[i + 1].startsWith(pre)) {
        const alt = (SOS_OLD[i] || []).find((o) => lines[i + 1].startsWith(o + ':'));
        if (alt) pre = alt + ':';
      }
      if (!lines[i + 1].startsWith(pre)) return null;
      rows.push([SOS_LABELS[i], lines[i + 1].slice(pre.length).trim()]);
    }
    return { rows, rest: lines.slice(7).join('\n') };
  }
  function parseCount(text) {
    const lines = text.split('\n');
    const m = lines[0].match(/^(\d{4}) COUNT$/);
    if (!m || lines.length < 3 || !lines[1].startsWith('Count Started at:') || !lines[2].startsWith('Count Ended at:')) return null;
    const rows = [['Count Started at', lines[1].slice(17).trim()], ['Count Ended at', lines[2].slice(15).trim()]];
    let i = 3;
    for (; i < lines.length; i++) {
      const u = lines[i].match(/^([A-Z0-9]{1,4}): (\d+)$/);
      if (!u) break;
      rows.push([u[1], u[2]]);
    }
    return { title: m[1] + ' COUNT', rows, rest: lines.slice(i).join('\n') };
  }
  const RHU_LABELS = ['Inmate Name', 'Booking #', 'Cell #', 'Date of Placement', 'Time of Placement', 'Admission Type',
    'Reason for Admission', 'Supervisor Housing Inmate', 'Tentative Release Date', 'Special Medical or Psychiatric Needs'];
  // Layout of RHU entries saved before "Admission Type" was added.
  const RHU_LABELS_V1 = ['Inmate Name', 'Booking #', 'Cell #', 'Date of Placement', 'Time of Placement', 'Reason for Admission',
    'Supervisor Housing Inmate', 'Tentative Release Date', 'Special Medical or Psychiatric Needs'];
  const RHU_RELEASE_LABELS = ['Inmate Name', 'Booking #', 'Cell #', 'Admission Type', 'Reason for Admission', 'Date of Placement', 'Date of Release', 'Time of Release', 'Released To', 'Authorized By'];
  const RHU_RELEASE_LABELS_V1 = ['Inmate Name', 'Booking #', 'Cell #', 'Date of Placement', 'Date of Release', 'Time of Release', 'Released To', 'Authorized By'];
  function parseRhu(text) {
    const lines = text.split('\n');
    const title = lines[0];
    if (title === 'RHU ROSTER UPDATE') {          // written by the RHU Roster add-on: any "Label: value" lines
      const rows = [];
      let i = 1;
      for (; i < lines.length; i++) {
        const m = /^([^:\n]{1,40}): (.*)$/.exec(lines[i]);
        if (!m) break;
        rows.push([m[1], m[2].trim()]);
      }
      return rows.length ? { title, rows, rest: lines.slice(i).join('\n') } : null;
    }
    if (title !== 'RHU ENTRY' && title !== 'RHU RELEASE') return null;
    for (const labels of (title === 'RHU RELEASE' ? [[...RHU_RELEASE_LABELS, 'Reason for Release'], RHU_RELEASE_LABELS, RHU_RELEASE_LABELS_V1] : [RHU_LABELS, RHU_LABELS_V1])) {
      if (lines.length < labels.length + 1) continue;
      const rows = [];
      let ok = true;
      for (let i = 0; i < labels.length; i++) {
        const pre = labels[i] + ':';
        if (!lines[i + 1].startsWith(pre)) { ok = false; break; }
        rows.push([labels[i], lines[i + 1].slice(pre.length).trim()]);
      }
      if (ok) return { title, rows, rest: lines.slice(labels.length + 1).join('\n') };
    }
    return null;
  }
  /** Log blocks written by add-on modules (CFG.blockTitles): title line + "Label: value" lines. */
  function parseBlock(text) {
    const lines = text.split('\n');
    if (!(CFG.blockTitles || []).includes(lines[0])) return null;
    const rows = [];
    let i = 1;
    for (; i < lines.length; i++) {
      const m = /^([^:\n]{1,40}): (.*)$/.exec(lines[i]);
      if (!m) break;
      rows.push([m[1], m[2].trim()]);
    }
    return rows.length ? { title: lines[0], rows, rest: lines.slice(i).join('\n'), addon: true } : null;
  }
  function sosTable(rows, title = 'START OF SHIFT HEADER') {
    const t = document.createElement('table');
    t.className = 'sos-table';
    const th = document.createElement('th');
    th.colSpan = 2;
    th.className = 'sos-title' + (title === 'RHU ENTRY' ? ' rhu-title' : (title === 'RHU RELEASE' ? ' rhu-release-title' : (title === 'RHU ROSTER UPDATE' ? ' rhu-update-title' : ((CFG.blockTitles || []).includes(title) ? ' addon-title' + ((CFG.blockStyles || {})[title] ? ' hdr-' + CFG.blockStyles[title] : '') : ''))));
    th.textContent = title;
    const hr = document.createElement('tr');
    hr.appendChild(th);
    t.appendChild(hr);
    rows.forEach(([k, v]) => {
      const tr = document.createElement('tr');
      const a = document.createElement('td'); a.className = 'sos-label'; a.textContent = k;
      const b = document.createElement('td'); b.className = 'sos-val'; b.textContent = v;
      tr.append(a, b);
      t.appendChild(tr);
    });
    return t;
  }

  function detailsCell(r) {
    const td = cell('', { pre: true });
    const text = r.details == null ? '' : String(r.details);
    const body = document.createElement('span');
    const sosParts = parseSos(text) || parseCount(text) || parseRhu(text) || parseBlock(text);
    const isLateRow = r.category === CFG.lateCategory || /^\*\*\*Late Entry/i.test(text);
    const pm = text.match(/^(\*\*\*PREA Rounds conducted(?: by [^*\n]*)?\*\*\*)([\s\S]*)$/i);
    if (sosParts) {
      body.appendChild(sosTable(sosParts.rows, sosParts.title));
      if (sosParts.rest) {
        const rest = document.createElement('div');
        rest.style.whiteSpace = 'pre-wrap';
        rest.textContent = sosParts.rest;
        body.appendChild(rest);
      }
    } else if (isLateRow) {
      body.textContent = text;
      body.classList.add('red-text');
    } else if (pm) {
      const head = document.createElement('span');
      head.className = 'red-text';
      head.textContent = pm[1];
      body.append(head, document.createTextNode(pm[2]));
    } else {
      body.textContent = text;
    }
    td.appendChild(body);
    if (Array.isArray(r.files) && r.files.length) td.appendChild(attachmentList(r.files));
    if (r.can_attach && !CFG.viewOnly) td.appendChild(addFileButton(r));
    if (r.offline_sent) {
      const note = document.createElement('div');
      note.className = 'offline-note';
      note.textContent = 'Saved on the device while offline; received ' + r.offline_sent;
      td.appendChild(note);
    }
    if (Number(r.is_voided) === 1) {
      body.className = 'struck';
      td.classList.add('voided-cell');
      const note = document.createElement('div');
      note.className = 'void-note';
      note.textContent = 'VOIDED by ' + (r.voided_by_name || 'administrator') + (r.voided_at ? ' on ' + fmtUtc(r.voided_at) : '') + ': ' + (r.void_reason || '');
      td.appendChild(note);
    }
    return td;
  }

  /** 📎 links (pictures as small previews) for an entry's attached files; each opens in a new tab. */
  function attachmentList(files) {
    const box = document.createElement('div');
    box.className = 'att-list';
    files.forEach((f) => {
      const a = document.createElement('a');
      a.className = 'att-item'; a.href = f.url; a.target = '_blank'; a.rel = 'noopener'; a.title = `${f.name} (${f.size})`;
      if (f.image) {
        const img = document.createElement('img');
        img.className = 'att-thumb no-print'; img.src = f.url; img.alt = ''; img.loading = 'lazy';
        a.appendChild(img);
      } else {
        const ic = document.createElement('span'); ic.className = 'att-icon no-print'; ic.textContent = 'PDF'; ic.setAttribute('aria-hidden', 'true');
        a.appendChild(ic);
      }
      const n = document.createElement('span'); n.className = 'att-name'; n.textContent = '\uD83D\uDCCE ' + f.name;
      a.appendChild(n);
      box.appendChild(a);
    });
    return box;
  }

  /** "📎 Add file" on an entry that may still take attachments (author within an hour, or a supervisor). */
  function addFileButton(r) {
    const b = document.createElement('button');
    b.type = 'button'; b.className = 'btn-secondary btn-small att-add no-print'; b.textContent = '\uD83D\uDCCE Add file';
    b.title = 'Attach a photo or PDF to this entry';
    b.addEventListener('click', () => {
      const inp = document.createElement('input');
      inp.type = 'file'; inp.multiple = true; inp.accept = ATT_TYPES.join(',');
      inp.addEventListener('change', async () => {
        const files = [...inp.files];
        if (!files.length) return;
        const room = (Number(CFG.attachMaxFiles) || 5) - (Array.isArray(r.files) ? r.files.length : 0);
        const err = files.length > room ? `This entry can take ${room} more file${room === 1 ? '' : 's'}.` : checkPicked(files);
        if (err) { notify(err); return; }
        b.disabled = true; b.textContent = '\u23F3 Attaching\u2026';
        const up = await uploadFiles(r.id, files);
        if (up.failed.length) notify('Not attached: ' + up.failed.join('; '), 'error');
        else notify(up.ok + ' file' + (up.ok === 1 ? '' : 's') + ' attached to the ' + r.entry_time + ' entry.', 'success');
        fetchActiveHistory();
        if ($('tab-overview') && !$('tab-overview').classList.contains('hidden')) fetchFacilityOverview();
      });
      inp.click();
    });
    return b;
  }

  function attachAllowed(unit) {
    return !Array.isArray(CFG.attachPosts) || CFG.attachPosts.includes(unit);
  }

  // ---------- attachments chosen on the entry form ----------
  const ATT_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];
  function pickedFiles() {
    const inp = $('log_files');
    if (!inp || (activeSetup && !attachAllowed(activeSetup.unit))) return [];
    return inp.files ? [...inp.files] : [];
  }
  /** A message when the chosen files cannot be attached, else ''. */
  function checkPicked(files) {
    const maxN = Number(CFG.attachMaxFiles) || 5, maxB = Number(CFG.attachMax) || 10485760;
    if (files.length > maxN) return `Attach up to ${maxN} files to one entry.`;
    const bad = files.find((f) => !ATT_TYPES.includes(f.type));
    if (bad) return `"${bad.name}" cannot be attached: only photos (JPG, PNG, GIF, WebP) and PDF files.`;
    const big = files.find((f) => f.size > maxB);
    if (big) return `"${big.name}" is too large (up to ${Math.round(maxB / 1048576)} MB per file).`;
    return '';
  }
  /** Uploads the files to the saved entry, one by one. Returns { ok: n, failed: [messages] }. */
  async function uploadFiles(logId, files) {
    const out = { ok: 0, failed: [] };
    for (const f of files) {
      const send = async () => {
        const fd = new FormData();
        fd.append('file', f, f.name);
        const res = await fetch(CFG.restUrl + 'logs/' + logId + '/attachments', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': CFG.nonce }, body: fd });
        let d = null; try { d = await res.json(); } catch (e) { /* not JSON */ }
        return { res, d };
      };
      try {
        let { res, d } = await send();
        if (d && d.code === 'rest_cookie_invalid_nonce' && await refreshNonce()) ({ res, d } = await send());
        if (res.ok && d && d.success) out.ok++;
        else out.failed.push(`${f.name}: ${(d && (d.error || d.message)) || 'not saved (' + res.status + ')'}`);
      } catch (e) { out.failed.push(`${f.name}: no connection`); }
    }
    return out;
  }

  function messageRow(tbody, cols, text, isError = false) {
    tbody.replaceChildren();
    const tr = document.createElement('tr');
    const td = document.createElement('td');
    td.colSpan = cols;
    td.style.textAlign = 'center';
    td.style.color = isError ? 'var(--late-strong)' : 'var(--text-muted)';
    td.textContent = text;
    tr.appendChild(td);
    tbody.appendChild(tr);
  }

  // ---------- time ----------
  function syncCurrentTime() {
    $('entry_time').value = nowHHMM();
    timeDirty = false;
  }

  function digitsOnly(el) { el.value = el.value.replace(/\D/g, '').slice(0, 4); }

  // ---------- late entry ----------
  function checkLateEntryCategory() {
    const isLate = $('category').value === CFG.lateCategory;
    $('late-entry-container').classList.toggle('hidden', !isLate);
    if (!isLate) $('actual_event_time').value = '';
  }

  // ---------- default category ----------
  const DEFAULT_CATEGORY = CFG.defaultCategory || 'Routine';
  function clearTempCategory() { $('category').querySelectorAll('option.temp-cat').forEach((o) => o.remove()); }
  function resetCategory() {
    const sel = $('category');
    sel.querySelectorAll('option.temp-cat').forEach((o) => o.remove());
    sel.value = [...sel.options].some((o) => o.value === DEFAULT_CATEGORY) ? DEFAULT_CATEGORY : '';
  }

  // ---------- PREA rounds ----------
  const PREA_RE = new RegExp(CFG.preaRegex, 'i');
  let preaFromButton = false;
  // The "conducted by" line lives at the top of the Log Details box itself.
  let lastPreaLine = '';
  function updatePreaPreview() {
    const d = $('details');
    let v = d.value;
    if (lastPreaLine && v.startsWith(lastPreaLine)) v = v.slice(lastPreaLine.length).replace(/^[ \n]/, '');
    const name = $('prea_by').value.replace(/[\r\n\t*]+/g, ' ').trim();
    if (name) { lastPreaLine = '***PREA Rounds conducted***\n' + name; v = lastPreaLine + ' ' + v; }
    else lastPreaLine = '';
    d.value = v;
  }
  function checkPrea() {
    const on = preaFromButton || PREA_RE.test($('category').value);
    $('prea-container').classList.toggle('hidden', !on);
    if (!on) $('prea_by').value = '';
    updatePreaPreview();
    return on;
  }

  // ---------- start of shift header ----------
  const SOS_RE = new RegExp(CFG.sosRegex, 'i');
  const SOS_IDS = ['sos_card', 'sos_ss', 'sos_as', 'sos_as2', 'sos_as3', 'sos_floor', 'sos_floor2', 'sos_floor3', 'sos_tower'];
  let sosFromButton = false;
  let lastSosBlock = '';
  const sosVal = (id) => $(id).value.replace(/[\r\n\t]+/g, ' ').trim();
  const sosAsst = () => ['sos_as', 'sos_as2', 'sos_as3'].map(sosVal).filter(Boolean).join(', ');
  const sosFloor = () => ['sos_floor', 'sos_floor2', 'sos_floor3'].map(sosVal).filter(Boolean).join(', ');
  function sosBlock() {
    return 'START OF SHIFT HEADER\nDate: ' + $('sos_date').value + '\nCard: ' + sosVal('sos_card') + '\nShift Supervisor(s): ' + sosVal('sos_ss') +
      '\nAsst. Shift Supervisor(s): ' + sosAsst() + '\nFloor Officer(s): ' + sosFloor() + '\nTower Officer: ' + sosVal('sos_tower');
  }
  function updateSosBlock() {
    const d = $('details');
    let v = d.value;
    if (lastSosBlock && v.startsWith(lastSosBlock)) v = v.slice(lastSosBlock.length).replace(/^\n/, '');
    if (sosFromButton) { lastSosBlock = sosBlock(); v = lastSosBlock + (v ? '\n' + v : ''); }
    else lastSosBlock = '';
    d.value = v;
  }
  function checkSos() {
    $('sos-container').classList.toggle('hidden', !sosFromButton);
    if (sosFromButton) {
      $('sos_date').value = activeSetup ? fmtDb(activeSetup.dbDate) : '';
      if (!$('sos_card').value && activeSetup) $('sos_card').value = activeSetup.shiftName || '';
    } else {
      $('sos_date').value = '';
      SOS_IDS.forEach((id) => { $(id).value = ''; });
    }
    updateSosBlock();
    return sosFromButton;
  }

  // ---------- count form (Count Complete button) ----------
  const COUNT_RE = new RegExp(CFG.countRegex, 'i');
  let countFromButton = false;
  let countLabels = [];
  let lastCountBlock = '';
  const countVal = (id) => $(id).value.replace(/\s+/g, '').trim();
  function countBlock() {
    const st = countVal('count_start') || 'HHMM';
    return st + ' COUNT\nCount Started at: ' + countVal('count_start') + '\nCount Ended at: ' + countVal('count_end') + '\n' +
      countLabels.map((l) => l + ': ' + countVal('cnt_' + l)).join('\n');
  }
  function updateCountBlock() {
    const d = $('details');
    let v = d.value;
    if (lastCountBlock && v.startsWith(lastCountBlock)) v = v.slice(lastCountBlock.length).replace(/^\n/, '');
    if (countFromButton) { lastCountBlock = countBlock(); v = lastCountBlock + (v ? '\n' + v : ''); }
    else lastCountBlock = '';
    d.value = v;
  }
  function checkCount() {
    $('count-container').classList.toggle('hidden', !countFromButton);
    const box = $('count-units');
    box.replaceChildren();
    if (countFromButton) {
      countLabels.forEach((l) => {
        const g = document.createElement('div');
        g.className = 'form-group';
        const lab = document.createElement('label');
        lab.htmlFor = 'cnt_' + l;
        lab.textContent = l;
        const inp = document.createElement('input');
        inp.type = 'text'; inp.id = 'cnt_' + l; inp.className = 'mono'; inp.inputMode = 'numeric';
        inp.maxLength = 4; inp.autocomplete = 'off'; inp.placeholder = '0';
        inp.addEventListener('input', () => { digitsOnly(inp); updateCountBlock(); });
        g.append(lab, inp);
        box.appendChild(g);
      });
    } else {
      $('count_start').value = ''; $('count_end').value = '';
    }
    updateCountBlock();
    return countFromButton;
  }

  const DEFAULT_PLACEHOLDER = $('details') ? $('details').placeholder : '';

  // ---------- RHU ENTRY form (RHU post only) ----------
  const RHU_IDS = ['rhu_name', 'rhu_booking', 'rhu_cell', 'rhu_date', 'rhu_time', 'rhu_supervisor', 'rhu_release_date', 'rhu_needs', 'rhu_other', 'rhu_reason'];
  /** 'TBD' while the TBD box is checked, otherwise the picked date as MM/DD/YYYY ('' if none picked). */
  const rhuRelease = () => ($('rhu_release_tbd') && $('rhu_release_tbd').checked ? 'TBD' : isoToMdy(rhuVal('rhu_release_date')));
  function paintRelease() {
    const tbd = $('rhu_release_tbd').checked, d = $('rhu_release_date');
    d.disabled = tbd;
    if (tbd) d.value = '';
    d.min = rhuVal('rhu_date') || '';
  }
  let rhuFromButton = false;
  let lastRhuBlock = '';
  const rhuVal = (id) => ($(id) ? $(id).value.replace(/[\r\n\t]+/g, ' ').trim() : '');
  const isoToday = () => { const d = new Date(); return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`; };
  const isoToMdy = (v) => (/^\d{4}-\d{2}-\d{2}$/.test(v) ? `${v.slice(5, 7)}/${v.slice(8, 10)}/${v.slice(0, 4)}` : v);
  const isRhuPost = () => !!(activeSetup && (CFG.rhuPosts || []).includes(activeSetup.unit));
  function rhuReasons() {
    return [...ROOT.querySelectorAll('.rhu-reason')].filter((c) => c.checked)
      .map((c) => (c.value === 'Other' ? 'Other - ' + rhuVal('rhu_other') : c.value));
  }
  function rhuBlock() {
    const vals = [rhuVal('rhu_name'), rhuVal('rhu_booking'), rhuVal('rhu_cell'), isoToMdy(rhuVal('rhu_date')), rhuVal('rhu_time'),
      rhuReasons().join(', '), rhuVal('rhu_reason'), rhuVal('rhu_supervisor'), rhuRelease(), rhuVal('rhu_needs')];
    return 'RHU ENTRY\n' + RHU_LABELS.map((l, i) => l + ': ' + vals[i]).join('\n');
  }
  function updateRhuBlock() {
    const d = $('details');
    if (!d) return;
    let v = d.value;
    if (lastRhuBlock && v.startsWith(lastRhuBlock)) v = v.slice(lastRhuBlock.length).replace(/^\n/, '');
    if (rhuFromButton) { lastRhuBlock = rhuBlock(); v = lastRhuBlock + (v ? '\n' + v : ''); }
    else lastRhuBlock = '';
    d.value = v;
  }
  /** Black text on light colors, white text on dark colors. */
  function textOnColor(hex) {
    const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || '').trim());
    if (!m) return '';
    const c = [0, 2, 4].map((i) => parseInt(m[1].slice(i, i + 2), 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)));
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2] > 0.30 ? '#000000' : '#ffffff';
  }
  /** Cell # dropdown (when the Admin Panel has a cell list): the default cell, and the chosen cell's color. */
  function paintRhuCell(useDefault = false) {
    const s = $('rhu_cell');
    if (!s || s.tagName !== 'SELECT') return;
    if (useDefault && !s.value) { const d = s.querySelector('option[data-default]'); if (d) s.value = d.value; }
    const o = s.selectedOptions[0], color = o ? o.dataset.color || '' : '';
    s.classList.toggle('rhu-cell-colored', !!color);
    s.style.setProperty('--rhu-cell-bg', color || 'transparent');
    s.style.setProperty('--rhu-cell-fg', textOnColor(color) || 'inherit');
  }
  /**
   * One inmate per cell: cells already held on the RHU Roster are left out of the Cell # dropdown.
   * Asked each time the RHU ENTRY form opens (no RHU Roster module = nothing is left out).
   */
  let rhuCellOpts = null;
  async function refreshRhuCells() {
    const s = $('rhu_cell');
    if (!s || s.tagName !== 'SELECT') return;
    if (!rhuCellOpts) rhuCellOpts = [...s.options].map((o) => o.cloneNode(true));
    let held = [];
    try { const r = await api('rhu-cells'); held = (r.occupied || []).map((c) => String(c).trim().toLowerCase()); } catch (e) { /* module off or offline: full list */ }
    const keep = s.value;
    s.replaceChildren(...rhuCellOpts.filter((o) => !o.value || !held.includes(o.value.toLowerCase())).map((o) => o.cloneNode(true)));
    s.value = [...s.options].some((o) => o.value === keep) ? keep : '';
    paintRhuCell(true);
    updateRhuBlock();
  }
  function resetRhuFields() {
    RHU_IDS.forEach((id) => { if ($(id)) $(id).value = ''; });
    paintRhuCell();
    ROOT.querySelectorAll('.rhu-reason').forEach((c) => { c.checked = false; });
    if ($('rhu_other')) $('rhu_other').classList.add('hidden');
    if ($('rhu_release_tbd')) { $('rhu_release_tbd').checked = true; paintRelease(); }
  }
  function checkRhu() {
    const box = $('rhu-container');
    if (!box) return false;
    if (rhuFromButton && !isRhuPost()) rhuFromButton = false;
    box.classList.toggle('hidden', !rhuFromButton);
    if (rhuFromButton) {
      if (!$('rhu_date').value) $('rhu_date').value = isoToday();
      paintRhuCell(true);
      refreshRhuCells();
      paintRelease();
    } else {
      resetRhuFields();
    }
    updateRhuBlock();
    return rhuFromButton;
  }
  /** The RHU ENTRY button is shown only while the active post is an RHU post. */
  function paintRhuButton() {
    const b = $('btn-rhu');
    if (!b) return;
    const show = isRhuPost();
    b.classList.toggle('hidden', !show);
    if (!show && rhuFromButton) { rhuFromButton = false; checkRhu(); }
  }
  function startRhu() {
    if (!isRhuPost()) return;
    // RHU ENTRY always files under the dedicated RHU category (added to the list for this entry only).
    applyQuickAction({ label: 'RHU ENTRY', category: CFG.rhuCategory || 'RHU', details: '', placeholder: 'Additional remarks (optional)' });
    rhuFromButton = true;
    checkRhu();
    $('rhu_name').focus();
  }

  // ---------- add-on modules (e.g. the RHU Roster plugin) ----------
  // An add-on registers an entry extension: { field, category, active(), collect(), reset() }.
  // While active() is true, collect() returns the value sent as body[field] (or { error, focus }).
  // Events dispatched on the app root: ccdf:setup, ccdf:tab, ccdf:quickaction, ccdf:saved.
  const extensions = [];
  function emit(name, detail = {}) {
    try { ROOT.dispatchEvent(new CustomEvent('ccdf:' + name, { detail })); } catch (e) { /* old browser */ }
  }
  function resetExtensions(except = null) {
    extensions.forEach((x) => { if (x !== except && typeof x.reset === 'function') { try { x.reset(); } catch (e) { /* add-on error */ } } });
  }

  function applyQuickAction(qa) {
    const sel = $('category');
    clearTempCategory();
    if (qa.category && ![...sel.options].some((o) => o.value === qa.category)) {
      // Late Entry / PREA Rounds are not in the dropdown; the button supplies them.
      const o = document.createElement('option');
      o.value = o.textContent = qa.category;
      o.className = 'temp-cat';
      sel.appendChild(o);
    }
    if ([...sel.options].some((o) => o.value === qa.category)) sel.value = qa.category;
    lastPreaLine = '';
    lastSosBlock = '';
    lastCountBlock = '';
    lastRhuBlock = '';
    rhuFromButton = false;
    resetRhuFields();
    if ($('rhu-container')) $('rhu-container').classList.add('hidden');
    resetExtensions();
    emit('quickaction', { label: qa.label || '', category: qa.category || '' });
    SOS_IDS.forEach((id) => { $(id).value = ''; });
    // [logged in user] in a button's pre-filled text becomes the current user's name.
    let qaText = qa.details || '';
    // "Relieved from Post": the user's title, first initial and last name go in front of the button's text.
    if (/^\s*relieved\s+from\s+post\s*$/i.test(qa.label || '') && !/\[logged in user\]/i.test(qaText)) {
      qaText = (CFG.userName ? CFG.userName + ' ' : '') + qaText;
    }
    $('details').value = qaText.replace(/\[logged in user\]/gi, () => CFG.userName || '');
    $('details').placeholder = qa.placeholder || DEFAULT_PLACEHOLDER;
    checkLateEntryCategory();
    preaFromButton = PREA_RE.test(qa.label || '');
    sosFromButton = SOS_RE.test(qa.label || '');
    checkSos();
    countLabels = (activeSetup && CFG.countLabels[activeSetup.unit]) || [];
    countFromButton = COUNT_RE.test(qa.label || '') && countLabels.length > 0;
    checkCount();
    if (countFromButton) $('count_start').focus();
    else if (sosFromButton) $('sos_ss').focus();
    else if (checkPrea()) $('prea_by').focus();
    else if (sel.value === CFG.lateCategory) $('actual_event_time').focus();
    else $('details').focus();
  }

  // ---------- setup ----------
  // The log date is always the current date. If midnight passes mid-shift,
  // the active date rolls over to the new day automatically.
  function persistSetup() {
    try { localStorage.setItem(STORE_KEY, JSON.stringify({ ...activeSetup, savedAt: Date.now() })); } catch (e) { /* storage unavailable */ }
  }

  function refreshDate() {
    const today = fmtMDY(new Date());
    $('setup-date').value = today;
    if (activeSetup && activeSetup.date !== today) {
      activeSetup.date = today;
      activeSetup.dbDate = toDbDate(today);
      setBanner();
      persistSetup();
    }
  }

  function setBanner() {
    const el = $('banner-text');
    el.textContent = '';
    [['ACTIVE POST', activeSetup.unit], ['Shift Card', activeSetup.shiftName], ['Date', activeSetup.date]].forEach(([k, v], i) => {
      if (i) el.append(' | ');
      const b = document.createElement('strong');
      b.textContent = k + ':';
      el.append(b, ' ' + v);
    });
    const h = $('entry-post');   // "Shift Log Entry - <post>"
    if (h) h.textContent = activeSetup.unit ? ' - ' + activeSetup.unit : '';
    if ($('prev-unit')) $('prev-unit').value = activeSetup.unit || '';
    // Attachments only on the posts chosen in Admin Panel > Settings > Attachments.
    if ($('attach-group')) {
      const ok = attachAllowed(activeSetup.unit);
      $('attach-group').classList.toggle('hidden', !ok);
      if (!ok && $('log_files')) $('log_files').value = '';
    }
    if ($('prev-post-title')) $('prev-post-title').textContent = activeSetup.unit ? ' - ' + activeSetup.unit : '';
  }

  /** Quick-action buttons limited to certain posts are shown only on those posts. */
  function paintQuickButtons() {
    ROOT.querySelectorAll('.quick-btn[data-qa]').forEach((b) => {
      let posts = [];
      try { posts = JSON.parse(b.dataset.posts || '[]'); } catch (e) { posts = []; }
      b.classList.toggle('hidden', posts.length > 0 && !(activeSetup && posts.includes(activeSetup.unit)));
    });
  }

  // The server keeps the officer's active post so add-on pages (Booking Intake, RHU Roster) can be limited to certain posts.
  let postSync = Promise.resolve(null);
  function syncActivePost() {
    const unit = activeSetup && activeSetup.unit;
    postSync = unit ? api('active-post', { method: 'POST', body: { unit, shift_id: activeSetup.shiftId || 0 } }).catch(() => null) : Promise.resolve(null);
    return postSync;
  }

  function showApp() {
    syncActivePost();
    setBanner();
    paintQuickButtons();
    paintRhuButton();
    $('setup-card').classList.add('hidden');
    $('main-app-container').classList.remove('hidden');
    switchTab('logging');
    fetchActiveHistory();
    emit('setup', { setup: activeSetup });
  }

  function saveActiveSetup() {
    const date = fmtMDY(new Date());
    const dbDate = toDbDate(date);
    const shiftSel = $('setup-shift-card');
    const unit = $('setup-unit').value;
    if (!shiftSel.value) { notify('Please select a shift card.'); return; }
    if (!unit) { notify('Please select an assigned unit or post.'); return; }

    activeSetup = {
      date, dbDate, unit,
      shiftId: +shiftSel.value,
      shiftName: shiftSel.selectedOptions[0].textContent,
    };
    persistSetup();
    showApp();
  }

  function restoreSetup() {
    try {
      const raw = localStorage.getItem(STORE_KEY);
      if (!raw) return false;
      const s = JSON.parse(raw);
      if (!s || Date.now() - s.savedAt > STORE_TTL_MS) {
        localStorage.removeItem(STORE_KEY);
        return false;
      }
      const shiftSel = $('setup-shift-card'), unitSel = $('setup-unit');
      const shiftOpt = [...shiftSel.options].find((o) => o.value === String(s.shiftId));
      if (!shiftOpt || ![...unitSel.options].some((o) => o.value === s.unit)) return false;
      shiftSel.value = String(s.shiftId);
      unitSel.value = s.unit;
      const today = fmtMDY(new Date());
      activeSetup = { date: today, dbDate: toDbDate(today), unit: s.unit, shiftId: +s.shiftId, shiftName: shiftOpt.textContent };
      return true;
    } catch (e) {
      return false;
    }
  }

  function openSetup() {
    $('setup-card').classList.remove('hidden');
    $('main-app-container').classList.add('hidden');
  }

  // ---------- tabs ----------
  function switchTab(name) {
    ROOT.querySelectorAll('.tab-content').forEach((el) => el.classList.add('hidden'));
    ROOT.querySelectorAll('.tab-btn').forEach((el) => el.classList.remove('active'));
    const tab = $('tab-' + name), btn = $('btn-tab-' + name);
    if (!tab || !btn) return;
    tab.classList.remove('hidden');
    btn.classList.add('active');
    if (name === 'logging') { if (!timeDirty) syncCurrentTime(); }
    else if (name === 'history') fetchActiveHistory();
    else if (name === 'previous') fetchPreviousHistory();
    else if (name === 'overview') fetchFacilityOverview();
    emit('tab', { name });
  }

  // ---------- submit ----------
  async function submitLog(e) {
    e.preventDefault();
    if (!activeSetup) { notify('Set up your shift and post first.'); return; }
    refreshDate();

    const entryTime = $('entry_time').value.trim();
    const category = $('category').value;
    const details = $('details').value.trim();
    const isLate = category === CFG.lateCategory;
    const eventTime = $('actual_event_time').value.trim();

    if (!TIME_RE.test(entryTime)) { notify('Log time must be 4 digits, 0000-2359 (HHMM).'); return; }
    if (!category) { notify('Please select a category.'); return; }
    if (isLate && !TIME_RE.test(eventTime)) { notify('Time of event must be 4 digits, 0000-2359 (HHMM).'); return; }
    const preaOn = checkPrea();
    const preaBy = preaOn ? $('prea_by').value.replace(/[\r\n\t*]+/g, ' ').trim() : '';
    if (preaOn && !preaBy) { notify('Enter who is conducting the PREA Rounds.'); $('prea_by').focus(); return; }
    let sos = null;
    if (sosFromButton) {
      sos = { card: sosVal('sos_card'), ss: sosVal('sos_ss'), as: sosAsst(), floor: sosFloor(), tower: sosVal('sos_tower') };
      const missing = [['card', 'Card', 'sos_card'], ['ss', 'Shift Supervisor', 'sos_ss'], ['as', 'Asst. Shift Supervisor', 'sos_as'], ['floor', 'Floor Officer', 'sos_floor'], ['tower', 'Tower Officer', 'sos_tower']].find((f) => !sos[f[0]]);
      if (missing) { notify('Start of shift header: enter ' + missing[1] + ' (or N/A).'); $(missing[2]).focus(); return; }
    }
    let count = null;
    if (countFromButton) {
      const units = {};
      countLabels.forEach((l) => { units[l] = countVal('cnt_' + l); });
      if (!TIME_RE.test(countVal('count_start'))) { notify('Count Started at must be 4 digits, 0000-2359 (HHMM).'); $('count_start').focus(); return; }
      if (!TIME_RE.test(countVal('count_end'))) { notify('Count Ended at must be 4 digits, 0000-2359 (HHMM).'); $('count_end').focus(); return; }
      const bad = countLabels.find((l) => !/^\d{1,4}$/.test(units[l]));
      if (bad) { notify('Enter the count for ' + bad + ' (0 if none).'); $('cnt_' + bad).focus(); return; }
      count = { start: countVal('count_start'), end: countVal('count_end'), units };
    }
    let rhu = null;
    let sendDetails = details;
    if (rhuFromButton) {
      if (!isRhuPost()) { notify('The RHU ENTRY form is only available on the RHU post.'); return; }
      const reasons = [...ROOT.querySelectorAll('.rhu-reason')].filter((c) => c.checked).map((c) => c.value);
      rhu = { name: rhuVal('rhu_name'), booking: rhuVal('rhu_booking'), cell: rhuVal('rhu_cell'), date: rhuVal('rhu_date'),
        time: rhuVal('rhu_time'), reasons, other: rhuVal('rhu_other'), reason: rhuVal('rhu_reason'), supervisor: rhuVal('rhu_supervisor'),
        release: rhuRelease(), needs: rhuVal('rhu_needs') };
      const missing = [['name', 'Inmate Name', 'rhu_name'], ['booking', 'Booking #', 'rhu_booking'], ['cell', 'Cell #', 'rhu_cell'],
        ['date', 'Date of Placement', 'rhu_date'], ['reason', 'the Reason for Admission', 'rhu_reason'], ['supervisor', 'Supervisor Housing Inmate', 'rhu_supervisor'],
        ['release', 'a Tentative Release Date (or check TBD)', 'rhu_release_date'], ['needs', 'Special Medical or Psychiatric Needs (or N/A)', 'rhu_needs']].find((f) => !rhu[f[0]]);
      if (missing) { notify('RHU entry: enter ' + missing[1] + '.'); $(missing[2]).focus(); return; }
      if (!TIME_RE.test(rhu.time)) { notify('RHU entry: Time of Placement must be 4 digits, 0000-2359 (HHMM).'); $('rhu_time').focus(); return; }
      if (rhu.release !== 'TBD' && rhuVal('rhu_release_date') < rhuVal('rhu_date')) { notify('RHU entry: the Tentative Release Date cannot be before the Date of Placement.'); $('rhu_release_date').focus(); return; }
      if (!reasons.length) { notify('RHU entry: check at least one Admission Type.'); return; }
      if (reasons.includes('Other') && !rhu.other) { notify('RHU entry: describe the "Other" admission type.'); $('rhu_other').focus(); return; }
      // The server rebuilds the RHU block from these fields and drops the preview lines from the box.
      sendDetails = details;
    }
    // Add-on forms (e.g. RHU RELEASE from the RHU Roster plugin).
    const extValues = {};
    let extCategory = '';
    for (const x of extensions) {
      let on = false;
      try { on = !!x.active(); } catch (e) { on = false; }
      if (!on) continue;
      const v = x.collect();
      if (v && v.error) { notify(v.error); if (v.focus && $(v.focus)) $(v.focus).focus(); return; }
      extValues[x.field] = v;
      if (x.category) extCategory = x.category;
    }
    const hasExt = Object.keys(extValues).length > 0;
    let remarks = details;
    if (lastPreaLine && remarks.startsWith(lastPreaLine)) remarks = remarks.slice(lastPreaLine.length).trim();
    if (!remarks && !rhu && !hasExt) { notify('Please enter log details.'); return; }

    const files = pickedFiles();
    const fileErr = checkPicked(files);
    if (fileErr) { notify(fileErr); return; }

    hideNotice();
    const btn = $('btn-submit');
    btn.disabled = true;
    const body = {
      client_uuid: newUuid(),
      log_date: activeSetup.dbDate,
      shift_id: activeSetup.shiftId,
      unit: activeSetup.unit,
      entry_time: entryTime,
      category,
      event_time: isLate ? eventTime : '',
      prea_by: preaBy,
      sos,
      count,
      rhu,
      details: sendDetails,
    };
    Object.assign(body, extValues);
    const shownCategory = rhu ? (CFG.rhuCategory || 'RHU') : (extCategory || category);
    try {
      // Entries already waiting on this device go first so the log stays in order.
      if (queueList().length) await flushQueue({ quiet: true });
      if (queueList().length) {
        if (files.length && !window.confirm('The connection is down. The entry can be kept on this device and sent later, but the attached files cannot. Keep the entry without the files?')) return;
        if (!queueEntry(body, shownCategory)) return;
        resetAfterSave();
        notifyQueued();
        return;
      }
      let saved;
      try {
        saved = await api('insert_log', { method: 'POST', body });
      } catch (err) {
        if (!err.transient) throw err;
        if (files.length && !window.confirm('The connection is down. The entry can be kept on this device and sent later, but the attached files cannot. Keep the entry without the files?')) return;
        if (!queueEntry(body, shownCategory, err)) return;
        resetAfterSave();
        notifyQueued(err);
        return;
      }
      let attNote = '';
      if (files.length && saved && saved.id) {
        btn.textContent = '\u23F3 Attaching files\u2026';
        const up = await uploadFiles(saved.id, files);
        btn.textContent = '\uD83D\uDCBE Submit Log Entry';
        if (up.failed.length) {
          resetAfterSave();
          notify('Log entry saved, but ' + up.failed.length + ' file(s) were not attached: ' + up.failed.join('; ') + '. You can attach them from Active Post History within an hour.', 'error');
          fetchActiveHistory();
          emit('saved', { queued: false, body });
          return;
        }
        attNote = ' \u00B7 ' + up.ok + ' file' + (up.ok === 1 ? '' : 's') + ' attached';
      }
      resetAfterSave();
      notify('Log entry saved \u2014 ' + ((saved && saved.entry_time) || entryTime) + ' \u00B7 ' + shownCategory + ' \u00B7 ' + activeSetup.unit + attNote + '.', 'success');
      fetchActiveHistory();
      emit('saved', { queued: false, body });
    } catch (err) {
      notify('Not saved: ' + err.message, 'error');
    } finally {
      btn.disabled = false;
    }
  }

  /** Clears the entry form after an entry was saved (or kept on the device to send later). */
  function resetAfterSave() {
      lastPreaLine = '';
      lastSosBlock = '';
      lastCountBlock = '';
      sosFromButton = false;
      countFromButton = false;
      rhuFromButton = false;
      lastRhuBlock = '';
      resetExtensions();
      checkSos();
      checkCount();
      checkRhu();
      $('details').value = '';
      $('details').placeholder = DEFAULT_PLACEHOLDER;
      if ($('log_files')) $('log_files').value = '';
      $('actual_event_time').value = '';
      $('late-entry-container').classList.add('hidden');
      resetCategory();
      preaFromButton = false;
      checkLateEntryCategory();
      checkPrea();
      syncCurrentTime();
  }

  // ---------- entries kept on the device while the connection is down ----------
  // An entry that cannot reach the server (no network, server unavailable, session ended) is stored
  // in this browser with the facility time at which Submit was pressed, and sent automatically in
  // order when the connection is back. The server keeps that time and marks the entry
  // "saved offline". Lists are per WordPress user, so another person on the same PC never sends them.
  function readList(key) {
    try { const v = JSON.parse(localStorage.getItem(key) || '[]'); return Array.isArray(v) ? v : []; } catch (e) { return []; }
  }
  function writeList(key, list) {
    try { if (list.length) localStorage.setItem(key, JSON.stringify(list)); else localStorage.removeItem(key); return true; } catch (e) { return false; }
  }
  function queueList() { return readList(QUEUE_KEY); }
  function newUuid() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    const b = new Uint8Array(16);
    (window.crypto || window.msCrypto).getRandomValues(b);
    b[6] = (b[6] & 0x0f) | 0x40; b[8] = (b[8] & 0x3f) | 0x80;
    const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
  }
  function queueEntry(body, shownCategory, err) {
    const list = queueList();
    list.push({ uuid: body.client_uuid, queued_ms: Date.now() + clockSkewMs, time: nowHHMM(), date: activeSetup.dbDate,
      unit: body.unit, category: shownCategory, details: body.details, session: !!(err && err.session), body });
    if (!writeList(QUEUE_KEY, list)) {
      notify('Not saved: the connection is down and this browser cannot store the entry (private window or storage blocked). Write it down and enter it when the connection is back.', 'error');
      return false;
    }
    paintQueue();
    return true;
  }
  function notifyQueued(err) {
    const n = queueList().length;
    const why = err && err.session ? 'Your login session has ended' : 'No connection to the server';
    const next = err && err.session ? ' Reload the page (log in again if asked) to send ' + (n === 1 ? 'it' : 'them') + '.' : ' It will be sent automatically when the connection is back.';
    notify(`${why} \u2014 entry kept on this device at ${nowHHMM()} (${n} waiting to send).${next} Do not clear this browser's data.`, 'warn');
  }
  let flushing = false;
  async function flushQueue({ quiet = false } = {}) {
    if (flushing || CFG.viewOnly) return;
    let list = queueList();
    if (!list.length) { paintQueue(); return; }
    flushing = true;
    let sent = 0, failed = 0, stopErr = null;
    try {
      for (const item of list) {
        try {
          await api('insert_log', { method: 'POST', body: Object.assign({}, item.body, { queued_ms: item.queued_ms }) });
          sent++;
        } catch (err) {
          if (err.transient) { stopErr = err; break; }
          // Rejected (e.g. too old, post deactivated): keep it visible so the officer can re-enter it.
          const bad = readList(FAILED_KEY);
          bad.push(Object.assign({}, item, { error: err.message }));
          writeList(FAILED_KEY, bad);
          failed++;
        }
        writeList(QUEUE_KEY, queueList().filter((q) => q.uuid !== item.uuid));
      }
    } finally {
      flushing = false;
    }
    paintQueue();
    if (sent) {
      if (!quiet) notify(`Connection restored \u2014 ${sent} entr${sent === 1 ? 'y' : 'ies'} kept on this device ${sent === 1 ? 'was' : 'were'} sent to the logbook.`, 'success');
      fetchActiveHistory();
      emit('saved', { queued: true, sent });
    }
    if (failed) notify(`${failed} entr${failed === 1 ? 'y' : 'ies'} kept on this device could not be saved. See "Not sent" on the Shift Log Entry tab and re-enter ${failed === 1 ? 'it' : 'them'}.`, 'error');
    else if (stopErr && stopErr.session && !quiet) notifyQueued(stopErr);
  }
  function paintQueue() {
    const pill = $('btn-queue');
    const n = queueList().length;
    if (pill) {
      pill.classList.toggle('hidden', !n);
      pill.textContent = `\u23F3 ${n} waiting to send`;
    }
    const box = $('queue-failed');
    if (!box) return;
    const bad = readList(FAILED_KEY);
    box.classList.toggle('hidden', !bad.length);
    const ul = box.querySelector('ul');
    ul.replaceChildren(...bad.map((b, i) => {
      const li = document.createElement('li');
      const head = document.createElement('strong');
      head.textContent = `${fmtDb(b.date)} ${b.time} \u00B7 ${b.unit} \u00B7 ${b.category}`;
      const why = document.createElement('div');
      why.className = 'red-text';
      why.textContent = b.error || '';
      const txt = document.createElement('div');
      txt.className = 'ccdf-pre';
      txt.textContent = b.details || '';
      const dismiss = document.createElement('button');
      dismiss.type = 'button';
      dismiss.className = 'btn-secondary btn-small';
      dismiss.textContent = 'Dismiss (I re-entered it)';
      dismiss.addEventListener('click', () => {
        const cur = readList(FAILED_KEY);
        cur.splice(i, 1);
        writeList(FAILED_KEY, cur);
        paintQueue();
      });
      li.append(head, why, txt, dismiss);
      return li;
    }));
  }
  /** Rows for entries still waiting on this device, shown at the end of the post history. */
  function pendingRows() {
    if (!activeSetup) return [];
    return queueList().filter((q) => q.unit === activeSetup.unit).map((q) => {
      const tr = document.createElement('tr');
      tr.className = 'pending-row';
      const d = cell(q.details || '', { pre: true });
      const note = document.createElement('div');
      note.className = 'offline-note';
      note.textContent = '\u23F3 Waiting to send (kept on this device)';
      d.appendChild(note);
      tr.append(cell(fmtDb(q.date)), cell(q.time, { strong: true }), cell(q.category), d, cell(CFG.userName || '', { small: true }));
      return tr;
    });
  }
  on('btn-queue', 'click', () => flushQueue());
  window.addEventListener('online', () => flushQueue());
  setInterval(() => { if (queueList().length && document.visibilityState === 'visible') flushQueue(); }, 20000);

  // ---------- history ----------
  let historyRows = [];

  async function fetchActiveHistory() {
    if (!activeSetup) return;
    refreshDate();
    const tbody = $('history-table-body');
    try {
      // Today's entries for the post, plus yesterday's entries for this post on the same shift card.
      const rows = await api('get_logs', { params: { date: activeSetup.dbDate, unit: activeSetup.unit, shift_id: activeSetup.shiftId } });
      historyRows = Array.isArray(rows) ? rows : [];
      const pending = pendingRows();
      if (historyRows.length === 0 && !pending.length) { messageRow(tbody, 5, 'No entries recorded yet.'); return; }
      tbody.replaceChildren(...rows.map((r) => {
        const tr = document.createElement('tr');
        if (r.log_date !== activeSetup.dbDate) tr.className = 'prev-day';   // previous day
        tr.append(cell(fmtDb(r.log_date)), cell(r.entry_time, { strong: true }), cell(r.category), detailsCell(r), cell(r.display_name || 'System', { small: true }));
        return tr;
      }), ...pending);
    } catch (err) {
      messageRow(tbody, 5, 'Could not load entries: ' + err.message, true);
      tbody.append(...pendingRows());
    }
  }

  // ---------- facility overview ----------
  // Returns {from, to} as DB dates (to defaults to from), or null after showing an error.
  function overviewRange() {
    // Date pickers give YYYY-MM-DD (older browsers may give typed MM/DD/YYYY).
    const asDb = (v) => (/^\d{4}-\d{2}-\d{2}$/.test(v) ? v : toDbDate(v));
    const from = asDb($('overview-date').value.trim());
    const toRaw = $('overview-date-to').value.trim();
    const to = toRaw === '' ? from : asDb(toRaw);
    if (!from || !to) return { error: 'Choose a valid date.' };
    if (to < from) return { error: 'The end date must not be before the start date.' };
    return { from, to };
  }

  async function fetchFacilityOverview() {
    const tbody = $('overview-table-body');
    if (!tbody) return;
    const range = overviewRange();
    if (range.error) { overviewRows = []; messageRow(tbody, 7, range.error, true); return; }
    const params = { date_from: range.from, date_to: range.to };
    if ($('overview-shift').value) params.shift_id = $('overview-shift').value;
    if ($('overview-unit').value) params.unit = $('overview-unit').value;
    if ($('overview-category').value) params.category = $('overview-category').value;
    if ($('overview-sort') && $('overview-sort').value === 'post') params.sort = 'post';
    try {
      const rows = await api('get_facility_logs', { params });
      overviewRows = Array.isArray(rows) ? rows : [];
      if (overviewRows.length === 0) { messageRow(tbody, 7, 'No logs match filters.'); return; }
      tbody.replaceChildren(...overviewRows.map((r) => {
        const tr = document.createElement('tr');
        tr.append(cell(fmtDb(r.log_date)), cell(r.shift), cell(r.unit, { strong: true }), cell(r.entry_time), cell(r.category), detailsCell(r), cell(r.display_name || 'System', { small: true }));
        return tr;
      }));
    } catch (err) {
      overviewRows = [];
      messageRow(tbody, 7, 'Could not load logs: ' + err.message, true);
    }
  }

  // ---------- Previous Post History (the officer's own post, any dates) ----------
  function previousRange() {
    const asDb = (v) => (/^\d{4}-\d{2}-\d{2}$/.test(v) ? v : toDbDate(v));
    const from = asDb($('prev-date').value.trim());
    const toRaw = $('prev-date-to').value.trim();
    const to = toRaw === '' ? from : asDb(toRaw);
    if (!from || !to) return { error: 'Choose a valid From date.' };
    if (to < from) return { error: 'The end date must not be before the start date.' };
    return { from, to };
  }
  async function fetchPreviousHistory() {
    const tbody = $('previous-table-body');
    if (!tbody) return;
    $('prev-unit').value = activeSetup ? activeSetup.unit : '';
    $('prev-post-title').textContent = activeSetup && activeSetup.unit ? ' - ' + activeSetup.unit : '';
    $('prev-count').textContent = '';
    const range = previousRange();
    if (range.error) { messageRow(tbody, 6, range.error, true); return; }
    const params = { date_from: range.from, date_to: range.to };
    if ($('prev-shift').value) params.shift_id = $('prev-shift').value;
    if ($('prev-category').value) params.category = $('prev-category').value;
    messageRow(tbody, 6, 'Loading\u2026');
    try {
      try { if (postSync) await postSync; } catch (e) { /* the server explains */ }
      const d = await api('post-logs', { params });
      const rows = (d && Array.isArray(d.rows)) ? d.rows : [];
      // The server searches the post most recently chosen by this account; show that one if it differs.
      if (d && d.unit && activeSetup && d.unit !== activeSetup.unit) {
        $('prev-unit').value = d.unit;
        $('prev-post-title').textContent = ' - ' + d.unit;
        notify(`Showing ${d.unit}: your account's active post was changed to ${d.unit} on another screen. Use Change Post here to search ${activeSetup.unit}.`);
      }
      $('prev-count').textContent = rows.length + ' entr' + (rows.length === 1 ? 'y' : 'ies');
      if (!rows.length) { messageRow(tbody, 6, 'No entries for ' + (d.unit || 'this post') + ' match these dates and filters.'); return; }
      tbody.replaceChildren(...rows.map((r) => {
        const tr = document.createElement('tr');
        if (Number(r.is_voided) === 1) tr.className = 'voided-row';
        tr.append(cell(fmtDb(r.log_date)), cell(r.shift), cell(r.entry_time), cell(r.category), detailsCell(r), cell(r.display_name || 'System', { small: true }));
        return tr;
      }));
    } catch (err) {
      messageRow(tbody, 6, 'Could not load the log: ' + err.message, true);
    }
  }

  // ---------- CSV ----------
  function csvCell(v) {
    let s = String(v == null ? '' : v);
    if (/^[=+\-@\t\r]/.test(s)) s = "'" + s;       // block spreadsheet formula injection
    return '"' + s.replace(/"/g, '""') + '"';
  }
  // HHMM written as ="0600" so Excel keeps the leading zero (value is validated server-side).
  function csvTime(t) { return /^\d{4}$/.test(String(t)) ? `"=""${t}"""` : csvCell(t); }

  function exportFacilityOverviewCSV() {
    if (!overviewRows.length) { notify('No data available to export.'); return; }
    const header = ['Date', 'Shift Card', 'Unit/Post', 'Time (HHMM)', 'Category', 'Details', 'Logged By', 'Status', 'Void Reason'].map(csvCell).join(',');
    const lines = overviewRows.map((r) => [
      csvCell(fmtDb(r.log_date)), csvCell(r.shift), csvCell(r.unit), csvTime(r.entry_time), csvCell(r.category), csvCell(r.details), csvCell(r.display_name || 'System'), csvCell(Number(r.is_voided) === 1 ? 'VOIDED' : 'Active'), csvCell(r.void_reason || ''),
    ].join(','));
    const blob = new Blob(['﻿' + [header, ...lines].join('\r\n')], { type: 'text/csv;charset=utf-8' });
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    const rg = overviewRange();
    link.download = `facility_overview_${rg.from}${rg.to !== rg.from ? '_to_' + rg.to : ''}.csv`;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
  }

  // ---------- wiring ----------
  on('btn-confirm-setup', 'click', saveActiveSetup);
  on('btn-change-post', 'click', openSetup);

  ROOT.querySelectorAll('.tab-btn').forEach((b) => b.addEventListener('click', () => switchTab(b.dataset.tab)));

  ROOT.querySelectorAll('.quick-btn[data-qa]').forEach((b) => b.addEventListener('click', () => {
    try { applyQuickAction(JSON.parse(b.dataset.qa)); } catch (e) { /* ignore bad data */ }
  }));

  if (!CFG.viewOnly && $('log-form')) {
    resetCategory();
    $('prea_by').addEventListener('input', updatePreaPreview);
    SOS_IDS.forEach((id) => $(id).addEventListener('input', updateSosBlock));
    ['count_start', 'count_end'].forEach((id) => $(id).addEventListener('input', (e) => { digitsOnly(e.target); updateCountBlock(); }));
    $('category').addEventListener('change', () => { ROOT.querySelectorAll('#category option.temp-cat').forEach((o) => { if (o.value !== $('category').value) o.remove(); }); preaFromButton = false; sosFromButton = false; countFromButton = false; if (rhuFromButton && $('category').value !== (CFG.rhuCategory || 'RHU')) { rhuFromButton = false; } extensions.forEach((x) => { try { if (x.active() && x.category && $('category').value !== x.category && x.reset) x.reset(); } catch (e) { /* add-on */ } }); checkRhu(); checkSos(); checkCount(); checkLateEntryCategory(); checkPrea(); });
    // RHU ENTRY form
    on('btn-rhu', 'click', startRhu);
    RHU_IDS.forEach((id) => on(id, 'input', updateRhuBlock));
    on('rhu_date', 'change', updateRhuBlock);
    on('rhu_cell', 'change', () => { paintRhuCell(); updateRhuBlock(); });
    on('rhu_time', 'input', (e) => { digitsOnly(e.target); updateRhuBlock(); });
    ROOT.querySelectorAll('.rhu-reason').forEach((c) => c.addEventListener('change', () => {
      if (c.value === 'Other') { $('rhu_other').classList.toggle('hidden', !c.checked); if (c.checked) $('rhu_other').focus(); else $('rhu_other').value = ''; }
      updateRhuBlock();
    }));
    on('rhu_release_tbd', 'change', () => { paintRelease(); if (!$('rhu_release_tbd').checked) $('rhu_release_date').focus(); updateRhuBlock(); });
    on('rhu_release_date', 'change', updateRhuBlock);
    on('rhu_date', 'change', paintRelease);
    $('actual_event_time').addEventListener('input', (e) => digitsOnly(e.target));
    $('btn-sync-time').addEventListener('click', syncCurrentTime);
    // Log time is locked for everyone: enforce it here too, even if an older (cached) copy of the
    // page markup is shown. Only Sync Time and the automatic refresh change it.
    const et = $('entry_time');
    et.readOnly = true;
    et.setAttribute('aria-readonly', 'true');
    et.classList.add('locked-time');
    ['keydown', 'keypress', 'beforeinput', 'paste', 'drop', 'cut'].forEach((ev) => et.addEventListener(ev, (e) => {
      if (e.type === 'keydown' && (e.key === 'Tab' || e.ctrlKey || e.metaKey) && !['v', 'x'].includes(String(e.key).toLowerCase())) return;
      e.preventDefault();
    }));
    et.addEventListener('input', () => { et.value = nowHHMM(); });
    $('log-form').addEventListener('submit', submitLog);
  }

  on('btn-refresh-history', 'click', fetchActiveHistory);
  // Entries written from other pages (Booking Intake, RHU Roster) appear when this page comes back into view.
  // Reloads whichever list is on screen (Active Post History or Facility Overview).
  function refreshVisibleList() {
    if (!activeSetup) return;
    const hist = $('tab-history'), ov = $('tab-overview');
    if (ov && !ov.classList.contains('hidden')) fetchFacilityOverview();
    else if (hist && !hist.classList.contains('hidden')) fetchActiveHistory();
    else fetchActiveHistory();
  }
  window.addEventListener('pageshow', (e) => { if (e.persisted) refreshVisibleList(); });
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') refreshVisibleList(); });
  // The open Facility Overview keeps itself current (every minute while it is on screen).
  setInterval(() => {
    const ov = $('tab-overview');
    if (document.visibilityState === 'visible' && ov && !ov.classList.contains('hidden')) fetchFacilityOverview();
  }, 60000);
  // Print / Save as PDF: fills the printed header and sets a descriptive file name (document.title).
  function printLog(pairs, fileTitle) {
    const meta = $('print-meta');
    meta.textContent = '';
    pairs.forEach(([k, v], i) => {
      if (i) meta.append(' | ');
      const b = document.createElement('strong');
      b.textContent = k + ':';
      meta.append(b, ' ' + v);
    });
    const oldTitle = document.title;
    document.title = fileTitle.replace(/[\\/:*?"<>|]+/g, '-');
    const restore = () => { document.title = oldTitle; window.removeEventListener('afterprint', restore); };
    window.addEventListener('afterprint', restore);
    window.print();
  }

  function addDays(dbDate, n) {
    const [y, m, d] = dbDate.split('-').map(Number);
    const dt = new Date(y, m - 1, d + n);
    return `${dt.getFullYear()}-${pad2(dt.getMonth() + 1)}-${pad2(dt.getDate())}`;
  }

  // Prints only the entries that belong to the current run of this shift card.
  //  - Day card (e.g. A/C, 0600-1800): today's entries for this card.
  //  - Overnight card (e.g. B/D, 1800-0600): from the start date at/after the start time
  //    through the following date up to the end time. Before the end time the run started yesterday.
  // Jump to the end of the history (newest entries) and back to the top.
  on('btn-history-bottom', 'click', () => {
    $('history-end').scrollIntoView({ behavior: 'smooth', block: 'end' });
  });
  on('btn-history-top', 'click', () => {
    ROOT.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });

  on('btn-print-history', 'click', async () => {
    if (!activeSetup) return;
    await fetchActiveHistory();
    const opt = [...$('setup-shift-card').options].find((o) => o.value === String(activeSetup.shiftId));
    const start = opt ? opt.dataset.start : '', end = opt ? opt.dataset.end : '';
    const overnight = /^\d{4}$/.test(start) && /^\d{4}$/.test(end) && end <= start;
    const today = activeSetup.dbDate;

    let startDate = today, endDate = today, rows;
    if (overnight) {
      if (nowHHMM() <= end) startDate = addDays(today, -1);      // still inside the run that began yesterday
      endDate = addDays(startDate, 1);
      rows = historyRows.filter((r) => r.shift === activeSetup.shiftName && (
        (r.log_date === startDate && r.entry_time >= start) || (r.log_date === endDate && r.entry_time <= end)));
    } else {
      rows = historyRows.filter((r) => r.shift === activeSetup.shiftName && r.log_date === today);
    }

    const pt = $('print-table');
    const body = pt.querySelector('tbody');
    if (!rows.length) messageRow(body, 5,'No entries recorded yet for this unit and shift.');
    else {
      body.replaceChildren(...rows.map((r) => {
        const tr = document.createElement('tr');
        const dateTd = cell(fmtDb(r.log_date));
        dateTd.className = 'col-date';
        tr.append(dateTd, cell(r.entry_time, { strong: true }), cell(r.category), detailsCell(r), cell(r.display_name || 'System', { small: true }));
        return tr;
      }));
    }

    const pairs = [['ACTIVE POST', activeSetup.unit], ['Shift Card', activeSetup.shiftName]];
    if (overnight) pairs.push(['Shift Period', `${fmtDb(startDate)} ${start} to ${fmtDb(endDate)} ${end}`]);
    else pairs.push(['Date', fmtDb(today)]);
    printLog(pairs, `${startDate} - ${activeSetup.shiftName} - ${activeSetup.unit}`);
  });

  if ($('prev-date')) {
    const wk = new Date(); wk.setDate(wk.getDate() - 7);
    $('prev-date').value = toDbDate(fmtMDY(wk));
    $('prev-date-to').value = toDbDate(fmtMDY(new Date()));
    ['prev-date', 'prev-date-to', 'prev-shift', 'prev-category'].forEach((id) => $(id).addEventListener('change', fetchPreviousHistory));
    $('btn-refresh-previous').addEventListener('click', fetchPreviousHistory);
    // Same as Active Post History: Go to End of Log at the top, Back to Start of Log at the bottom.
    $('btn-prev-bottom').addEventListener('click', () => $('previous-end').scrollIntoView({ behavior: 'smooth', block: 'end' }));
    $('btn-prev-top').addEventListener('click', () => ROOT.scrollIntoView({ behavior: 'smooth', block: 'start' }));
  }
  if ($('overview-date')) {
    $('overview-date').value = toDbDate(fmtMDY(new Date()));
    $('overview-date').addEventListener('change', fetchFacilityOverview);
    $('overview-date-to').addEventListener('change', fetchFacilityOverview);
    $('overview-shift').addEventListener('change', fetchFacilityOverview);
    $('overview-unit').addEventListener('change', fetchFacilityOverview);
    $('overview-category').addEventListener('change', fetchFacilityOverview);
    if ($('overview-sort')) {
      try { const v = localStorage.getItem('ccdf_overview_sort'); if (v === 'post' || v === 'time') $('overview-sort').value = v; } catch (e) { /* default */ }
      $('overview-sort').addEventListener('change', () => {
        try { localStorage.setItem('ccdf_overview_sort', $('overview-sort').value); } catch (e) { /* not saved */ }
        fetchFacilityOverview();
      });
    }
    $('btn-refresh-overview').addEventListener('click', fetchFacilityOverview);
    $('btn-export-csv').addEventListener('click', exportFacilityOverviewCSV);
    $('btn-print-overview').addEventListener('click', () => {
      const sh = $('overview-shift'), un = $('overview-unit');
      const rg = overviewRange();
      if (rg.error) { notify(rg.error); return; }
      const date = rg.to === rg.from ? fmtDb(rg.from) : `${fmtDb(rg.from)} to ${fmtDb(rg.to)}`;
      printLog(
        [[rg.to === rg.from ? 'Date' : 'Date Range', date], ['Shift', sh.value ? sh.options[sh.selectedIndex].text : 'All Shifts'], ['Unit/Post', un.value || 'All Units'], ['Category', $('overview-category').value || 'All Categories']],
        `Facility Log - ${date}`
      );
    });
  }

  // The read-only log time follows the facility clock (checked every 15 s so it never lags a minute).
  setInterval(() => {
    if ($('entry_time') && !$('tab-logging').classList.contains('hidden')) $('entry_time').value = nowHHMM();
  }, 15000);

  // ---------- API for add-on modules ----------
  window.CCDF_APP = Object.freeze({
    cfg: CFG, root: ROOT, api, notify, hideNotice, applyQuickAction, switchTab, printLog, messageRow, cell, fmtDb,
    nowHHMM, isoToday, digitsOnly, isRhuPost, getSetup: () => activeSetup, activePostSynced: () => postSync,
    registerExtension(x) { if (x && x.field && typeof x.active === 'function' && typeof x.collect === 'function') extensions.push(x); },
  });

  // ---------- tab order (Admin Panel > Appearance > Tab order) ----------
  (function orderTabs() {
    const bar = ROOT.querySelector('.tab-bar');
    if (!bar) return;
    const order = CFG.tabOrder || [];
    const btns = [...bar.querySelectorAll('.tab-btn')];
    const rank = (b) => { const i = order.indexOf(b.dataset.tab); return i < 0 ? order.length + btns.indexOf(b) : i; };
    const clock = bar.querySelector('.facility-clock');
    btns.slice().sort((a, b) => rank(a) - rank(b)).forEach((b) => bar.insertBefore(b, clock));
  })();

  // ---------- init ----------
  if (CFG.viewOnly) {
    // Approved outside account: Facility Overview only.
    $('setup-card').classList.add('hidden');
    $('main-app-container').classList.remove('hidden');
    switchTab('overview');
  } else {
    syncCurrentTime();
    $('setup-date').value = fmtMDY(new Date());
    if (restoreSetup()) showApp();
    paintQueue();
    if (queueList().length) setTimeout(() => flushQueue(), 1500);
  }
})();
