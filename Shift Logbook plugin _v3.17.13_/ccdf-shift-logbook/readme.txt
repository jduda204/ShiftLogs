=== CCDF Shift Logbook ===
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 3.17.13
License: GPLv2 or later

Electronic unit/shift logbook for the facility, packaged as a WordPress plugin
(replaces the standalone /CCDF/ folder: index.php, api.php, admin_control.php, config.php).

== What it includes ==

* [ccdf_logbook] - officer app: Active Shift Setup, quick actions (Start of Shift header,
  Count form, PREA Rounds, Late Entry, Relieved from Post), Active Post History with
  print/PDF, Facility Overview with CSV export (supervisors and approved outside accounts),
  keep-awake / session keep-alive, Light/Dark/Auto theme.
* RHU ENTRY (RHU post only): red button that opens the RHU placement form (inmate name,
  booking #, cell #, date/time of placement, admission type PH/PC/AC/DC/Other, reason for admission,
  supervisor housing inmate, tentative release date (TBD box or date picker), special medical/psychiatric
  needs). Saved entries show as a table in the history, overview, log search and printouts.
  Which posts count as RHU: filter ccdf_is_rhu_post ($is_rhu, $unit_name).
  RHU entries are always filed under the dedicated RHU log category.
* Log time: read-only for every user. It shows the facility (WordPress) clock and is refreshed
  automatically and by Sync Time; the server stamps each entry with its own clock when saved.
  Event times (Late Entry time of event, Count started/ended, RHU time of placement) stay editable.
* Log categories: every entry is Routine unless a quick-action button sets another. Only
  supervisors and administrators can change the Category list on the entry screen.
  Routine, LATE ENTRY, PREA ROUNDS and RHU are locked.
