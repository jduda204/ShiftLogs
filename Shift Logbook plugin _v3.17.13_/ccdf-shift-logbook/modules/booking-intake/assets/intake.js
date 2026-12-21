/* CCDF Booking Intake board. Config: window.CCDF_BI */
(() => {
  'use strict';
  const CFG = window.CCDF_BI || {};
  const RO = !!CFG.readOnly;   // view-only post: see, refresh and print; no changes, no pop-ups
  const ROOT = document.getElementById('ccdf-bi');
  if (!ROOT) return;
  const $ = (id) => document.getElementById(id);
  const pad2 = (n) => String(n).padStart(2, '0');

  let rows = [], columns = [], alerts = {}, watch = {}, widths = {}, cells = [], cellDefault = '', addCellTouched = false, skewMs = (CFG.serverMs || Date.now()) - Date.now();
  let dragging = null, editing = false, current = null;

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
    const bar = $('bi-notice');
    clearTimeout(timer);
    bar.classList.remove('hidden', 'is-success', 'is-error');
    bar.classList.add(type === 'success' ? 'is-success' : 'is-error');
    bar.querySelector('.ccdf-notice-icon').textContent = type === 'success' ? '✅' : '⚠️';
    bar.querySelector('.ccdf-notice-text').textContent = msg;
    if (type === 'success') timer = setTimeout(() => bar.classList.add('hidden'), 4000);
  }
  $('bi-notice').querySelector('.ccdf-notice-close').addEventListener('click', () => $('bi-notice').classList.add('hidden'));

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
    const t = $('bi-notice').querySelector('.ccdf-notice-text');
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
      e.code = (data && data.code) || ''; e.status = res.status; e.data = data;
      throw e;
    }
    return data;
  }

  // ---------- time in system ----------
  function elapsed(ms) {
    const mins = Math.max(0, Math.floor((Date.now() + skewMs - ms) / 60000));
    return `${Math.floor(mins / 60)}h ${pad2(mins % 60)}m`;
  }
  function tick() {
    ROOT.querySelectorAll('.bi-elapsed').forEach((el) => { el.textContent = elapsed(Number(el.dataset.ms)); });
    ROOT.querySelectorAll('#bi-body tr.bi-row').forEach((tr) => {
      const r = rows.find((x) => String(x.id) === tr.dataset.id);
      if (!r) return;
      paintRow(tr, r);
      const b = tr.querySelector('.bi-watch-badge'); if (b) b.replaceWith(watchBadge(r));
    });
    checkWatch();
    checkChecks();
  }

  // ---------- booking watch log (pop-up + sound at N hours until marked started) ----------
  const hoursIn = (r) => (Date.now() + skewMs - r.time_in_ms) / 3600000;
  const needsWatch = (r) => !!watch.enabled && !r.watch_at && hoursIn(r) >= (Number(watch.hours) || 8);
  const snoozed = {};                 // row id -> until (ms), this browser only
  let lastSound = 0;
  function watchBadge(r) {
    const s = el('span', 'bi-watch-badge');
    if (r.watch_at) {
      s.textContent = `\uD83D\uDC41 Watch log ${r.watch_at.slice(-4)}${r.watch_by ? ' \u00B7 ' + r.watch_by : ''}`;
      s.title = `Booking watch log started ${r.watch_at}${r.watch_by ? ' by ' + r.watch_by : ''}`;
      s.classList.add('is-started');
      if (watch.doc) s.appendChild(printBtn(r, 'bi-watch-printrow no-print', '\uD83D\uDDA8\uFE0F', `Print the watch log for ${r.name}`));
      if (checksOn()) {
        const c = el('span', 'bi-check-info');
        if (checkDue(r) && RO) {
          c.appendChild(el('span', 'bi-watch-need bi-check-due', checkLate(r) ? '\uD83D\uDD26 Check OVERDUE' : '\uD83D\uDD26 Check due'));
        } else if (checkDue(r)) {
          const due = el('button', 'bi-watch-need bi-check-due no-print', checkLate(r) ? '\uD83D\uDD26 Check OVERDUE' : '\uD83D\uDD26 Check due');
          due.type = 'button'; due.title = 'A security check is due for this person';
          due.addEventListener('click', () => openChecks([r], true));
          c.appendChild(due);
        } else {
          c.textContent = r.last_check ? `Last check ${r.last_check}${r.last_check_by ? ' \u00B7 ' + r.last_check_by : ''}` : 'No check yet';
        }
        s.appendChild(c);
      }
    } else if (needsWatch(r) && RO) {
      s.appendChild(el('span', 'bi-watch-need', '\uD83D\uDEA8 Watch log needed'));
    } else if (needsWatch(r)) {
      const b = el('button', 'bi-watch-need', '\uD83D\uDEA8 Watch log needed');
      b.type = 'button'; b.title = 'A booking watch log must be started';
      b.addEventListener('click', () => openWatch([r], true));
      s.appendChild(b);
    }
    return s;
  }
  function checkWatch() {
    if (RO || !watch.enabled) { $('bi-watch').classList.add('hidden'); return; }
    const now = Date.now();
    const due = rows.filter(needsWatch);
    const modal = $('bi-watch');
    if (!modal.classList.contains('hidden')) {
      // Keep the open pop-up current (someone else may have marked one started, or another person reached the limit).
      const shown = due.filter((r) => !(snoozed[r.id] > now) || modal.dataset.ids.split(',').includes(String(r.id)));
      if (!shown.length) { modal.classList.add('hidden'); return; }
      fillWatch(shown);
      if (watch.sound && now - lastSound >= (Number(watch.repeat) || 5) * 60000) beep();
      return;
    }
    const fresh = due.filter((r) => !(snoozed[r.id] > now));
    if (fresh.length) openWatch(fresh, false);
  }
  function openWatch(list, manual) {
    fillWatch(list);
    $('bi-watch').classList.remove('hidden');
    if (watch.sound && !manual) beep();
    const first = $('bi-watch-list').querySelector('button');
    if (first) first.focus();
  }
  function fillWatch(list) {
    const h = (Math.round((Number(watch.hours) || 8) * 100) / 100);
    $('bi-watch').dataset.ids = list.map((r) => r.id).join(',');
    $('bi-watch-sub').textContent = list.length === 1
      ? `This person has been in booking ${h} hours or more. A booking watch log needs to be started.`
      : `These ${list.length} people have been in booking ${h} hours or more. A booking watch log needs to be started for each.`;
    $('bi-watch-list').replaceChildren(...list.map((r) => {
      const li = el('li');
      const who = el('div', 'bi-watch-who');
      who.append(el('strong', '', r.name), document.createTextNode(`${r.number ? ' #' + r.number : ''}${r.cell ? ' \u00B7 Cell ' + r.cell : ''} \u00B7 ${r.type || '\u2014'} \u00B7 ${r.sex}`));
      const t = el('div', 'muted', `In booking since ${r.time_in} \u2014 ${elapsed(r.time_in_ms)}`);
      const b = el('button', 'bi-watch-ok', '\u2714 Watch log started');
      b.type = 'button';
      b.addEventListener('click', () => markWatch(r, b));
      const btns = el('div', 'bi-watch-btns');
      if (watch.doc) btns.appendChild(printBtn(r, 'btn-secondary', '\uD83D\uDDA8\uFE0F Print watch log', `Print the watch log for ${r.name}, filled in`));
      btns.appendChild(b);
      li.append(who, t, btns);
      return li;
    }));
    const m = Number(watch.repeat) || 5;
    $('bi-watch-snooze').textContent = `Remind me in ${m} minute${m === 1 ? '' : 's'}`;
  }
  async function markWatch(r, btn) {
    btn.disabled = true;
    try {
      const res = await api('booking-intake/watch', { id: r.id });
      r.watch_at = res.watch_at || 'now'; r.watch_by = res.watch_by || '';
      load(true);   // picks up the first random check time
      notify(res.already ? `The watch log for ${r.name} was already marked started (${r.watch_at}${r.watch_by ? ' by ' + r.watch_by : ''}).`
        : `Watch log started for ${r.name} \u2014 written to the Booking log.`, 'success');
      const tr = ROOT.querySelector(`#bi-body tr.bi-row[data-id="${r.id}"]`);
      if (tr) { const b = tr.querySelector('.bi-watch-badge'); if (b) b.replaceWith(watchBadge(r)); }
      const left = rows.filter((x) => needsWatch(x) && $('bi-watch').dataset.ids.split(',').includes(String(x.id)));
      if (left.length) fillWatch(left); else $('bi-watch').classList.add('hidden');
    } catch (err) {
      btn.disabled = false;
      notify('Not saved: ' + err.message);
    }
  }
  function snoozeWatch() {
    const until = Date.now() + (Number(watch.repeat) || 5) * 60000;
    ($('bi-watch').dataset.ids || '').split(',').filter(Boolean).forEach((id) => { snoozed[id] = until; });
    $('bi-watch').classList.add('hidden');
  }
  $('bi-watch-snooze').addEventListener('click', snoozeWatch);
  // Clicking outside the pop-up or pressing Escape is the same as "Remind me".
  $('bi-watch').addEventListener('click', (e) => { if (e.target === $('bi-watch')) snoozeWatch(); });

  // The alarm: three loud beeps, made in the browser (no sound file to load). Browsers only allow
  // sound after someone has clicked the page once, so the toolbar shows when sound is still blocked.
  let audio = null;
  function audioCtx() {
    if (!audio) { try { audio = new (window.AudioContext || window.webkitAudioContext)(); } catch (e) { audio = null; } }
    return audio;
  }
  function beep() {
    lastSound = Date.now();
    const ctx = audioCtx();
    if (!ctx) return;
    if (ctx.state === 'suspended') ctx.resume().catch(() => {});
    const t0 = ctx.currentTime + 0.05;
    for (let i = 0; i < 3; i++) {
      const o = ctx.createOscillator(), g = ctx.createGain();
      o.type = 'square';
      o.frequency.setValueAtTime(i % 2 ? 660 : 880, t0 + i * 0.45);
      g.gain.setValueAtTime(0.0001, t0 + i * 0.45);
      g.gain.exponentialRampToValueAtTime(0.35, t0 + i * 0.45 + 0.02);
      g.gain.exponentialRampToValueAtTime(0.0001, t0 + i * 0.45 + 0.35);
      o.connect(g); g.connect(ctx.destination);
      o.start(t0 + i * 0.45); o.stop(t0 + i * 0.45 + 0.4);
    }
    paintSound();
  }
  function paintSound() {
    const b = $('bi-sound');
    if (RO || !watch.enabled || !watch.sound) { b.classList.add('hidden'); return; }
    const ctx = audio;
    const blocked = !ctx || ctx.state !== 'running';
    b.classList.remove('hidden');
    b.textContent = blocked ? '\uD83D\uDD07 Tap to enable alert sound' : '\uD83D\uDD14 Alert sound on';
    b.classList.toggle('bi-sound-off', blocked);
    b.title = blocked ? 'Your browser blocks sound until the page is clicked once. Click here (plays a test beep).' : 'Click to play a test beep';
  }
  $('bi-sound').addEventListener('click', () => beep());
  const unlock = () => {
    const ctx = audioCtx();
    if (ctx && ctx.state === 'suspended') ctx.resume().then(paintSound).catch(() => {});
    else paintSound();
  };
  document.addEventListener('pointerdown', unlock, { passive: true });
  document.addEventListener('keydown', unlock);

  // The Booking Watch Log form: print (same-site PDF prints from a hidden frame), download, or open.
  function setupWatchDoc() {
    const d = watch.doc;
    $('bi-watch-doc').classList.toggle('hidden', !d);
    $('bi-watch-docbar').classList.toggle('hidden', !d);
    paintSound();
    if (!d) return;
    $('bi-watch-download').href = d.url;
    $('bi-watch-download').setAttribute('download', d.name || 'booking-watch-log.pdf');
    $('bi-watch-open').href = d.url;
  }
  function printWatchDoc() {
    const d = watch.doc;
    if (!d) return;
    if (!d.same_site || !/\.pdf(\?|#|$)/i.test(d.url)) { window.open(d.url, '_blank', 'noopener'); return; }
    const f = $('bi-watch-frame');
    f.onload = () => {
      try { f.contentWindow.focus(); f.contentWindow.print(); }
      catch (e) { window.open(d.url, '_blank', 'noopener'); }
    };
    f.src = d.url + (d.url.includes('?') ? '&' : '?') + 'print=' + Date.now();
  }
  $('bi-watch-print').addEventListener('click', printWatchDoc);

  // ---------- security checks while on watch (random 11-15 minutes, chosen by the server) ----------
  const checksOn = () => !!(watch.enabled && watch.check && watch.check.enabled);
  const nowMs = () => Date.now() + skewMs;
  const checkDue = (r) => checksOn() && !!r.watch_at && r.next_check_ms > 0 && nowMs() >= r.next_check_ms;
  // Late: past the longest interval since the last check (or since the watch log started).
  const checkLate = (r) => checkDue(r) && nowMs() - (r.last_check_ms || r.watch_ms || r.next_check_ms) >= (Number(watch.check.max) || 15) * 60000;
  let checkHideUntil = 0, lastCheckSound = 0;
  function checkChecks() {
    const modal = $('bi-check');
    if (RO || !checksOn()) { modal.classList.add('hidden'); return; }
    const due = rows.filter(checkDue);
    if (!due.length) { modal.classList.add('hidden'); return; }
    if (modal.classList.contains('hidden')) {
      if (nowMs() < checkHideUntil) return;
      openChecks(due, false);
      return;
    }
    fillChecks(due);
    // Still not answered: sound again every minute (every 30 seconds once overdue).
    const gap = due.some(checkLate) ? 30000 : 60000;
    if (watch.sound && Date.now() - lastCheckSound >= gap) { lastCheckSound = Date.now(); beep(); }
  }
  function openChecks(list, manual) {
    fillChecks(list);
    $('bi-check').classList.remove('hidden');
    if (watch.sound && !manual) { lastCheckSound = Date.now(); beep(); }
    const first = $('bi-check-list').querySelector('.bi-check-ok');
    if (first) first.focus();
  }
  function ago(ms) { const m = Math.max(0, Math.floor((nowMs() - ms) / 60000)); return m < 60 ? `${m} min ago` : `${Math.floor(m / 60)}h ${pad2(m % 60)}m ago`; }
  function fillChecks(list) {
    $('bi-check-text').textContent = watch.check.text || 'According to FMJS, the inmate check must be conducted every 15 minutes at random intervals.';
    const late = list.some(checkLate);
    $('bi-check').classList.toggle('is-late', late);
    $('bi-check-title').textContent = late ? '\uD83D\uDD26 Security Check OVERDUE' : '\uD83D\uDD26 Security Check Due';
    $('bi-check-list').replaceChildren(...list.map((r) => {
      const li = el('li', checkLate(r) ? 'is-late' : '');
      const who = el('div', 'bi-watch-who');
      who.append(el('strong', '', r.name), document.createTextNode((r.number ? `  #${r.number}` : '  (no inmate number yet)') + (r.cell ? `  \u00B7  Cell ${r.cell}` : '')));
      const since = r.last_check_ms
        ? `Last check ${r.last_check} (${ago(r.last_check_ms)})${r.last_check_by ? ' by ' + r.last_check_by : ''}`
        : `No check yet \u2014 watch log started ${r.watch_at ? r.watch_at.slice(-4) : ''} (${ago(r.watch_ms || r.next_check_ms)})`;
      const t = el('div', 'muted', since);
      const b = el('button', 'bi-watch-ok bi-check-ok', '\u2714 Check completed');
      b.type = 'button';
      b.addEventListener('click', () => markCheck(r, b));
      const btns = el('div', 'bi-watch-btns'); btns.appendChild(b);
      li.append(who, t, btns);
      return li;
    }));
  }
  async function markCheck(r, btn) {
    btn.disabled = true;
    try {
      const res = await api('booking-intake/check', { id: r.id });
      if (res.row) Object.assign(r, res.row);
      notify(res.already ? `${r.name} was just checked by ${r.last_check_by || 'another officer'} (${r.last_check}).`
        : `Security check recorded for ${r.name} (${r.last_check}).`, 'success');
      const tr = ROOT.querySelector(`#bi-body tr.bi-row[data-id="${r.id}"]`);
      if (tr) { const b = tr.querySelector('.bi-watch-badge'); if (b) b.replaceWith(watchBadge(r)); }
      const left = rows.filter(checkDue);
      if (left.length) fillChecks(left); else $('bi-check').classList.add('hidden');
    } catch (err) {
      btn.disabled = false;
      notify('Not saved: ' + err.message);
    }
  }
  function hideChecks() { checkHideUntil = nowMs() + 60000; $('bi-check').classList.add('hidden'); }
  $('bi-check-later').addEventListener('click', hideChecks);
  $('bi-check').addEventListener('click', (e) => { if (e.target === $('bi-check')) hideChecks(); });

  // ---------- the watch log filled in for one person ----------
  // A fillable PDF stored on this site gets the person's details in its form fields (matched by name:
  // Inmate Name, Inmate Number, Assigned Cell, Start Date, End Date); anything else prints blank.
  function printBtn(r, cls, label, title) {
    const b = el('button', cls, label);
    b.type = 'button'; b.title = title; b.setAttribute('aria-label', title);
    b.addEventListener('click', () => printFor(r, b));
    return b;
  }
  let pdfLibLoading = null;
  function loadPdfLib() {
    if (window.PDFLib) return Promise.resolve(window.PDFLib);
    if (!pdfLibLoading) {
      pdfLibLoading = new Promise((resolve, reject) => {
        const s = document.createElement('script');
        s.src = CFG.pdfLib; s.async = true;
        s.onload = () => (window.PDFLib ? resolve(window.PDFLib) : reject(new Error('PDF tool did not load')));
        s.onerror = () => { pdfLibLoading = null; reject(new Error('PDF tool did not load')); };
        document.head.appendChild(s);
      });
    }
    return pdfLibLoading;
  }
  const mdy = (d) => `${pad2(d.getMonth() + 1)}/${pad2(d.getDate())}/${d.getFullYear()}`;
  async function filledWatchPdf(r) {
    const d = watch.doc;
    if (!d || !d.same_site || !CFG.pdfLib) return null;
    const PDFLib = await loadPdfLib();
    const res = await fetch(d.url, { credentials: 'same-origin', cache: 'no-store' });
    if (!res.ok) throw new Error(`the form could not be loaded (${res.status})`);
    const doc = await PDFLib.PDFDocument.load(await res.arrayBuffer(), { ignoreEncryption: true });
    const form = doc.getForm();
    const values = {
      'inmate name': r.name || '',
      'inmate number': r.number || '',
      'assigned cell': r.cell || '',
      'start date': r.watch_at ? r.watch_at.slice(0, 10) : mdy(new Date(Date.now() + skewMs)),
    };
    let filled = 0;
    form.getFields().forEach((f) => {
      const n = f.getName().toLowerCase().replace(/\s+/g, ' ');
      const key = Object.keys(values).find((k) => n.endsWith(k));
      if (!key || !(f instanceof PDFLib.PDFTextField)) return;
      try { f.setText(values[key]); filled++; } catch (e) { /* field too short or read-only: leave it */ }
    });
    if (!filled) return null;
    try { form.updateFieldAppearances(); } catch (e) { /* viewer will draw them */ }
    return new Blob([await doc.save()], { type: 'application/pdf' });
  }
  async function printFor(r, btn) {
    if (!watch.doc) return;
    const old = btn.textContent;
    btn.disabled = true;
    try {
      const blob = await filledWatchPdf(r);
      if (!blob) { printWatchDoc(); return; }          // not fillable: the blank form
      const url = URL.createObjectURL(blob);
      const f = $('bi-watch-frame');
      f.onload = () => {
        try { f.contentWindow.focus(); f.contentWindow.print(); }
        catch (e) { window.open(url, '_blank', 'noopener'); }
        setTimeout(() => URL.revokeObjectURL(url), 120000);
      };
      f.src = url;
      notify(`Watch log for ${r.name} sent to print.`, 'success');
    } catch (err) {
      notify(`Could not fill in the watch log (${err.message}). Printing the blank form instead.`);
      printWatchDoc();
    } finally {
      btn.disabled = false; btn.textContent = old;
    }
  }
  $('bi-watch-doc').addEventListener('click', () => { if (watch.doc) window.open(watch.doc.url, '_blank', 'noopener'); });

  /**
   * Row color, highest first: overdue (red), warning (yellow), checked boxes that color the row
   * (the right-most one wins, e.g. Ready for Housing / Ready for Release), sex T (purple), juvenile.
   * Adults: yellow from adult_warn hours, red at adult_over. Juveniles: juv_warn / juv_over.
   */
  function rowState(r) {
    const juvKey = alerts.juvenile_key;
    const juv = !!(juvKey && r.flags[juvKey]);
    const hours = (Date.now() + skewMs - r.time_in_ms) / 3600000;
    const warn = Number(juv ? alerts.juv_warn : alerts.adult_warn) || Infinity;
    const over = Number(juv ? alerts.juv_over : alerts.adult_over) || Infinity;
    const fmt = (h) => (Math.round(h * 100) / 100) + 'h';
    if (hours >= over) return { cls: 'bi-over', color: alerts.over_color, tag: `\u26D4 ${fmt(over)}+${juv ? ' (juvenile)' : ''}` };
    if (hours >= warn) return { cls: 'bi-warn', color: alerts.warn_color, tag: `\u26A0 ${fmt(warn)}+${juv ? ' (juvenile)' : ''}` };
    let pick = null;
    columns.forEach((c) => { if (c.color && c.key !== juvKey && r.flags[c.key]) pick = c; });
    if (pick) return { cls: 'bi-flag-color', color: pick.color, tag: '' };
    if (r.sex === 'T') return { cls: 'bi-trans', color: alerts.trans_color || '#d8b4fe', tag: '' };
    const jc = columns.find((c) => c.key === juvKey);
    if (juv && jc && jc.color) return { cls: 'bi-juvenile', color: jc.color, tag: '' };
    return { cls: '', color: '', tag: '' };
  }
  function paintRow(tr, r) {
    const st = rowState(r);
    tr.classList.remove('bi-over', 'bi-warn', 'bi-flag-color', 'bi-trans', 'bi-juvenile', 'bi-colored');
    if (st.cls) tr.classList.add(st.cls, 'bi-colored');
    if (st.color) { tr.style.setProperty('--bi-row', st.color); tr.style.setProperty('--bi-row-fg', textOn(st.color)); }
    else { tr.style.removeProperty('--bi-row'); tr.style.removeProperty('--bi-row-fg'); }
    const tag = tr.querySelector('.bi-alert');
    if (tag) { tag.textContent = st.tag; tag.classList.toggle('hidden', !st.tag); }
  }

  // ---------- render ----------
  function el(tag, cls = '', text = null) {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text != null) e.textContent = text;
    return e;
  }
  function colCount() { return 8 + columns.length + (RO ? 0 : 1); }
  /**
   * Cell dropdown: the cells in Admin Panel > Booking Intake > Cells (values are cell ids). A person whose
   * cell has since been hidden or removed keeps it: it is added as an extra choice with its saved name.
   */
  function fillCellSelect(sel, value, keepBlank, savedName = '') {
    const v = value ? String(value) : '';
    const opts = [['', '--']].concat(cells.map((c) => [String(c.id), c.name]));
    if (v && !cells.some((c) => String(c.id) === v)) opts.push([v, savedName || '(removed cell)']);
    sel.replaceChildren(...opts.map(([val, t]) => new Option(t, val)));
    sel.value = v;
    paintCell(sel);
    return sel;
  }
  /** A cell with a color shades its dropdown (black or white text, whichever reads better). */
  function paintCell(sel) {
    const c = cells.find((x) => String(x.id) === sel.value);
    if (c && c.color) { sel.style.setProperty('--bi-cell-bg', c.color); sel.style.setProperty('--bi-cell-fg', textOn(c.color)); sel.classList.add('bi-cell-colored'); }
    else { sel.style.removeProperty('--bi-cell-bg'); sel.style.removeProperty('--bi-cell-fg'); sel.classList.remove('bi-cell-colored'); }
  }
  /** CCSO Prints does not apply to Marshal inmates. */
  const blocked = (r, key) => key === 'ccso_prints' && r.type === 'Marshal';
  /** Black text on light colors, white text on dark colors. */
  function textOn(hex) {
    const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || '').trim());
    if (!m) return '#000000';
    const c = [0, 2, 4].map((i) => parseInt(m[1].slice(i, i + 2), 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)));
    // Light text unless the color is clearly light (white would have less than 3:1 contrast there).
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2] > 0.30 ? '#000000' : '#ffffff';
  }
  function renderHead() {
    const tr = el('tr');
    const h = el('th', 'bi-col-handle no-print'); h.setAttribute('aria-label', 'Drag to reorder'); tr.appendChild(h);
    tr.append(el('th', 'bi-col-cell', 'Cell'), el('th', 'bi-col-name bi-col-last', 'Last Name'), el('th', 'bi-col-name bi-col-first', 'First Name'), el('th', 'bi-col-number', 'Inmate Number'), el('th', 'bi-col-type', 'Inmate Type'),
      el('th', 'bi-col-time', 'Time In System'), el('th', 'bi-col-sex', 'Sex'));
    columns.forEach((c) => tr.appendChild(el('th', 'bi-col-flag', c.label)));
    if (!RO) tr.appendChild(el('th', 'bi-col-act no-print', 'Clear from Board'));
    $('bi-thead').replaceChildren(tr);
  }
  /** Column widths from Admin Panel > Booking Intake (0 = automatic). */
  function applyWidths() {
    const t = ROOT.querySelector('.bi-table');
    if (!t) return;
    ['cell', 'last', 'first', 'number', 'type', 'time', 'sex', 'flags', 'act'].forEach((k) => {
      const v = Number(widths[k]) || 0;
      t.classList.toggle('bi-w-' + k, v > 0);
      if (v > 0) t.style.setProperty('--bi-w-' + k, v + 'px'); else t.style.removeProperty('--bi-w-' + k);
    });
  }
  function checkbox(r, field, checked, label, disabled = false) {
    const td = el('td', 'bi-flag');
    const lab = el('label', 'bi-check');
    const cb = document.createElement('input');
    cb.type = 'checkbox';
    cb.checked = !!checked;
    cb.disabled = disabled;
    cb.dataset.key = field.startsWith('flag:') ? field.slice(5) : '';
    cb.setAttribute('aria-label', `${label} for ${r.name}`);
    cb.addEventListener('change', () => save(r, field, cb.checked, () => { cb.checked = !cb.checked; }, cb));
    const mark = el('span', 'print-only bi-print-mark', checked ? '☑' : '☐');
    lab.append(cb, mark);
    td.appendChild(lab);
    return td;
  }
  function renderRows() {
    $('bi-count').textContent = String(rows.length);
    if (!rows.length) {
      const tr = el('tr'); const td = el('td', 'muted', 'No one is in intake.');
      td.colSpan = colCount(); td.style.textAlign = 'center'; tr.appendChild(td);
      $('bi-body').replaceChildren(tr);
      return;
    }
    $('bi-body').replaceChildren(...rows.map((r) => {
      const tr = el('tr', 'bi-row');
      tr.dataset.id = r.id;
      // drag handle
      const h = el('td', 'bi-handle no-print', RO ? '' : '⠿');
      if (!RO) {
        h.title = 'Drag to change the order';
        h.addEventListener('pointerdown', (e) => startDrag(e, tr));
      }
      // last name, first name, inmate number (click the pencil to correct)
      const last = textCell(r, 'last_name', 'Last Name', 'bi-name bi-last');
      const first = textCell(r, 'first_name', 'First Name', 'bi-name bi-first');
      const num = textCell(r, 'number', 'Inmate Number', 'bi-number');
      // time in system (set by the server; not editable)
      const time = el('td', 'bi-time');
      time.append(el('span', 'bi-time-in', r.time_in), el('span', 'bi-elapsed', elapsed(r.time_in_ms)));
      time.lastChild.dataset.ms = r.time_in_ms;
      time.appendChild(el('span', 'bi-alert hidden'));
      time.appendChild(watchBadge(r));
      // sex
      const sexTd = el('td', 'bi-sex');
      const sel = document.createElement('select');
      sel.setAttribute('aria-label', `Sex for ${r.name}`);
      sel.title = 'M = Male, F = Female, T = Other or Transgender';
      ['M', 'F', 'T'].forEach((v) => sel.appendChild(new Option(v, v)));
      sel.value = r.sex;
      sel.disabled = RO;
      let before = r.sex;
      sel.addEventListener('change', () => save(r, 'sex', sel.value, () => { sel.value = before; }, sel, () => { before = sel.value; }));
      sexTd.append(sel, el('span', 'print-only', r.sex));
      // inmate type
      const typeTd = el('td', 'bi-type');
      const tsel = document.createElement('select');
      tsel.setAttribute('aria-label', `Inmate Type for ${r.name}`);
      if (!r.type) tsel.appendChild(new Option('--', ''));
      ['CCSO', 'Marshal', 'ICE', 'Other'].forEach((v) => tsel.appendChild(new Option(v, v)));
      tsel.value = r.type || '';
      tsel.disabled = RO;
      let tBefore = r.type || '';
      tsel.addEventListener('change', () => save(r, 'inmate_type', tsel.value, () => { tsel.value = tBefore; }, tsel, () => { tBefore = tsel.value; }));
      typeTd.append(tsel, el('span', 'print-only', r.type || ''));
      // cell (first column)
      const cellTd = el('td', 'bi-cell');
      const csel = fillCellSelect(document.createElement('select'), r.cell_id || (r.cell ? 'x' : ''), false, r.cell || '');
      csel.setAttribute('aria-label', `Cell for ${r.name}`);
      csel.disabled = RO;
      let cBefore = csel.value;
      csel.addEventListener('change', () => { paintCell(csel); save(r, 'cell', csel.value, () => { csel.value = cBefore; paintCell(csel); }, csel, () => { cBefore = csel.value; }); });
      cellTd.append(csel, el('span', 'print-only', r.cell || ''));
      tr.append(h, cellTd, last, first, num, typeTd, time, sexTd);
      columns.forEach((c) => {
        const td = checkbox(r, 'flag:' + c.key, r.flags[c.key] && !blocked(r, c.key), c.label, !c.canMark || blocked(r, c.key));
        if (blocked(r, c.key)) { td.title = `${c.label} does not apply to Marshal inmates`; td.classList.add('bi-na'); }
        else if (RO) td.title = 'View only';
        else if (!c.canMark) td.title = 'Only a supervisor can change this';
        tr.appendChild(td);
      });
      if (!RO) {
        const act = el('td', 'bi-act no-print');
        const clr = el('button', 'btn-secondary btn-small', 'Clear');
        clr.type = 'button'; clr.title = 'Remove from intake (logged)';
        clr.addEventListener('click', () => openClear(r));
        act.appendChild(clr);
        tr.appendChild(act);
      }
      paintRow(tr, r);
      return tr;
    }));
  }

  // ---------- fit every column in the window (no side scrolling) ----------
  function fitTable() {
    const wrap = ROOT.querySelector('.table-wrap'), t = ROOT.querySelector('.bi-table');
    if (!wrap || !t) return;
    // Step by step, only as far as needed. Names are never wrapped or cut; if a window is too narrow even
    // at the smallest step, the table scrolls sideways rather than squeezing a name.
    ROOT.classList.remove('bi-tight', 'bi-tighter', 'bi-tightest');
    for (const c of ['bi-tight', 'bi-tighter', 'bi-tightest']) {
      if (t.scrollWidth <= wrap.clientWidth + 1) break;
      ROOT.classList.add(c);
    }
  }
  let fitTimer = null;
  window.addEventListener('resize', () => { clearTimeout(fitTimer); fitTimer = setTimeout(fitTable, 120); });

  async function load(force = false) {
    if (!force && (dragging || editing || ROOT.querySelector('.modal-overlay:not(.hidden):not(#bi-watch):not(#bi-check)'))) return;
    try {
      const d = await api('booking-intake');
      if (!force && (dragging || editing)) return;
      skewMs = (d.serverMs || Date.now()) - Date.now();
      rows = d.rows || [];
      columns = d.columns || [];
      alerts = d.alerts || {};
      watch = d.watch || {};
      cells = d.cells || [];
      widths = d.widths || {};
      applyWidths();
      cellDefault = d.cellDefault ? String(d.cellDefault) : '';
      // Add form: keep what the officer picked; otherwise show the default cell (it may have been changed).
      fillCellSelect($('bi-cell'), addCellTouched ? $('bi-cell').value : cellDefault, true);
      renderLegend();
      renderHead();
      renderRows();
      fitTable();
      setupWatchDoc();
      checkWatch();
      checkChecks();
    } catch (err) {
      notify('Could not load the intake board: ' + err.message);
    }
  }

  function renderLegend() {
    const box = $('bi-legend');
    if (!box) return;
    const juvLabel = (columns.find((c) => c.key === alerts.juvenile_key) || {}).label;
    const items = columns.filter((c) => c.color).map((c) => [c.color, c.label]);
    items.push([alerts.trans_color || '#d8b4fe', 'Sex - Other or Transgender (T)']);
    const h = (x) => (Math.round(Number(x) * 100) / 100) + 'h';
    items.push([alerts.warn_color, `Adult ${h(alerts.adult_warn)}\u2013${h(alerts.adult_over)}${juvLabel ? ` \u00B7 ${juvLabel} ${h(alerts.juv_warn)}\u2013${h(alerts.juv_over)}` : ''}`]);
    items.push([alerts.over_color, `Adult ${h(alerts.adult_over)}+${juvLabel ? ` \u00B7 ${juvLabel} ${h(alerts.juv_over)}+` : ''}`]);
    box.replaceChildren(...items.map(([c, t]) => { const s = el('span', 'bi-legend-item'); const sw = el('i', 'bi-swatch'); sw.style.background = c; s.append(sw, document.createTextNode(t)); return s; }));
  }

  // ---------- saving one change ----------
  async function save(r, field, value, revert, control, done) {
    if (control) control.disabled = true;
    try {
      const res = await api('booking-intake/update', { id: r.id, field, value });
      if (field === 'cell') {
        const c = cells.find((x) => String(x.id) === String(value));
        r.cell_id = value ? Number(value) : 0; r.cell = c ? c.name : (value ? r.cell : ''); r.cell_color = c ? c.color : '';
        const p = control.parentElement.querySelector('.print-only'); if (p) p.textContent = r.cell;
      }
      else if (field === 'sex') { r.sex = value; const p = control.parentElement.querySelector('.print-only'); if (p) p.textContent = value; }
      else if (field === 'inmate_type') { r.type = value; if (res.flags) r.flags = res.flags; const p = control.parentElement.querySelector('.print-only'); if (p) p.textContent = value; }
      else if (field.startsWith('flag:')) { if (res.flags) r.flags = res.flags; else r.flags[field.slice(5)] = value; }
      const tr = control && control.closest('tr');
      if (tr) {
        // Either/or boxes (e.g. Ready for Release / Ready for Housing): the server may have unchecked another one.
        tr.querySelectorAll('input[type=checkbox][data-key]').forEach((cb) => {
          const col = columns.find((c) => c.key === cb.dataset.key) || {};
          const na = blocked(r, cb.dataset.key);
          cb.checked = !!r.flags[cb.dataset.key] && !na;
          cb.disabled = na || !col.canMark;
          cb.closest('td').classList.toggle('bi-na', na);
          cb.closest('td').title = na ? `${col.label} does not apply to Marshal inmates` : (!col.canMark ? 'Only a supervisor can change this' : '');
          const m = cb.parentElement.querySelector('.bi-print-mark'); if (m) m.textContent = cb.checked ? '\u2611' : '\u2610';
        });
        paintRow(tr, r);
      }
      if (done) done();
      notify('Saved — written to the Booking log.', 'success');
    } catch (err) {
      revert();
      notify('Not saved: ' + err.message);
    } finally {
      if (control && !control.dataset.key) control.disabled = false;
      else if (control) { const col = columns.find((c) => c.key === control.dataset.key) || {}; control.disabled = !col.canMark || blocked(r, control.dataset.key); }
    }
  }

  /**
   * Same person twice: the server refuses an exact match (last, first name and inmate number) and asks for
   * confirmation when only the names match. send(confirm) makes the request; returns false if not saved.
   */
  async function sendChecked(send, who) {
    try { await send(false); return true; } catch (err) {
      if (err.code === 'duplicate_name') {
        const list = ((err.data && err.data.matches) || []).map((m) => '\u2022 ' + m).join('\n');
        if (!window.confirm(`\u26A0\uFE0F POSSIBLE DUPLICATE\n\nSomeone with the same last and first name is already on the Booking Intake board:\n${list}\n\nCheck that this is a different person. Save ${who} anyway?`)) {
          notify('Not saved \u2014 possible duplicate.');
          return false;
        }
        await send(true);
        return true;
      }
      if (err.code === 'duplicate_exact') window.alert('\u26D4 ' + err.message);
      throw err;
    }
  }

  /** A text cell (Last Name / First Name / Inmate Number) with a pencil to correct it. */
  function textCell(r, key, label, cls) {
    const td = el('td', cls);
    const val = r[key] || '';
    const text = el('span', 'bi-text' + (val ? '' : ' muted'), val || '\u2014');
    if (RO) { td.appendChild(text); return td; }
    const pen = el('button', 'bi-edit no-print', '\u270F\uFE0F');
    pen.type = 'button'; pen.title = `Correct the ${label}`; pen.setAttribute('aria-label', `Correct the ${label} for ${r.name}`);
    pen.addEventListener('click', () => editText(r, key, label, td));
    td.append(text, pen);
    return td;
  }
  function editText(r, key, label, td) {
    if (editing) return;
    editing = true;
    const field = key === 'number' ? 'inmate_number' : key;
    const inp = document.createElement('input');
    inp.type = 'text'; inp.maxLength = key === 'number' ? 30 : 60; inp.value = r[key] || ''; inp.className = 'bi-name-input';
    inp.setAttribute('aria-label', label);
    td.replaceChildren(inp);
    inp.focus(); inp.select();
    let finished = false;
    const finish = async (commit) => {
      if (finished) return;
      finished = true;
      const v = inp.value.trim();
      if (commit && v !== (r[key] || '') && (v || key === 'number')) {
        try {
          const ok = await sendChecked((confirm) => api('booking-intake/update', Object.assign({ id: r.id, field, value: v }, confirm ? { confirm_duplicate: 1 } : {})), `${label} "${v}"`);
          if (!ok) { editing = false; renderRows(); return; }
          r[key] = v;
          if (key !== 'number') r.name = r.first_name ? `${r.last_name}, ${r.first_name}` : r.last_name;
          notify(`${label} saved \u2014 written to the Booking log.`, 'success');
        } catch (err) { notify('Not saved: ' + err.message); }
      } else if (commit && !v && key !== 'number') {
        notify(`${label} cannot be blank.`);
      }
      editing = false;
      renderRows();
    };
    inp.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); finish(true); } else if (e.key === 'Escape') finish(false); });
    inp.addEventListener('blur', () => finish(true));
  }

  // ---------- add ----------
  $('bi-cell').addEventListener('change', () => { addCellTouched = true; paintCell($('bi-cell')); });
  $('bi-add').addEventListener('submit', async (e) => {
    e.preventDefault();
    const last = $('bi-last').value.trim(), first = $('bi-first').value.trim(), number = $('bi-number').value.trim(), type = $('bi-type').value, sex = $('bi-sex').value, cell = $('bi-cell').value;
    if (!last) { notify('Enter the Last Name.'); $('bi-last').focus(); return; }
    if (!first) { notify('Enter the First Name.'); $('bi-first').focus(); return; }
    if (!type) { notify('Select the Inmate Type (CCSO, Marshal, ICE or Other).'); $('bi-type').focus(); return; }
    if (!sex) { notify('Select the sex (M, F or T).'); $('bi-sex').focus(); return; }
    const btn = $('bi-add-btn');
    btn.disabled = true;
    try {
      const ok = await sendChecked((confirm) => api('booking-intake/add', Object.assign({ cell, last_name: last, first_name: first, inmate_number: number, inmate_type: type, sex }, confirm ? { confirm_duplicate: 1 } : {})), `${last}, ${first}`);
      if (!ok) return;
      ['bi-last', 'bi-first', 'bi-number', 'bi-type', 'bi-sex'].forEach((id) => { $(id).value = ''; });
      $('bi-cell').value = cellDefault; paintCell($('bi-cell')); addCellTouched = false;
      notify(`${last}, ${first} added to intake \u2014 written to the Booking log.`, 'success');
      await load(true);
      $('bi-cell').focus();
    } catch (err) {
      notify('Not added: ' + err.message);
    } finally { btn.disabled = false; }
  });

  // ---------- drag and drop (mouse, pen and touch) ----------
  function startDrag(e, tr) {
    if (e.button !== undefined && e.button !== 0) return;
    e.preventDefault();
    const body = $('bi-body');
    const startOrder = [...body.children].map((x) => x.dataset.id).join(',');
    dragging = tr;
    tr.classList.add('bi-dragging');
    document.body.classList.add('bi-no-select');
    const move = (ev) => {
      const y = ev.clientY;
      const sibs = [...body.querySelectorAll('tr.bi-row')].filter((x) => x !== tr);
      let placed = false;
      for (const s of sibs) {
        const rc = s.getBoundingClientRect();
        if (y < rc.top + rc.height / 2) { if (tr.nextSibling !== s) body.insertBefore(tr, s); placed = true; break; }
      }
      if (!placed && body.lastElementChild !== tr) body.appendChild(tr);
      // keep the row in view while dragging near the window edges
      if (y < 40) window.scrollBy(0, -12); else if (y > window.innerHeight - 40) window.scrollBy(0, 12);
    };
    const up = async () => {
      window.removeEventListener('pointermove', move);
      window.removeEventListener('pointerup', up);
      window.removeEventListener('pointercancel', up);
      tr.classList.remove('bi-dragging');
      document.body.classList.remove('bi-no-select');
      const order = [...body.querySelectorAll('tr.bi-row')].map((x) => Number(x.dataset.id));
      dragging = null;
      if (order.join(',') === startOrder) return;
      rows.sort((a, b) => order.indexOf(a.id) - order.indexOf(b.id));
      try { await api('booking-intake/reorder', { order }); } catch (err) { notify('Could not save the new order: ' + err.message); load(true); }
    };
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
    window.addEventListener('pointercancel', up);
  }

  // ---------- clear ----------
  ROOT.querySelectorAll('.modal-overlay').forEach((m) => m.addEventListener('click', (e) => {
    if (e.target === m || e.target.closest('[data-close]')) m.classList.add('hidden');
  }));
  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    if (!$('bi-watch').classList.contains('hidden')) snoozeWatch();
    if (!$('bi-check').classList.contains('hidden')) hideChecks();
    ROOT.querySelectorAll('.modal-overlay').forEach((m) => m.classList.add('hidden'));
  });
  function openClear(r) {
    current = r;
    $('bi-clear-sub').textContent = `${r.cell ? 'Cell ' + r.cell + ' \u2014 ' : ''}${r.name}${r.number ? ' (#' + r.number + ')' : ''} — ${r.sex} — in system since ${r.time_in} (${elapsed(r.time_in_ms)})`;
    $('bi-outcome').value = '';
    $('bi-remarks').value = '';
    $('bi-clear').classList.remove('hidden');
    $('bi-outcome').focus();
  }
  $('bi-clear-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!current) return;
    const outcome = $('bi-outcome').value, remarks = $('bi-remarks').value.trim();
    if (!outcome) { notify('Select how the person left intake.'); return; }
    if ((outcome === 'Other' || outcome === 'Entered in error') && !remarks) { notify(`Enter remarks for "${outcome}".`); $('bi-remarks').focus(); return; }
    const btn = $('bi-clear-save');
    btn.disabled = true;
    try {
      await api('booking-intake/clear', { id: current.id, outcome, remarks });
      $('bi-clear').classList.add('hidden');
      notify(`${current.name} cleared from intake (${outcome}) — written to the Booking log.`, 'success');
      load(true);
    } catch (err) {
      notify('Not cleared: ' + err.message);
    } finally { btn.disabled = false; }
  });

  // ---------- Light / Dark / Auto (same control and saved choice as the shift log page) ----------
  ROOT.querySelectorAll('[data-theme-opt]').forEach((b) => b.addEventListener('click', async () => {
    const t = b.dataset.themeOpt;
    ROOT.querySelectorAll('[data-theme-opt]').forEach((x) => {
      const on = x === b;
      x.classList.toggle('on', on);
      x.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    ROOT.setAttribute('data-theme', t);
    const bg = getComputedStyle(ROOT).backgroundColor;
    if (bg) document.documentElement.style.setProperty('--ccdf-page-bg', bg);
    try { await api('theme', { theme: t }); } catch (e) { /* the choice still applies on this page */ }
  }));
  try {
    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
      const bg = getComputedStyle(ROOT).backgroundColor;
      if (bg) document.documentElement.style.setProperty('--ccdf-page-bg', bg);
    });
  } catch (e) { /* old browser */ }

  // ---------- sort (saved as the shared order) ----------
  function sortBoard(byColor) {
    if (!rows.length) return;
    const rank = (r) => {
      const st = rowState(r);
      if (st.cls === 'bi-over') return 0;
      if (st.cls === 'bi-warn') return 1;
      if (st.cls === 'bi-flag-color') {   // each colored check box is its own group, right-most first
        const i = columns.findIndex((c) => c.color === st.color);
        return 2 + (columns.length - Math.max(i, 0)) / 1000;
      }
      if (st.cls === 'bi-trans') return 3;
      if (st.cls === 'bi-juvenile') return 4;
      return 5;
    };
    rows.sort((a, b) => (byColor ? rank(a) - rank(b) : 0) || (a.time_in_ms - b.time_in_ms));   // most time in system first
    renderRows();
    api('booking-intake/reorder', { order: rows.map((r) => r.id) })
      .then(() => notify(byColor ? 'Grouped by color, longest time first. Every station sees this order.' : 'Sorted by longest time in system. Every station sees this order.', 'success'))
      .catch((err) => { notify('Could not save the new order: ' + err.message); load(true); });
  }
  // Sort dropdown: "Longest time first" (default) or "Group by color". Choosing one sorts right away;
  // the ↕️ Sort button sorts again with the chosen option (e.g. after someone has been added).
  const SORT_KEY = 'ccdf_bi_sort';
  try { const v = localStorage.getItem(SORT_KEY); if (v === 'time' || v === 'color') $('bi-sort').value = v; } catch (e) { /* default */ }
  $('bi-sort').addEventListener('change', () => {
    try { localStorage.setItem(SORT_KEY, $('bi-sort').value); } catch (e) { /* not saved */ }
    sortBoard($('bi-sort').value === 'color');
  });
  $('bi-sort-go').addEventListener('click', () => sortBoard($('bi-sort').value === 'color'));
  $('bi-to-end').addEventListener('click', () => { const e = ROOT.querySelector('.bi-bottom'); if (e) e.scrollIntoView({ behavior: 'smooth', block: 'end' }); });
  $('bi-to-top').addEventListener('click', () => ROOT.scrollIntoView({ behavior: 'smooth', block: 'start' }));

  // ---------- toolbar ----------
  $('bi-refresh').addEventListener('click', () => load(true));
  $('bi-print').addEventListener('click', () => {
    const n = new Date(Date.now() + skewMs);
    $('bi-print-date').textContent = `${pad2(n.getMonth() + 1)}/${pad2(n.getDate())}/${n.getFullYear()} ${pad2(n.getHours())}${pad2(n.getMinutes())}`;
    window.print();
  });
  // Landscape letter with 0.4in margins leaves about 10.2in (980px) of width: shrink the table if it is wider.
  function fitForPrint() {
    const t = ROOT.querySelector('.bi-table');
    if (!t) return;
    ROOT.style.removeProperty('--bi-print-zoom');
    ROOT.classList.add('bi-fit-measure');           // page width + print sizes, just long enough to measure
    const need = t.scrollWidth;
    ROOT.classList.remove('bi-fit-measure');
    const avail = 980;
    if (need > avail) ROOT.style.setProperty('--bi-print-zoom', String(Math.max(0.5, Math.floor((avail / need) * 100) / 100)));
  }
  window.addEventListener('beforeprint', fitForPrint);
  window.addEventListener('afterprint', () => ROOT.style.removeProperty('--bi-print-zoom'));
  try { window.matchMedia('print').addEventListener('change', (e) => { if (e.matches) fitForPrint(); }); } catch (e) { /* old browser */ }

  load(true);
  setInterval(tick, 10000);   // time in system, colors, watch log and check reminders
  setInterval(() => { if (document.visibilityState === 'visible') load(); }, 15000);   // other booking stations' changes
})();
