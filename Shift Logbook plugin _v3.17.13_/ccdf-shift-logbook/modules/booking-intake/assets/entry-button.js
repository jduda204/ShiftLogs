/* CCDF Booking Intake: the BOOKING INTAKE buttons on the Shift Log Entry screen - the full board
   (#btn-booking-intake) and the view-only board (#btn-booking-intake-view), each on its own posts.
   Opens the board in a new tab, a new window or the same tab (Admin Panel > Booking Intake setting). */
(() => {
  'use strict';
  const APP = window.CCDF_APP;
  if (!APP) return;
  ['btn-booking-intake', 'btn-booking-intake-view'].forEach((id) => {
    const btn = document.getElementById(id);
    if (!btn) return;
    let posts = [];
    try { posts = JSON.parse(btn.dataset.posts || '[]'); } catch (e) { posts = []; }
    const mode = () => btn.dataset.open || 'tab';   // tab | window | same
    const what = id.endsWith('-view') ? 'Booking Intake board (view only)' : 'Booking Intake board';
    btn.title = `Open the ${what} (${mode() === 'window' ? 'new window' : mode() === 'same' ? 'this tab' : 'new tab'})`;

    const paint = () => {
      const s = APP.getSetup();
      btn.classList.toggle('hidden', !(s && posts.includes(s.unit)));
    };
    APP.root.addEventListener('ccdf:setup', paint);

    btn.addEventListener('click', async (e) => {
      if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) return;   // the browser's own new tab / window
      e.preventDefault();
      const m = mode();
      // Open the tab/window right away (browsers block pop-ups opened after a wait), then point it at the board
      // once the server knows this officer's post. A named target reuses the same board tab/window.
      let w = null;
      if (m === 'window') {
        const W = Math.min(1500, screen.availWidth - 40), H = Math.min(1000, screen.availHeight - 60);
        w = window.open('', 'ccdf_booking_intake_win', `popup=yes,width=${W},height=${H},left=${Math.max(0, (screen.availWidth - W) / 2)},top=20,resizable=yes,scrollbars=yes`);
      } else if (m === 'tab') {
        w = window.open('', 'ccdf_booking_intake_tab');
      }
      try { if (typeof APP.activePostSynced === 'function') await APP.activePostSynced(); } catch (err) { /* the board explains if access is refused */ }
      if (w && !w.closed) {
        let already = false;
        try { already = w.location.href.split('#')[0] === btn.href.split('#')[0]; } catch (err) { /* other page */ }
        if (!already) w.location.href = btn.href;
        w.focus();
      } else {
        window.location.href = btn.href;   // pop-ups blocked or "same tab": open it here
      }
    });
    paint();
  });
})();