* Quick actions can be limited to specific posts (Admin Panel > Quick Actions > "Available on
  posts"; none checked = all posts). The built-in RHU ENTRY button is RHU-only.
* Posts can be renamed (Admin Panel > Posts > Edit): existing log entries are renamed with the
  post in one transaction and the change is audited (post_rename).
* Deleting accounts: WordPress Administrators can delete an account (outside or facility) from Admin
  Panel > Users & Roles with Delete. It deletes the WordPress account and the logbook account; a
  logbook record that has log entries is kept hidden so those entries keep the name. Site
  administrators and your own account cannot be deleted there.
* Users deleted in WordPress are deactivated and hidden from Admin Panel > Users (the record is
  kept so their log entries still show who wrote them). Re-registering the same email restores it.
* Each quick-action button has its own color (Admin Panel > Quick Actions > Button color:
  preset swatches or any custom color; text color is picked automatically for contrast).
* Admin Panel - wp-admin > Shift Logbook (and optionally [ccdf_logbook_admin] on a page):
  Shifts, Users & Roles (incl. outside-account approval, rank_field and default access by rank), Posts,
  Post Categories, Log Categories, Quick Actions, Log Search (void/restore, CSV, print),
  Audit Log (CSV, print), Appearance, Settings.
* Modules (Admin Panel > Modules): Booking Intake, Central Control and RHU Roster, each switched
  on or off (see Modules below). Entries the modules write still display as tables when a module is off.
* Help button: Admin Panel > Settings > Help document (a PDF uploaded or chosen from the Media
  Library, or a link). A "Help" button in the top bar and the Admin Panel opens it in a new tab;
  the PDF is sent to open in the browser's own viewer, not as a download. None hides the button.
* A "Time: HHMM Hrs" clock (24-hour facility time, time in bold) at the right of the tab row.
* Connection drops: an entry that cannot reach the server (no network, server down, session ended)
  is kept in that browser with the facility time Submit was pressed and sent automatically, in order,
  when the connection is back ("N waiting to send" button in the top bar). The server keeps that time
  (up to 12 hours old; filter ccdf_offline_max_age) and marks the entry "Saved on the device while
  offline; received ...". Each entry has a unique id, so a retry never creates a duplicate. Entries
  the server rejects are listed under "Not sent" for the officer to re-enter. The page itself must be
  open before the connection drops.
* Backups (Admin Panel > Backups, WordPress Administrators): daily automatic gzip SQL dump of the
  logbook tables to wp-content/uploads/ccdf-backups/ (web access blocked by .htaccess/web.config;
  on nginx block that folder in the server config), keeps the newest N, optional email copy, Back up
  now, download, delete. Restore by importing the .sql.gz in phpMyAdmin. Runs on WP-Cron.
* REST API under /wp-json/ccdf/v1/ (replaces api.php), protected by WordPress nonces.

== Previous Post History ==

A tab next to Active Post History for every officer: the log of the officer's own active post for any
dates (From date, optional To date), any shift card or one, any category or one. The post is fixed to
the active post (the server uses the officer's post, never the request). Archived years are included.
Refresh Overview reloads it; Go to Top / Go to Bottom sit on the right. No print or export.

== Updates, staging and version history ==

* Updates: Admin Panel > Settings > Updates and staging > Update file address. The plugin reads that
  JSON file (made by tools/build-release.sh together with the zip) twice a day; when it lists a newer
  version for this site's channel, the Plugins screen shows "Update now". The downloaded zip must match
  the checksum (sha256) in the file or nothing is installed. "Check the channel now" checks at once.
* Plugin update (Admin Panel > Settings, top card): site administrators and logbook Admins (Super Users)
  can update without the website back end. "Update from a file": select the plugin zip and click
  "Upload and check"; the installed version and the uploaded version (version, file, size, build date,
  checksum and "What's new") are shown side by side. Tick "I have reviewed this update"
  and click Install; a "Update complete" note confirms the change. "Update channel": shows the version
  on this site's channel and installs it the same way (checksum verified). Every upload, install,
  cancel or refusal is in the Audit Log.
* Channels: Stable for the live logbook, Test for the staging copy. Publish a version to "test" first,
  update the staging site and try it, then publish it to "stable" for the live site.
* Staging copy: a copy of the site (your host's staging tool, or a plugin such as WP Staging) with
  "This site is the staging (test) copy" checked: every page shows a TEST COPY bar and backups are
  never emailed from it.
* Version history: the plugin is kept in a git repository (every release since 2.12.1 is tagged, plus
  the old Booking Intake and RHU Roster add-ons on their own branches), so any change can be traced or
  rolled back exactly.

== Attachments ==

Photos (JPG, PNG, GIF, WebP) and PDFs can be attached to a log entry: up to 5 files, 10 MB each (or the
server's upload limit if lower), when the entry is saved, or afterwards with "Add file" (the author
within an hour of saving, or a supervisor at any time; not on voided or archived entries). Files are
stored in wp-content/uploads/ccdf-attachments/ under random names with web access blocked, and open
only for signed-in logbook users. They show in post history, the Facility Overview and Log Search, and
every upload is in the Audit Log. Include that folder in the host's file backups (the logbook's own
backups hold the database only). An entry kept on the device while offline cannot carry files.

== Archive of old years ==

Admin Panel > Backups > Archive old years moves a finished year's entries (except RHU entries, which the
RHU Roster needs) into an archive table, and back. Archived entries are never deleted: Log Search and the
Facility Overview still find them when the dates searched reach that year (marked Archived, read only),
and they are in every backup. Searches by post, category and officer use new database indexes.

== Default logbook access by rank ==

Admin Panel > Users & Roles lists the ranks of the rank_field profile field (User Registration &
Membership) with a default logbook access for each: Officer, Supervisor, Admin (set by WordPress
Administrators) or Read-Only. A new account gets its rank's default when it enrolls, as soon as its
rank is known (also when the registration form saves the rank a moment after the account is
created). After that, access is changed per person in the users table; changing a default does not
change existing accounts unless "Save and apply to existing accounts" is clicked (WordPress
Administrators and your own account are never changed). The Civilian rank is always read-only.
Every change is in the audit log.

== Tab order ==

Admin Panel > Appearance > Tab order (site administrators) sets the order of the tabs across the top of the
Shift Log (▲ ▼, top = leftmost). Each person still sees only the tabs they have access to, and Shift Log Entry
still opens first. Module tabs (📄 End of Shift Report) appear in the list when their module is on.

== Logbook Admin = website role Super User ==

* The logbook role Admin and the website role Super User (super_user) are the same thing, both ways:
  choosing Admin in Users & Roles gives the Super User role, and giving someone Super User on the
  website makes them a logbook Admin. Taking either away takes away the other (they become Supervisor).
  The plugin does not create the Super User role; if the website has none, Admin stays logbook-only.
* Admins (Super Users) never see the website back end: every wp-admin page, including the profile page,
  sends them to the Admin Panel page (or the logbook) and the admin bar is hidden. Passwords are
  changed with the "Lost your password?" link on the sign-in page.
* Set Settings > Admin Panel page so Admins have a front-end Admin Panel to go to.
* Admins (Super Users) have every section of the Admin Panel and every setting, the same as site administrators.
  Only site administrators can give the logbook role Admin, change or delete a site administrator's account,
  or delete website accounts.
* Saving to the logbook works for a signed-in person even when another plugin restricts the REST API to
  certain users: the logbook's own routes (ccdf/v1) accept a request with a valid sign-in cookie and page nonce.

== Modules ==

Booking Intake, Central Control, RHU Roster and Shift Report are built into the plugin. Admin Panel > Modules
(site administrators and logbook Admins) turns each one on or off. A module that is off does not load at all:
its buttons, pop-ups, page and settings section disappear. Its settings and data are kept (same
option and table names as the old separate plugins), so turning it back on brings everything back.
A new site starts with all modules off; a site upgraded from the separate plugins starts with the
modules it was already using turned on. A page holding the shortcode of a module that is off shows
a short "turned off" note.

== Moving from the separate Booking Intake and RHU Roster plugins ==

1. Back up (Admin Panel > Backups, plus a host or database backup if available).
2. Admin Panel > Settings: make sure "Delete all logbook tables and data" is off.
3. Plugins: deactivate CCDF Booking Intake and CCDF RHU Roster.
4. Upload this plugin (it replaces CCDF Shift Logbook; choose "Replace current with uploaded").
5. Admin Panel > Modules: check the modules you use are on. Every setting, intake row, cell,
   count time and roster entry carries over.
6. Delete the old CCDF Booking Intake and CCDF RHU Roster plugins (deleting them never touches
   the data). While either old plugin is still active, its module keeps running from the old
   plugin and the WordPress dashboard shows a reminder to deactivate it.

== Moving from the standalone /CCDF/ folder ==

1. Back up the database (the sl_* tables at minimum).
2. Plugins > Add New > Upload Plugin > choose ccdf-shift-logbook.zip > Activate.
   The plugin uses the existing sl_* tables as they are: every log entry, user, setting
   and audit row is kept. Missing columns are added automatically; nothing is dropped.
3. Rename the old folder (e.g. CCDF -> CCDF_old) so it no longer answers at /CCDF/.
4. Pages > Add New, title "CCDF", content: [ccdf_logbook]. Publish. The logbook is now at
   /ccdf/ (same address as before). Officers' saved shift setups carry over.
5. Open the logbook once as an administrator, then Admin Panel > Settings to check the
   facility name, email domain and display mode.
6. Optional: if logbook Admins (non-WordPress-administrators) cannot open wp-admin, create
   a page with [ccdf_logbook_admin] and select it in Settings.
7. When everything checks out, delete CCDF_old.

== Notes ==

* Site header / footer: Admin Panel > Settings has "Show the site header and menu" and
  "Show the site footer" for the full-window display. Any page can override them:
  [ccdf_logbook header="yes" footer="no"] (also works on [ccdf_logbook_admin]).
  Works with block themes (header/footer template parts) and classic themes
  (header.php/footer.php). Printouts never include them.
* Page builders (Elementor, Beaver Builder, Divi, Bricks, Oxygen, WPBakery): while a builder
  is editing/previewing, and on pages whose layout is built with one, the logbook renders inside
  the theme template (builders need the_content()). For a full-window look on an Elementor
  page, choose the "Elementor Canvas" or "Elementor Full Width" page template.
* Pages holding the shortcodes are never page-cached (DONOTCACHEPAGE + no-cache headers).
  If a caching/CDN layer ignores those, exclude the logbook page and /wp-json/ccdf/.
* Table prefix: define('CCDF_TABLE_PREFIX', 'sl_'); in wp-config.php to change it.
* Behind Cloudflare/a proxy: define('CCDF_CLIENT_IP_HEADER', 'HTTP_CF_CONNECTING_IP');
  so the audit log records real client IPs.
* Deleting the plugin keeps all data unless Settings > "Delete all logbook tables and data"
  is checked (that also removes the modules' settings and the Booking Intake tables).
  Deactivating, or turning a module off, never deletes data.
* Filters: ccdf_count_labels (count fields per post), ccdf_rank_options.
  Action: ccdf_log_inserted ($id, $unit, $category).
* Add-on hooks: ccdf_app_quick_buttons, ccdf_app_entry_fields, ccdf_app_after_entry (markup on the
  Shift Log Entry screen), ccdf_app_enqueue (scripts; also add the handles to the ccdf_standalone_styles / ccdf_standalone_scripts filters; depend on 'ccdf-app', which exposes
  window.CCDF_APP with registerExtension() and ccdf:setup / ccdf:tab / ccdf:saved events) and the
  filter ccdf_insert_log_block (null | WP_Error | array('block' => ..., 'category' => ...)).
  Add-on pages: filter ccdf_page_shortcodes (shortcode tags that get the login / no-cache /
  full-window treatment) and CCDF_Frontend::slot() for wpautop-safe output.
  Filter ccdf_admin_sections: add-on settings sections in the Admin Panel (label, render, save,
  lb_admin); WordPress Administrators only unless lb_admin is true.
  Filter ccdf_log_block_titles: titles of add-on log entries (first line) whose "Label: value" lines
  display as a table in the history, overview and Log Search. Filter ccdf_log_block_styles
  (title => 'red' | 'yellow') gives such a header an alert color; all other headers are gray.

== Module: Booking Intake ==

= The INTAKE block =

One row per person in intake:
* LAST NAME, FIRST NAME and INMATE NUMBER (number optional, it can be added later) - each can be
  corrected with its pencil.
* Time in System - the facility (server) clock when the person was added, plus a running total
  (e.g. 2h 15m). It cannot be changed.
* INMATE TYPE - CCSO, Marshal, ICE or Other. For Marshal inmates CCSO Prints does not apply: the box
  is greyed out (and cleared if the type is changed to Marshal).
* Sex - M (Male), F (Female) or T (Other or Transgender; turns the row purple).
* Light / Dark / Auto selector at the top, the same one (and the same saved choice) as the shift log page.
* Check boxes - by default Juvenile (pink), CCSO Prints, Medical, Booked, Scanned, Ready for Release
  (green) and Ready for Housing (blue). Administrators can add, rename, remove, hide and arrange them
  in any order, give any of them a row color, and choose who may check each one: anyone who uses the
  intake board, or supervisors (logbook Supervisor/Admin role and WordPress Administrators).
  Boxes in the same "either/or group" can't both be checked: Ready for Release and Ready for
  Housing are either/or by default (checking one unchecks the other, and both are logged).
* Time alerts: adults turn yellow at 7 hours and red at 8 hours or more; juveniles turn yellow at 5
  hours and red at 6 hours or more (the row also shows a warning tag). Priority: red, yellow, checked
  colored boxes (the right-most one wins), purple (T), juvenile. All colors and hours are set in the
  Admin Panel; a color legend shows under the board.
* Sort buttons at the bottom: "Group by color - longest time first" (red, yellow, each row color, ...)
  and "Longest time first". The sorted order is saved for every station. Go to End / Go to Top buttons.
* Text on colored rows is black on light colors and white on dark colors.
* Drag a row by its handle to change the order (mouse or touch). The order is shared by every station.
* Clear - removes the person from the board with an outcome (Released, Transferred, Housed, Entered in
  error, Other) and remarks.

The board refreshes every 15 seconds so several booking stations stay in step. Print gives a
landscape sheet with the date and time; if the check boxes do not fit across, the table is shrunk to fit the page width.

= Fitting the window =

Every column fits the open window without side scrolling: the table is compact, Last Name and First Name are never wrapped or made narrower than the name in them, spare width goes to the name and check-box columns, and on narrow windows the board tightens itself in steps (smaller text, padding and dropdowns) only as much as needed. Time in System shows mm/dd/yy hhmm; log entries keep the full year.

= Column widths =

Admin Panel > Booking Intake > Column widths on the board: a width in pixels for Cell, Last Name, First Name, Inmate Number, Inmate Type, Time In System, Sex, each check-box column and Clear from Board (empty = automatic). Last Name and First Name never get narrower than the name in them. The last column is headed "Clear from Board".

= Cell =

The first column on the board is Cell. Its choices come from the Cells list in Admin Panel > Booking Intake (stored in its own table, {prefix}booking_cells), edited like the check boxes: add, remove, rename, drag or arrow to reorder, a color (shades the cell's box on the board), Default (already selected when someone is added) and Show (hide without removing). A person's cell is saved with their record; renaming a cell renames it for everyone assigned to it, and a removed cell keeps its name on people already assigned to it. Every change is written to the Booking log, Cell is shown first in every Booking Intake log entry, and it fills the watch log's Assigned Cell.

If this site's database will not let the plugin create or change the cells table, the cell list is kept with the Booking Intake settings instead (it works the same), and the Cells section says where the list is saved and why.

If a database update cannot finish (for example the database user is not allowed to change tables), Admin Panel > Booking Intake shows the database's own error and the module retries every 10 minutes.

= Same person twice =

Adding a person (board or + pop-up), or correcting a name or inmate number, is checked against everyone on the board: the same last name, first name and inmate number is refused (hard stop); the same last and first name only shows a "Possible duplicate" warning listing the match, and the officer must confirm before it is saved. Case and extra spaces are ignored; a blank inmate number never counts as a match.

= Which posts see the buttons =

Admin Panel > Booking Intake has three post lists: "Posts with the 📋 BOOKING INTAKE board" (the button that opens the full board, and access to it), "Posts with the 📋 BOOKING INTAKE board — view only" (a 📋 BOOKING INTAKE (VIEW ONLY) button: the same board, read-only - see, refresh and print, no adding, changing, reordering or clearing, no watch log or security check pop-ups; a post with full access keeps it) and "Posts with the ➕ BOOKING INTAKE pop-up button". Posts with the pop-up get a ➕ BOOKING INTAKE button on the Shift Log Entry screen. It opens a pop-up with the same fields as adding a person on the intake board (Cell with the default cell, Last Name, First Name, Inmate Number, Inmate Type, Sex); the person is added to the board and written to the Booking log.

= Opening the board =

The BOOKING INTAKE button on the Shift Log Entry screen opens the board in a new tab (default), a new window, or the same tab (Admin Panel setting). Clicking the button again returns to the same board tab or window.

= Booking watch log alert =

When someone has been in booking 8 hours or more (setting), every open intake board shows a pop-up with an alarm sound: "Booking Watch Log Required". It repeats every few minutes (setting) until an officer clicks "Watch log started", which is saved on the row and written to the Booking shift log (BOOKING WATCH LOG STARTED, red header). The row shows "Watch log needed" until then, and who started it after.

Browsers only play sound after the page has been clicked once; the toolbar shows "Tap to enable alert sound" until then.

The Booking Watch Log form can be a PDF uploaded in Admin Panel > Booking Intake (kept in the Media Library), a PDF already in the Media Library, or a link to another location. The plugin includes the facility's Booking Watch Log (the default). A fillable PDF stored on this site is printed filled in for each person (Inmate Name, Inmate Number, Start Date) from the pop-up's "Print watch log" button or the printer button next to the row's watch log note. Other PDFs and links print blank. pdf-lib 1.17.1 (MIT) fills the form in the browser.

= Security check reminders =

Once the watch log is started for a person, every open intake board shows a "Security Check Due" pop-up with that person's name and inmate number, the reminder text (default: "According to FMJS, the inmate check must be conducted every 15 minutes at random intervals.") and an alarm sound. The time is chosen at random by the server, 11 to 15 minutes (settings) after the last check, so every station reminds at the same moment. "Check completed" records who checked and when and picks the next random time; the reminder then clears on every station. If nobody answers, the sound repeats every minute, and once the longest interval has passed the pop-up turns red: "Security Check OVERDUE". Each completed check can also be written to the Booking shift log (BOOKING WATCH CHECK; off by default).

= Data =

Rows are kept in the module's own table ({prefix}booking_intake; cleared rows stay there with their
outcome). Every addition, change and clearing is ALSO written to the shift log of the Booking post
(category "BOOKING INTAKE" by default) as BOOKING INTAKE ADDED / UPDATE / CLEARED entries, which the
logbook shows as tables in the post history, Facility Overview and Log Search. Reordering rows is not
logged. Each change and its log entry are saved together or not at all. When a change is logged
while the person is over the time limit, the log entry header is red ("... - OVER TIME LIMIT"); in
the warning time it is yellow ("... - TIME WARNING"); otherwise gray.

= Admin panel =

Admin Panel > Booking Intake (WordPress Administrators only; also reachable from the "Booking Intake" link under Shift Logbook in the WordPress menu): intake page,
Booking post (where changes are logged), posts with booking access (which posts show the BOOKING INTAKE button), log category, check-box columns, and the Ready for Release options.

= Setup =

1. Admin Panel > Modules: turn on Booking Intake.
2. Pages > Add New: title "Booking Intake", content [ccdf_booking_intake]. Publish.
3. Admin Panel > Booking Intake: check the page, the Booking post and which posts see the 📋 and ➕ buttons.

== Module: Central Control ==

Central Control works on the Shift Log; it has no page of its own (Admin Panel > Central Control holds the settings).

Count times are set in 24-hour time, as many as needed. STOP MOVEMENT is called a set number of minutes (default 15) before each count: officers working a Central Control post get a pop-up with adjustable text on their Shift Log and an alarm of about 5 seconds that repeats every 20 seconds until "Dismiss" is clicked. At count time a COUNT TIME pop-up with adjustable text and a two-tone alarm (repeating every 15 seconds) appears. It has two buttons: "Silence Alarm" stops the sound and keeps the pop-up on screen; "Dismiss" closes it (and stops the sound). The first dismissal of each STOP MOVEMENT and COUNT TIME is written once to the Central Control post's log (setting).

Central Control posts also get a 🧱 FENCE CHECK STARTED button. It asks for the Officer Inside Perimeter and the Officer Outside Perimeter (both required) and writes them to the log with the start time. Fence check entries use the Routine category unless another is chosen in Admin Panel > Central Control. The button then becomes ✅ FENCE CHECK COMPLETED; pressing it writes the finish time and duration to the log and turns it back. The state is shared by every Central Control station (updated within 30 seconds) and survives page reloads; a check left open more than 24 hours is dropped.

== Module: Shift Report ==

The End of Shift Report (paper form rev. 9/17/2025) built on the Shift Log.

* Admin Panel > Modules: turn on Shift Report. Admin Panel > Shift Report (site administrators and logbook
  Admins):
  - Who can use it: by rank only (the rank_field on the user's profile). Site administrators always can (to set
    it up and test it); read-only accounts never.
  - Email Report recipients (one address per line).
  - Form title and revision, and the lines on the form: count lines (with "In TOTAL"), Housing Rounds locations
    and Areas of Responsibility (each with default notes that show in its Notes and can be changed on the form),
    Tool/Equipment Verifications and Metal Detectors. Each list: add, rename, Show on/off,
    drag or arrows to order, Remove.
* The 📄 End of Shift Report tab: the shift card comes from the user's shift (the card chosen on the Shift Log setup
  screen). The date is always the date the shift started: a day card (0600-1800) uses today's date; a night card
  (1800-0600) uses the previous day's date from midnight until 30 minutes after it ends (the 1800-0600 shift that
  ends 12/16 is the 12/15 shift).
