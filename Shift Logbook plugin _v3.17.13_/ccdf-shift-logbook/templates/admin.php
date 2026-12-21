<?php
/**
 * Administration Panel markup (ported from admin_control.php). Rendered by CCDF_Admin::render().
 * Only the current section is rendered; each nav item is a link (?ccdf_s=section).
 */
if (!defined('ABSPATH')) {
    exit;
}
$A = 'CCDF_Admin';
$is_admin = $c['is_admin'];
$nav = array(
    'shifts'     => '⏰ Shifts',
    'users'      => '👤 Users &amp; Roles',
    'posts'      => '🏢 Posts',
    'postcats'   => '🗂️ Post Categories',
    'logcats'    => '📂 Log Categories',
    'quick'      => '⚡ Quick Actions',
    'logs'       => '🔎 Log Search',
    'audit'      => '📜 Audit Log',
    'backups'    => '💾 Backups',
    'appearance' => '🎨 Appearance',
    'settings'   => '🛠️ Settings',
);
// Add-on module settings go just before Appearance.
$ccdf_nav = array();
foreach ($nav as $ccdf_k => $ccdf_l) {
    if ($ccdf_k === 'appearance') {
        foreach ($addon_sections as $ccdf_ak => $ccdf_a) {
            $ccdf_nav[$ccdf_ak] = esc_html($ccdf_a['label']);
        }
    }
    $ccdf_nav[$ccdf_k] = $ccdf_l;
}
$nav = $ccdf_nav;
$form_action = esc_url($A::url(array('ccdf_s' => $section)));
$tbl_open  = '<div class="table-wrap"><table>';
$tbl_close = '</table></div>';
?>
<div class="ccdf ccdf-admin<?php echo $in_wpadmin ? ' ccdf-in-wpadmin' : ''; ?>" data-theme="<?php echo esc_attr($theme); ?>" id="ccdf-admin">
<?php echo ccdf_staging_banner(); // static text ?>
<div class="container admin-shell">

  <aside class="admin-side no-print">
    <div class="admin-brand">
      <div class="admin-mark">CC</div>
      <div><div class="admin-brand-t">Admin Control</div><div class="admin-brand-s">CCDF Shift Logbook</div><div class="admin-brand-s" style="opacity:.6;">v<?php echo esc_html(CCDF_VERSION); ?></div></div>
    </div>
    <nav class="section-nav">
      <?php foreach ($nav as $key => $label): if (!in_array($key, $allowed, true)) { continue; } ?>
        <a href="<?php echo esc_url($A::url(array('ccdf_s' => $key))); ?>" class="<?php echo $section === $key ? 'active' : ''; ?>"><?php echo $label; // static labels ?></a>
      <?php endforeach; ?>
    </nav>
    <a href="<?php echo esc_url(CCDF_Frontend::logbook_url()); ?>" class="btn btn-secondary">Back to Logbook</a>
    <?php if (CCDF_Settings::help_url() !== ''): ?><a href="<?php echo esc_url(CCDF_Settings::help_url()); ?>" target="_blank" rel="noopener" class="btn btn-secondary">❓ Help</a><?php endif; ?>
    <?php if ($is_admin && !$in_wpadmin): ?><a href="<?php echo esc_url(admin_url()); ?>" class="btn btn-secondary">Dashboard</a><?php endif; ?>
  </aside>

  <div class="admin-main">
  <?php if ($message !== ''): ?><div class="alert-success" role="status">✅ <?php echo esc_html($message); ?></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="alert-error" role="alert">⚠️ <?php echo esc_html($error); ?></div><?php endif; ?>

  <?php if ($section === 'shifts'): ?>
  <!-- ============================ SHIFTS ============================ -->
  <div class="card">
    <h3>⏰ Shift Cards &amp; Hours</h3>
    <form method="post" action="<?php echo $form_action; ?>" style="margin-bottom: 24px;">
      <?php $A::hidden('shift', 'add'); ?>
      <div class="grid-shift">
        <div class="form-group"><label for="ns-name">Shift Name</label><input type="text" id="ns-name" name="name" maxlength="40" required placeholder="A-Card (0600-1800)"></div>
        <div class="form-group"><label for="ns-start">Start Time</label><input type="time" id="ns-start" name="start_time" required value="06:00"></div>
        <div class="form-group"><label for="ns-end">End Time</label><input type="time" id="ns-end" name="end_time" required value="18:00"></div>
      </div>
      <button type="submit">➕ Add Shift Card</button>
    </form>
    <p class="muted">Shift cards are never deleted; deactivate to hide one from officers. Logs reference the card by ID, so renaming is safe. Drag rows or use ▲ ▼ to reorder.</p>
    <?php echo $tbl_open; ?>
      <thead><tr><th style="width:4%;">↕</th><th>Shift Name</th><th>Start</th><th>End</th><th>Logs</th><th>Status</th><th>Order</th><th style="text-align:right;">Actions</th></tr></thead>
      <tbody class="sortable" data-entity="shift">
        <?php foreach ($shift_cards as $r): ?>
          <tr draggable="true" class="draggable-row middle<?php echo (int) $r->is_active ? '' : ' inactive'; ?>" data-id="<?php echo esc_attr($r->id); ?>">
            <td>☰</td>
            <td><strong><?php echo esc_html($r->name); ?></strong></td>
            <td><?php echo esc_html(substr($r->start_time, 0, 5)); ?></td>
            <td><?php echo esc_html(substr($r->end_time, 0, 5)); ?></td>
            <td><?php echo (int) $r->log_count; ?></td>
            <td><?php echo $A::status_badge($r); ?></td>
            <?php $A::move_cells(); ?>
            <td><div class="actions">
              <?php $A::edit_btn('modal-shift', array('id' => (int) $r->id, 'name' => $r->name, 'start_time' => substr($r->start_time, 0, 5), 'end_time' => substr($r->end_time, 0, 5))); ?>
              <?php $A::toggle_form('shift', $r); ?>
            </div></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    <?php echo $tbl_close; ?>
  </div>

  <div id="modal-shift" class="modal-overlay hidden" role="dialog" aria-modal="true">
    <div class="modal-card">
      <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
      <h2>✏️ Edit Shift Card</h2>
      <form method="post" action="<?php echo $form_action; ?>">
        <?php $A::hidden('shift', 'edit'); ?>
        <input type="hidden" name="id" data-field="id">
        <div class="form-group"><label>Shift Name</label><input type="text" name="name" data-field="name" maxlength="40" required></div>
        <div class="form-group"><label>Start Time</label><input type="time" name="start_time" data-field="start_time" required></div>
        <div class="form-group"><label>End Time</label><input type="time" name="end_time" data-field="end_time" required></div>
        <div class="modal-foot"><button type="button" class="btn-secondary" data-close>✖️ Cancel</button><button type="submit">💾 Save Changes</button></div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($section === 'users'): ?>
  <!-- ============================ USERS ============================ -->
  <div class="card">
    <h3>👤 Users &amp; Roles</h3>
    <p class="muted">Accounts are imported from the website automatically: anyone who registers on the website appears here, and names follow their website profile. <strong>Site administrators and editors are always supervisors</strong> in the logbook; the logbook role below can promote anyone else. Add accounts and change website roles on the website's Users screen. A site administrator can delete an account here with 🗑 Delete: it removes the website account and the logbook account, and past log entries keep the person's name.</p>

    <?php if ($data['sync_skipped']): ?>
      <div class="alert-error" style="margin: 12px 0;"><strong>Not imported from the website:</strong>
        <?php foreach ($data['sync_skipped'] as $sk): ?><br>&bull; <?php echo esc_html($sk[0]); ?> &mdash; <?php echo esc_html($sk[1]); ?><?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php
    // ---------- Default logbook access by rank ----------
    $rd_opts  = ccdf_rank_options();
    $rd_defs  = ccdf_rank_access_defaults();
    $rd_count = array();
    foreach ($data['users_listed'] as $rd_u) {
        $rd_r = ccdf_user_rank($rd_u->wpu->ID);
        if ($rd_r !== '') {
            $rd_count[$rd_r] = ($rd_count[$rd_r] ?? 0) + 1;
        }
    }
    $rd_ro = ccdf_readonly_ranks();
    ?>
    <h4 style="margin:18px 0 6px;">Default logbook access by rank</h4>
    <p class="muted">The ranks below come from the <strong>rank_field</strong> profile field (User Registration &amp; Membership). Choose the logbook access each rank gets <strong>when someone enrolls</strong>: their logbook account starts with it as soon as their rank is known. After that, change a person's access in the table further down; changing a default never changes existing accounts unless you click <em>Apply to existing accounts</em>. Site administrators and editors are always supervisors, and accounts without a <?php echo esc_html(CCDF_Settings::domain()); ?> email always need approval.</p>
    <?php if (!$rd_opts): ?>
      <div class="alert-error" style="margin:8px 0 16px;">No ranks found. Add the choices to the <strong>rank_field</strong> field in User Registration &amp; Membership (or save a rank on a user), then come back here.</div>
    <?php else: ?>
    <form method="post" action="<?php echo $form_action; ?>" class="rank-defaults">
      <?php $A::hidden('user', 'rank_defaults'); ?>
      <?php echo $tbl_open; ?>
        <thead><tr><th>Rank</th><th>Default logbook access</th><th>Accounts with this rank</th></tr></thead>
        <tbody>
          <?php foreach ($rd_opts as $rd_v => $rd_l):
              $rd_v   = (string) $rd_v;
              $rd_cur = $rd_defs[$rd_v] ?? '';
              $rd_civ = (bool) array_intersect(array(strtolower($rd_v), strtolower((string) $rd_l)), $rd_ro); ?>
            <tr class="middle">
              <td><strong><?php echo esc_html($rd_l); ?></strong></td>
              <td>
                <?php if ($rd_civ): ?>
                  <span class="badge" title="This rank is always read-only and uses the website Subscriber role">Read-Only</span> <span class="muted" style="font-size:12px;">always, for this rank</span>
                <?php else: ?>
                  <select name="rank_access[<?php echo esc_attr($rd_v); ?>]" style="width:auto;" aria-label="Default logbook access for <?php echo esc_attr($rd_l); ?>">
                    <option value=""<?php selected($rd_cur, ''); ?>>No default (Officer)</option>
                    <?php foreach (ccdf_access_levels() as $rd_a): if ($rd_a === 'Admin' && !$is_admin && $rd_cur !== 'Admin') { continue; } ?>
                      <option value="<?php echo esc_attr($rd_a); ?>"<?php selected($rd_cur, $rd_a); ?>><?php echo esc_html($rd_a); ?></option>
                    <?php endforeach; ?>
                  </select>
                <?php endif; ?>
              </td>
              <td><?php echo (int) ($rd_count[$rd_v] ?? 0); ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      <?php echo $tbl_close; ?>
      <div class="actions" style="justify-content:flex-start;margin:10px 0 22px;gap:10px;">
        <button type="submit">💾 Save defaults</button>
        <button type="submit" name="ccdf_action" value="rank_apply" class="btn-secondary" data-confirm="Save these defaults and apply them to every existing account now? Each account with a rank that has a default gets that access, replacing what it has today. Site administrators and your own account are not changed.">↻ Save and apply to existing accounts</button>
      </div>
    </form>
    <?php endif; ?>

    <h4 style="margin:18px 0 6px;">Outside accounts &mdash; approval required</h4>
    <p class="muted">People who register with an email that does not end in <?php echo esc_html(CCDF_Settings::domain()); ?> cannot use the logbook until you approve them. Approved outside accounts can only open the <strong>Facility Overview</strong>.</p>
    <?php if (!$data['ext_users']): ?>
      <p class="muted">No outside accounts have registered.</p>
    <?php else: ?>
      <?php echo $tbl_open; ?>
        <thead><tr><th>User</th><th>Status</th><th style="text-align:right;">Actions</th></tr></thead>
        <tbody>
          <?php foreach ($data['ext_users'] as $x): $x_ok = (int) $x->approved === 1; ?>
            <tr class="middle">
              <td><strong><?php echo esc_html($x->display_name); ?></strong><br><span class="muted"><?php echo esc_html($x->email); ?></span><?php $x_wpu = get_user_by('email', $x->email); if ($x_wpu): ?><br><span class="muted">Employee # (username): <span class="mono" style="letter-spacing:0;"><?php echo esc_html($x_wpu->user_login); ?></span></span><?php endif; ?>
                <form method="post" action="<?php echo $form_action; ?>" style="margin:0;">
                  <?php $A::hidden('user', 'ext_active', $x->id); ?>
                  <label class="switch"><input type="checkbox" name="is_active" value="1"<?php checked((int) $x->is_active, 1); ?> data-autosubmit aria-label="Active"><span class="switch-track"></span><span class="switch-text">Active</span></label>
                </form></td>
              <td><span class="badge<?php echo $x_ok ? '' : ' off'; ?>"><?php echo $x_ok ? 'Approved &mdash; view only' : 'Pending approval'; ?></span></td>
              <td><div class="actions">
                <form method="post" action="<?php echo $form_action; ?>" class="inline-form">
                  <?php $A::hidden('user', $x_ok ? 'revoke' : 'approve', $x->id); ?>
                  <button type="submit" class="<?php echo $x_ok ? 'btn-danger' : 'btn-ok'; ?>"><?php echo $x_ok ? 'Revoke access' : 'Approve'; ?></button>
                </form>
                <?php $x_wpu = get_user_by('email', $x->email); if (current_user_can('delete_users') && !($x_wpu && user_can($x_wpu, 'manage_options'))): ?>
                <form method="post" action="<?php echo $form_action; ?>" class="inline-form" data-confirm="<?php echo esc_attr('Permanently delete ' . $x->display_name . ' (' . $x->email . ')? This deletes their website account and their logbook account. It cannot be undone.'); ?>">
                  <?php $A::hidden('user', 'delete_account', $x->id); ?>
                  <button type="submit" class="btn-delete" title="Delete this account from the website and the logbook">🗑 Delete</button>
                </form>
                <?php endif; ?>
              </div></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      <?php echo $tbl_close; ?>
    <?php endif; ?>

    <h4 style="margin:24px 0 6px;"><?php echo esc_html(CCDF_Settings::domain()); ?> accounts</h4>
    <p class="muted" style="margin:0 0 8px;">The logbook role <strong>Admin</strong> is the website role <strong>Super User</strong>: choosing Admin here gives the Super User role, and anyone given Super User on the website is a logbook Admin. Admins use this Admin Panel (including Settings &gt; Plugin update) and never see the website back end.<?php if (!CCDF_Auth::super_role_exists()): ?> <strong style="color:var(--danger,#c0392b);">The website has no Super User role (<?php echo esc_html(CCDF_Auth::super_role()); ?>) yet, so Admin is kept in the logbook only.</strong><?php endif; ?></p>
    <?php if ($data['users_hidden_count'] > 0): ?>
      <details class="removed-accounts">
        <summary class="muted"><?php echo (int) $data['users_hidden_count']; ?> account(s) deleted from the website are hidden. They cannot sign in; their log entries keep their name. Show list</summary>
        <?php echo $tbl_open; ?>
          <thead><tr><th>Name</th><th>Email</th><th>Logs</th></tr></thead>
          <tbody>
            <?php foreach ($data['users_hidden'] as $h): ?>
              <tr class="inactive"><td><?php echo esc_html($h->display_name); ?></td><td><?php echo esc_html($h->email); ?></td><td><?php echo (int) ($h->log_count ?? 0); ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        <?php echo $tbl_close; ?>
      </details>
    <?php endif; ?>
    <?php echo $tbl_open; ?>
      <thead><tr><th>User</th><th title="The website username: used as the Employee Number in 📑 Forms">Employee # <span class="muted" style="font-weight:400;">(username)</span></th><th>Rank</th><th>Website Role</th><th>Logbook access</th><th>Effective</th><th>Last login</th><th>Logs</th><th style="text-align:right;">Actions</th></tr></thead>
      <tbody>
        <?php
        $rank_opts = ccdf_rank_options();
        foreach ($data['users_listed'] as $u):
            $wpu = $u->wpu;
            $wp_role_labels = array();
            foreach ((array) $wpu->roles as $rk) {
                $wp_role_labels[] = translate_user_role($data['wp_role_names'][$rk] ?? $rk);
            }
            $via_wp     = CCDF_Auth::wp_is_supervisor($wpu);
            $is_sup     = $via_wp || in_array($u->role, array('Supervisor', 'Admin'), true);
            $is_self    = (int) $u->id === (int) $c['id'];
            $locked_row = !$is_admin && in_array('administrator', (array) $wpu->roles, true);
            $rank_cur   = ccdf_user_rank($wpu->ID);
            $ro_now     = ccdf_is_read_only($wpu);
            $acc_ro     = ccdf_user_access($wpu->ID) === 'read';
            $fid        = 'uf' . (int) $u->id;
        ?>
          <tr class="middle<?php echo (int) $u->is_active ? '' : ' inactive'; ?>">
            <td><strong><?php echo esc_html($u->display_name); ?></strong><?php echo $is_self ? ' <span class="muted">(you)</span>' : ''; ?><br><span class="muted"><?php echo esc_html($u->email); ?></span>
              <?php if (!$locked_row): ?><br><label class="switch" title="<?php echo $is_self ? 'You cannot deactivate your own account' : 'Active'; ?>"><input type="checkbox" name="is_active" value="1" form="<?php echo esc_attr($fid); ?>"<?php checked((int) $u->is_active, 1); ?><?php echo $is_self ? ' disabled' : ''; ?> aria-label="Active"><span class="switch-track"></span><span class="switch-text">Active</span></label><?php if ($is_self): ?><input type="hidden" name="is_active" value="1" form="<?php echo esc_attr($fid); ?>"><?php endif; ?><?php endif; ?></td>
            <td class="mono" style="letter-spacing:0;"><?php echo esc_html($wpu->user_login); ?></td>
            <td>
              <?php if ($rank_opts && !$locked_row): ?>
                <select name="rank" form="<?php echo esc_attr($fid); ?>" style="width:auto;">
                  <option value="">—</option>
                  <?php if ($rank_cur !== '' && !isset($rank_opts[$rank_cur])): ?><option value="<?php echo esc_attr($rank_cur); ?>" selected><?php echo esc_html($rank_cur); ?></option><?php endif; ?>
                  <?php foreach ($rank_opts as $rv => $rl): ?>
                    <option value="<?php echo esc_attr($rv); ?>"<?php selected($rank_cur, (string) $rv); ?>><?php echo esc_html($rl); ?></option>
                  <?php endforeach; ?>
                </select>
              <?php else: echo $rank_cur !== '' ? esc_html($rank_opts[$rank_cur] ?? $rank_cur) : '<span class="muted">—</span>'; endif; ?>
            </td>
            <td><?php echo esc_html(implode(', ', $wp_role_labels) ?: '—'); ?></td>
            <td>
              <?php if ($locked_row): ?><span class="muted">Managed by a site administrator (<?php echo esc_html($u->role); ?>, <?php echo (int) $u->is_active ? 'active' : 'inactive'; ?>)</span><?php else: ?>
              <form method="post" action="<?php echo $form_action; ?>" class="inline-form" id="<?php echo esc_attr($fid); ?>">
                <?php $A::hidden('user', 'edit', $u->id); ?>
                <select name="role" title="Read-Only: the same access as an account without a <?php echo esc_attr(CCDF_Settings::domain()); ?> email (Facility Overview only)">
                  <?php foreach (array('Officer', 'Supervisor', 'Admin') as $ro): if ($ro === 'Admin' && !$is_admin && $u->role !== 'Admin') { continue; } ?>
                    <option<?php selected(!$acc_ro && $u->role === $ro); ?>><?php echo esc_html($ro); ?></option>
                  <?php endforeach; ?>
                  <option value="Read-Only"<?php selected($acc_ro); ?>>Read-Only</option>
                </select>
                <button type="submit" class="btn-ok">💾 Save</button>
              </form>
              <?php endif; ?>
            </td>
            <td><?php if ($ro_now): $why = $acc_ro ? 'Read-Only chosen in Logbook access' : array('domain' => 'email outside ' . CCDF_Settings::domain(), 'subscriber' => 'website role Subscriber', 'civilian' => 'Civilian rank')[ccdf_read_only_reason($wpu)] ?? ''; ?><span class="badge" title="<?php echo esc_attr($why); ?>">Read-Only</span><?php if (!$acc_ro && $why): ?><br><span class="muted" style="font-size:11px;"><?php echo esc_html($why); ?></span><?php endif; ?><?php else: ?><span class="badge<?php echo $is_sup ? ' sup' : ''; ?>"><?php echo $is_sup ? 'Supervisor' : 'Officer'; ?></span><?php echo $u->role === 'Admin' ? ' <span class="badge sup" title="Logbook Admin = website role Super User: Admin Panel, no website back end">Admin &middot; Super User</span>' : ''; ?><?php endif; ?></td>
            <td><?php echo $u->last_login_at ? esc_html(get_date_from_gmt($u->last_login_at, 'm/d/Y H:i')) : '<span class="muted">never</span>'; ?></td>
            <td><?php echo (int) $u->log_count; ?></td>
            <td><div class="actions">
              <?php if ($is_admin): ?><a class="btn btn-secondary act-btn" href="<?php echo esc_url(admin_url('user-edit.php?user_id=' . (int) $wpu->ID)); ?>" target="_blank" rel="noopener">👤 Profile</a><?php endif; ?>
              <?php if (current_user_can('delete_users') && !$is_self && !user_can($wpu, 'manage_options')): ?>
                <form method="post" action="<?php echo $form_action; ?>" class="inline-form" data-confirm="<?php echo esc_attr('Permanently delete ' . $u->display_name . ' (' . $u->email . ')? This deletes their website account and their logbook account. Their ' . (int) $u->log_count . ' past log entries stay, still showing their name. It cannot be undone.'); ?>">
                  <?php $A::hidden('user', 'delete_account', $u->id); ?>
                  <button type="submit" class="btn-delete" title="Delete this account from the website and the logbook">🗑 Delete</button>
                </form>
              <?php endif; ?>
            </div></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    <?php echo $tbl_close; ?>
  </div>
  <?php endif; ?>

  <?php if ($section === 'posts'): ?>
  <!-- ============================ POSTS ============================ -->
  <div class="card">
    <h3>🏢 Posts / Units</h3>
    <form method="post" action="<?php echo $form_action; ?>" style="margin-bottom: 24px;">
      <?php $A::hidden('post', 'add'); ?>
      <div class="grid-add">
        <div class="form-group" style="margin:0;"><label for="np-name">Post / Unit name</label><input type="text" id="np-name" name="unit_name" maxlength="100" required placeholder="Pod A"></div>
        <div class="form-group" style="margin:0;"><label for="np-cat">Category</label>
          <select id="np-cat" name="category" required>
            <option value="">-- Category --</option>
            <?php foreach ($post_cats as $pc): ?><option value="<?php echo esc_attr($pc->category_name); ?>"><?php echo esc_html($pc->category_name); ?></option><?php endforeach; ?>
          </select>
        </div>
        <button type="submit">➕ Add Post</button>
      </div>
    </form>
    <p class="muted">Renaming a post (✏️ Edit) also renames it on all of its existing log entries, so its history follows it; every rename is recorded in the Audit Log. Posts with log entries cannot be deleted. Posts in an inactive category are hidden from officers.</p>
    <?php echo $tbl_open; ?>
      <thead><tr><th style="width:4%;">↕</th><th>Post / Unit</th><th>Category</th><th>Logs</th><th>Status</th><th>Order</th><th style="text-align:right;">Actions</th></tr></thead>
      <tbody class="sortable" data-entity="post">
        <?php foreach ($data['posts'] as $r): ?>
          <tr draggable="true" class="draggable-row middle<?php echo (int) $r->is_active ? '' : ' inactive'; ?>" data-id="<?php echo esc_attr($r->id); ?>">
            <td>☰</td>
            <td><strong><?php echo esc_html($r->unit_name); ?></strong></td>
            <td><?php echo esc_html($r->category); ?></td>
            <td><?php echo (int) $r->log_count; ?></td>
            <td><?php echo $A::status_badge($r); ?></td>
            <?php $A::move_cells(); ?>
            <td><div class="actions">
              <?php
                $feat = array();
                if (ccdf_count_labels($r->unit_name)) { $feat[] = 'the Count form (' . implode(', ', ccdf_count_labels($r->unit_name)) . ')'; }
                if (ccdf_is_rhu_post($r->unit_name)) { $feat[] = 'the RHU ENTRY button'; }
                $A::edit_btn('modal-post', array('id' => (int) $r->id, 'unit_name' => $r->unit_name, 'orig_name' => $r->unit_name, 'category' => $r->category, 'log_count' => (int) $r->log_count, 'features' => implode(' and ', $feat)));
              ?>
              <?php $A::toggle_form('post', $r); ?>
              <?php $A::delete_form('post', $r->id, (int) $r->log_count > 0 ? 'Has log entries - deactivate instead.' : ''); ?>
            </div></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    <?php echo $tbl_close; ?>
  </div>

  <div id="modal-post" class="modal-overlay hidden" role="dialog" aria-modal="true">
    <div class="modal-card">
      <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
      <h2>✏️ Edit Post</h2>
      <form method="post" action="<?php echo $form_action; ?>" data-post-rename>
        <?php $A::hidden('post', 'edit'); ?>
        <input type="hidden" name="id" data-field="id">
        <input type="hidden" data-field="orig_name">
        <input type="hidden" data-field="log_count">
        <input type="hidden" data-field="features">
        <div class="form-group"><label for="ep-name">Post / Unit name</label><input type="text" id="ep-name" name="unit_name" data-field="unit_name" maxlength="100" required>
          <small class="muted">Renaming updates every existing log entry for this post to the new name.</small></div>
        <div class="form-group"><label>Category</label>
          <select name="category" data-field="category" required>
            <?php foreach ($post_cats as $pc): ?><option value="<?php echo esc_attr($pc->category_name); ?>"><?php echo esc_html($pc->category_name); ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="modal-foot"><button type="button" class="btn-secondary" data-close>✖️ Cancel</button><button type="submit">💾 Save Changes</button></div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($section === 'postcats'): ?>
  <!-- ============================ POST CATEGORIES ============================ -->
  <div class="card">
    <h3>🗂️ Post Categories</h3>
    <form method="post" action="<?php echo $form_action; ?>" style="margin-bottom: 24px;">
      <?php $A::hidden('postcat', 'add'); ?>
      <div class="grid-add-1">
        <div class="form-group" style="margin:0;"><label for="npc-name">Category name</label><input type="text" id="npc-name" name="name" maxlength="100" required placeholder="Housing Units"></div>
        <button type="submit">➕ Add Category</button>
      </div>
    </form>
    <p class="muted">Renaming a category renames it on all of its posts. A category with posts cannot be deleted. Deactivating a category hides all of its posts from officers.</p>
    <?php echo $tbl_open; ?>
      <thead><tr><th style="width:4%;">↕</th><th>Category</th><th>Posts</th><th>Status</th><th>Order</th><th style="text-align:right;">Actions</th></tr></thead>
      <tbody class="sortable" data-entity="postcat">
        <?php foreach ($post_cats as $r): ?>
          <tr draggable="true" class="draggable-row middle<?php echo (int) $r->is_active ? '' : ' inactive'; ?>" data-id="<?php echo esc_attr($r->id); ?>">
            <td>☰</td>
            <td><strong><?php echo esc_html($r->category_name); ?></strong></td>
            <td><?php echo (int) $r->post_count; ?></td>
            <td><?php echo $A::status_badge($r); ?></td>
            <?php $A::move_cells(); ?>
            <td><div class="actions">
              <?php $A::edit_btn('modal-postcat', array('id' => (int) $r->id, 'name' => $r->category_name)); ?>
              <?php $A::toggle_form('postcat', $r); ?>
              <?php $A::delete_form('postcat', $r->id, (int) $r->post_count > 0 ? 'Has posts - move or remove them first.' : ''); ?>
            </div></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    <?php echo $tbl_close; ?>
  </div>

  <div id="modal-postcat" class="modal-overlay hidden" role="dialog" aria-modal="true">
    <div class="modal-card">
      <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
      <h2>✏️ Edit Post Category</h2>
      <form method="post" action="<?php echo $form_action; ?>">
        <?php $A::hidden('postcat', 'edit'); ?>
        <input type="hidden" name="id" data-field="id">
        <div class="form-group"><label>Category name</label><input type="text" name="name" data-field="name" maxlength="100" required></div>
        <p class="muted">Renaming also renames the category on all of its posts.</p>
        <div class="modal-foot"><button type="button" class="btn-secondary" data-close>✖️ Cancel</button><button type="submit">💾 Save Changes</button></div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($section === 'logcats'): ?>
  <!-- ============================ LOG CATEGORIES ============================ -->
  <div class="card">
    <h3>📂 Log Categories</h3>
    <form method="post" action="<?php echo $form_action; ?>" style="margin-bottom: 24px;">
      <?php $A::hidden('logcat', 'add'); ?>
      <div class="grid-add-1">
        <div class="form-group" style="margin:0;"><label for="nlc-name">Category name (max 50 characters)</label><input type="text" id="nlc-name" name="name" maxlength="50" required placeholder="Routine"></div>
        <button type="submit">➕ Add Category</button>
      </div>
    </form>
    <p class="muted">Renaming a category renames it everywhere, including on existing log entries and quick actions. A category used by log entries or quick actions cannot be deleted (deactivate it instead). <strong>Routine</strong> (the default for every entry), <strong>LATE ENTRY</strong>, <strong>PREA ROUNDS</strong> and <strong>RHU</strong> are used by the logbook itself and cannot be renamed, deactivated or deleted.</p>
    <p class="muted">Only supervisors and administrators can pick a category on the entry screen. For everyone else the category is <strong>Routine</strong> unless a quick-action button sets another one (Admin Panel &gt; Quick Actions). LATE ENTRY, PREA ROUNDS and RHU are set only by their buttons.</p>
    <?php echo $tbl_open; ?>
      <thead><tr><th style="width:4%;">↕</th><th>Category</th><th>Logs</th><th>Quick actions</th><th>Status</th><th>Order</th><th style="text-align:right;">Actions</th></tr></thead>
      <tbody class="sortable" data-entity="logcat">
        <?php foreach ($log_cats as $r):
            $lock_why = ccdf_category_lock_reason($r->category_name);
            $is_late  = $lock_why !== '';
            if ($is_late) {
                $del_block = 'Locked: ' . $lock_why . '.';
            } elseif ((int) $r->log_count > 0) {
                $del_block = 'Has log entries - deactivate instead.';
            } elseif ((int) $r->quick_count > 0) {
                $del_block = 'Used by quick actions - change those first.';
            } else {
                $del_block = '';
            }
        ?>
          <tr draggable="true" class="draggable-row middle<?php echo (int) $r->is_active ? '' : ' inactive'; ?>" data-id="<?php echo esc_attr($r->id); ?>">
            <td>☰</td>
            <td><strong><?php echo esc_html($r->category_name); ?></strong><?php echo $is_late ? ' 🔒' : ''; ?></td>
            <td><?php echo (int) $r->log_count; ?></td>
            <td><?php echo (int) $r->quick_count; ?></td>
            <td><?php echo $A::status_badge($r); ?></td>
            <?php $A::move_cells(); ?>
            <td><div class="actions">
              <?php $A::edit_btn('modal-logcat', array('id' => (int) $r->id, 'name' => $r->category_name, 'locked' => $is_late ? 1 : 0)); ?>
              <?php $A::toggle_form('logcat', $r, $is_late); ?>
              <?php $A::delete_form('logcat', $r->id, $del_block); ?>
            </div></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    <?php echo $tbl_close; ?>
  </div>

  <div id="modal-logcat" class="modal-overlay hidden" role="dialog" aria-modal="true">
    <div class="modal-card">
      <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
      <h2>✏️ Edit Log Category</h2>
      <form method="post" action="<?php echo $form_action; ?>">
        <?php $A::hidden('logcat', 'edit'); ?>
        <input type="hidden" name="id" data-field="id">
        <div class="form-group"><label>Category name</label><input type="text" name="name" data-field="name" data-lock="locked" maxlength="50" required></div>
        <p class="muted hidden" data-lock-note>The logbook depends on this name, so it cannot be changed.</p>
        <div class="modal-foot"><button type="button" class="btn-secondary" data-close>✖️ Cancel</button><button type="submit">💾 Save Changes</button></div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($section === 'quick'): ?>
  <!-- ============================ QUICK ACTIONS ============================ -->
  <div class="card">
    <h3>⚡ Quick Action Buttons</h3>
    <form method="post" action="<?php echo $form_action; ?>" style="margin-bottom: 24px;">
      <?php $A::hidden('quick', 'add'); ?>
      <div class="grid-2">
        <div class="form-group"><label for="nq-label">Button label</label><input type="text" id="nq-label" name="button_label" maxlength="100" required placeholder="Security Check"></div>
        <div class="form-group"><label for="nq-cat">Log category</label>
          <select id="nq-cat" name="category" required>
            <option value="">-- Category --</option>
            <?php foreach ($log_cats as $lc): ?><option value="<?php echo esc_attr($lc->category_name); ?>"><?php echo esc_html($lc->category_name . ((int) $lc->is_active ? '' : ' (inactive)')); ?></option><?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="form-group"><label for="nq-details">Pre-filled log details (may be left empty)</label><textarea id="nq-details" name="details" rows="3" maxlength="5000"></textarea><small class="muted">Use <code>[logged in user]</code> to insert the officer's rank and name.</small></div>
      <div class="form-group"><label for="nq-ph">Suggestion text (placeholder, max 255 characters)</label><input type="text" id="nq-ph" name="placeholder" maxlength="255" placeholder="e.g. Enter the cell number and the time of the check"><small class="muted">Grey hint shown in the details box when this button is used. It is not saved with the log, and is only visible while the details box is empty.</small></div>
      <?php $A::qa_color_field(''); ?>
      <?php $A::qa_posts_field($data['qa_posts']); ?>
      <button type="submit">➕ Add Quick Action</button>
    </form>
    <p class="muted">Quick actions are shortcuts, so they can be edited or deleted freely. Buttons named <strong>Start of Shift</strong>, <strong>Count Complete</strong>, <strong>PREA Rounds</strong> and <strong>Relieved from Post</strong> open their special forms. A quick action whose category is inactive will not submit until the category is reactivated. The <strong>RHU ENTRY</strong> button is built in and always appears on the RHU post only.</p>
    <?php echo $tbl_open; ?>
      <thead><tr><th style="width:4%;">↕</th><th>Label</th><th>Category</th><th>Posts</th><th>Details</th><th>Color</th><th>Status</th><th>Order</th><th style="text-align:right;">Actions</th></tr></thead>
      <tbody class="sortable" data-entity="quick">
        <?php foreach ($data['quick_actions'] as $r): ?>
          <tr draggable="true" class="draggable-row middle<?php echo (int) $r->is_active ? '' : ' inactive'; ?>" data-id="<?php echo esc_attr($r->id); ?>">
            <td>☰</td>
            <td><strong><?php echo esc_html($r->button_label); ?></strong></td>
            <td><?php echo esc_html($r->category); ?></td>
            <td><?php
              $qa_ids = ccdf_qa_post_ids($r->post_ids ?? '');
              if (!$qa_ids) {
                  echo '<span class="badge">All posts</span>';
              } else {
                  $qa_names = array();
                  foreach ($data['qa_posts'] as $qp) {
                      if (in_array((int) $qp->id, $qa_ids, true)) {
                          $qa_names[] = $qp->unit_name;
                      }
                  }
                  echo esc_html(implode(', ', $qa_names));
              }
            ?></td>
            <td><span class="muted"><?php echo $r->details === '' ? '(empty)' : esc_html(mb_strimwidth($r->details, 0, 70, '…')); ?></span><?php if ($r->placeholder !== ''): ?><br><em class="muted">Hint: <?php echo esc_html(mb_strimwidth($r->placeholder, 0, 70, '…')); ?></em><?php endif; ?></td>
            <td><?php $qs = ccdf_qa_style($r->color ?? ''); ?><span class="quick-btn<?php echo $qs !== '' ? ' colored' : ''; ?> qa-sample"<?php echo $qs !== '' ? ' style="' . esc_attr($qs) . '"' : ''; ?>><?php echo esc_html($r->button_label); ?></span></td>
            <td><?php echo $A::status_badge($r); ?></td>
            <?php $A::move_cells(); ?>
            <td><div class="actions">
              <?php $A::edit_btn('modal-quick', array('id' => (int) $r->id, 'button_label' => $r->button_label, 'category' => $r->category, 'details' => $r->details, 'placeholder' => $r->placeholder, 'color' => ccdf_sanitize_color($r->color ?? ''), 'post_ids' => ccdf_qa_post_ids($r->post_ids ?? ''))); ?>
              <?php $A::toggle_form('quick', $r); ?>
              <?php $A::delete_form('quick', $r->id); ?>
            </div></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    <?php echo $tbl_close; ?>
  </div>

  <div id="modal-quick" class="modal-overlay hidden" role="dialog" aria-modal="true">
    <div class="modal-card">
      <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
      <h2>✏️ Edit Quick Action</h2>
      <form method="post" action="<?php echo $form_action; ?>">
        <?php $A::hidden('quick', 'edit'); ?>
        <input type="hidden" name="id" data-field="id">
        <div class="form-group"><label>Button label</label><input type="text" name="button_label" data-field="button_label" maxlength="100" required></div>
        <div class="form-group"><label>Log category</label>
          <select name="category" data-field="category" required>
            <?php foreach ($log_cats as $lc): ?><option value="<?php echo esc_attr($lc->category_name); ?>"><?php echo esc_html($lc->category_name . ((int) $lc->is_active ? '' : ' (inactive)')); ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Pre-filled log details</label><textarea name="details" data-field="details" rows="4" maxlength="5000"></textarea></div>
        <div class="form-group"><label>Suggestion text (placeholder, max 255 characters)</label><input type="text" name="placeholder" data-field="placeholder" maxlength="255"></div>
        <?php $A::qa_color_field('', true); ?>
        <?php $A::qa_posts_field($data['qa_posts'], array(), true); ?>
        <div class="modal-foot"><button type="button" class="btn-secondary" data-close>✖️ Cancel</button><button type="submit">💾 Save Changes</button></div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($section === 'logs'): ?>
  <!-- ============================ LOG SEARCH ============================ -->
  <div class="card">
    <h3 class="no-print">🔎 Log Search, Export &amp; Corrections</h3>
    <p class="muted no-print">Search every log entry. Entries are never edited or deleted: to correct a mistake, <strong>void</strong> the entry with a reason (the original text stays visible, struck through) and have the officer log a corrected entry. A voided entry can be restored. Every void, restore and export is written to the audit log.</p>

    <form method="get" action="<?php echo esc_url($A::url()); ?>" class="no-print" style="margin-bottom: 16px;">
      <?php
      // Keep the base URL's own query args (e.g. page=ccdf-logbook in wp-admin, page_id on a front-end page).
      $base_q = array();
      wp_parse_str((string) wp_parse_url($A::url(), PHP_URL_QUERY), $base_q);
      foreach ($base_q as $bk => $bv): if (is_string($bv)): ?><input type="hidden" name="<?php echo esc_attr($bk); ?>" value="<?php echo esc_attr($bv); ?>"><?php endif; endforeach; ?>
      <input type="hidden" name="ccdf_s" value="logs">
      <div class="grid-4f">
        <div class="form-group"><label for="lf_from">From date</label><input type="date" id="lf_from" name="lf_from" value="<?php echo esc_attr((string) ccdf_mdy_to_db($A::g('lf_from'))); ?>"></div>
        <div class="form-group"><label for="lf_to">To date</label><input type="date" id="lf_to" name="lf_to" value="<?php echo esc_attr((string) ccdf_mdy_to_db($A::g('lf_to'))); ?>"></div>
        <div class="form-group"><label for="lf_shift">Shift card</label>
          <select id="lf_shift" name="lf_shift"><option value="">All</option>
            <?php foreach ($shift_cards as $sc): ?><option value="<?php echo esc_attr($sc->id); ?>"<?php selected($A::g('lf_shift'), (string) $sc->id); ?>><?php echo esc_html($sc->name); ?></option><?php endforeach; ?>
          </select></div>
        <div class="form-group"><label for="lf_unit">Post / unit</label>
          <select id="lf_unit" name="lf_unit"><option value="">All</option>
            <?php foreach ($data['filter_units'] as $fu): ?><option value="<?php echo esc_attr($fu); ?>"<?php selected($A::g('lf_unit'), $fu); ?>><?php echo esc_html($fu); ?></option><?php endforeach; ?>
          </select></div>
        <div class="form-group"><label for="lf_cat">Category</label>
          <select id="lf_cat" name="lf_cat"><option value="">All</option>
            <?php foreach ($log_cats as $lc): ?><option value="<?php echo esc_attr($lc->category_name); ?>"<?php selected($A::g('lf_cat'), $lc->category_name); ?>><?php echo esc_html($lc->category_name); ?></option><?php endforeach; ?>
          </select></div>
        <div class="form-group"><label for="lf_user">Logged by</label>
          <select id="lf_user" name="lf_user"><option value="">Anyone</option>
            <?php foreach ($users as $uu): ?><option value="<?php echo esc_attr($uu->id); ?>"<?php selected($A::g('lf_user'), (string) $uu->id); ?>><?php echo esc_html($uu->display_name); ?></option><?php endforeach; ?>
          </select></div>
        <div class="form-group"><label for="lf_status">Status</label>
          <select id="lf_status" name="lf_status">
            <option value="">All entries</option>
            <option value="active"<?php selected($A::g('lf_status'), 'active'); ?>>Active only</option>
            <option value="voided"<?php selected($A::g('lf_status'), 'voided'); ?>>Voided only</option>
          </select></div>
        <div class="form-group"><label for="lf_q">Text in details</label><input type="text" id="lf_q" name="lf_q" value="<?php echo esc_attr($A::g('lf_q')); ?>" maxlength="100" autocomplete="off"></div>
      </div>
      <div class="actions" style="justify-content:flex-start;">
        <button type="submit">🔎 Search</button>
        <a class="btn btn-secondary" href="<?php echo esc_url($A::url(array('ccdf_s' => 'logs'))); ?>">Clear</a>
        <?php if ($data['log_filter_error'] === ''): ?>
          <a class="btn btn-secondary" href="<?php echo esc_url($A::export_url('logs_csv', CCDF_Admin::LOG_FILTER_KEYS)); ?>">📥 Export CSV</a>
          <button type="button" class="btn-secondary" data-print="Log Search">🖨️ Print / Save as PDF</button>
        <?php endif; ?>
      </div>
    </form>

    <?php if ($data['log_filter_error'] !== ''): ?><div class="alert-error">⚠️ <?php echo esc_html($data['log_filter_error']); ?></div><?php endif; ?>

    <div class="print-only print-head">
      <div class="facility"><?php echo esc_html($facility); ?></div>
      <div class="doc-title">LOG SEARCH REPORT</div>
      <div class="print-meta">
        <?php
        $bits = array();
        if ($A::g('lf_from') !== '' || $A::g('lf_to') !== '') { $bits[] = 'Dates: ' . ($A::g('lf_from') !== '' ? ccdf_fmt_date((string) ccdf_mdy_to_db($A::g('lf_from'))) : 'start') . ' to ' . ($A::g('lf_to') !== '' ? ccdf_fmt_date((string) ccdf_mdy_to_db($A::g('lf_to'))) : 'present'); }
        if ($A::g('lf_unit') !== '') { $bits[] = 'Post: ' . $A::g('lf_unit'); }
        if ($A::g('lf_cat') !== '') { $bits[] = 'Category: ' . $A::g('lf_cat'); }
        if ($A::g('lf_q') !== '') { $bits[] = 'Text: "' . $A::g('lf_q') . '"'; }
        if ($A::g('lf_status') !== '') { $bits[] = 'Status: ' . $A::g('lf_status'); }
        $bits[] = 'Generated ' . wp_date('m/d/Y H:i') . ' by ' . $c['display_name'];
        echo esc_html(implode('  |  ', $bits));
        ?>
      </div>
    </div>
    <p class="muted"><?php echo esc_html(number_format_i18n($data['log_total'])); ?> matching entr<?php echo $data['log_total'] === 1 ? 'y' : 'ies'; ?><?php echo $data['log_total'] > CCDF_Admin::PAGE_SIZE ? ' (' . CCDF_Admin::PAGE_SIZE . ' per page; print shows this page, export includes all)' : ''; ?></p>
    <?php echo $tbl_open; ?>
      <thead><tr><th>Date</th><th>Time</th><th>Shift</th><th>Post</th><th>Category</th><th>Details</th><th>Logged by</th><th class="no-print" style="text-align:right;">Action</th></tr></thead>
      <tbody>
        <?php if (!$data['log_rows']): ?>
          <tr><td colspan="8" style="text-align:center;" class="muted">No entries match.</td></tr>
        <?php endif; ?>
        <?php $att_map = CCDF_Attachments::for_logs(wp_list_pluck((array) $data['log_rows'], 'id'));
        foreach ($data['log_rows'] as $r): $voided = (int) $r->is_voided === 1; ?>
          <tr<?php echo $voided ? ' class="voided-row"' : ''; ?>>
            <td><?php echo esc_html(ccdf_fmt_date($r->log_date)); ?></td>
            <td><strong><?php echo esc_html($r->entry_time); ?></strong></td>
            <td><?php echo esc_html($r->shift_card_name ?: $r->shift); ?></td>
            <td><?php echo esc_html($r->unit); ?></td>
            <td><?php echo esc_html($r->category); ?></td>
            <td class="ccdf-pre"><?php echo ccdf_details_html($r); // escaped inside ?><?php echo ccdf_attachments_html($att_map[(int) $r->id] ?? array()); // escaped inside ?></td>
            <td><small><?php echo esc_html($r->display_name ?: 'System'); ?></small><br><span class="muted">#<?php echo (int) $r->id; ?></span></td>
            <td class="no-print"><div class="actions">
              <?php if (!empty($r->archived)): ?>
                <span class="badge off" title="This entry is in the archive of old years (Admin Panel > Backups). Bring the year back to change it.">📦 Archived</span>
              <?php elseif ($voided): ?>
                <form method="post" action="<?php echo $form_action; ?>" data-confirm="Restore this entry (remove the void)?">
                  <?php $A::hidden('log', 'restore', $r->id); $A::filter_hidden(CCDF_Admin::LOG_FILTER_KEYS); ?>
                  <button type="submit" class="btn-ok">↩ Restore</button>
                </form>
              <?php else: ?>
                <button type="button" class="btn-delete" data-void="<?php echo esc_attr((int) $r->id); ?>" data-void-label="<?php echo esc_attr(ccdf_fmt_date($r->log_date) . ' ' . $r->entry_time . ' - ' . $r->unit); ?>">🚫 Void</button>
              <?php endif; ?>
            </div></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    <?php echo $tbl_close; ?>
    <?php $A::pager('logs', CCDF_Admin::LOG_FILTER_KEYS, 'lp', $data['log_page'], $data['log_total']); ?>
  </div>

  <div id="modal-void" class="modal-overlay hidden" role="dialog" aria-modal="true">
    <div class="modal-card">
      <button type="button" class="modal-close" data-close aria-label="Close">&times;</button>
      <h2>🚫 Void Log Entry</h2>
      <p class="muted" id="void-label"></p>
      <p class="muted">The entry stays on the record, struck through, with your name and the reason below. It can be restored later.</p>
      <form method="post" action="<?php echo $form_action; ?>">
        <?php $A::hidden('log', 'void'); $A::filter_hidden(CCDF_Admin::LOG_FILTER_KEYS); ?>
        <input type="hidden" name="id" data-field="id">
        <div class="form-group"><label>Reason (required, 5-500 characters)</label><textarea name="reason" rows="3" minlength="5" maxlength="500" required></textarea></div>
        <div class="modal-foot"><button type="button" class="btn-secondary" data-close>✖️ Cancel</button><button type="submit" class="btn-delete" style="padding:10px 20px;font-size:1rem;">🚫 Void Entry</button></div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($section === 'audit'): ?>
  <!-- ============================ AUDIT LOG ============================ -->
  <div class="card">
    <h3 class="no-print">📜 Audit Log</h3>
    <p class="muted no-print">Every administrative change (users, roles, posts, categories, shift cards, quick actions, voids, exports, settings) and every blocked attempt to open this panel. Times are shown in the facility time zone.</p>
    <form method="get" action="<?php echo esc_url($A::url()); ?>" class="no-print" style="margin-bottom: 16px;">
      <?php
      $base_q = array();
      wp_parse_str((string) wp_parse_url($A::url(), PHP_URL_QUERY), $base_q);
      foreach ($base_q as $bk => $bv): if (is_string($bv)): ?><input type="hidden" name="<?php echo esc_attr($bk); ?>" value="<?php echo esc_attr($bv); ?>"><?php endif; endforeach; ?>
      <input type="hidden" name="ccdf_s" value="audit">
      <div class="grid-4f">
        <div class="form-group"><label for="af_from">From date</label><input type="date" id="af_from" name="af_from" value="<?php echo esc_attr((string) ccdf_mdy_to_db($A::g('af_from'))); ?>"></div>
        <div class="form-group"><label for="af_to">To date</label><input type="date" id="af_to" name="af_to" value="<?php echo esc_attr((string) ccdf_mdy_to_db($A::g('af_to'))); ?>"></div>
        <div class="form-group"><label for="af_admin">User</label>
          <select id="af_admin" name="af_admin"><option value="">Anyone</option>
            <?php foreach ($users as $uu): ?><option value="<?php echo esc_attr($uu->id); ?>"<?php selected($A::g('af_admin'), (string) $uu->id); ?>><?php echo esc_html($uu->display_name); ?></option><?php endforeach; ?>
          </select></div>
        <div class="form-group"><label for="af_action">Action</label>
          <select id="af_action" name="af_action"><option value="">All</option>
            <?php foreach ($data['audit_actions'] as $aa): ?><option value="<?php echo esc_attr($aa); ?>"<?php selected($A::g('af_action'), $aa); ?>><?php echo esc_html($aa); ?></option><?php endforeach; ?>
          </select></div>
        <div class="form-group"><label for="af_type">Target type</label>
          <select id="af_type" name="af_type"><option value="">All</option>
            <?php foreach ($data['audit_types'] as $at): ?><option value="<?php echo esc_attr($at); ?>"<?php selected($A::g('af_type'), $at); ?>><?php echo esc_html($at); ?></option><?php endforeach; ?>
          </select></div>
      </div>
      <div class="actions" style="justify-content:flex-start;">
        <button type="submit">🔎 Filter</button>
        <a class="btn btn-secondary" href="<?php echo esc_url($A::url(array('ccdf_s' => 'audit'))); ?>">Clear</a>
        <?php if ($data['audit_filter_error'] === ''): ?>
          <a class="btn btn-secondary" href="<?php echo esc_url($A::export_url('audit_csv', CCDF_Admin::AUDIT_FILTER_KEYS)); ?>">📥 Export CSV</a>
          <button type="button" class="btn-secondary" data-print="Audit Log">🖨️ Print / Save as PDF</button>
        <?php endif; ?>
      </div>
    </form>

    <?php if ($data['audit_filter_error'] !== ''): ?><div class="alert-error">⚠️ <?php echo esc_html($data['audit_filter_error']); ?></div><?php endif; ?>

    <div class="print-only print-head">
      <div class="facility"><?php echo esc_html($facility); ?></div>
      <div class="doc-title">ADMINISTRATIVE AUDIT LOG</div>
      <div class="print-meta"><?php echo esc_html('Generated ' . wp_date('m/d/Y H:i') . ' by ' . $c['display_name']); ?></div>
    </div>
    <p class="muted"><?php echo esc_html(number_format_i18n($data['audit_total'])); ?> entr<?php echo $data['audit_total'] === 1 ? 'y' : 'ies'; ?><?php echo $data['audit_total'] > CCDF_Admin::PAGE_SIZE ? ' (' . CCDF_Admin::PAGE_SIZE . ' per page, newest first)' : ''; ?></p>
    <?php echo $tbl_open; ?>
      <thead><tr><th>Time</th><th>User</th><th>Action</th><th>Target</th><th>Details</th><th>IP</th></tr></thead>
      <tbody>
        <?php if (!$data['audit_rows']): ?>
          <tr><td colspan="6" style="text-align:center;" class="muted">No entries match.</td></tr>
        <?php endif; ?>
        <?php foreach ($data['audit_rows'] as $a):
            $dj = json_decode((string) $a->details, true);
            $pretty = is_array($dj) ? wp_json_encode($dj, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $a->details;
        ?>
          <tr>
            <td style="white-space:nowrap;"><?php echo esc_html(ccdf_local_time($a->created_at, 'm/d/Y H:i:s')); ?></td>
            <td><?php echo esc_html($a->admin_name ?: 'System'); ?></td>
            <td><span class="badge"><?php echo esc_html($a->action); ?></span></td>
            <td><?php echo esc_html(trim($a->target_type . ($a->target_id !== null ? ' #' . $a->target_id : ''))); ?></td>
            <td><?php if ($pretty !== ''): ?><details><summary class="muted"><?php echo esc_html(mb_strimwidth(preg_replace('/\s+/', ' ', $pretty), 0, 90, '…')); ?></summary><pre class="audit-pre"><?php echo esc_html($pretty); ?></pre></details><?php endif; ?></td>
            <td class="muted"><?php echo esc_html($a->ip_address); ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    <?php echo $tbl_close; ?>
    <?php $A::pager('audit', CCDF_Admin::AUDIT_FILTER_KEYS, 'ap', $data['audit_page'], $data['audit_total']); ?>
  </div>
  <?php endif; ?>

  <?php if ($section === 'backups'):
    $bo = $data['backup_opts']; $bs = $data['backup_status']; $bfiles = $data['backup_files']; ?>
  <!-- ============================ BACKUPS ============================ -->
  <div class="card">
    <h3>💾 Backups</h3>
    <p class="muted">Each backup is a compressed copy of every logbook table (<code><?php echo esc_html(CCDF_TABLE_PREFIX); ?>*</code>): log entries, users, posts, categories, quick actions, settings and the audit log. It does not include the rest of the website. Photos and PDFs attached to log entries are files in <code>wp-content/uploads/ccdf-attachments/</code>: include that folder in your host's file backups.</p>

    <div class="backup-status <?php echo empty($bs) ? '' : (!empty($bs['ok']) ? 'is-ok' : 'is-bad'); ?>">
      <strong>Last backup:</strong>
      <?php if (empty($bs)): ?>
        none yet.
      <?php elseif (!empty($bs['ok'])): ?>
        ✅ <?php echo esc_html(wp_date('m/d/Y H:i', (int) $bs['time'])); ?> (<?php echo esc_html($bs['trigger'] === 'scheduled' ? 'automatic' : 'manual'); ?>) &middot;
        <?php echo esc_html(size_format((int) $bs['size'])); ?> &middot; <?php echo esc_html(number_format((int) $bs['rows'])); ?> rows
        <?php if (!empty($bs['emailed'])): ?>&middot; email: <?php echo esc_html(array('attached' => 'sent with the file attached', 'notice' => 'sent (file too large to attach)', 'failed' => 'FAILED to send')[$bs['emailed']] ?? $bs['emailed']); ?><?php endif; ?>
      <?php else: ?>
        ⚠️ FAILED <?php echo esc_html(wp_date('m/d/Y H:i', (int) $bs['time'])); ?>: <?php echo esc_html($bs['error'] ?? ''); ?>
      <?php endif; ?>
      <br><strong>Next automatic backup:</strong>
      <?php echo $data['backup_next'] ? esc_html(wp_date('m/d/Y H:i', (int) $data['backup_next'])) : 'off'; ?>
    </div>

    <form method="post" action="<?php echo $form_action; ?>" class="inline-form" style="margin: 14px 0 22px;">
      <?php $A::hidden('backup', 'run'); ?>
      <button type="submit">💾 Back up now</button>
    </form>

    <h4>Saved backups (<?php echo count($bfiles); ?>)</h4>
    <?php if (!$bfiles): ?>
      <p class="muted">No backups yet.</p>
    <?php else: ?>
      <?php echo $tbl_open; ?>
        <thead><tr><th>Created</th><th>File</th><th>Size</th><th style="width:1%;">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($bfiles as $bf): ?>
          <tr>
            <td><?php echo esc_html(wp_date('m/d/Y H:i', $bf['time'])); ?></td>
            <td class="mono" style="font-size:.8rem;letter-spacing:0;"><?php echo esc_html($bf['name']); ?></td>
            <td><?php echo esc_html(size_format($bf['size'])); ?></td>
            <td class="actions">
              <a class="btn btn-secondary btn-small" href="<?php echo esc_url($A::url(array('ccdf_s' => 'backups', 'ccdf_export' => 'backup', 'ccdf_file' => $bf['name'], '_ccdfnonce' => $export_nonce))); ?>">⬇️ Download</a>
              <form method="post" action="<?php echo $form_action; ?>" data-confirm="Delete this backup file? This cannot be undone.">
                <?php $A::hidden('backup', 'delete'); ?>
                <input type="hidden" name="file" value="<?php echo esc_attr($bf['name']); ?>">
                <button type="submit" class="btn-danger btn-small">Delete</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      <?php echo $tbl_close; ?>
    <?php endif; ?>
  </div>

  <div class="card">
    <h3>⏰ Automatic backups</h3>
    <form method="post" action="<?php echo $form_action; ?>" style="max-width: 640px;">
      <?php $A::hidden('backup', 'save'); ?>
      <div class="form-group">
        <label class="check"><input type="checkbox" name="backup_enabled" value="1"<?php checked((int) $bo['enabled'], 1); ?>> Back up automatically every day</label>
      </div>
      <div class="grid-2">
        <div class="form-group">
          <label for="backup_hour">Time of day (facility time)</label>
          <select id="backup_hour" name="backup_hour">
            <?php for ($h = 0; $h < 24; $h++): ?>
              <option value="<?php echo $h; ?>"<?php selected((int) $bo['hour'], $h); ?>><?php echo esc_html(sprintf('%02d00', $h)); ?></option>
            <?php endfor; ?>
          </select>
        </div>
        <div class="form-group">
          <label for="backup_keep">Backups to keep</label>
          <input type="number" id="backup_keep" name="backup_keep" min="1" max="365" value="<?php echo (int) $bo['keep']; ?>">
          <small class="muted">Older files are deleted after each new backup.</small>
        </div>
      </div>
      <div class="form-group">
        <label for="backup_email">Email a copy to (off-site copy, optional)</label>
        <input type="email" id="backup_email" name="backup_email" maxlength="190" value="<?php echo esc_attr($bo['email']); ?>" placeholder="name@corecivic.com">
        <small class="muted">Each backup is emailed as an attachment (up to 10 MB; larger backups send a notice instead). Failures are emailed too. The file contains the full logbook, including RHU records, so use an approved mailbox.</small>
      </div>
      <button type="submit">Save backup settings</button>
    </form>
    <p class="muted" style="margin-top:18px;">Backups are stored on this server in <code><?php echo esc_html(str_replace(ABSPATH, '', $data['backup_dir'])); ?></code> with web access blocked. A copy that lives only on this server will not survive the server being lost, so download one regularly or use the email copy.</p>
    <p class="muted">Automatic backups run on the website's scheduler, which starts when someone visits the site (an open logbook page keeps it running). For an exact time every night, ask your host to call <code>wp-cron.php</code> from a server cron job.</p>
    <details class="muted"><summary><strong>How to restore a backup</strong></summary>
      <ol>
        <li>Download the backup (<code>.sql.gz</code>).</li>
        <li>In your host's phpMyAdmin, open the website's database and choose <em>Import</em>, then select the file (phpMyAdmin reads .gz files directly). From a command line: <code>gunzip &lt; file.sql.gz | mysql -u USER -p DATABASE</code>.</li>
        <li>The import replaces only the logbook tables with the backed-up copy; everything entered after that backup is lost, so back up the current data first.</li>
      </ol>
    </details>
  </div>

  <?php $ar_live = ccdf_log_year_counts(false); $ar_arch = ccdf_log_year_counts(true); $ar_this = (int) wp_date('Y'); ?>
  <div class="card">
    <h3>📦 Archive old years</h3>
    <p class="muted">As the logbook grows, moving finished years out of the daily log keeps the entry screen, post history and everyday searches fast. Archived entries are <strong>not deleted</strong>: Log Search and the Facility Overview still find them when the dates you search reach that year (marked 📦 Archived, read only), and they stay in every backup. RHU entries always stay in the daily log so the RHU Roster is complete. A year can be brought back at any time.</p>
    <?php echo $tbl_open; ?>
      <thead><tr><th>Year</th><th>In the daily log</th><th>In the archive</th><th style="text-align:right;">Actions</th></tr></thead>
      <tbody>
        <?php $ar_years = array_unique(array_merge(array_keys($ar_live), array_keys($ar_arch))); rsort($ar_years);
        if (!$ar_years): ?><tr><td colspan="4" class="muted">No log entries yet.</td></tr><?php endif;
        foreach ($ar_years as $ay): ?>
          <tr class="middle">
            <td><strong><?php echo (int) $ay; ?></strong><?php echo $ay === $ar_this ? ' <span class="muted">(this year)</span>' : ''; ?></td>
            <td><?php echo number_format((int) ($ar_live[$ay] ?? 0)); ?></td>
            <td><?php echo number_format((int) ($ar_arch[$ay] ?? 0)); ?></td>
            <td><div class="actions">
              <?php if ($ay < $ar_this && !empty($ar_live[$ay])): ?>
                <form method="post" action="<?php echo $form_action; ?>" data-confirm="<?php echo esc_attr('Move the ' . $ay . ' log entries (except RHU) into the archive? They stay searchable and in backups, and can be brought back.'); ?>">
                  <?php $A::hidden('backup', 'archive'); ?><input type="hidden" name="archive_year" value="<?php echo (int) $ay; ?>">
                  <button type="submit" class="btn-secondary">📦 Archive <?php echo (int) $ay; ?></button>
                </form>
              <?php endif; ?>
              <?php if (!empty($ar_arch[$ay])): ?>
                <form method="post" action="<?php echo $form_action; ?>" data-confirm="<?php echo esc_attr('Bring the archived ' . $ay . ' entries back into the daily log?'); ?>">
                  <?php $A::hidden('backup', 'unarchive'); ?><input type="hidden" name="archive_year" value="<?php echo (int) $ay; ?>">
                  <button type="submit" class="btn-ok">↩ Bring back</button>
                </form>
              <?php endif; ?>
            </div></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    <?php echo $tbl_close; ?>
  </div>
  <?php endif; ?>

  <?php if (isset($addon_sections[$section])): ?>
  <!-- ============================ ADD-ON MODULE: <?php echo esc_html($section); ?> ============================ -->
  <?php echo $addon_html; // rendered by the add-on (escaped there) ?>
  <?php endif; ?>

  <?php if ($section === 'appearance'): ?>
  <!-- ============================ APPEARANCE ============================ -->
  <div class="card">
    <h3>🎨 Appearance</h3>
    <p class="muted">Set the facility default. When user choice is on, each person can pick Light, Dark or Auto (match their device) from the toggle at the top of the logbook. Printed logs and PDFs always stay black-on-white.</p>
    <form method="post" action="<?php echo $form_action; ?>" style="max-width: 560px;">
      <?php $A::hidden('appearance', 'save'); ?>
      <div class="form-group">
        <label for="theme_default">Default theme</label>
        <select id="theme_default" name="theme_default">
          <?php foreach (array('light' => 'Light', 'dark' => 'Dark', 'auto' => 'Auto (match each device)') as $k => $l): ?>
            <option value="<?php echo esc_attr($k); ?>"<?php selected(CCDF_Settings::theme_default(), $k); ?>><?php echo esc_html($l); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label class="check"><input type="checkbox" name="theme_allow_user" value="1"<?php checked(CCDF_Settings::theme_allow_user()); ?>> Let users choose their own theme</label>
        <span class="muted">When off, everyone sees the default and the toggle is hidden.</span>
      </div>
      <div class="form-group">
        <label for="theme_accent">Accent color</label>
        <select id="theme_accent" name="theme_accent">
          <?php foreach (CCDF_Settings::accents() as $k => $a): ?>
            <option value="<?php echo esc_attr($k); ?>"<?php selected(CCDF_Settings::theme_accent(), $k); ?>><?php echo esc_html($a[0]); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <span class="field-label">Tab order (Shift Log)</span>
        <ol class="tab-order-list" id="tab-order-list">
          <?php $ccdf_tl = CCDF_Settings::tab_labels(); foreach (CCDF_Settings::tab_order() as $ccdf_k): ?>
            <li><input type="hidden" name="tab_order[]" value="<?php echo esc_attr($ccdf_k); ?>"><span class="tab-order-name"><?php echo esc_html($ccdf_tl[$ccdf_k]); ?></span>
              <span class="tab-order-btns"><button type="button" class="btn-move" data-tab-move="up" title="Move up" aria-label="Move <?php echo esc_attr(wp_strip_all_tags($ccdf_tl[$ccdf_k])); ?> up">&#9650;</button><button type="button" class="btn-move" data-tab-move="down" title="Move down" aria-label="Move <?php echo esc_attr(wp_strip_all_tags($ccdf_tl[$ccdf_k])); ?> down">&#9660;</button></span></li>
          <?php endforeach; ?>
        </ol>
        <span class="muted">The order of the tabs across the top of the Shift Log, left to right (top of this list = leftmost). Each person only sees the tabs they have access to. Shift Log Entry still opens first.</span>
        <style>.ccdf .tab-order-list{list-style:none;counter-reset:tab;margin:6px 0;padding-left:0;max-width:420px}.ccdf .tab-order-list li{counter-increment:tab;display:flex;align-items:center;justify-content:space-between;gap:10px;padding:5px 8px;margin:3px 0;border:1px solid var(--border);border-radius:6px}.ccdf .tab-order-list .tab-order-name::before{content:counter(tab) ". ";font-weight:700}.ccdf .tab-order-list .tab-order-name{margin-right:auto}.ccdf .tab-order-btns{display:inline-flex;gap:4px}</style>
        <script>(function(){var l=document.getElementById('tab-order-list');if(!l)return;l.addEventListener('click',function(e){var b=e.target.closest('[data-tab-move]');if(!b)return;var li=b.closest('li');if(b.getAttribute('data-tab-move')==='up'&&li.previousElementSibling){l.insertBefore(li,li.previousElementSibling);}else if(b.getAttribute('data-tab-move')==='down'&&li.nextElementSibling){l.insertBefore(li.nextElementSibling,li);}b.focus();});})();</script>
      </div>
      <button type="submit">Save appearance</button>
    </form>
  </div>
  <?php endif; ?>

  <?php if ($section === 'settings'): ?>
  <!-- ============================ SETTINGS ============================ -->
  <?php echo CCDF_Plugin_Update::render($form_action); // escaped inside ?>
  <?php if ($is_admin || !empty($c['can_panel'])): ?>
  <div class="card">
    <h3>🛠️ Settings</h3>
    <form method="post" action="<?php echo $form_action; ?>" style="max-width: 640px;" enctype="multipart/form-data">
      <?php $A::hidden('settings', 'save'); ?>
      <div class="form-group">
        <label for="facility_name">Facility name (printed on log books and reports)</label>
        <input type="text" id="facility_name" name="facility_name" maxlength="120" required value="<?php echo esc_attr(CCDF_Settings::opt('facility_name')); ?>">
      </div>
      <div class="form-group">
        <label for="allowed_domain">Official email domain</label>
        <input type="text" id="allowed_domain" name="allowed_domain" maxlength="100" required value="<?php echo esc_attr(CCDF_Settings::domain()); ?>">
        <small class="muted">Accounts with this domain use the logbook directly. Everyone else must be approved and can only view the Facility Overview.</small>
      </div>
      <div class="form-group">
        <label for="display_mode">Logbook page display</label>
        <select id="display_mode" name="display_mode">
          <option value="standalone"<?php selected(CCDF_Settings::opt('display_mode'), 'standalone'); ?>>Full window (no site header/footer) &mdash; recommended</option>
          <option value="theme"<?php selected(CCDF_Settings::opt('display_mode'), 'theme'); ?>>Inside the site theme's page layout</option>
        </select>
      </div>
      <div class="form-group">
        <label class="check"><input type="checkbox" name="show_header" value="1"<?php checked((int) CCDF_Settings::opt('show_header'), 1); ?>> Show the site header and menu above the logbook</label>
        <label class="check"><input type="checkbox" name="show_footer" value="1"<?php checked((int) CCDF_Settings::opt('show_footer'), 1); ?>> Show the site footer below the logbook</label>
        <small class="muted">Applies to the full-window display (the logbook keeps its full width). A page can override this with shortcode options, for example <code>[ccdf_logbook header="yes" footer="no"]</code>. In "Inside the site theme's page layout" the theme always shows its own header and footer. Printed logs never include them.</small>
      </div>
      <div class="form-group">
        <label for="stay_signed_in_hours">Keep users signed in</label>
        <select name="stay_signed_in_hours" id="stay_signed_in_hours">
          <?php foreach (array(0 => 'Website default (2 days; ends when the browser is closed)', 16 => '16 hours (one 12-hour shift plus time)', 24 => '1 day', 72 => '3 days', 168 => '7 days', 336 => '14 days') as $hv => $hl): ?>
            <option value="<?php echo (int) $hv; ?>"<?php selected((int) CCDF_Settings::opt('stay_signed_in_hours'), $hv); ?>><?php echo esc_html($hl); ?></option>
          <?php endforeach; ?>
        </select>
        <small class="muted">How long a sign-in lasts, including while the computer is locked, asleep or the browser is closed and reopened. Locking the computer never signs anyone out; the logbook, Booking Intake and RHU Roster pages renew their connection by themselves when the computer is unlocked. Applies to sign-ins made after saving. On shared computers, officers should still use Log Out at the end of their shift.</small>
      </div>
      <div class="form-group">
        <label for="logbook_page_id">Logbook page (holds <code>[ccdf_logbook]</code>)</label>
        <?php wp_dropdown_pages(array('name' => 'logbook_page_id', 'id' => 'logbook_page_id', 'selected' => (int) CCDF_Settings::opt('logbook_page_id'), 'show_option_none' => '— Not set —', 'option_none_value' => '0')); ?>
      </div>
      <div class="form-group">
        <label for="admin_page_id">Front-end Admin Panel page (optional, holds <code>[ccdf_logbook_admin]</code>)</label>
        <?php wp_dropdown_pages(array('name' => 'admin_page_id', 'id' => 'admin_page_id', 'selected' => (int) CCDF_Settings::opt('admin_page_id'), 'show_option_none' => '— Use wp-admin —', 'option_none_value' => '0')); ?>
        <small class="muted">Use this if logbook Admins cannot reach the website dashboard (for example when another plugin hides it from non-administrators).</small>
      </div>
      <?php
      $hs_src  = (string) CCDF_Settings::opt('help_source');
      $hs_mid  = (int) CCDF_Settings::opt('help_media_id');
      $hs_url  = CCDF_Settings::help_url();
      $hs_list = get_posts(array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => array_values(CCDF_Settings::help_mimes()), 'numberposts' => 200, 'orderby' => 'date', 'order' => 'DESC'));
      ?>
      <fieldset class="form-group help-doc" style="border:1px solid var(--border);border-radius:8px;padding:12px 14px;">
        <legend style="font-weight:700;padding:0 6px;">❓ Help document</legend>
        <small class="muted" style="display:block;margin-bottom:8px;">A <strong>❓ Help</strong> button in the logbook's top bar opens this document in a new tab (for example the user guide saved as a PDF). The PDF opens in the browser's own viewer. Choose None to hide the button.</small>
        <label class="check"><input type="radio" name="help_source" value="none"<?php checked($hs_src, 'none'); ?>> None (no Help button)</label>
        <label class="check"><input type="radio" name="help_source" value="media"<?php checked($hs_src, 'media'); ?>> A PDF file</label>
        <div style="margin:4px 0 10px 26px;">
          <?php if (current_user_can('upload_files')): ?>
            <label for="help_file" style="font-weight:400;">Upload a new PDF</label>
            <input type="file" id="help_file" name="help_file" accept=".pdf,application/pdf">
          <?php endif; ?>
          <label for="help_media_id" style="font-weight:400;margin-top:6px;display:block;"><?php echo current_user_can('upload_files') ? 'or choose' : 'Choose'; ?> a PDF already on the site</label>
          <select id="help_media_id" name="help_media_id" style="width:auto;max-width:100%;">
            <option value="0">—</option>
            <?php foreach ($hs_list as $hs_a): ?>
              <option value="<?php echo (int) $hs_a->ID; ?>"<?php selected($hs_mid, (int) $hs_a->ID); ?>><?php echo esc_html(get_the_title($hs_a) . ' (' . basename((string) get_attached_file($hs_a->ID)) . ')'); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <label class="check"><input type="radio" name="help_source" value="url"<?php checked($hs_src, 'url'); ?>> A link</label>
        <div style="margin:4px 0 6px 26px;">
          <input type="url" id="help_url" name="help_url" maxlength="500" placeholder="https://" style="width:100%;" value="<?php echo esc_attr((string) CCDF_Settings::opt('help_url')); ?>" aria-label="Help document link">
        </div>
        <?php if ($hs_url !== ''): ?><small class="muted">Current Help document: <a href="<?php echo esc_url($hs_url); ?>" target="_blank" rel="noopener">open it</a></small><?php endif; ?>
      </fieldset>
      <?php
      $at_posts = (array) $wpdb->get_col('SELECT unit_name FROM `' . CCDF_DB::t('post') . '` WHERE is_active = 1 ORDER BY category ASC, sort_order ASC');
      $at_on    = CCDF_Attachments::allowed_posts();
      ?>
      <fieldset class="form-group" style="border:1px solid var(--border);border-radius:8px;padding:12px 14px;">
        <legend style="font-weight:700;padding:0 6px;">📎 Attachments</legend>
        <small class="muted" style="display:block;margin-bottom:8px;">Officers on a checked post can attach photos and PDFs to their log entries. Unchecked posts have no attach box and no Add file button. Files already attached stay visible.</small>
        <div style="display:flex;gap:10px;margin-bottom:6px;"><button type="button" class="btn-secondary btn-small" data-check-all="attach_posts[]">Check all</button><button type="button" class="btn-secondary btn-small" data-check-none="attach_posts[]">Uncheck all</button></div>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:2px 12px;max-height:240px;overflow-y:auto;padding:6px 8px;border:1px solid var(--border);border-radius:6px;">
          <?php foreach ($at_posts as $ap): ?>
            <label class="check" style="font-weight:400;margin:2px 0;"><input type="checkbox" name="attach_posts[]" value="<?php echo esc_attr($ap); ?>"<?php checked($at_on === null || in_array((string) $ap, $at_on, true)); ?>> <?php echo esc_html($ap); ?></label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <fieldset class="form-group" style="border:1px solid var(--border);border-radius:8px;padding:12px 14px;">
        <legend style="font-weight:700;padding:0 6px;">🔄 Updates and staging</legend>
        <label for="update_url" style="font-weight:400;">Update file address (https://)</label>
        <input type="url" id="update_url" name="update_url" maxlength="500" placeholder="https://example.com/ccdf/ccdf-shift-logbook-update.json" value="<?php echo esc_attr((string) CCDF_Settings::opt('update_url')); ?>" style="width:100%;">
        <small class="muted" style="display:block;margin-bottom:8px;">When set, the plugin checks this file twice a day and the Plugins screen offers "Update now" for a newer version, like any other plugin. Each download is checked against its checksum before it is installed. The plugin zip is downloaded from the <strong>same folder</strong> as this file<?php $u_url = (string) CCDF_Settings::opt('update_url'); if ($u_url !== ''): ?> (<code><?php echo esc_html(substr(preg_replace('#[?\#].*$#', '', $u_url), 0, strrpos(preg_replace('#[?\#].*$#', '', $u_url), '/') + 1)); ?></code>)<?php endif; ?>, so put both files there. Leave empty to update by uploading the zip. Install updates under <strong>Plugin update</strong> at the top of this page.</small>
        <span class="field-label">Update channel</span>
        <label class="check"><input type="radio" name="update_channel" value="stable"<?php checked(CCDF_Settings::opt('update_channel') !== 'test'); ?>> Stable &mdash; the live logbook</label>
        <label class="check"><input type="radio" name="update_channel" value="test"<?php checked(CCDF_Settings::opt('update_channel'), 'test'); ?>> Test &mdash; the staging copy (gets new versions first, to try them)</label>
        <label class="check" style="margin-top:8px;"><input type="checkbox" name="is_staging" value="1"<?php checked(CCDF_Settings::is_staging()); ?>> This site is the <strong>staging (test) copy</strong>: show a "TEST COPY" bar on every page and never email backups</label>
      </fieldset>
      <div class="form-group">
        <label class="check"><input type="checkbox" name="delete_on_uninstall" value="1"<?php checked((int) CCDF_Settings::opt('delete_on_uninstall'), 1); ?>> Delete all logbook tables and data when the plugin is deleted (including the modules' settings and the Booking Intake tables)</label>
        <small class="muted">Leave this off to keep every log entry if the plugin is removed. Deactivating never deletes data.</small>
      </div>
      <button type="submit">Save settings</button>
    </form>
  </div>
  <?php endif; // is_admin ?>
  <?php endif; ?>
  </div>
</div>

<button type="button" id="btn-to-top" class="no-print" aria-label="Back to top" style="display:none;">&#8679; Back to Top</button>
</div>
