/* CCDF Shift Report - Admin Panel: the user list (check all / none) and the form's line lists
   (add, remove, show/hide, reorder by drag or arrows; the order on screen is the order saved). */
(() => {
  'use strict';
  const form = document.getElementById('sr-settings-form');
  if (!form) return;
  let next = Date.now();

  form.addEventListener('click', (e) => {
    const all = e.target.closest('[data-sr-check]');
    if (all) {
      form.querySelectorAll('input[name="sr_users[]"]').forEach((c) => { c.checked = all.dataset.srCheck === '1'; });
      return;
    }
    const add = e.target.closest('[data-sr-add]');
    if (add) {
      const key = add.dataset.srAdd, body = document.getElementById('sr-body-' + key), tpl = document.getElementById('sr-tpl-' + key);
      const tmp = document.createElement('tbody');
      tmp.innerHTML = tpl.innerHTML.replace(/__I__/g, 'n' + String(next++));
      const tr = tmp.querySelector('tr');
      body.appendChild(tr);
      tr.querySelector('.bi-col-label').focus();
      return;
    }
    const b = e.target.closest('tbody[id^="sr-body-"] button');
    if (!b) return;
    const tr = b.closest('tr'), body = tr.parentElement;
    const prev = () => { let p = tr.previousElementSibling; while (p && p.style.display === 'none') p = p.previousElementSibling; return p; };
    const nxt = () => { let n = tr.nextElementSibling; while (n && n.style.display === 'none') n = n.nextElementSibling; return n; };
    if (b.dataset.biMove === 'up' && prev()) body.insertBefore(tr, prev());
    else if (b.dataset.biMove === 'down' && nxt()) body.insertBefore(nxt(), tr);
    else if (b.hasAttribute('data-bi-delete')) {
      const label = tr.querySelector('.bi-col-label').value.trim() || 'this line';
      if (!window.confirm(`Remove "${label}" from the Shift Report form? (To hide it for now, uncheck Show instead.)`)) return;
      tr.querySelector('.bi-col-deleted').value = '1';
      tr.style.display = 'none';
    }
  });

  // Drag by the handle (mouse, pen or touch).
  form.addEventListener('pointerdown', (e) => {
    const hnd = e.target.closest('tbody[id^="sr-body-"] .bi-col-drag');
    if (!hnd) return;
    e.preventDefault();
    const tr = hnd.closest('tr'), body = tr.parentElement;
    tr.classList.add('bi-col-dragging');
    const move = (ev) => {
      const sibs = [...body.querySelectorAll('tr.bi-col-row')].filter((x) => x !== tr && x.style.display !== 'none');
      let placed = false;
      for (const s of sibs) {
        const r = s.getBoundingClientRect();
        if (ev.clientY < r.top + r.height / 2) { if (tr.nextSibling !== s) body.insertBefore(tr, s); placed = true; break; }
      }
      if (!placed) body.appendChild(tr);
    };
    const up = () => {
      tr.classList.remove('bi-col-dragging');
      window.removeEventListener('pointermove', move);
      window.removeEventListener('pointerup', up);
      window.removeEventListener('pointercancel', up);
    };
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
    window.addEventListener('pointercancel', up);
  });

  form.addEventListener('submit', () => {
    form.querySelectorAll('tbody[id^="sr-body-"]').forEach((body) => {
      [...body.querySelectorAll('tr.bi-col-row')].forEach((tr, i) => { tr.querySelector('.bi-col-order').value = String(i + 1); });
    });
  });
})();