* The Shift Supervisor printed name on the form is the rank and name of the person signed in.
* Stages, each a tab with Submit and Reset: Beginning Count, Housing Rounds, Areas of Responsibility, Fence Check,
  Count Monitoring, Ending Count, Booking Numbers, Notes & Sign-off. Tool/Equipment and Metal Detector checks print
  as Y or N.
* Beginning Count / Ending Count: one box per count line (renamable in the settings) and a Total Inmates box under
  them that adds up as you type (lines with "In TOTAL"). Lines set to "Blank = 0" (USMS, OTHER, JUVENILES by
  default) show a gray 0 and count as 0 when left blank; the others (CITRUS) must be typed.
* Booking Numbers: Intakes, Releases, Intakes not completed within 8 hours and Inmates Housed in Booking over 8
  hours (with reasons). Totals Match checks Beginning Count Total Inmates + Intakes = Ending Count Total Inmates +
  Releases: green YES or red NO. When it is NO, a reason for the difference is required. Totals Match is for the
  supervisors and assigned staff on screen only: it is not printed on the report, not in the PDF or email, and not
  written to the shift log.
* Reset on a tab clears only that tab for the shift. 🗑️ Reset Entire Report (top of the End of Shift Report tab)
  clears every tab except Fence Check, after a confirmation, for everyone using it.
