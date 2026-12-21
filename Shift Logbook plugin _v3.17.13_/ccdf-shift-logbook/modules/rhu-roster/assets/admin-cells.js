/* CCDF RHU Roster - Admin Panel: the RHU Cells list.
   Add, remove, show/hide and reorder (drag or arrows); the order on screen is the order saved. */
(() => {
  'use strict';
  const form = document.getElementById('rr-settings-form');
  if (!form) return;
  let next = Date.now();

  function setup(bodyId, tplId, addId, what) {
    const body = document.getElementById(bodyId), tpl = document.getElementById(tplId), add = document.getElementById(addId);
    if (!body || !tpl) return;

    function wire(tr) {
      const use = tr.querySelector('.bi-col-usecolor'), color = tr.querySelector('input[type=color]');
      if (use && color) use.addEventListener('change', () => { color.disabled = !use.checked; });
    }
    body.querySelectorAll('tr.bi-col-row').forEach(wire);

    if (add) add.addEventListener('click', () => {
      const tmp = document.createElement('tbody');
      tmp.innerHTML = tpl.innerHTML.replace(/__I__/g, 'n' + String(next++));
      const tr = tmp.querySelector('tr');
      body.appendChild(tr);
      wire(tr);
      tr.querySelector('.bi-col-label').focus();
    });

    // Move up / down, remove.
    body.addEventListener('click', (e) => {
      const b = e.target.closest('button');
      if (!b) return;
      const tr = b.closest('tr');
      const prev = () => { let p = tr.previousElementSibling; while (p && p.style.display === 'none') p = p.previousElementSibling; return p; };
      const nxt = () => { let n = tr.nextElementSibling; while (n && n.style.display === 'none') n = n.nextElementSibling; return n; };
      if (b.dataset.biMove === 'up' && prev()) body.insertBefore(tr, prev());
      else if (b.dataset.biMove === 'down' && nxt()) body.insertBefore(nxt(), tr);
      else if (b.hasAttribute('data-bi-delete')) {
        const label = tr.querySelector('.bi-col-label').value.trim() || `this ${what}`;
        const msg = what === 'cell'
          ? `Remove "${label}" from the cell list? Entries already in the log keep it. (To hide it for now, uncheck Show instead.)`
          : `Delete "${label}" from the Reasons for Change? Entries already in the log keep it. (To hide it for now, uncheck Active instead.)`;
        if (!window.confirm(msg)) return;
        tr.querySelector('.bi-col-deleted').value = '1';
        const def = tr.querySelector('input[type=radio]');
        if (def && def.checked) { def.checked = false; const none = form.querySelector('input[name=rr_cell_default][value=""]'); if (none) none.checked = true; }
        tr.style.display = 'none';
      }
    });

    // Drag by the handle (mouse, pen or touch).
    body.addEventListener('pointerdown', (e) => {
      const h = e.target.closest('.bi-col-drag');
      if (!h) return;
      e.preventDefault();
      const tr = h.closest('tr');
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

    // The order on screen is the order saved.
    form.addEventListener('submit', () => {
      [...body.querySelectorAll('tr.bi-col-row')].forEach((tr, i) => { tr.querySelector('.bi-col-order').value = String(i + 1); });
    });
  }

  setup('rr-cells-body', 'rr-cell-template', 'rr-add-cell', 'cell');
  setup('rr-reasons-body', 'rr-reason-template', null, 'reason');

  // Reasons for Change: type a name, then Add Reason (saved with the form).
  const addReason = document.getElementById('rr-add-reason'), newReason = document.getElementById('rr-new-reason');
  if (addReason && newReason) {
    const add = () => {
      const name = newReason.value.trim();
      if (!name) { newReason.focus(); return; }
      const body = document.getElementById('rr-reasons-body');
      const dup = [...body.querySelectorAll('tr.bi-col-row')].some((tr) => tr.style.display !== 'none' && tr.querySelector('.bi-col-label').value.trim().toLowerCase() === name.toLowerCase());
      if (dup) { window.alert(`"${name}" is already in the list.`); return; }
      const tmp = document.createElement('tbody');
      tmp.innerHTML = document.getElementById('rr-reason-template').innerHTML.replace(/__I__/g, 'n' + String(next++));
      const tr = tmp.querySelector('tr');
      tr.querySelector('.bi-col-label').value = name;
      body.appendChild(tr);
      newReason.value = '';
      newReason.focus();
    };
    addReason.addEventListener('click', add);
    newReason.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); add(); } });
  }

  // Up to 4 cells can be Temporary (e.g. Shower-Temporary).
  const MAX_TEMP = 4;
  form.addEventListener('change', (e) => {
    const t = e.target;
    if (!t.classList || !t.classList.contains('rr-temp') || !t.checked) return;
    const on = [...form.querySelectorAll('.rr-temp')].filter((x) => x.checked && x.closest('tr').style.display !== 'none');
    if (on.length > MAX_TEMP) { t.checked = false; window.alert(`Up to ${MAX_TEMP} cells can be marked Temporary.`); }
  });
})();
