=== White Label for MainWP ===
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 1.8.2
License: GPLv2 or later

White label the MainWP Dashboard and every connected child site, and give clients a "Site Viewer" login that can only list sites and log in to them.

== Description ==

Install this plugin on the MainWP Dashboard site only. Nothing extra is installed on child sites:
branding is delivered through MainWP Child's own built-in branding handler.

**Dashboard branding** (Settings > White Label > Dashboard Branding)

* Replace the word "MainWP" across the dashboard UI, menus and page titles with your brand name
* Custom header logo, logo link, login page logo, admin footer and admin CSS
* Rename MainWP Dashboard and MainWP extensions on the Plugins screen

**Child site branding** (Settings > White Label > Child Sites Branding)

* Hide or rename the MainWP Child plugin on every child site
* Remove MainWP Child settings / restore / server info / connection details pages
* Child login logo, favicon, admin footer, front-end footer, admin and login CSS, text replacements
* Optional wp-admin clean-up (dashboard widgets, update nag, Help/Screen Options tabs, Tools/Settings menus)
* "Push to all sites" applies settings to every child site with a per-site result log
* "Remove branding from all sites" undoes it
* New sites are branded automatically when added (optional)

**Site Viewer role**

* Create a user with the "Site Viewer" role, then pick which child sites they can access on their profile
* Viewers see a single "My Sites" screen listing their sites with Visit and Log in buttons
* Log in signs into the child's wp-admin with the same signed request MainWP's "Open WP Admin" uses,
  but without needing MainWP's admin-only scripts, so it works for non-admin viewers
* "Add site" connects a new child site (MainWP Child must be installed on it first). Admins can always
  use it; viewers only when "Let viewers connect new sites" is enabled, and sites they add are assigned to them
* Every other wp-admin screen, admin-ajax action and REST endpoint is blocked for viewers
* New viewers have no sites until an admin assigns some

**Site Status** (Settings > White Label > Site Status)

* One table for every child site: connection state, MainWP Child version (flagged when older than
  the newest on your network), WordPress/PHP version, pending updates, branding state and last check
* Branding state per site: Applied, Outdated (settings changed since the last push), Failed, Not applied
* "Check now" runs a fresh MainWP sync; "Details" shows theme, plugin count, MySQL, memory limit,
  debug mode, search engine visibility, language, server IP and the last sync error
* "Check all sites now" and "Push branding where needed" bulk actions
* "Check a site for MainWP Child" tells you if any URL has the child plugin installed and is ready to connect
* The Add site form has a "Test connection" button that does the same check

**Login Log** (Settings > White Label > Login Log)

* Records every login to a child site's wp-admin: from My Sites, from Site Status, and from MainWP's
  own "Open WP Admin" button, with user, site, time, IP address and browser
* Also records blocked login attempts, failed logins, viewer sign-ins to the dashboard, and sites
  connected (or failed to connect) from the My Sites screen
* Filter by user, site, event and date range; export the filtered list as CSV
* Retention setting (default 180 days, 0 = forever); old entries are removed daily
* Option to log administrators too (on by default) or only Site Viewers
* Site Status > Details shows each site's last login with a link to its log
* Behind a proxy or CDN, use the `mwpwl_audit_ip` filter to return the real visitor IP

**Plugin Finder** (Settings > White Label > Plugin Finder)

* Find sites by the plugins they have, e.g. "Gravity Forms installed AND WPForms installed"
* Each condition: a plugin (picked from every plugin found on your sites, or "name contains" to match
  Lite and Pro editions together) + installed / active / installed but inactive / not installed,
  optionally with a version check (older than, at least, exactly...)
* Combine conditions with ALL or ANY, and limit to sites whose name or URL contains some text (e.g. mydomain.com)
* Quick checks for common overlaps: Gravity Forms + WPForms, Yoast + Rank Math, Contact Form 7 + WPForms,
  WP Rocket + W3 Total Cache, Elementor + WPBakery
* Save queries for one-click reuse, export results as CSV, log in to any matching site
* Uses the plugin lists MainWP stores at each sync, so results are instant but only as current as the last sync
* Bulk actions on results: activate, deactivate, update or delete a plugin on the selected matching sites,
  one site at a time with a result per site; every change is recorded in the Login Log
* Daily email alerts: click the bell on a saved query to be emailed when sites start or stop matching it

**Branding profiles** (Child Sites Branding tab)