* Fence Check: 🔄 Reset and Retrieve from Central Control reads the shift's fence checks again (and clears a chosen
  check or a "no fence check" reason). 🚫 No Fence Check Conducted opens a required reason box; the form then prints
  "NO FENCE CHECK CONDUCTED" with the reason. The report cannot be printed, downloaded or emailed until the Fence
  Check has either times from Central Control or that reason.
* Count Monitoring: the number of counts monitored is set in the settings (default 2); each has a Count Time and
  Count Observed By.
* Fence Check is filled in from Central Control's FENCE CHECK STARTED / COMPLETED entries logged during the shift
  (Officer Inside Perimeter = INNER PERIMETER, Officer Outside Perimeter = OUTER PERIMETER); the latest check is
  used unless another is chosen.
* The form always fills exactly one letter page, on screen, printed and as a PDF: the notes box takes the room that
  is left; when the content runs long, the rows above get shorter. The notes always print at 8.5 pt (fixed); a gauge
  under the notes box shows how many lines are used of the lines the box holds, and notes that do not fit cannot be
  submitted. In COUNT and BOOKING, INTAKES / RELEASES, then "Intakes not completed within 8 hours" and "Inmates Housed in
  Booking over 8 hours" with their reasons, move up beside the counts under Count Monitoring as far as there are free
  rows there, leaving more room for the notes. The Shift Supervisor
  printed name sits on the line above "SHIFT SUPERVISOR Printed Name"; the ADO lines and signatures are completed by hand.
