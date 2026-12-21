/* CCDF Shift Logbook - Administration Panel (ported from admin_control.php). Config: window.CCDF_ADMIN */
(() => {
  'use strict';
  const CFG = window.CCDF_ADMIN || {};
  const ROOT = document.getElementById('ccdf-admin');
  if (!ROOT) return;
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


  // ---------- fixed left menu: start level with the top of the main area ----------
  const side = ROOT.querySelector('.admin-side'), mainCol = ROOT.querySelector('.admin-main');
  function alignSide() {
    if (!side || !mainCol) return;
    if (getComputedStyle(side).position !== 'fixed') { ROOT.style.removeProperty('--ccdf-side-top'); return; }
    // Level with the top of the first panel (board) in the main area, below any saved / error message.
    const target = mainCol.querySelector(':scope > .card') || mainCol;
    const docTop = target.getBoundingClientRect().top + window.scrollY;
    ROOT.style.setProperty('--ccdf-side-top', Math.max(0, Math.round(docTop)) + 'px');
  }
  alignSide();
  window.addEventListener('resize', alignSide);
  window.addEventListener('load', alignSide);
  // Messages, notices or late-loading styles can move the panel: follow it.
  if (mainCol && typeof ResizeObserver === 'function') new ResizeObserver(() => alignSide()).observe(mainCol);

  // ---------- back to top ----------
  const topBtn = document.getElementById('btn-to-top');
  if (topBtn) {
    const toggleTop = () => { topBtn.style.display = window.scrollY > 300 ? 'block' : 'none'; };
    window.addEventListener('scroll', toggleTop, { passive: true });
    topBtn.addEventListener('click', () => window.scrollTo({ top: 0, behavior: 'smooth' }));
    toggleTop();
  }

  // ---------- modals ----------
  const closeAll = () => ROOT.querySelectorAll('.modal-overlay').forEach((m) => m.classList.add('hidden'));
  ROOT.querySelectorAll('.modal-overlay').forEach((m) => {
    m.addEventListener('click', (e) => { if (e.target === m || e.target.closest('[data-close]')) m.classList.add('hidden'); });
  });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeAll(); });

  ROOT.querySelectorAll('[data-edit]').forEach((btn) => btn.addEventListener('click', () => {
    const m = document.getElementById(btn.dataset.edit);
    if (!m) return;
    let d;
    try { d = JSON.parse(btn.dataset.row); } catch (e) { return; }
    m.querySelectorAll('[data-field]').forEach((inp) => {
      const v = d[inp.dataset.field];
      if (inp.type === 'checkbox') inp.checked = !!Number(v);
      else inp.value = v == null ? '' : v;
    });
    setTimeout(() => m.querySelectorAll('[data-color-field]').forEach(paintColorField), 0);
    m.querySelectorAll('[data-multi]').forEach((inp) => {
      const list = (d[inp.dataset.multi] || []).map(String);
      inp.checked = list.includes(String(inp.value));
    });
    m.querySelectorAll('[data-lock]').forEach((inp) => { inp.readOnly = !!Number(d[inp.dataset.lock]); });
    m.querySelectorAll('[data-lock-note]').forEach((n) => n.classList.toggle('hidden', !Number(d.locked)));
    m.classList.remove('hidden');
    const first = m.querySelector('input:not([type=hidden]):not([readonly]), select, textarea');
    if (first) first.focus();
  }));

  // ---------- button color picker ----------
  function contrastText(hex) {
    const c = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255)
      .map((v) => (v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)));
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2] > 0.179 ? '#111827' : '#ffffff';
  }
  function paintColorField(field) {
    const hidden = field.querySelector('input[name="color"]');
    const v = /^#[0-9a-f]{6}$/i.test(hidden.value) ? hidden.value.toLowerCase() : '';
    field.querySelectorAll('.swatch').forEach((s) => s.classList.toggle('on', s.dataset.color === v));
    const custom = field.querySelector('input[type=color]');
    const isPreset = [...field.querySelectorAll('.swatch')].some((s) => s.dataset.color === v);
    field.querySelector('.swatch-custom').classList.toggle('on', v !== '' && !isPreset);
    if (v) custom.value = v;
    const pv = field.querySelector('.qa-preview');
    const form = field.closest('form');
    const lbl = form && form.querySelector('[name="button_label"]');
    pv.textContent = (lbl && lbl.value.trim()) || 'Button';
    pv.classList.toggle('colored', !!v);
    pv.style.cssText = v ? `--qa-bg:${v};--qa-fg:${contrastText(v)};` : '';
  }
  ROOT.querySelectorAll('[data-color-field]').forEach((field) => {
    const hidden = field.querySelector('input[name="color"]');
    field.querySelectorAll('.swatch').forEach((s) => s.addEventListener('click', () => { hidden.value = s.dataset.color; paintColorField(field); }));
    field.querySelector('input[type=color]').addEventListener('input', (e) => { hidden.value = e.target.value; paintColorField(field); });
    const lbl = field.closest('form') && field.closest('form').querySelector('[name="button_label"]');
    if (lbl) lbl.addEventListener('input', () => paintColorField(field));
    paintColorField(field);
  });

  // "Available on posts": check all / clear
  ROOT.querySelectorAll('[data-qa-posts]').forEach((b) => b.addEventListener('click', () => {
    const fs = b.closest('.qa-posts');
    fs.querySelectorAll('input[type=checkbox]').forEach((c) => { c.checked = b.dataset.qaPosts === 'all'; });
  }));

  // void modal
  ROOT.querySelectorAll('[data-void]').forEach((btn) => btn.addEventListener('click', () => {
    const m = document.getElementById('modal-void');
    m.querySelector('[data-field="id"]').value = btn.dataset.void;
    document.getElementById('void-label').textContent = 'Entry #' + btn.dataset.void + ' - ' + btn.dataset.voidLabel;
    m.querySelector('textarea').value = '';
    m.classList.remove('hidden');
    m.querySelector('textarea').focus();
  }));

  // ---------- confirm / auto-submit ----------
  // Renaming a post: confirm, and warn when the name drives the Count form or the RHU button.
  ROOT.querySelectorAll('form[data-post-rename]').forEach((f) => f.addEventListener('submit', (e) => {
    const val = (k) => (f.querySelector(`[data-field="${k}"]`) || {}).value || '';
    const oldName = val('orig_name'), newName = f.querySelector('[name="unit_name"]').value.trim();
    if (!oldName || newName === oldName) return;
    let msg = `Rename "${oldName}" to "${newName}"?\n\n${Number(val('log_count')) || 0} existing log entr${Number(val('log_count')) === 1 ? 'y' : 'ies'} will be updated to the new name.`;
    if (val('features')) msg += `\n\nNote: this post currently has ${val('features')}. Those depend on the post name and may not appear under the new name.`;
    msg += '\n\nOfficers using this post will need to select it again in Active Shift Setup.';
    if (!window.confirm(msg)) { e.preventDefault(); e.stopImmediatePropagation(); }
  }));
  ROOT.querySelectorAll('form[data-confirm]').forEach((f) => f.addEventListener('submit', (e) => {
    if (!window.confirm(f.dataset.confirm)) e.preventDefault();
  }));
  ROOT.querySelectorAll('button[data-confirm]').forEach((b) => b.addEventListener('click', (e) => {
    if (!window.confirm(b.dataset.confirm)) e.preventDefault();
  }));
  ROOT.querySelectorAll('[data-check-all],[data-check-none]').forEach((b) => b.addEventListener('click', () => {
    const name = b.dataset.checkAll || b.dataset.checkNone;
    ROOT.querySelectorAll(`input[type=checkbox][name="${name}"]`).forEach((c) => { c.checked = !!b.dataset.checkAll; });
  }));
  ROOT.querySelectorAll('[data-autosubmit]').forEach((el) => el.addEventListener('change', () => el.form && el.form.submit()));
  // Prevent double submits.
  ROOT.querySelectorAll('form[method="post"]').forEach((f) => f.addEventListener('submit', (e) => {
    if (e.defaultPrevented) return;
    if (f.dataset.sent) { e.preventDefault(); return; }
    f.dataset.sent = '1';
  }));

  // ---------- print / save as PDF ----------
  ROOT.querySelectorAll('[data-print]').forEach((b) => b.addEventListener('click', () => {
    ROOT.querySelectorAll('details').forEach((d) => { d.open = true; });
    const old = document.title;
    document.title = b.dataset.print + ' - ' + new Date().toISOString().slice(0, 10);
    const restore = () => { document.title = old; window.removeEventListener('afterprint', restore); };
    window.addEventListener('afterprint', restore);
    document.body.classList.add('ccdf-print-scope');
    window.print();
  }));

  // ---------- reorder (▲ ▼ and drag/drop) ----------
  async function saveOrder(tbody) {
    const order = [...tbody.querySelectorAll('tr.draggable-row')].map((r) => r.dataset.id);
    try {
      const res = await fetch(CFG.restUrl + 'admin/reorder', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': CFG.nonce },
        body: JSON.stringify({ entity: tbody.dataset.entity, order }),
      });
      const data = await res.json().catch(() => null);
      if (!res.ok || !data || !data.success) throw new Error((data && (data.error || data.message)) || 'Request failed.');
    } catch (err) {
      window.alert('Could not save the new order: ' + err.message + '\nReload the page to see the saved order.');
    }
  }

  ROOT.querySelectorAll('tbody.sortable').forEach((tbody) => {
    tbody.addEventListener('click', (e) => {
      const btn = e.target.closest('.btn-move');
      if (!btn) return;
      const row = btn.closest('tr');
      if (btn.dataset.dir === 'up' && row.previousElementSibling) tbody.insertBefore(row, row.previousElementSibling);
      else if (btn.dataset.dir === 'down' && row.nextElementSibling) tbody.insertBefore(row.nextElementSibling, row);
      else return;
      saveOrder(tbody);
    });

    let dragRow = null;
    tbody.addEventListener('dragstart', (e) => {
      if (e.target.closest('input, select, textarea, button, a')) return;
      dragRow = e.target.closest('tr.draggable-row');
      if (!dragRow) return;
      dragRow.classList.add('dragging');
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/plain', dragRow.dataset.id);
    });
    tbody.addEventListener('dragover', (e) => {
      if (!dragRow) return;
      e.preventDefault();
      const target = e.target.closest('tr.draggable-row');
      if (!target || target === dragRow) return;
      const rect = target.getBoundingClientRect();
      tbody.insertBefore(dragRow, e.clientY > rect.top + rect.height / 2 ? target.nextSibling : target);
    });
    tbody.addEventListener('dragend', () => {
      if (!dragRow) return;
      dragRow.classList.remove('dragging');
      dragRow = null;
      saveOrder(tbody);
    });
  });
})();