* Different branding per MainWP client or tag; a profile only replaces the fields it fills in
* A client match wins over a tag match, then the first profile in the list
* Site Status shows each site's profile and marks sites Outdated when their profile changes

**Branding preview**

* "Preview child login page" shows the login page, plugin entry, footers, favicon and text replacements
  using the values in the form, before saving or pushing (on the main branding form and in each profile)

**My Sites for viewers**

* Optional WordPress version, pending updates, last backup (when MainWP records one) and last check per site
* Optional welcome / support message at the top

**Import / Export**

* Download settings, branding profiles and saved queries as one JSON file; import it on another dashboard
* Viewer site assignments, the login log and push history are not included

**The helper** (Site Status → tick sites → "Install or update helper")

* A small must-use plugin the dashboard sends to each child's wp-content/mu-plugins over MainWP's own signed
  connection; the site checks its SHA-256 before saving it. It only answers requests that come through that connection
* Needed for switching comments off, login attempt limits and the file browser; Users and comment moderation work without it
* After installing, the dashboard checks the file matches its own copy (by hash); "Remove helper" deletes it and its data
* Works even when the dashboard is local, password-protected or firewalled. Only if a site's MainWP Child refuses the
  direct send does the site download the helper from the dashboard instead (that fallback needs an HTTPS dashboard
  the site can reach). If installing fails, the message says which step failed and why

**Comments** tab

* Pick sites, choose statuses (approved, pending, spam, trash) and optional text, then "Load comments"
* Tick individual comments and Trash, Mark as spam, Unapprove, Approve, Restore or Not spam. Nothing is deleted permanently
* "Switch comments off" on selected sites: no new comments or pingbacks, existing ones hidden, Comments screens removed
  from wp-admin. Fully reversible with "Switch comments back on" (needs the helper)

**Users** tab

* Lists every user on the selected sites with username, name, email, role(s), post count, registration date and site
* Filter by role or text, export CSV. Covers the standard WordPress and WooCommerce roles

**Files** tab

* Read-only browser for one site, hidden files included, starting in the WordPress folder or one level above it
* View text files up to 1 MB, download any file up to 5 MB. Every view and download is recorded in the Login Log

**Login Security** tab

* Set allowed failed attempts, the time window and the lockout length; IP allowlist (exact, wildcard, IPv4 range)
* Choose where the visitor IP comes from (direct, Cloudflare, other proxy); optionally show attempts remaining
* Apply to selected sites (installs the helper where missing); optionally protect this dashboard's own login too
* Login attempts viewer across sites: time, site, result (failed / locked out / blocked / success), username tried,
  IP, country (behind Cloudflare), browser; top offending IPs, currently locked IPs with Unlock, CSV export
* Attempt history is kept on each site for the number of days you choose

**Passwords** tab (automatic password rotation)

* Give accounts on chosen child sites new random passwords every day, week, 2 weeks, month, 2 months, 3 months,
  or a custom number of days (counted per site from its last change; checked hourly)
* Choose which roles are changed (administrators by default) and usernames that must never change
* Password length 16–64 characters; optionally log the account out everywhere after each change
* Keep an encrypted copy on the dashboard so administrators can reveal a password (every reveal is logged),
  and/or email the new password to the account owner (off by default)
* New passwords are only sent back to the dashboard when the child site is reached over HTTPS
* "Which accounts?" previews what would change; "Change now" rotates immediately
* MainWP connects with its own key, so management and one-click "Log in" keep working after every change
* Needs the helper; sites with an older helper need "Install or update helper" on the Site Status tab first

== Security notes ==

* The helper is checked by SHA-256 on the site before it is saved and again by the dashboard after install; a copy
  that does not match is refused or removed. The download fallback is only used with an HTTPS dashboard
* Locked out of a site (or this dashboard) by the login limits? Add this line to that site's wp-config.php,
  and remove it once you are back in:  define( 'MWPWL_DISABLE_LOGIN_LIMITS', true );
* The file browser never opens server credential stores (.ssh, .aws, .gnupg, .kube, .docker, .azure, SSH key files)
* "Log in" signs a viewer in as the child's MainWP administrator account; only give viewers sites you trust them with
* "Let viewers connect new sites" lets viewers add any site to this dashboard; leave it off unless needed

== Changelog ==

= 1.8.2 =
* Fixed: "The helper file was saved on the site, but WordPress did not load it" on sites where the helper was loaded
  but its answer never reached the dashboard. The dashboard now falls back to MainWP Child's snippet route,
  remembers which route works for each site, and every helper feature works through it.