* Report Form: the filled report with 🖨️ Print, ⬇️ Download PDF and ✉️ Email Report. The email goes to the
  recipients set in the settings, from the signed-in user (From and Reply-To), with the PDF attached. If the mail
  server refuses to send "from" other addresses, set up an SMTP plugin that allows it.
* One report per shift (date + card), shared by everyone using it on that shift. Everything entered clears
  automatically 30 minutes after the shift ends (on the next request and by an hourly clean-up). Nothing is
  written to the shift log; print, download or email the report before it clears.

== Module: Forms ==

* Turn on 📑 Forms in Admin Panel > Modules.
* Admin Panel > 📑 Forms (site administrators and logbook Admins), top to bottom: ➕ Add a form, the forms index,
  the sections, who forms can be emailed to:
  - 🗂️ Sections of the forms index (starts with Shift, Supervisor, Central Control): add, rename, Show on/off,
    remove; 🔤 Sort A–Z, then drag ⠿ or ▲ ▼ to fine-tune, and 💾 Save sections.
  - ➕ Add a form: choose the form's fillable PDF. The browser reads its fields (text, several-line text,
    dropdowns, check boxes, dates, times, fixed values) and the Clear / Save / Print / Spell Check buttons are left
    out. Title and form number are guessed from the file name ("05-01c_Incident_Statement.pdf" = 5-1C Incident
    Statement).
  - On the form's page: title, number, description, "In the forms index", Sections (one or more; none = Other),
    who can use it (everyone with full access, or chosen ranks), and the fields (label, type, dropdown choices,
    fill in automatically, default, required, show, order, 🗑️ delete). Dropdown choices are a list: ✏️ Edit choices to
    add (➕), change, order (▲ ▼) or remove (✖) them. When a PDF is read, hidden fields, zero-size helper fields and
    fields that are not on a page are left out, and the boxes are placed by the page's visible area (crop box), so they
    line up with the form. Fill in automatically includes "Name and Rank" and
    "User (Employee #)": it fills in the user's website username, which is their Employee Number (shown in Users &
    Roles); fields named Employee # / Employee Number are set to it automatically when a form is added. Dates print
    as mm/dd/yyyy. Under the fields: 💾 Save form and 👁️ Preview (what prints before anyone types, also before
    saving). 🔁 Replace the PDF, 🗑️ Delete.
  - The forms list in the Admin Panel sorts by clicking a column heading (again to reverse), and each form has
    ✏️ Edit, ⏸ Deactivate (out of the forms index but kept; ▶ Activate puts it back) and 🗑️ Delete.
  - ✉️ Who forms can be emailed to: the ranks whose people can be chosen in ✉️ Email (A/S, S/S and SCO).
