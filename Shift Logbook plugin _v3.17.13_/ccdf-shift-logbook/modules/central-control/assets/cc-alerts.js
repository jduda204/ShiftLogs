/* CCDF Central Control: STOP MOVEMENT and COUNT TIME pop-ups (with alarm), on the Central Control page
   and on the Shift Log of officers working a Central Control post. Times follow the facility clock. */
(() => {
  'use strict';
  const pad2 = (n) => String(n).padStart(2, '0');
  const COUNT_WINDOW_MIN = 30;   // the COUNT TIME pop-up is offered for 30 minutes after the count
  const REPEAT_MS = { count: 15000, stop: 20000 };   // the alarm repeats until silenced or dismissed

  window.CCDF_CC_Alerts = function (root, cfg, opts = {}) {
    let skewMs = (cfg.serverMs || Date.now()) - Date.now();
    let enabled = () => (typeof opts.enabled === 'function' ? opts.enabled() : true);

    // ---------- facility clock ----------
    /** A Date whose UTC fields are the facility's wall-clock time. */
    const facilityNow = () => new Date(Date.now() + skewMs + (Number(cfg.tzOffsetMin) || 0) * 60000);
    const ymd = (d) => `${d.getUTCFullYear()}-${pad2(d.getUTCMonth() + 1)}-${pad2(d.getUTCDate())}`;
    const hhmm = (d) => `${pad2(d.getUTCHours())}${pad2(d.getUTCMinutes())}`;

    /** Count and stop-movement moments around now (yesterday, today, tomorrow), as facility wall-clock ms. */
    function events() {
      const now = facilityNow(), out = [];
      const base = Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate());
      (cfg.times || []).forEach((t) => {
        const m = /^(\d{2}):(\d{2})$/.exec(t);
        if (!m) return;
        for (const day of [-1, 0, 1]) {
          const count = base + day * 86400000 + (Number(m[1]) * 60 + Number(m[2])) * 60000;
          const d = new Date(count);
          out.push({ time: t, label: hhmm(d), date: ymd(d), count, stop: count - (Number(cfg.stopMinutes) || 15) * 60000 });
        }
      });
      return out.sort((a, b) => a.count - b.count);
    }

    /** The next count after now: { label, count, stop, msToStop, msToCount } or null. */
    function next() {
      const now = facilityNow().getTime();
      const e = events().find((x) => x.count > now);
      return e ? { ...e, msToStop: e.stop - now, msToCount: e.count - now } : null;
    }

    // ---------- acknowledged (this browser) ----------
    const key = (type, e) => `ccdf_cc_ack_${type}_${e.date}_${e.label}`;
    const acked = (type, e) => { try { return localStorage.getItem(key(type, e)) === '1'; } catch (x) { return !!(window.__ccdfCcAck || {})[key(type, e)]; } };
    const setAcked = (type, e) => { try { localStorage.setItem(key(type, e), '1'); } catch (x) { (window.__ccdfCcAck = window.__ccdfCcAck || {})[key(type, e)] = true; } };
    // COUNT TIME alarm silenced (pop-up still showing) - remembered in this browser like the acknowledgements.
    const muted = (d) => acked('mute_' + d.type, d.e);
    const setMuted = (d) => setAcked('mute_' + d.type, d.e);

    /** What should be on screen now: the COUNT TIME (first) or STOP MOVEMENT that is due and not acknowledged. */
    function due() {
      const now = facilityNow().getTime();
      let pick = null;
      events().forEach((e) => {
        if (now >= e.count && now < e.count + COUNT_WINDOW_MIN * 60000 && !acked('count', e)) pick = { type: 'count', e };
        else if (!pick && now >= e.stop && now < e.count && !acked('stop', e)) pick = { type: 'stop', e };
      });
      return pick;
    }

    // ---------- pop-up ----------
    const wrap = document.createElement('div');
    wrap.className = 'modal-overlay hidden cc-alert no-print';
    wrap.setAttribute('role', 'alertdialog');
    wrap.setAttribute('aria-modal', 'true');
    wrap.innerHTML = '<div class="modal-card cc-alert-card"><div class="cc-alert-head"></div><p class="cc-alert-text"></p>'
      + '<p class="cc-alert-sub muted"></p><div class="modal-foot">'
      + '<button type="button" class="btn-secondary cc-alert-mute hidden">🔇 Silence Alarm</button>'
      + '<button type="button" class="cc-alert-ok">✔ Dismiss</button></div></div>';
    (root || document.body).appendChild(wrap);
    const head = wrap.querySelector('.cc-alert-head'), text = wrap.querySelector('.cc-alert-text'), sub = wrap.querySelector('.cc-alert-sub'), ok = wrap.querySelector('.cc-alert-ok'), mute = wrap.querySelector('.cc-alert-mute');
    wrap.setAttribute('aria-labelledby', 'cc-alert-head-' + Math.random().toString(36).slice(2));
    head.id = wrap.getAttribute('aria-labelledby');
    let shown = null, lastSound = 0;

    const fill = (s, e) => String(s || '').replace(/\{count_time\}/g, e.label)
      .replace(/\{minutes\}/g, String(Math.max(0, Math.ceil((e.count - facilityNow().getTime()) / 60000))));

    function show(d) {
      const same = shown && shown.type === d.type && shown.e.count === d.e.count;
      shown = d;
      wrap.classList.toggle('is-count', d.type === 'count');
      wrap.classList.toggle('is-stop', d.type === 'stop');
      head.textContent = d.type === 'count' ? `🚨 COUNT TIME ${d.e.label}` : `✋ STOP MOVEMENT`;
      text.textContent = fill(d.type === 'count' ? cfg.countText : cfg.stopText, d.e);
      sub.textContent = d.type === 'count'
        ? `Count time ${d.e.label}.`
        : `Count at ${d.e.label} — ${Math.max(0, Math.ceil((d.e.count - facilityNow().getTime()) / 60000))} minute(s) from now.`;
      if (!same) {
        wrap.classList.remove('hidden');
        ok.disabled = false;
        paintMute(d);
        ok.focus();
        if (!muted(d)) sound(d.type, true);
      }
    }
    /** 🔇 Silence Alarm: COUNT TIME only, when the alarm sound is on. */
    function paintMute(d) {
      const can = d.type === 'count' && !!Number(cfg.sound);
      mute.classList.toggle('hidden', !can);
      mute.disabled = muted(d);
      mute.textContent = muted(d) ? '🔇 Alarm silenced' : '🔇 Silence Alarm';
    }
    function hide() { shown = null; wrap.classList.add('hidden'); stopSound(); }

    mute.addEventListener('click', () => {
      if (!shown) return;
      setMuted(shown);
      stopSound();
      paintMute(shown);
      ok.focus();
    });

    ok.addEventListener('click', async () => {
      if (!shown) return;
      const d = shown;
      setAcked(d.type, d.e);
      ok.disabled = true;
      hide();
      if (opts.onAck) opts.onAck(d);
      if (cfg.restUrl && opts.log !== false) {
        try {
          const res = await api('central-control/ack', { type: d.type, time: d.e.time, date: d.e.date });
          if (opts.onLogged) opts.onLogged(d, res);
        } catch (err) { if (opts.onError) opts.onError(err); }
      }
      check();
    });

    function check() {
      if (!enabled()) { hide(); return; }
      const d = due();
      if (!d) { hide(); return; }
      show(d);
      if (!muted(d)) sound(d.type, false);   // the alarm repeats until silenced (count) or dismissed
    }

    // ---------- sound (made in the browser; works after the page has been clicked once) ----------
    let audio = null, playing = [];
    const ctx = () => { if (!audio) { try { audio = new (window.AudioContext || window.webkitAudioContext)(); } catch (e) { audio = null; } } return audio; };
    function tone(c, f, at, len, vol) {
      const o = c.createOscillator(), g = c.createGain();
      o.type = 'square'; o.frequency.setValueAtTime(f, at);
      g.gain.setValueAtTime(0.0001, at); g.gain.exponentialRampToValueAtTime(vol, at + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, at + len);
      o.connect(g); g.connect(c.destination); o.start(at); o.stop(at + len + 0.05);
      playing.push(o);
      o.onended = () => { playing = playing.filter((x) => x !== o); };
    }
    /** Stops the alarm at once (tones already scheduled included). */
    function stopSound() {
      playing.forEach((o) => { try { o.stop(); } catch (e) { /* already stopped */ } });
      playing = [];
    }
    function sound(type, first) {
      if (!Number(cfg.sound)) return;
      const now = Date.now();
      if (!first && now - lastSound < (REPEAT_MS[type] || 15000)) return;
      lastSound = now;
      const c = ctx(); if (!c) return;
      if (c.state === 'suspended') c.resume().catch(() => {});
      const t0 = c.currentTime + 0.05;
      if (type === 'count') { for (let i = 0; i < 6; i++) tone(c, i % 2 ? 660 : 990, t0 + i * 0.32, 0.26, 0.4); }
      else {
        // STOP MOVEMENT: about 5 seconds - three groups of three rising beeps.
        for (let g = 0; g < 3; g++) for (let i = 0; i < 3; i++) tone(c, 700 + i * 180, t0 + g * 1.7 + i * 0.4, 0.3, 0.35);
      }
    }
    const unlock = () => { const c = ctx(); if (c && c.state === 'suspended') c.resume().catch(() => {}); };
    document.addEventListener('pointerdown', unlock, { passive: true });
    document.addEventListener('keydown', unlock);

    // ---------- REST (renews an expired token by itself) ----------
    async function refreshNonce() {
      if (!cfg.ajaxUrl) return false;
      try {
        const r = await fetch(cfg.ajaxUrl + '?action=ccdf_nonce&_ts=' + Date.now(), { credentials: 'same-origin', cache: 'no-store' });
        const d = await r.json();
        if (d && d.success && d.nonce) { cfg.nonce = d.nonce; return true; }
      } catch (e) { /* offline */ }
      return false;
    }
    async function api(path, body = null, retry = true) {
      const opts2 = { method: body ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store', headers: { 'X-WP-Nonce': cfg.nonce } };
      if (body) { opts2.headers['Content-Type'] = 'application/json'; opts2.body = JSON.stringify(body); }
      const url = cfg.restUrl + path + (body ? '' : (path.includes('?') ? '&' : '?') + '_ts=' + Date.now());
      let res;
      try { res = await fetch(url, opts2); } catch (e) { throw new Error('Network error: check the connection and try again.'); }
      let data = null;
      try { data = await res.json(); } catch (e) { /* not JSON */ }
      if (!res.ok || !data || data.success === false) {
        if (retry && data && data.code === 'rest_cookie_invalid_nonce' && await refreshNonce()) return api(path, body, false);
        throw new Error((data && (data.error || data.message)) || `Request failed (${res.status}).`);
      }
      if (typeof data.serverMs === 'number') skewMs = data.serverMs - Date.now();
      return data;
    }

    /** New settings from the server (count times or texts changed in the Admin Panel). */
    function update(c) {
      ['times', 'stopMinutes', 'stopText', 'countText', 'sound', 'tzOffsetMin', 'posts'].forEach((k) => { if (c[k] !== undefined) cfg[k] = c[k]; });
      if (typeof c.serverMs === 'number') skewMs = c.serverMs - Date.now();
      check();
    }

    setInterval(check, 5000);
    setTimeout(check, 300);
    return { facilityNow, next, check, update, api, sound, stopSound, unlock, audioState: () => (audio ? audio.state : 'none'), refreshNonce };
  };
})();
