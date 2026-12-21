/* CCDF Central Control module on the Shift Log Entry screen (Central Control posts):
   - STOP MOVEMENT / COUNT TIME pop-ups (cc-alerts.js)
   - the 🧱 FENCE CHECK STARTED / ✅ FENCE CHECK COMPLETED button
   Set in Admin Panel > Central Control. Config: window.CCDF_CC_CFG */
(() => {
  'use strict';
  const APP = window.CCDF_APP, CFG = window.CCDF_CC_CFG;
  if (!APP || !CFG) return;
  const unit = () => { const s = APP.getSetup(); return s ? s.unit : ''; };
  const notify = (m, t) => (APP.notify ? APP.notify(m, t) : window.alert(m));

  // ---------- STOP MOVEMENT / COUNT TIME ----------
  const ccPosts = Array.isArray(CFG.posts) ? CFG.posts : [];
  const onCC = () => ccPosts.includes(unit());
  const alerts = window.CCDF_CC_Alerts ? window.CCDF_CC_Alerts(APP.root, CFG, {
    enabled: onCC,
    onLogged: (d, res) => {
      if (res && res.logged) notify(`${d.type === 'count' ? 'COUNT TIME' : 'STOP MOVEMENT'} ${d.e.label} written to the log.`, 'success');
    },
    onError: (err) => notify('Not logged: ' + err.message),
  }) : null;
  // Count times may change in the Admin Panel while the Shift Log stays open: refresh them every 10 minutes.
  setInterval(() => { if (alerts && onCC()) alerts.api('central-control').then((d) => alerts.update(d)).catch(() => {}); }, 10 * 60 * 1000);

  // ---------- Fence check (Central Control posts) ----------
  // 🧱 FENCE CHECK STARTED asks for the officers inside and outside the perimeter and logs it; the button then
  // becomes ✅ FENCE CHECK COMPLETED, which logs the finish time and turns back. Shared by every station.
  const fStart = document.getElementById('btn-fence-start'), fDone = document.getElementById('btn-fence-done');
  let fence = CFG.fence || { running: false };
  let fModal = null;
  function paintFence() {
    if (!fStart || !fDone) return;
    const show = onCC();
    fStart.classList.toggle('hidden', !show || !!fence.running);
    fDone.classList.toggle('hidden', !show || !fence.running);
    fDone.title = fence.running ? `Fence check started ${fence.started} (inside: ${fence.inside}, outside: ${fence.outside}). Click when complete (logged).` : '';
  }
  function setFence(f) { if (f) { fence = f; paintFence(); } }
  function buildFenceModal() {
    fModal = document.createElement('div');
    fModal.className = 'modal-overlay hidden fence-modal no-print';
    fModal.setAttribute('role', 'dialog'); fModal.setAttribute('aria-modal', 'true'); fModal.setAttribute('aria-labelledby', 'fence-title');
    fModal.innerHTML = '<div class="modal-card fence-card"><button type="button" class="modal-close" aria-label="Close">&times;</button>'
      + '<h2 id="fence-title">🧱 Fence Check Started</h2><p class="muted">Written to the log with the time now. The button then changes to ✅ FENCE CHECK COMPLETED.</p>'
      + '<form novalidate autocomplete="off"><div class="fence-grid">'
      + '<div class="form-group"><label for="fence-inside">OFFICER INSIDE PERIMETER</label><input type="text" id="fence-inside" maxlength="100" placeholder="Name / rank"></div>'
      + '<div class="form-group"><label for="fence-outside">OFFICER OUTSIDE PERIMETER</label><input type="text" id="fence-outside" maxlength="100" placeholder="Name / rank"></div>'
      + '</div><div class="modal-foot"><button type="button" class="btn-secondary" data-cancel>✖️ Cancel</button><button type="submit">🧱 Start Fence Check</button></div></form></div>';
    APP.root.appendChild(fModal);
    const hide = () => fModal.classList.add('hidden');
    fModal.querySelector('.modal-close').addEventListener('click', hide);
    fModal.querySelector('[data-cancel]').addEventListener('click', hide);
    fModal.addEventListener('click', (e) => { if (e.target === fModal) hide(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !fModal.classList.contains('hidden')) hide(); });
    const form = fModal.querySelector('form'), inside = fModal.querySelector('#fence-inside'), outside = fModal.querySelector('#fence-outside'), go = form.querySelector('button[type=submit]');
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!inside.value.trim()) { notify('Enter the Officer Inside Perimeter.'); inside.focus(); return; }
      if (!outside.value.trim()) { notify('Enter the Officer Outside Perimeter.'); outside.focus(); return; }
      go.disabled = true;
      try {
        const r = await alertsApi('central-control/fence', { action: 'start', inside: inside.value.trim(), outside: outside.value.trim() });
        setFence(r.fence);
        hide();
        notify(`Fence check started ${r.fence.started} \u2014 written to the log.`, 'success');
        refreshHistory();
      } catch (err) {
        notify('Not started: ' + err.message);
        poll();
      } finally { go.disabled = false; }
    });
    fModal.reset = () => { inside.value = ''; outside.value = ''; setTimeout(() => inside.focus(), 30); };
  }
  if (fStart) fStart.addEventListener('click', () => { if (!fModal) buildFenceModal(); fModal.reset(); fModal.classList.remove('hidden'); });
  if (fDone) fDone.addEventListener('click', async () => {
    fDone.disabled = true;
    try {
      const r = await alertsApi('central-control/fence', { action: 'complete' });
      setFence(r.fence);
      notify('Fence check completed \u2014 written to the log.', 'success');
      refreshHistory();
    } catch (err) {
      notify('Not saved: ' + err.message);
      poll();
    } finally { fDone.disabled = false; }
  });
  /** Other Central Control stations may start or finish a check: check every 30 seconds. */
  function poll() {
    if (!alerts || !onCC()) return;
    alerts.api('central-control').then((d) => { setFence(d.fence); alerts.update(d); }).catch(() => {});
  }
  setInterval(poll, 30000);
  APP.root.addEventListener('ccdf:setup', () => { paintFence(); poll(); });
  /** Reload the Active Post History so the new entry shows. */
  function refreshHistory() { const b = document.getElementById('btn-refresh-history'); if (b) b.click(); }
  paintFence();

  /** REST call with the logbook's token (renewed automatically when it has expired). */
  async function alertsApi(path, body) {
    if (alerts) return alerts.api(path, body);
    throw new Error('Not available.');
  }

  APP.root.addEventListener('ccdf:setup', () => alerts && alerts.check());
})();
