/* CCDF Central Control - Admin Panel: add / remove count times. */
(() => {
  'use strict';
  const box = document.getElementById('cc-times'), add = document.getElementById('cc-add-time');
  if (!box || !add) return;
  add.addEventListener('click', () => {
    const s = document.createElement('span');
    s.className = 'cc-time';
    s.innerHTML = '<input type="text" name="cc_times[]" inputmode="numeric" maxlength="5" pattern="([01]?[0-9]|2[0-3]):?[0-5][0-9]" placeholder="1400" aria-label="Count time (24-hour, e.g. 1400)"><button type="button" class="btn-secondary btn-small" data-cc-remove title="Remove this count time" aria-label="Remove this count time">✖</button>';
    box.appendChild(s);
    s.querySelector('input').focus();
  });
  box.addEventListener('click', (e) => {
    const b = e.target.closest('[data-cc-remove]');
    if (!b) return;
    if (box.querySelectorAll('.cc-time').length === 1) { b.closest('.cc-time').querySelector('input').value = ''; return; }
    b.closest('.cc-time').remove();
  });
})();
