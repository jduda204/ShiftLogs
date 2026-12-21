<?php
/**
 * Officer app markup (ported from index.php). Variables come from CCDF_Frontend::shortcode_app().
 */
if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="ccdf ccdf-app" data-theme="<?php echo esc_attr($theme); ?>" id="ccdf-app">
<?php echo ccdf_staging_banner(); // static text ?>
<div class="container">
  <div id="ccdf-notice" class="ccdf-notice hidden no-print" role="status" aria-live="polite">
    <span class="ccdf-notice-icon" aria-hidden="true"></span>
    <span class="ccdf-notice-text"></span>
    <button type="button" class="ccdf-notice-close" aria-label="Dismiss">&times;</button>
  </div>

  <div class="nav-bar card">
    <div>
      <span class="nav-user"><?php echo esc_html($formal); ?></span>
      <span class="badge-role"><?php echo esc_html($role_label); ?></span>
    </div>
    <div class="nav-actions">
      <?php if ($allow_theme): ?>
        <div class="theme-seg no-print" role="group" aria-label="<?php esc_attr_e('Theme', 'ccdf-logbook'); ?>">
          <?php foreach (array('light' => 'Light', 'dark' => 'Dark', 'auto' => 'Auto') as $tk => $tl): ?>
            <button type="button" data-theme-opt="<?php echo esc_attr($tk); ?>" class="<?php echo $cur_theme === $tk ? 'on' : ''; ?>" aria-pressed="<?php echo $cur_theme === $tk ? 'true' : 'false'; ?>"><?php echo esc_html($tl); ?></button>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <button type="button" id="btn-queue" class="nav-btn queue-pill hidden no-print" title="Entries kept on this device because the connection was down. Click to try sending them now."></button>
      <button type="button" id="btn-awake" class="btn-secondary nav-btn no-print">👀 Keep awake: On</button>
      <?php $ccdf_help = CCDF_Settings::help_url(); if ($ccdf_help !== ''): ?>
        <a href="<?php echo esc_url($ccdf_help); ?>" target="_blank" rel="noopener" class="btn btn-secondary nav-btn no-print" title="Open the logbook's help document in a new tab">❓ Help</a>
      <?php endif; ?>
      <?php if ($can_panel): ?>
        <a href="<?php echo esc_url(CCDF_Frontend::admin_panel_url()); ?>" class="btn btn-admin-panel nav-btn no-print"><svg class="nav-icon gear-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path fill="currentColor" d="M19.14 12.94c.04-.31.06-.62.06-.94s-.02-.63-.06-.94l2.03-1.58a.49.49 0 0 0 .12-.62l-1.92-3.32a.49.49 0 0 0-.6-.22l-2.39.96a7.03 7.03 0 0 0-1.63-.94l-.36-2.54A.48.48 0 0 0 13.9 2h-3.84a.48.48 0 0 0-.48.41l-.36 2.54c-.59.24-1.13.56-1.63.94l-2.39-.96a.49.49 0 0 0-.6.22L2.68 8.47a.48.48 0 0 0 .12.62l2.03 1.58c-.04.31-.07.63-.07.94s.02.63.06.94l-2.03 1.58a.49.49 0 0 0-.12.62l1.92 3.32c.12.22.37.29.6.22l2.39-.96c.5.38 1.04.7 1.63.94l.36 2.54c.05.24.25.41.48.41h3.84c.24 0 .44-.17.47-.41l.36-2.54c.59-.24 1.13-.56 1.63-.94l2.39.96c.22.08.47 0 .6-.22l1.92-3.32a.48.48 0 0 0-.12-.62l-2.01-1.58zM12 15.6A3.6 3.6 0 1 1 12 8.4a3.6 3.6 0 0 1 0 7.2z"/></svg> Admin Panel</a>
      <?php endif; ?>
      <a href="<?php echo esc_url(wp_logout_url(home_url())); ?>" class="btn btn-danger-logout nav-btn no-print">🚪 Log Out</a>
    </div>
  </div>

  <div id="setup-card" class="card<?php echo $view_only ? ' hidden' : ''; ?>">
    <h3>📌 Active Shift Setup</h3>
    <p class="muted" style="margin-bottom: 16px;">Please select your active shift card and assigned post.</p>
    <div class="grid-2">
      <div class="form-group">
        <label for="setup-date">📅 Date (always today)</label>
        <input type="text" id="setup-date" readonly>
      </div>
      <div class="form-group">
        <label for="setup-shift-card">⏰ Shift Card &amp; Hours</label>
        <select id="setup-shift-card">
          <option value="">-- Select Shift Card --</option>
          <?php foreach ($shift_cards as $sc): ?>
            <option value="<?php echo esc_attr($sc->id); ?>"
                    data-start="<?php echo esc_attr(str_replace(':', '', substr($sc->start_time, 0, 5))); ?>"
                    data-end="<?php echo esc_attr(str_replace(':', '', substr($sc->end_time, 0, 5))); ?>"><?php echo esc_html($sc->name); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <div class="form-group">
      <label for="setup-unit">🏢 Assigned Unit / Post</label>
      <select id="setup-unit">
        <option value="">-- Select Assigned Post --</option>
        <?php foreach ($posts as $p): ?>
          <option value="<?php echo esc_attr($p->unit_name); ?>"><?php echo esc_html($p->unit_name); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="button" id="btn-confirm-setup">✅ Confirm Shift Setup &amp; Continue</button>
  </div>

  <div id="main-app-container" class="hidden">
    <div class="active-post-banner<?php echo $view_only ? ' hidden' : ''; ?>">
      <div id="banner-text"></div>
      <button type="button" id="btn-change-post" class="btn-secondary no-print"><svg class="nav-icon gear-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path fill="currentColor" d="M19.14 12.94c.04-.31.06-.62.06-.94s-.02-.63-.06-.94l2.03-1.58a.49.49 0 0 0 .12-.62l-1.92-3.32a.49.49 0 0 0-.6-.22l-2.39.96a7.03 7.03 0 0 0-1.63-.94l-.36-2.54A.48.48 0 0 0 13.9 2h-3.84a.48.48 0 0 0-.48.41l-.36 2.54c-.59.24-1.13.56-1.63.94l-2.39-.96a.49.49 0 0 0-.6.22L2.68 8.47a.48.48 0 0 0 .12.62l2.03 1.58c-.04.31-.07.63-.07.94s.02.63.06.94l-2.03 1.58a.49.49 0 0 0-.12.62l1.92 3.32c.12.22.37.29.6.22l2.39-.96c.5.38 1.04.7 1.63.94l.36 2.54c.05.24.25.41.48.41h3.84c.24 0 .44-.17.47-.41l.36-2.54c.59-.24 1.13-.56 1.63-.94l2.39.96c.22.08.47 0 .6-.22l1.92-3.32a.48.48 0 0 0-.12-.62l-2.01-1.58zM12 15.6A3.6 3.6 0 1 1 12 8.4a3.6 3.6 0 0 1 0 7.2z"/></svg> Change Post</button>
    </div>

    <div class="tab-bar">
      <?php if (!$view_only): ?>
        <button type="button" id="btn-tab-logging" class="tab-btn active" data-tab="logging">📝 Shift Log Entry</button>
        <button type="button" id="btn-tab-history" class="tab-btn" data-tab="history">📋 Active Post History</button>
        <button type="button" id="btn-tab-previous" class="tab-btn" data-tab="previous">🗂️ Previous Post History</button>
        <?php do_action('ccdf_app_tabs'); // add-on modules add their tab buttons here (data-tab="<name>", panel id "tab-<name>") ?>
      <?php endif; ?>
      <?php if ($is_sup || $view_only): ?>
        <button type="button" id="btn-tab-overview" class="tab-btn" data-tab="overview">📊 Facility Overview</button>
      <?php endif; ?>
      <div class="facility-clock" role="timer" aria-live="off" title="Facility time (24-hour)"><span class="fc-label">Time:</span> <span id="facility-clock" class="fc-time"></span> <span class="fc-unit">Hrs</span></div>
    </div>

    <?php if (!$view_only): ?>
    <div id="tab-logging" class="card tab-content">
      <h3>Shift Log Entry<span id="entry-post"></span></h3>
      <div id="queue-failed" class="queue-failed hidden">
        <strong>⚠️ Not sent &mdash; these entries were kept on this device but the logbook rejected them. Re-enter each one (use Late Entry if needed), then dismiss it.</strong>
        <ul></ul>
      </div>
      <div class="quick-actions-bar">
        <?php foreach ($quick_actions as $qa): ?>
          <?php $qa_style = ccdf_qa_style($qa->color ?? ''); ?>
          <button type="button" class="quick-btn<?php echo $qa_style !== '' ? ' colored' : ((int) $qa->is_danger ? ' danger' : ''); ?>"<?php echo $qa_style !== '' ? ' style="' . esc_attr($qa_style) . '"' : ''; ?>
                  data-posts="<?php echo esc_attr(wp_json_encode($qa->posts)); ?>"
                  data-qa="<?php echo esc_attr(wp_json_encode(array('label' => $qa->button_label, 'category' => $qa->category, 'details' => $qa->details, 'placeholder' => $qa->placeholder))); ?>"><?php echo esc_html($qa->button_label); ?></button>
        <?php endforeach; ?>
        <button type="button" id="btn-rhu" class="quick-btn colored hidden" style="<?php echo esc_attr(ccdf_qa_style('#dc2626')); ?>" title="RHU placement record (RHU post only)">RHU ENTRY</button>
        <?php do_action('ccdf_app_quick_buttons'); // add-on modules add their buttons here ?>
      </div>

      <form id="log-form" novalidate>
        <div class="grid-2">
          <div class="form-group">
            <label for="entry_time" style="display: flex; justify-content: space-between; align-items: center;">
              <span>⏰ Log Time (24-Hour Military HHMM)</span>
              <button type="button" id="btn-sync-time" class="btn-secondary" style="padding: 2px 8px; font-size: 0.75rem;" title="Set the log time to the current facility time">🔄 Sync Time</button>
            </label>
            <input type="text" id="entry_time" class="locked-time" readonly tabindex="-1" aria-readonly="true" title="Set automatically from the facility clock. Use Sync Time to refresh it." placeholder="HHMM" autocomplete="off">
          </div>
          <div class="form-group">
            <label for="category">📂 Category</label>
            <select id="category" required<?php echo $is_sup ? '' : ' disabled title="Set by the quick-action buttons. Only a supervisor can change it."'; ?>>
              <option value="">-- Select Category --</option>
              <?php foreach ($log_categories as $cat): ?>
                <?php if (ccdf_is_button_only_category($cat->category_name)) { continue; } // set by their buttons ?>
                <option value="<?php echo esc_attr($cat->category_name); ?>"><?php echo esc_html($cat->category_name); ?></option>
              <?php endforeach; ?>
            </select>
            <?php if (!$is_sup): ?><small class="muted">Set automatically (Routine unless a quick-action button sets another). Only a supervisor can change it.</small><?php endif; ?>
          </div>
        </div>

        <div id="late-entry-container" class="late-entry-box hidden">
          <div class="form-group" style="margin-bottom: 0;">
            <label for="actual_event_time">Time of Event (Actual Occurrence Time - HHMM)</label>
            <input type="text" id="actual_event_time" class="mono" inputmode="numeric" maxlength="4" placeholder="HHMM" autocomplete="off">
            <small>This time will be recorded in the log as ***Late Entry [HHMM]***.</small>
          </div>
        </div>

        <div id="prea-container" class="late-entry-box hidden">
          <div class="form-group" style="margin-bottom: 0;">
            <label for="prea_by">Who is conducting the PREA Rounds? (required)</label>
            <input type="text" id="prea_by" maxlength="100" autocomplete="off" placeholder="Name / rank">
            <small>This will be placed at the start of the log details, in red.</small>
          </div>
        </div>

        <div id="sos-container" class="info-box hidden">
          <strong>START OF SHIFT HEADER (all fields required &mdash; enter N/A if none)</strong>
          <div class="grid-2">
            <div class="form-group"><label for="sos_date">Date</label><input type="text" id="sos_date" readonly></div>
            <div class="form-group"><label for="sos_card">Card</label><input type="text" id="sos_card" maxlength="100" autocomplete="off"></div>
            <?php
            $ccdf_ph = 'Enter the Rank and Name, e.g. C/A Smith';
            foreach (array(
                'sos_ss'     => 'Shift Supervisor',
                'sos_as'     => 'Asst. Shift Supervisor',
                'sos_as2'    => 'Asst. Shift Supervisor (2nd, optional)',
                'sos_as3'    => 'Asst. Shift Supervisor (3rd, optional)',
                'sos_floor'  => 'Floor Officer',
                'sos_floor2' => 'Floor Officer (2nd, optional)',
                'sos_floor3' => 'Floor Officer (3rd, optional)',
                'sos_tower'  => 'Tower Officer',
            ) as $ccdf_id => $ccdf_label): ?>
              <div class="form-group"><label for="<?php echo esc_attr($ccdf_id); ?>"><?php echo esc_html($ccdf_label); ?></label><input type="text" id="<?php echo esc_attr($ccdf_id); ?>" maxlength="100" autocomplete="off" placeholder="<?php echo esc_attr($ccdf_ph); ?>"></div>
            <?php endforeach; ?>
          </div>
        </div>

        <div id="count-container" class="info-box hidden">
          <strong>COUNT (all fields required &mdash; enter 0 for an empty unit)</strong>
          <div class="grid-2">
            <div class="form-group"><label for="count_start">Count Started at (HHMM)</label><input type="text" id="count_start" class="mono" inputmode="numeric" maxlength="4" placeholder="HHMM" autocomplete="off"></div>
            <div class="form-group"><label for="count_end">Count Ended at (HHMM)</label><input type="text" id="count_end" class="mono" inputmode="numeric" maxlength="4" placeholder="HHMM" autocomplete="off"></div>
          </div>
          <div id="count-units" class="grid-2"></div>
        </div>

        <div id="rhu-container" class="late-entry-box hidden">
          <strong class="box-title">RHU ENTRY (all fields required &mdash; enter N/A if none)</strong>
          <div class="grid-2">
            <div class="form-group"><label for="rhu_name">Inmate Name</label><input type="text" id="rhu_name" maxlength="100" autocomplete="off" placeholder="Last, First"></div>
            <div class="form-group"><label for="rhu_booking">Booking #</label><input type="text" id="rhu_booking" maxlength="50" autocomplete="off"></div>
            <div class="form-group"><label for="rhu_cell">Cell #</label>
              <?php $ccdf_rhu_cells = ccdf_rhu_cells(true); if ($ccdf_rhu_cells): ?>
                <select id="rhu_cell" class="rhu-cell-select"><option value="">— Choose the cell —</option>
                  <?php foreach ($ccdf_rhu_cells as $ccdf_c): ?><option value="<?php echo esc_attr($ccdf_c['name']); ?>" data-color="<?php echo esc_attr($ccdf_c['color']); ?>"<?php echo $ccdf_c['default'] ? ' data-default="1"' : ''; ?><?php echo $ccdf_c['temp'] ? ' data-temp="1"' : ''; ?>><?php echo esc_html($ccdf_c['name']); ?></option><?php endforeach; ?>
                </select>
              <?php else: ?>
                <input type="text" id="rhu_cell" maxlength="50" autocomplete="off">
              <?php endif; ?>
            </div>
            <div class="form-group"><label for="rhu_date">Date of Placement</label><input type="date" id="rhu_date"></div>
            <div class="form-group"><label for="rhu_time">Time of Placement (HHMM)</label><input type="text" id="rhu_time" class="mono" inputmode="numeric" maxlength="4" placeholder="HHMM" autocomplete="off"></div>
            <div class="form-group"><label for="rhu_supervisor">Supervisor Housing Inmate</label><input type="text" id="rhu_supervisor" maxlength="100" autocomplete="off" placeholder="Enter the Rank and Name, e.g. S/S or Higher"></div>
          </div>
          <div class="form-group">
            <span class="field-label">Admission Type (check all that apply)</span>
            <div class="check-row" role="group" aria-label="Admission Type">
              <?php foreach (ccdf_rhu_reasons() as $ccdf_reason): ?>
                <label class="check"><input type="checkbox" class="rhu-reason" value="<?php echo esc_attr($ccdf_reason); ?>"> <?php echo esc_html($ccdf_reason); ?></label>
              <?php endforeach; ?>
              <input type="text" id="rhu_other" class="hidden" maxlength="100" autocomplete="off" placeholder="Describe the other admission type" aria-label="Other admission type">
            </div>
          </div>
          <div class="form-group"><label for="rhu_reason">Reason for Admission</label><textarea id="rhu_reason" rows="2" maxlength="300" placeholder="Free text, e.g. Assault, Poss. of Contraband, Failure to Follow Orders"></textarea></div>
          <div class="grid-2">
            <div class="form-group">
              <label for="rhu_release_date">Tentative Release Date</label>
              <div class="input-pair release-pair">
                <label class="check tbd-check" title="Release date not known yet"><input type="checkbox" id="rhu_release_tbd" checked> TBD</label>
                <input type="date" id="rhu_release_date" disabled aria-label="Tentative release date">
              </div>
              <small class="muted">Leave TBD checked if the release date is not known. Uncheck it to pick a date.</small>
            </div>
            <div class="form-group"><label for="rhu_needs">Special Medical or Psychiatric Needs</label><input type="text" id="rhu_needs" maxlength="300" autocomplete="off" placeholder="None / describe"></div>
          </div>
        </div>

        <?php do_action('ccdf_app_entry_fields'); // add-on modules add their form sections here ?>

        <div class="form-group">
          <label for="details">✍️ Log Details / Remarks</label>
          <textarea id="details" rows="4" required placeholder="Enter detailed operational notes..."></textarea>
        </div>
        <div class="form-group attach-group no-print hidden" id="attach-group">
          <label for="log_files">📎 Attach photos or PDFs <span class="muted" style="font-weight:400;">(optional)</span></label>
          <input type="file" id="log_files" multiple accept="image/jpeg,image/png,image/gif,image/webp,application/pdf">
          <small class="muted">Up to <?php echo (int) CCDF_Attachments::MAX_FILES; ?> files, <?php echo esc_html(size_format(CCDF_Attachments::max_bytes())); ?> each: incident photos, a scanned form. They are saved with this entry (a connection is needed).</small>
        </div>
        <button type="submit" id="btn-submit">💾 Submit Log Entry</button>
      </form>
    </div>
    <?php do_action('ccdf_app_after_entry'); // add-on panels shown with the Shift Log Entry tab ?>
    <?php endif; ?>

    <div id="print-header" class="print-only">
      <div class="print-meta" id="print-meta"></div>
      <div class="print-head">
        <div class="facility"><?php echo esc_html($facility); ?></div>
        <div class="doc-title">OFFICIAL UNIT LOG BOOK</div>
      </div>
    </div>

    <?php if (!$view_only): ?>
    <div id="tab-history" class="card tab-content hidden">
      <h3>Active Post History</h3>
      <div class="row-actions no-print">
        <button type="button" id="btn-refresh-history" class="btn-secondary">🔄 Refresh History</button>
        <button type="button" id="btn-print-history" class="btn-secondary">🖨️ Print / Save Unit Log as PDF</button>
        <button type="button" id="btn-history-bottom" class="btn-secondary" style="margin-left: auto;">⬇️ Go to End of Log</button>
      </div>
      <table id="print-table" class="print-only">
        <thead><tr><th style="width:14%;">Date</th><th style="width:10%;">Time<br>(HHMM)</th><th style="width:16%;">Category</th><th>Details</th><th style="width:14%;">Logged By</th></tr></thead>
        <tbody></tbody>
      </table>
      <div class="table-wrap screen-only">
        <table>
          <thead><tr><th style="width:14%;">Date</th><th style="width:10%;">Time<br>(HHMM)</th><th style="width:16%;">Category</th><th>Details</th><th style="width:14%;">Logged By</th></tr></thead>
          <tbody id="history-table-body"><tr><td colspan="5" class="muted" style="text-align: center;">No entries recorded yet.</td></tr></tbody>
        </table>
      </div>
      <div id="history-end" class="no-print" style="margin-top: 16px; text-align: right;">
        <button type="button" id="btn-history-top" class="btn-secondary">⬆️ Back to Start of Log</button>
      </div>
    </div>

    <div id="tab-previous" class="card tab-content hidden">
      <h3>Previous Post History<span id="prev-post-title"></span></h3>
      <p class="muted no-print" style="margin-top:-6px;">Search the log of your active post. To look at another post, change your post first.</p>
      <div class="grid-3 no-print" style="margin-bottom: 16px;">
        <div class="form-group"><label for="prev-date">📅 From date</label><input type="date" id="prev-date"></div>
        <div class="form-group"><label for="prev-date-to">📅 To date (optional)</label><input type="date" id="prev-date-to" aria-describedby="prev-date-to-hint"><small id="prev-date-to-hint" class="muted">Leave blank for a single day.</small></div>
        <div class="form-group">
          <label for="prev-shift">⏰ Shift Card</label>
          <select id="prev-shift">
            <option value="">All Shifts</option>
            <?php foreach ($all_shift_cards as $sc): ?>
              <option value="<?php echo esc_attr($sc->id); ?>"><?php echo esc_html($sc->name . ((int) $sc->is_active ? '' : ' (inactive)')); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label for="prev-unit">🏢 Unit/Post</label>
          <input type="text" id="prev-unit" readonly aria-readonly="true" title="Your active post (change it with Change Post)" class="prev-unit-fixed">
        </div>
        <div class="form-group">
          <label for="prev-category">📂 Category</label>
          <select id="prev-category">
            <option value="">All Categories</option>
            <?php foreach ($all_log_cats as $lc): ?>
              <option value="<?php echo esc_attr($lc->category_name); ?>"><?php echo esc_html($lc->category_name . ((int) $lc->is_active ? '' : ' (inactive)')); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="row-actions no-print">
        <button type="button" id="btn-refresh-previous" class="btn-secondary">🔄 Refresh Overview</button>
        <span id="prev-count" class="muted" style="align-self:center;"></span>
        <button type="button" id="btn-prev-bottom" class="btn-secondary" style="margin-left: auto;">⬇️ Go to End of Log</button>
      </div>
      <div class="table-wrap">
        <table>
          <thead><tr><th style="width:12%;">Date</th><th style="width:14%;">Shift</th><th style="width:8%;">Time</th><th style="width:14%;">Category</th><th>Details</th><th style="width:13%;">Logged By</th></tr></thead>
          <tbody id="previous-table-body"><tr><td colspan="6" class="muted" style="text-align: center;">Choose the dates and press Refresh Overview.</td></tr></tbody>
        </table>
      </div>
      <div id="previous-end" class="no-print" style="margin-top: 16px; text-align: right;">
        <button type="button" id="btn-prev-top" class="btn-secondary">⬆️ Back to Start of Log</button>
      </div>
    </div>
    <?php endif; ?>


    <?php if (!$view_only) { do_action('ccdf_app_tab_panels'); } // add-on modules add their tab panels here ?>

    <?php if ($is_sup || $view_only): ?>
      <div id="tab-overview" class="card tab-content hidden">
        <h3>Facility Log Overview</h3>
        <div class="grid-3 no-print" style="margin-bottom: 16px;">
          <div class="form-group"><label for="overview-date">📅 From date</label><input type="date" id="overview-date"></div>
          <div class="form-group"><label for="overview-date-to">📅 To date (optional)</label><input type="date" id="overview-date-to" aria-describedby="overview-date-to-hint"><small id="overview-date-to-hint" class="muted">Leave blank for a single day.</small></div>
          <div class="form-group">
            <label for="overview-shift">⏰ Shift</label>
            <select id="overview-shift">
              <option value="">All Shifts</option>
              <?php foreach ($all_shift_cards as $sc): ?>
                <option value="<?php echo esc_attr($sc->id); ?>"><?php echo esc_html($sc->name . ((int) $sc->is_active ? '' : ' (inactive)')); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label for="overview-unit">🏢 Unit/Post</label>
            <select id="overview-unit">
              <option value="">All Units</option>
              <?php foreach ($all_posts as $p): ?>
                <option value="<?php echo esc_attr($p->unit_name); ?>"><?php echo esc_html($p->unit_name); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label for="overview-category">📂 Category</label>
            <select id="overview-category">
              <option value="">All Categories</option>
              <?php foreach ($all_log_cats as $lc): ?>
                <option value="<?php echo esc_attr($lc->category_name); ?>"><?php echo esc_html($lc->category_name . ((int) $lc->is_active ? '' : ' (inactive)')); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label for="overview-sort">↕️ Order</label>
            <select id="overview-sort">
              <option value="time">Time order (all posts together)</option>
              <option value="post">Grouped by shift card, then post</option>
            </select>
          </div>
        </div>
        <div class="row-actions no-print">
          <button type="button" id="btn-refresh-overview" class="btn-secondary">🔄 Refresh Overview</button>
          <button type="button" id="btn-export-csv" class="btn-secondary btn-success">📥 Export CSV</button>
          <button type="button" id="btn-print-overview" class="btn-secondary">🖨️ Print Log</button>
        </div>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Date</th><th>Shift</th><th>Unit/Post</th><th>Time</th><th>Category</th><th>Details</th><th>Logged By</th></tr></thead>
            <tbody id="overview-table-body"><tr><td colspan="7" class="muted" style="text-align: center;">No logs match filters.</td></tr></tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>

    <div class="print-only print-sign">
      <div><div class="line"></div>Officer Signature / ID</div>
      <div><div class="line"></div>Shift Supervisor Verification</div>
    </div>
  </div>
  <p class="ccdf-version no-print">CCDF Shift Logbook v<?php echo esc_html(CCDF_VERSION); ?></p>
</div>
</div>