* The 📑 Forms tab on the Shift Log: search, 🔃 Sort (Title A–Z, Title Z–A or Form number; remembered), section
  buttons, and the forms under their section headings (a form can be under several sections; forms in none are
  under Other, last). Sections can have subsections (e.g. Supervisor › Admin, Supervisor › Transport): in Admin Panel >
  📑 Forms > Sections, drag a section's ⠿ under another section and to the right (or ⇥) to indent it as a
  subsection, to the left (or ⇤) to make it a section again; a section is dragged with its subsections; a section shows its own forms and then each subsection, with buttons
  to show one subsection. One section is shown at a time: ☆ Make this my default section (kept on the user's
  account) picks the one that opens first. "All sections" is shown only to the ranks chosen under "Who sees All
  sections" (off by default, administrators too). A new form is shown in the Forms tab to everyone with full access
  by default; the "Shown in the Forms tab" switch (forms list and the form's page) hides it.
  - Fields with the same PDF name are one field, as in Adobe Acrobat: typing in one fills the others at once (☰ As a
    list shows it once).
  - 📄 On the form: the boxes to fill sit on the form itself; ☰ As a list: one field under another (phones start
    here). The choice is remembered.
  - 👁️ Live preview: the filled form, redrawn as the user types, under the fields at full width (in both views).
  - 📄 Continuation page (check "📄 Continuation page" on the form's page to open its settings box; hidden otherwise;
    unchecking it and saving removes the continuation page) (set per form, e.g. the 5-1C → "5-1C Page 2"): add the continuation sheet as its own form
    (it is not listed in the Forms tab once chosen as a continuation page) and choose it on the form's page with the box
    that continues. That box keeps its size and print size; it never shrinks or scrolls. When it is full, the user is
    offered "➕ Open 5-1C Page 2": the writing carries on in the same box on the next page, and the fields with the same
    name as on page 1 are copied from page 1 (locked; change them on page 1). Page 3, 4 … are more copies of the sheet.
    Print, Download and Email include every page. "Characters that fit" (e.g. 1834) sets where the writing stops on
    the form and on the continuation page (at the end of a word); blank = as many as fit at the box's print size. The
    box on the continuation page is always written from its top line, even if the PDF made it a one-line field. "Box on
    the continuation page that the writing carries on in" picks that box (automatic: the same PDF name, else the
    largest writing box there).
  - ➕ Add page (forms without a continuation page): when a several-lines box is full, a button offers a continuation page. The rest of the text
    prints on "<form number> <title> - Page 2" (and more pages if needed), and the box ends with "(continued on
    page 2)". ✖ Remove page takes it off. The choice is kept with the draft.
  - The draft is kept on the user's account while they type (any PC), until 🗑️ Clear and start again or 7 days
    without changes.
  - 🖨️ Print and the previews are drawn by the logbook (PDF.js), so they work also where the browser's PDF viewer is
    turned off. ⬇️ Download PDF opens a Save As window (Chrome, Edge). ✉️ Email to one A/S, S/S or SCO, from the
    user's account email. Required fields are checked first.
* Filled forms are NOT kept on the site; only the drafts (7 days at most). The Audit Log notes who printed,
  downloaded or emailed which form (not the answers).
* Blank form PDFs are kept in wp-content/uploads/ccdf-forms/ (blocked from direct access).
* Only fillable PDFs for now (make a flat PDF fillable in Adobe Acrobat > Prepare Form first).
* Includes PDF.js 3.11.174 (Mozilla, Apache License 2.0) in modules/forms/assets/vendor/pdfjs/.

== Module: RHU Roster ==

= What it does =

* Roster page: put the shortcode [ccdf_rhu_roster] on a page. Like the logbook page it requires a
  login, is never cached and opens full-window (site header/footer per the logbook Settings, or
  [ccdf_rhu_roster header="yes" footer="no"]).
* Columns: Cell, Inmate Name, Booking #, Date of Initial Placement, Days in RHU (the placement day counts as day 1; counted from the
  date of placement), Reason for Placement, Status
  (the Admission Type checked on the RHU ENTRY: PH, PC, AC, DC, Other), EOS Date (TBD or a
  date; starts as the RHU ENTRY's Tentative Release Date), Recommendation for Review and Outcome of Review (each shows
  "Release  Retain" to be circled by hand on the printout). Filter, print.
* Print Roster: landscape (letter), the facility date and time of printing at the top, and four
  signature lines at the end (titles set in Shift Logbook > RHU Roster; default RHU Officer,
  RHU Supervisor, Shift Supervisor, Chief of Security).
* Supervisors (logbook Supervisor or Admin role) and WordPress Administrators can Edit a record (inmate name, cell, admission type (Status), reason, EOS date (TBD or a
  date), special needs; a reason for the change is required) and Release
  an inmate (date/time, released to, authorized by, reason for release - required, remarks).
