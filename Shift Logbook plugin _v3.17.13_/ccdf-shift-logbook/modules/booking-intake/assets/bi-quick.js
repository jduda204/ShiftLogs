/* CCDF Booking Intake module: the "➕ BOOKING INTAKE" button on the Shift Log Entry screen (posts chosen in
   Admin Panel > Booking Intake). A pop-up with the intake board's add form. Config: window.CCDF_BI_QUICK */
(() => {
  'use strict';
  const APP = window.CCDF_APP, CFG = window.CCDF_BI_QUICK;
  if (!APP || !CFG) return;
  const unit = () => { const s = APP.getSetup(); return s ? s.unit : ''; };
  const notify = (m, t) => (APP.notify ? APP.notify(m, t) : window.alert(m));

  // ---------- ➕ BOOKING INTAKE pop-up ----------
  const IN = CFG;
  const btn = document.getElementById('btn-quick-intake');
  const inPosts = Array.isArray(IN.posts) ? IN.posts : [];
  let modal = null;

  function opt(sel, value, text) { sel.appendChild(new Option(text, value)); }
  function field(label, id, control, cls) {
    const g = document.createElement('div'); g.className = 'form-group ' + (cls || '');
    const l = document.createElement('label'); l.htmlFor = id; l.textContent = label;
    control.id = id; g.append(l, control); return g;
  }
  function buildModal() {
    modal = document.createElement('div');
    modal.className = 'modal-overlay hidden qi-modal no-print';
    modal.setAttribute('role', 'dialog'); modal.setAttribute('aria-modal', 'true'); modal.setAttribute('aria-labelledby', 'qi-title');
    const card = document.createElement('div'); card.className = 'modal-card qi-card';
    const close = document.createElement('button'); close.type = 'button'; close.className = 'modal-close'; close.setAttribute('aria-label', 'Close'); close.innerHTML = '&times;';
    const plus = () => { const p = document.createElement('span'); p.className = 'qi-plus'; p.setAttribute('aria-hidden', 'true'); p.textContent = '+'; return p; };
    const h = document.createElement('h2'); h.id = 'qi-title'; h.append(plus(), ' Booking Intake');
    const sub = document.createElement('p'); sub.className = 'muted'; sub.textContent = `Adds the person to the Booking Intake board. Time in System starts now and the entry is written to the ${IN.post || 'Booking'} log.`;
    const form = document.createElement('form'); form.noValidate = true; form.autocomplete = 'off';

    const cell = document.createElement('select'); opt(cell, '', '--'); (IN.cells || []).forEach((c) => opt(cell, String(c.id), c.name));
    const last = document.createElement('input'); last.type = 'text'; last.maxLength = 60; last.placeholder = 'Last name';
    const first = document.createElement('input'); first.type = 'text'; first.maxLength = 60; first.placeholder = 'First name';
    const num = document.createElement('input'); num.type = 'text'; num.maxLength = 30; num.placeholder = 'If assigned';
    const type = document.createElement('select'); opt(type, '', '--'); (IN.types || ['CCSO', 'Marshal', 'ICE', 'Other']).forEach((t) => opt(type, t, t));
    const sex = document.createElement('select'); opt(sex, '', '--'); [['M', 'M - Male'], ['F', 'F - Female'], ['T', 'T - Other or Transgender']].forEach(([v, t]) => opt(sex, v, t));

    const grid = document.createElement('div'); grid.className = 'qi-grid';
    grid.append(field('CELL', 'qi-cell', cell), field('LAST NAME', 'qi-last', last), field('FIRST NAME', 'qi-first', first),
      field('INMATE NUMBER', 'qi-number', num), field('INMATE TYPE', 'qi-type', type), field('SEX', 'qi-sex', sex));
    const foot = document.createElement('div'); foot.className = 'modal-foot';
    const cancel = document.createElement('button'); cancel.type = 'button'; cancel.className = 'btn-secondary'; cancel.textContent = '✖️ Cancel';
    const save = document.createElement('button'); save.type = 'submit'; save.append(plus(), ' Add to Intake');
    foot.append(cancel, save);
    form.append(grid, foot);
    card.append(close, h, sub, form);
    modal.appendChild(card);
    APP.root.appendChild(modal);

    const hide = () => modal.classList.add('hidden');
    close.addEventListener('click', hide);
    cancel.addEventListener('click', hide);
    modal.addEventListener('click', (e) => { if (e.target === modal) hide(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !modal.classList.contains('hidden')) hide(); });

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const v = { cell: cell.value, last_name: last.value.trim(), first_name: first.value.trim(), inmate_number: num.value.trim(), inmate_type: type.value, sex: sex.value };
      if (!v.last_name) { notify('Enter the Last Name.'); last.focus(); return; }
      if (!v.first_name) { notify('Enter the First Name.'); first.focus(); return; }
      if (!v.inmate_type) { notify('Select the Inmate Type (CCSO, Marshal, ICE or Other).'); type.focus(); return; }
      if (!v.sex) { notify('Select the sex (M, F or T).'); sex.focus(); return; }
      save.disabled = true;
      try {
        try {
          await APP.api('booking-intake/add', { method: 'POST', body: v });
        } catch (err) {
          // Same person twice: an exact match (names + inmate number) is refused; a name match must be confirmed.
          if (err.code === 'duplicate_name') {
            const list = ((err.data && err.data.matches) || []).map((m) => '\u2022 ' + m).join('\n');
            if (!window.confirm(`\u26A0\uFE0F POSSIBLE DUPLICATE\n\nSomeone with the same last and first name is already on the Booking Intake board:\n${list}\n\nCheck that this is a different person. Add ${v.last_name}, ${v.first_name} anyway?`)) {
              notify('Not added \u2014 possible duplicate.');
              return;
            }
            await APP.api('booking-intake/add', { method: 'POST', body: Object.assign({ confirm_duplicate: 1 }, v) });
          } else {
            if (err.code === 'duplicate_exact') window.alert('\u26D4 ' + err.message);
            throw err;
          }
        }
        hide();
        notify(`${v.last_name}, ${v.first_name} added to Booking Intake — written to the ${IN.post || 'Booking'} log.`, 'success');
      } catch (err) {
        notify('Not added: ' + err.message);
      } finally { save.disabled = false; }
    });
    modal.reset = () => {
      [last, first, num].forEach((x) => { x.value = ''; });
      type.value = ''; sex.value = '';
      cell.value = IN.cellDefault ? String(IN.cellDefault) : '';
      setTimeout(() => (cell.value ? last : cell).focus(), 30);
    };
  }
  if (btn) {
    const paint = () => btn.classList.toggle('hidden', !inPosts.includes(unit()));
    APP.root.addEventListener('ccdf:setup', paint);
    btn.addEventListener('click', () => {
      if (!modal) buildModal();
      modal.reset();
      modal.classList.remove('hidden');
    });
    paint();
  }
})();