* Improved: when the helper really is not running, the error now says why: PHP's own error message if the file
  cannot be loaded, or the list of must-use plugins WordPress does load if it is skipping the helper.
* Site Status shows "Not loading" or "Broken" with the reason when you hover the helper badge.

= 1.8.1 =
* Fixed: the helper would not install on many sites because the site had to download it from the dashboard
  (fails for local, password-protected or firewalled dashboards). It is now sent directly over MainWP's connection,
  with download only as a fallback.
* Improved: install errors now say exactly which step failed (folder not writable, file altered, not loaded, unreachable).

= 1.8.0 =
* Added: Passwords tab with automatic password rotation on child sites, chosen frequency, roles and exclusions.
* Added: Encrypted password storage on the dashboard with logged reveal; optional email to the account owner.
* Changed: The helper was updated; use "Install or update helper" on Site Status for sites that show "Needs update".

= 1.7.1 =
* Security: helper install requires HTTPS; a helper that fails the integrity check is removed automatically.
* Security: IPv6 lockouts apply to the whole /64 block, so rotating addresses no longer dodges them.
* Security: lockout list capped and repeated blocked attempts throttled in the log, so floods cannot slow logins.
* Security: allowlist wildcards must end in ".*" or ":*" (a bare "*" no longer exempts everyone).
* Security: file browser refuses SSH keys and cloud credential folders.
* Security: file access, helper, plugin and comment changes are always logged, even when admin logins are not.
* Security: the one-click login page no longer sends its login nonce to the child site in the Referer header.
* Added: MWPWL_DISABLE_LOGIN_LIMITS emergency switch for wp-config.php.

= 1.7.0 =
* Added: Comments tab to load comments from selected sites and moderate the ones you pick.
* Added: Switch comments off (and back on) on selected sites.
* Added: Login Security tab: login attempt limits, lockouts, IP allowlist and login attempt logs per site.
* Added: Files tab: read-only file browser including hidden files, with view and download.
* Added: Users tab listing all users of selected sites, with CSV export.
* Added: Helper that the dashboard installs on child sites for the features MainWP Child cannot do itself.
* Removed: "Trash all comments" bar from Plugin Finder and Site Status (replaced by the Comments tab).

= 1.6.0 =
* Added: Comment cleanup to trash all comments on selected sites (Plugin Finder and Site Status).
* Added: Site Status now has site checkboxes.

= 1.5.0 =
* Added: Plugin Finder bulk plugin actions (activate, deactivate, update, delete) with per-site results and logging.
* Added: Daily email alerts for saved Plugin Finder queries.
* Added: Branding profiles per MainWP client or tag.
* Added: Branding preview of the child login page and other branded elements.
* Added: My Sites shows WordPress version, pending updates, last backup and last check, plus an optional message.
* Added: Import / Export tab.

= 1.4.0 =
* Added: Plugin Finder tab to query sites by installed/active plugins and versions, with saved queries and CSV export.

= 1.3.0 =
* Added: Login Log tab recording child-site logins, blocked attempts, viewer dashboard sign-ins and site additions.
* Added: CSV export, filters and a retention period for the log.
* Added: "Last login" on each site's details in Site Status.
* Changed: Requires WordPress 6.2 or newer.

= 1.2.0 =
* Added: Site Status tab with per-site connection, child version, WordPress/PHP details and branding state.
* Added: "Check a site for MainWP Child" tool and "Test connection" on the Add site form.
* Added: Branding pushes are recorded so outdated or failed sites are easy to spot and re-push.

= 1.1.0 =
* Fixed: "Log in" did nothing for Site Viewers (MainWP only loads its redirect script for administrators).
* Added: "Add site" form on the My Sites screen, with an option to allow viewers to use it.

== Important ==

* "Log in" signs the viewer in to the child site as the administrator account MainWP uses for that connection.
  Inside the child site they have whatever rights that account has. Only assign sites to people you trust with that access.
* Login logo and favicon URLs must be publicly reachable; each child downloads its own copy.
* Requires MainWP Dashboard and MainWP Child 4.0 or newer.

== Installation ==

1. Upload the `mainwp-white-label` folder to `wp-content/plugins/` on the MainWP Dashboard site.
2. Activate it.
3. Go to Settings > White Label and fill in the Dashboard tab, then the Child Sites tab.
4. On the Child Sites tab, click Save, then "Push to all sites".
5. Add users with the "Site Viewer" role and assign their sites on each user's profile.