* Shift Log Entry screen: the only addition is an "RHU ROSTER" button, shown on the RHU post, that
  opens the roster page.
* The number of inmates on the roster is shown next to the RHU Roster title.
* Sort by Cell # (the order of the RHU cell list) or Inmate Name (A-Z): the Sort by list, or click the Cell or
  Inmate Name column heading. The choice is remembered on that computer and used for printing too.
* RHU Cells (Admin Panel > RHU Roster): the list of RHU cells / locations, with Color, Default, Show,
  drag (or arrows) to set the order, and Remove. When the list has cells, Cell # on the RHU ENTRY form
  and in the roster's Edit window is a dropdown of the shown cells, the default cell is picked when an
  RHU ENTRY starts, the roster is sorted in list order and each cell is shaded with its color. Entries
  already in the log keep the cell they were saved with. With no cells listed, Cell # stays a free-text box.
* One inmate per cell: a cell assigned to someone on the roster is left out of both dropdowns (and refused by
  the server) until that inmate is moved to another cell or released.
* Temporary locations: up to 4 cells can be marked Temporary (e.g. Shower 1-4). Moving an inmate to one fills in
  the Reason for Change as "Temporary Assignment" (moving back fills in "Returned from Temporary Assignment"),
  and the inmate's own cell is kept for them as the Home Cell (shown under the cell on the roster) until they
  move to a regular cell.
* Reason for Change (roster Edit window) is a dropdown. Its choices are set in Admin Panel > RHU Roster >
  Reasons for Change: add, rename, Active on/off, drag or arrows to order, Delete. "Other" is always last and
  opens a box for free text (saved as "Other - <text>"). Temporary moves fill in their own reason and lock the dropdown.

= Data =

