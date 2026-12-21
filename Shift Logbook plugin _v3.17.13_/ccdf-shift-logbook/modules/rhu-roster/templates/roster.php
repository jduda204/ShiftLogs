<?php
/** RHU Roster page markup. Variables: $theme, $is_sv, $c (from CCDF_RR_Plugin::shortcode). */
if (!defined('ABSPATH')) {
    exit;
}
$ccdf_rr_reasons = ccdf_rhu_reasons();
?>
<div class="ccdf ccdf-rr" data-theme="<?php echo esc_attr($theme); ?>" id="ccdf-rr">
<?php echo ccdf_staging_banner(); // static text ?>
<div class="container">
  <div id="rr-notice" class="ccdf-notice hidden no-print" role="status" aria-live="polite">
    <span class="ccdf-notice-icon" aria-hidden="true"></span><span class="ccdf-notice-text"></span>
    <button type="button" class="ccdf-notice-close" aria-label="Dismiss">&times;</button>
  </div>

  <div class="nav-bar card no-print">
    <div>
      <span class="nav-user"><?php echo esc_html(ccdf_formal_name($c['wp_user'], $c['display_name'])); ?></span>
      <span class="badge-role"><?php echo $is_sv ? 'Supervisor' : 'View only'; ?></span>
    </div>
    <div class="nav-actions">
      <?php if (ccdf_can_settings()): ?><a href="<?php echo esc_url(add_query_arg('ccdf_s', 'rhu', CCDF_Frontend::admin_panel_url())); ?>" class="btn btn-admin-panel nav-btn">⚙️ Roster Settings</a><?php endif; ?>
      <a href="<?php echo esc_url(CCDF_Frontend::logbook_url()); ?>" class="btn btn-secondary nav-btn">📝 Back to Shift Log</a>
      <a href="<?php echo esc_url(wp_logout_url(home_url())); ?>" class="btn btn-danger-logout nav-btn">🚪 Log Out</a>
    </div>
  </div>

  <div id="print-header" class="print-only rr-print-header">
    <div class="rr-print-date">Date: <strong id="rr-print-date"><?php echo esc_html(wp_date('m/d/Y')); ?></strong> <span id="rr-print-time"><?php echo esc_html(wp_date('Hi')); ?></span></div>
    <div class="print-head">
      <div class="facility"><?php echo esc_html((string) CCDF_Settings::opt('facility_name')); ?></div>
      <div class="doc-title">RHU ROSTER</div>
      <div class="print-meta" id="rr-print-meta"></div>
    </div>
  </div>

  <div class="card">
    <div class="rr-head">
      <h3>🔒 RHU Roster <span id="rr-count" class="rr-count" title="Inmates on the RHU roster"></span></h3>
      <span id="rr-summary" class="muted"></span>
    </div>
    <p class="muted no-print">Built from the shift log's RHU entries.<?php echo $is_sv ? ' Edit and Release add a new RHU entry to the log recording who made the change, when, and why.' : ' Only a supervisor can change records.'; ?></p>
    <div class="row-actions no-print">
      <button type="button" id="rr-refresh" class="btn-secondary">🔄 Refresh</button>
      <button type="button" id="rr-print" class="btn-secondary">🖨️ Print Roster</button>
      <label class="rr-sort" for="rr-sort">Sort by
        <select id="rr-sort"><option value="cell">Cell #</option><option value="name">Inmate Name</option></select>
      </label>
      <input type="search" id="rr-filter" placeholder="Filter by name, booking # or cell" aria-label="Filter the roster" style="max-width:280px;margin-left:auto;">
    </div>
    <div class="table-wrap">
      <table class="roster-table">
        <thead><tr>
          <th class="rr-col-cell"><button type="button" class="rr-sort-head" data-sort="cell" title="Sort by cell">Cell<span class="rr-sort-mark" aria-hidden="true"></span></button></th><th class="rr-col-name"><button type="button" class="rr-sort-head" data-sort="name" title="Sort by inmate name">Inmate Name<span class="rr-sort-mark" aria-hidden="true"></span></button></th><th class="rr-col-booking">Booking #</th>
          <th class="rr-col-date">Date of Initial Placement</th><th class="rr-col-days rr-c">Days in RHU</th><th class="rr-col-reason">Reason for Placement</th><th class="rr-col-status">Status</th>
          <th class="rr-col-date">EOS Date</th><th class="rr-col-rec">Recommendation for Review</th><th class="rr-col-outcome">Outcome of Review</th>
          <?php if ($is_sv): ?><th class="no-print rr-col-act"></th><?php endif; ?>
        </tr></thead>
        <tbody id="rr-body"><tr><td colspan="11" class="muted" style="text-align:center;">Loading&hellip;</td></tr></tbody>
      </table>
    </div>
  </div>

  <div class="print-only rr-sign">
    <?php foreach (ccdf_rr_signature_labels() as $ccdf_rr_sig): ?>
      <div class="rr-sign-box">
        <div class="rr-sign-row"><span class="rr-sign-line"></span><span class="rr-sign-date"></span></div>
        <div class="rr-sign-label"><span><?php echo esc_html($ccdf_rr_sig); ?> &mdash; Signature / Printed Name</span><span>Date</span></div>
      </div>
    <?php endforeach; ?>
  </div>

  <?php if ($is_sv): ?>
  <!-- Edit record -->
  <div id="rr-edit" class="modal-overlay hidden no-print" role="dialog" aria-modal="true" aria-labelledby="rr-edit-title">
    <div class="modal-card">
      <h3 id="rr-edit-title">Edit RHU Record</h3>
      <p class="muted" id="rr-edit-sub"></p>
      <form id="rr-edit-form" novalidate>
        <div class="grid-2">
          <div class="form-group"><label for="rr-name">Inmate Name</label><input type="text" id="rr-name" maxlength="100" autocomplete="off"></div>
          <div class="form-group"><label for="rr-cell">Cell #</label>
            <?php $ccdf_rr_cells = ccdf_rhu_cells(true); if ($ccdf_rr_cells): ?>
              <select id="rr-cell" class="rhu-cell-select">
                <?php foreach ($ccdf_rr_cells as $ccdf_c): ?><option value="<?php echo esc_attr($ccdf_c['name']); ?>" data-color="<?php echo esc_attr($ccdf_c['color']); ?>"<?php echo $ccdf_c['temp'] ? ' data-temp="1"' : ''; ?>><?php echo esc_html($ccdf_c['name']); ?></option><?php endforeach; ?>
              </select>
            <?php else: ?>
              <input type="text" id="rr-cell" maxlength="50" autocomplete="off">
            <?php endif; ?>
          </div>
        </div>
        <div class="form-group">
          <span class="field-label">Admission Type &mdash; shown as Status (check all that apply)</span>
          <div class="check-row" role="group" aria-label="Admission Type">
            <?php foreach ($ccdf_rr_reasons as $r): ?>
              <label class="check"><input type="checkbox" class="rr-type" value="<?php echo esc_attr($r); ?>"> <?php echo esc_html($r); ?></label>
            <?php endforeach; ?>
            <input type="text" id="rr-other" class="hidden" maxlength="100" autocomplete="off" placeholder="Describe the other placement type" aria-label="Other placement type">
          </div>
        </div>
        <div class="form-group"><label for="rr-reason">Reason for Placement</label><textarea id="rr-reason" rows="2" maxlength="300" placeholder="e.g. Assault, Poss. of Contraband, Failure to Follow Orders"></textarea></div>
        <div class="grid-2">
          <div class="form-group">
            <label for="rr-release">EOS Date</label>
            <div class="input-pair">
              <label class="check tbd-check" title="EOS date not known yet"><input type="checkbox" id="rr-release-tbd"> TBD</label>
              <input type="date" id="rr-release" aria-label="EOS date">
            </div>
            <small class="muted">Uncheck TBD to pick the EOS date.</small>
          </div>
        </div>
        <div class="form-group"><label for="rr-needs">Special Medical or Psychiatric Needs</label><input type="text" id="rr-needs" maxlength="300" autocomplete="off"></div>
        <div class="form-group"><label for="rr-why">Reason for Change (required, saved in the log)</label>
          <select id="rr-why"><option value="">— Choose a reason —</option>
            <?php foreach (ccdf_rr_change_reasons(true) as $ccdf_r): ?><option value="<?php echo esc_attr($ccdf_r['name']); ?>"><?php echo esc_html($ccdf_r['name']); ?></option><?php endforeach; ?>
            <option value="Other">Other</option>
          </select>
          <input type="text" id="rr-why-other" class="hidden" maxlength="280" autocomplete="off" placeholder="Describe the reason for change" aria-label="Other reason for change" style="margin-top:6px;">
        </div>
        <div class="modal-foot">
          <button type="button" class="btn-secondary" data-close>Cancel</button>
          <button type="submit" id="rr-edit-save">💾 Save Changes</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Release -->
  <div id="rr-release-modal" class="modal-overlay hidden no-print" role="dialog" aria-modal="true" aria-labelledby="rr-rel-title">
    <div class="modal-card">
      <h3 id="rr-rel-title">Release from RHU</h3>
      <p class="muted" id="rr-rel-sub"></p>
      <form id="rr-rel-form" novalidate>
        <div class="grid-2">
          <div class="form-group"><label for="rr-rel-date">Date of Release</label><input type="date" id="rr-rel-date"></div>
          <div class="form-group"><label for="rr-rel-time">Time of Release (HHMM)</label><input type="text" id="rr-rel-time" class="mono" inputmode="numeric" maxlength="4" placeholder="HHMM" autocomplete="off"></div>
          <div class="form-group"><label for="rr-rel-to">Released To</label><input type="text" id="rr-rel-to" maxlength="100" autocomplete="off" placeholder="Housing unit / cell, medical, transfer, court ..."></div>
          <div class="form-group"><label for="rr-rel-by">Authorized By</label><input type="text" id="rr-rel-by" maxlength="100" autocomplete="off"></div>
        </div>
        <div class="form-group"><label for="rr-rel-reason">Reason for Release (required, saved in the log)</label><input type="text" id="rr-rel-reason" maxlength="300" autocomplete="off" placeholder="e.g. End of disciplinary sentence"></div>
        <div class="form-group"><label for="rr-rel-remarks">Remarks (optional)</label><textarea id="rr-rel-remarks" rows="2" maxlength="1000"></textarea></div>
        <div class="modal-foot">
          <button type="button" class="btn-secondary" data-close>Cancel</button>
          <button type="submit" id="rr-rel-save" class="rr-release-btn">Release Inmate</button>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <p class="ccdf-version no-print">CCDF RHU Roster v<?php echo esc_html(CCDF_RR_VERSION); ?></p>
</div>
</div>
