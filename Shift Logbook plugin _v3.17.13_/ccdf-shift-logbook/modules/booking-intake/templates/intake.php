<?php
/** Booking Intake board. Variables: $theme, $c, $is_admin, $read_only (from CCDF_BI_Plugin::shortcode). */
if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="ccdf ccdf-bi<?php echo !empty($read_only) ? ' bi-readonly' : ''; ?>" data-theme="<?php echo esc_attr($theme); ?>" id="ccdf-bi">
<?php echo ccdf_staging_banner(); // static text ?>
<div class="container">
  <div id="bi-notice" class="ccdf-notice hidden no-print" role="status" aria-live="polite">
    <span class="ccdf-notice-icon" aria-hidden="true"></span><span class="ccdf-notice-text"></span>
    <button type="button" class="ccdf-notice-close" aria-label="Dismiss">&times;</button>
  </div>

  <div class="nav-bar card no-print">
    <div>
      <span class="nav-user"><?php echo esc_html(ccdf_formal_name($c['wp_user'], $c['display_name'])); ?></span>
      <span class="badge-role"><?php echo esc_html(ccdf_bi_booking_post()); ?></span>
      <?php if (!empty($read_only)): ?><span class="badge-role bi-view-badge" title="This post can see the board but not change it">👁 View only</span><?php endif; ?>
    </div>
    <div class="nav-actions">
      <?php if (CCDF_Settings::theme_allow_user()): $ccdf_cur = CCDF_Settings::user_theme() !== '' ? CCDF_Settings::user_theme() : CCDF_Settings::theme_default(); ?>
        <div class="theme-seg no-print" role="group" aria-label="Theme">
          <?php foreach (array('light' => 'Light', 'dark' => 'Dark', 'auto' => 'Auto') as $tk => $tl): ?>
            <button type="button" data-theme-opt="<?php echo esc_attr($tk); ?>" class="<?php echo $ccdf_cur === $tk ? 'on' : ''; ?>" aria-pressed="<?php echo $ccdf_cur === $tk ? 'true' : 'false'; ?>"><?php echo esc_html($tl); ?></button>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <?php if ($is_admin): ?><a href="<?php echo esc_url(add_query_arg('ccdf_s', 'booking', CCDF_Frontend::admin_panel_url())); ?>" class="btn btn-admin-panel nav-btn">⚙️ Intake Settings</a><?php endif; ?>
      <a href="<?php echo esc_url(CCDF_Frontend::logbook_url()); ?>" class="btn btn-secondary nav-btn">📝 Back to Shift Log</a>
      <a href="<?php echo esc_url(wp_logout_url(home_url())); ?>" class="btn btn-danger-logout nav-btn">🚪 Log Out</a>
    </div>
  </div>

  <div id="print-header" class="print-only">
    <div class="bi-print-date">Date: <strong id="bi-print-date"></strong></div>
    <div class="print-head"><div class="facility"><?php echo esc_html((string) CCDF_Settings::opt('facility_name')); ?></div><div class="doc-title">BOOKING INTAKE</div></div>
  </div>

  <div class="card bi-block">
    <div class="bi-head">
      <h3>INTAKE <span id="bi-count" class="bi-count"></span></h3>
      <div class="row-actions no-print">
        <button type="button" id="bi-refresh" class="btn-secondary btn-small">🔄 Refresh</button>
        <button type="button" id="bi-print" class="btn-secondary btn-small">🖨️ Print</button>
        <button type="button" id="bi-watch-doc" class="btn-secondary btn-small hidden" title="Open the Booking Watch Log form to print or download">📄 Watch Log Form</button>
        <button type="button" id="bi-sound" class="btn-secondary btn-small hidden" title="Alert sound"></button>
        <button type="button" id="bi-to-end" class="btn-secondary btn-small">⬇️ Go to End</button>
      </div>
    </div>

    <?php if (!empty($read_only)): ?>
      <p class="bi-view-note no-print">👁 <strong>View only.</strong> This post can see the intake board but cannot add, change or clear anyone. Changes made at Booking show here within 15 seconds.</p>
    <?php endif; ?>
    <form id="bi-add" class="bi-add no-print<?php echo !empty($read_only) ? ' hidden' : ''; ?>" novalidate autocomplete="off">
      <div class="form-group bi-add-cell"><label for="bi-cell">CELL</label>
        <select id="bi-cell"><option value="">--</option><?php foreach (ccdf_bi_cells(true) as $o): ?><option value="<?php echo (int) $o->id; ?>"<?php selected(ccdf_bi_cell_default_id(), (int) $o->id); ?>><?php echo esc_html($o->name); ?></option><?php endforeach; ?></select>
      </div>
      <div class="form-group bi-add-name"><label for="bi-last">LAST NAME</label><input type="text" id="bi-last" maxlength="60" placeholder="Last name"></div>
      <div class="form-group bi-add-name"><label for="bi-first">FIRST NAME</label><input type="text" id="bi-first" maxlength="60" placeholder="First name"></div>
      <div class="form-group bi-add-number"><label for="bi-number">INMATE NUMBER</label><input type="text" id="bi-number" maxlength="30" placeholder="If assigned"></div>
      <div class="form-group bi-add-type"><label for="bi-type">INMATE TYPE</label>
        <select id="bi-type"><option value="">--</option><?php foreach (ccdf_bi_type_options() as $o): ?><option value="<?php echo esc_attr($o); ?>"><?php echo esc_html($o); ?></option><?php endforeach; ?></select>
      </div>
      <div class="form-group bi-add-sex"><label for="bi-sex">SEX</label>
        <select id="bi-sex" title="M = Male, F = Female, T = Other or Transgender"><option value="">--</option><option value="M">M - Male</option><option value="F">F - Female</option><option value="T">T - Other or Transgender</option></select>
      </div>
      <button type="submit" id="bi-add-btn">➕ Add to Intake</button>
    </form>

    <div class="table-wrap">
      <table class="bi-table">
        <thead id="bi-thead"></thead>
        <tbody id="bi-body"><tr><td class="muted" style="text-align:center;">Loading&hellip;</td></tr></tbody>
      </table>
    </div>
    <div id="bi-legend" class="bi-legend" aria-label="Row colors"></div>
    <div class="bi-bottom no-print">
      <div class="bi-sort<?php echo !empty($read_only) ? ' hidden' : ''; ?>" role="group" aria-label="Sort the board">
        <label for="bi-sort" class="bi-sort-label">Sort:</label>
        <select id="bi-sort" title="Choose how to sort the board; every station sees the new order">
          <option value="time" selected>⏱️ Longest time first</option>
          <option value="color">🎨 Group by color · longest time first</option>
        </select>
        <button type="button" id="bi-sort-go" class="btn-secondary btn-small" title="Sort the board again">↕️ Sort</button>
      </div>
      <div class="bi-jump">
        <button type="button" id="bi-to-top" class="btn-secondary btn-small">⬆️ Go to Top</button>
      </div>
    </div>
    <p class="muted no-print bi-hint<?php echo !empty($read_only) ? ' hidden' : ''; ?>">Drag a row by its ⠿ handle to change the order. Time in System is set by the facility clock when the person is added and cannot be changed. Every change is written to the <?php echo esc_html(ccdf_bi_booking_post()); ?> shift log.</p>
  </div>

  <!-- Booking watch log alert -->
  <div id="bi-watch" class="modal-overlay hidden no-print" role="alertdialog" aria-modal="true" aria-labelledby="bi-watch-title" aria-describedby="bi-watch-sub">
    <div class="modal-card bi-watch-card">
      <h3 id="bi-watch-title">🚨 Booking Watch Log Required</h3>
      <p id="bi-watch-sub"></p>
      <ul id="bi-watch-list" class="bi-watch-list"></ul>
      <div id="bi-watch-docbar" class="bi-watch-docbar hidden">
        <span class="muted">Blank form:</span>
        <button type="button" id="bi-watch-print" class="btn-secondary btn-small">🖨️ Print blank</button>
        <a id="bi-watch-download" class="btn btn-secondary btn-small" href="#" download>⬇️ Download</a>
        <a id="bi-watch-open" class="btn btn-secondary btn-small" href="#" target="_blank" rel="noopener">📄 Open</a>
      </div>
      <div class="modal-foot">
        <button type="button" id="bi-watch-snooze" class="btn-secondary"></button>
      </div>
    </div>
  </div>
  <!-- Security check reminder (people on watch; random 11-15 minutes) -->
  <div id="bi-check" class="modal-overlay hidden no-print" role="alertdialog" aria-modal="true" aria-labelledby="bi-check-title" aria-describedby="bi-check-text">
    <div class="modal-card bi-check-card">
      <h3 id="bi-check-title">🔦 Security Check Due</h3>
      <p id="bi-check-text" class="bi-check-text"></p>
      <ul id="bi-check-list" class="bi-watch-list"></ul>
      <div class="modal-foot">
        <button type="button" id="bi-check-later" class="btn-secondary">Hide for 1 minute</button>
      </div>
    </div>
  </div>
  <iframe id="bi-watch-frame" class="bi-watch-frame" title="Booking Watch Log (for printing)" aria-hidden="true" tabindex="-1"></iframe>

  <!-- Clear from intake -->
  <div id="bi-clear" class="modal-overlay hidden no-print" role="dialog" aria-modal="true" aria-labelledby="bi-clear-title">
    <div class="modal-card">
      <h3 id="bi-clear-title">Clear from Intake</h3>
      <p class="muted" id="bi-clear-sub"></p>
      <form id="bi-clear-form" novalidate>
        <div class="form-group"><label for="bi-outcome">Outcome</label>
          <select id="bi-outcome"><option value="">-- Select --</option><?php foreach (CCDF_BI_Plugin::clear_outcomes() as $o): ?><option value="<?php echo esc_attr($o); ?>"><?php echo esc_html($o); ?></option><?php endforeach; ?></select>
        </div>
        <div class="form-group"><label for="bi-remarks">Remarks</label><textarea id="bi-remarks" rows="2" maxlength="500" placeholder="Required for Other or Entered in error"></textarea></div>
        <div class="modal-foot">
          <button type="button" class="btn-secondary" data-close>Cancel</button>
          <button type="submit" id="bi-clear-save">Clear from Intake</button>
        </div>
      </form>
    </div>
  </div>

  <p class="ccdf-version no-print">CCDF Booking Intake v<?php echo esc_html(CCDF_BI_VERSION); ?></p>
</div>
</div>