The roster uses only the shift log. It is worked out from the RHU entries in the log:
RHU ENTRY adds an inmate (by booking #), RHU ROSTER UPDATE changes the record, RHU RELEASE removes
the inmate. Edits and releases made on the roster page are written to the shift log as new RHU
entries that always include the inmate's Admission Type and Reason for Admission
entries (on the inmate's RHU post, current shift card), so the log shows who changed what, when
and why. Voiding an entry in Log Search undoes it on the roster. 

The module keeps no table of its own; it can be turned off at any time and the log is untouched. Its settings are the roster page, the printed signature lines, the posts with roster access, the RHU cell list and the Reasons for Change.

= Setup =

1. Admin Panel > Modules: turn on RHU Roster.
2. Pages > Add New: title "RHU Roster", content [ccdf_rhu_roster]. Publish.
3. Admin Panel > RHU Roster (site administrators and logbook Admins): select the page, set the signature lines and list the RHU cells.

= Who can do what =

* View: every facility logbook account (not view-only outside accounts).
* Edit and release: logbook Supervisors and Admins, and WordPress Administrators.

== Changelog ==

= 3.17.13 =
* Forms: fields with the same PDF name are one field, as in Adobe Acrobat: typing in one fills the others at once (listed once in ☰ As a list).
* Forms setup: the Choices column shows only for Dropdown fields (the choices list showed on every row).

= 3.17.12 =
* Forms tab: "All sections" is off by default for everyone, administrators too, until chosen under "Who sees All sections".
* Forms: a new form is shown in the Forms tab by default (to everyone with full access); a "Shown in the Forms tab" switch in the forms list and on the form's page hides it.
* Forms sections: drag ⠿ to order; drag to the right under a section to make a subsection (or ⇥ / ⇤); a section moves with its subsections; Sort A–Z keeps subsections under their section.

= 3.17.11 =
* Forms: reading a PDF leaves out hidden fields, zero-size helper fields and fields not on a page; boxes on screen are placed where the PDF draws them (crop box and page rotation), so they line up.
* Forms: 🗑️ Delete for each field on the form's page; dropdown choices are a real list (✏️ Edit choices: add, change, order, remove).
* Forms: "📄 Continuation page" is a checkbox; its settings open in a box when checked (hidden otherwise).
* Forms tab: subsections (e.g. Supervisor › Admin, Supervisor › Transport); one section at a time with ☆ Make this my default section; "All sections" only for the ranks chosen (off by default; administrators always). Form numbers are brighter in dark mode.
* End of Shift Report: "Beginning Count" on one line; Count Monitoring rows on one line; INTAKES / RELEASES and the 8-hour lines move up under Count Monitoring when there is room; the notes always print at 8.5 pt, with a gauge of lines used and notes that do not fit cannot be submitted.

= 3.17.10 =
* Forms: a box whose only "lines" are its own top and bottom borders (e.g. Narrative Continued on the 5-1C continuation sheet) is written from its top line, on screen and in print (it was centred).
* Forms: a one-line field drawn as a tall box is written like a box of several lines, from the top.
* Forms (continuation page): a blank "Characters that fit" on the continuation page means as many as fit there (it no longer copies the form's own count).
* Forms: empty date fields show nothing; "mm/dd/yyyy" appears only while choosing a date.

= 3.17.9 =
* Forms (continuation page): new setting "Box on the continuation page that the writing carries on in". Automatic: the box with the same PDF name, else the largest writing box on that page, including a tall one-line field (such as "Narrative Continued"). The box is always shown and printed from its top line.

= 3.17.8 =
* Forms (continuation page): "Characters that fit" for the box on the form and on the continuation page (e.g. 1834). The writing stops there, at the end of a word, and carries on on the next page.
* Forms: the box on the continuation page is always written from its top line (on screen and in print), also when the PDF made it a one-line field.

= 3.17.7 =
* Forms (continuation page): the writing box never overflows or scrolls on screen; it counts as full when the text fills it on screen or in print, whichever comes first. Typing at the end of a full box stops (nothing is jumbled); pasted text that does not fit waits for the next page.
* Forms: "⚠️ The box … is full" with ➕ Open … (page 2) appears right under page 1 (and under each later page).
* Forms: opening page 2 scrolls to the top of page 2 with the cursor in its box; the writing starts on its first line. In ☰ As a list the box grows instead of scrolling.

= 3.17.6 =
* Forms: 📄 Continuation page. A form (e.g. the 5-1C) can continue on another form (e.g. "5-1C Page 2"). Its writing box keeps its size and print size (it never shrinks or scrolls); when it is full, the user is offered the next page, where the writing carries on and the fields with the same name are copied from page 1 (locked). Page 3, 4 … as needed. Print, Download and Email include every page.
* Forms: a form chosen as a continuation page is not listed in the Forms tab by itself; users can open it from its form even when it is deactivated.

= 3.17.5 =
* Forms: ➕ Add page. When a several-lines box is full, the rest of the text goes on a continuation page ("5-1C Incident Statement - Page 2"); the box ends with "(continued on page 2)". ✖ Remove page takes it off; kept with the draft.
* Forms: in ☰ As a list, the 👁️ Live preview is under the fields at full width (as in 📄 On the form).
* Forms: 💾 Save form / 👁️ Preview (and the Sections buttons) can no longer be hidden by other styles on the page.
* Forms settings: ➕ Add a form is at the top, then the forms index, sections and email ranks.
* Updates: the plugin zip is downloaded from the same folder as the update file set in Settings > Updates and staging; a failed download shows the address it tried.

= 3.17.4 =
* Forms: the fill-in-automatically choice for the Employee Number is now "User (Employee #)".
* Forms: "Name of the user" is no longer offered; forms that used it now fill in Name and Rank.
* Forms: every date prints as mm/dd/yyyy (also on forms added before).
* Forms: the bar at the top of a form's page is removed; 💾 Save form and 👁️ Preview are under the fields.

= 3.17.3 =
* Fix: saving a log entry (and everything else in the logbook) no longer fails with "The REST API has been restricted to authenticated users" when another plugin restricts the REST API. The logbook's own routes accept a signed-in person with a valid page nonce; other routes and signed-out visitors stay restricted.
* Logbook Admins (Super Users) now have every section and setting of the Admin Panel: Shifts, Posts, Post and Log Categories, Backups, Modules, Booking Intake, Central Control, RHU Roster, Appearance and all of Settings. Only site administrators can give the logbook role Admin, change a site administrator's account or delete website accounts.

= 3.17.2 =
* Forms (Admin Panel): each form in the list has ⏸ Deactivate / ▶ Activate and 🗑️ Delete next to ✏️ Edit, and the list sorts by clicking a column heading.
* Forms tab: 🔃 Sort by Title A–Z, Title Z–A or Form number (remembered on the computer).
* Fill in automatically: "Rank and name of the user" is now "Name and Rank", and "Employee number of the user" is now "User".
* A form's page has a bar at the top that stays in view with 💾 Save form and 👁️ Preview, so they no longer sit only at the bottom of a long list of fields.

= 3.17.1 =
* Users & Roles shows each person's website username as their Employee # (username).
* Forms: "Employee number of the user" (the website username) can be filled in automatically; Employee # / Employee Number fields get it when a form is added.

= 3.17.0 =
* Forms: sections for the forms index (Shift, Supervisor, Central Control ...), editable with Sort A–Z and ▲ ▼; each form in one or more sections; forms alphabetical by title.
* Forms: fill in on the form itself (📄 On the form) or as a list; 👁️ Live preview that changes as you type; 👁️ Preview on the form's Admin Panel page.
* Forms: Print and previews drawn by the logbook, so they work where the browser's PDF viewer is off.
* End of Shift Report: notes limited to 2,300 characters so the one-page report stays readable, with a gauge showing the print size as you type.

= 3.16.1 =
* End of Shift Report: Totals Match is shown on screen only (for the supervisors and assigned staff); it is no longer printed on the report, in the PDF or in the email.

= 3.16.0 =
* Forms: drafts kept on the user's account until cleared (7 days at most), so a form left half-done is still there after logging back in; 🗑️ Clear and start again.
* Forms: filled forms are no longer kept on the site (the 3.15.0 filled copies are removed); 🖨️ Print, ⬇️ Download with a Save As window, and ✉️ Email to an A/S, S/S or SCO chosen from the shift log users (ranks set in Admin Panel > 📑 Forms).

= 3.15.0 =
* New module 📑 Forms: add fillable PDF forms in the Admin Panel; the logbook reads their fields, lists them in a 📑 Forms tab for the ranks chosen per form, and fills them in on screen. Filled copies are saved, and can be printed, downloaded or emailed.

= 3.14.3 =
* End of Shift Report: Areas of Responsibility get default notes set in the Admin Panel, like Housing Rounds; the user can change them on the form.
* Count Monitoring: Count Time and Count Observed By on one row.
* The report's fields no longer show the browser's suggestion bubble of earlier entries.

= 3.14.2 =
* Plugin update: the uploaded file's details show the Author instead of the Requires row.

= 3.14.1 =
* Users & Roles lists accounts alphabetically by last name.
* Settings no longer shows the database table prefix.

= 3.14.0 =
* Admin Panel > Settings > Plugin update: upload the plugin zip, compare the installed and uploaded
  versions (with details and What's new), confirm and install; or install from the update channel.
* Logbook Admins (Super Users) can install plugin updates from Admin Panel > Settings.
* Logbook Admin = website role Super User, both ways.
* Admins (Super Users) are kept out of the website back end (wp-admin and the admin bar).

= 3.13.3 =
* End of Shift Report: Fence Check keeps Central Control data on Reset Entire Report, has "Reset and
  Retrieve from Central Control" and "No Fence Check Conducted" with a required reason.
