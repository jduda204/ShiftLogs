/* CCDF RHU Roster: shows the "RHU ROSTER" button on the Shift Log Entry screen only on posts with RHU Roster access. */
(() => {
  'use strict';
  const APP = window.CCDF_APP, btn = document.getElementById('btn-rhu-roster');
  if (!APP || !btn) return;
  let posts = [];
  try { posts = JSON.parse(btn.dataset.posts || '[]'); } catch (e) { posts = []; }
  const paint = () => { const s = APP.getSetup(); btn.classList.toggle('hidden', !(s && posts.includes(s.unit))); };
  APP.root.addEventListener('ccdf:setup', paint);
  // Make sure the server knows the active post before the roster checks it.
  btn.addEventListener('click', async (e) => {
    if (typeof APP.activePostSynced !== 'function' || e.ctrlKey || e.metaKey || e.shiftKey) return;
    e.preventDefault();
    try { await APP.activePostSynced(); } catch (err) { /* the roster explains if access is refused */ }
    window.location.href = btn.href;
  });
  paint();
})();
