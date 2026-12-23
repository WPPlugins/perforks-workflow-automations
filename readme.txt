=== Perforks Workflow Automations ===
Contributors: jbosnakis
Tags: automation, workflow, scheduler, updates, cron
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Schedule and automate updates, backups, scans, content and the actions of any installed plugin, with email alerts when something fails.

== Description ==

Perforks Workflow Automations lets administrators build recipes: **when** something happens (or on a schedule) → **if** conditions match → **do** one or more steps.

**Schedules for everything**

* Once on a date, every N minutes/hours/days/weeks (at least every 5 minutes), on chosen weekdays at a time, or monthly on a day.
* Optional start and end dates. Times follow the site time zone.
* "Wait" steps between actions: for a while (for example: back up, wait 45 minutes, then update) or until a time of day (create a page at 04:00, publish it at 07:00).

**Works with any plugin**

* Run the scheduled task (WP-Cron event) of any installed plugin on your own schedule.
* Reads the code of WordPress, of every installed plugin and of the active theme, and lists every hook they fire (thousands on a typical shop), with their arguments and documentation. Search them in Discover or in the editor and start a recipe when any of them runs; the arguments become named data such as {{trigger.order_id}}. The list refreshes by itself when plugins are added or updated.
* A recorder in Discover also shows which hooks fire while you use the site.
* Run an action hook, change a plugin setting, or switch a plugin on/off at a set time.
* Run WordPress abilities (Abilities API, WordPress 6.9+) registered by any plugin.
* Call any REST API route of WordPress or of a plugin, with the rights of the recipe owner.
* React when a setting of any plugin changes.

**Ready-made integrations**

* Plugin, theme and translation updates, one at a time: a copy is kept before each update, the site is checked after it, and an update that breaks the site is rolled back automatically (you get an email saying which one). The rollback restores the files of the previous version; it does not undo changes an update made to the database.
* WordPress core updates (security and maintenance releases by default, major versions only if you allow them), and a trigger when a new update becomes available.
* UpdraftPlus: queue a backup (UpdraftPlus runs it in the background); react when a backup finishes.
* Wordfence: start a scan every few days, or as often as you like.
* WooCommerce: new order, order status changes, low and out of stock; create coupons, add order notes, change order status.
* Pages and posts: create them (with slug, parent, template, featured image, or a publish date that schedules them), change them, duplicate them with their custom fields and page-builder data, find and replace text in them (also inside Elementor and other page builders), change many at once (for example: unpublish drafts older than 30 days), set custom fields and terms, add images from a web address.
* Content events: posts published, updated, changing status, trashed or deleted; files added to the media library.
* Site: change WordPress settings (site title, tagline, time zone, formats, homepage, search engine visibility, permalinks), refresh permalinks, clear caches (WordPress and common caching plugins such as WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, Autoptimize), add pages or links to menus; react when the theme changes, a plugin is activated or deactivated, or anything is updated.
* Users and comments: new, updated or deleted user, login, role change, new, approved or spam comment; create users, change a role (never to or from administrator) or a user field, start personal data export or erasure requests; approve, hold, spam or trash comments and reply to them.
* Forms (Contact Form 7, WPForms, Fluent Forms, Ninja Forms, Formidable Forms, Forminator, Mammoth Forms): react to submissions with every field as a token (passwords, card data and captcha answers are left out); create a form from a simple list of fields and put it on a new page.
* SEO (Yoast SEO, Rank Math, All in One SEO): set a post's SEO title, description, focus keyword, search engine visibility and canonical URL.
* Advanced Custom Fields: set a field on a post or user. Polylang: set the language of a post and link translations. Redirection: add redirects, react to 404 errors.
* Email marketing (MailPoet, FluentCRM, Newsletter, Mailchimp for WP): add subscribers or contacts to lists and tags, respecting each plugin's double opt-in and never subscribing again someone who unsubscribed; react to new subscribers, tags and lists.
* Backups: UpdraftPlus, BackWPup and Duplicator backups started in the background (at most once an hour per job); react when a backup finishes or fails.
* Easy Digital Downloads: purchases, refunds, new customers; create discount codes, add order notes. Paid Memberships Pro: level changes, checkouts, cancellations and expiries; change or cancel a membership. Ultimate Member: registrations, approvals and status changes; set an account status.
* Courses (Tutor LMS, LifterLMS): enrolments, completed courses and lessons, quiz results; enroll or unenroll students.
* Events and bookings: create events in The Events Calendar; react to Simply Schedule Appointments bookings, cancellations and reschedules.
* Community: BuddyPress activations, activity updates and group joins, post updates and add members to groups; bbPress new topics and replies, create topics.
* Send: email, webhook (for example to Make, Zapier or n8n) and Telegram messages.
* Database cleanup.

**Suggestions for your site**

* The Recipes screen suggests ready-made recipes for the plugins active on your site (for example a nightly UpdraftPlus backup, an email for every WooCommerce order, forwarding form submissions). The list follows the plugins you add or remove, and after you activate a plugin the Plugins screen tells you about new suggestions once. Suggestions are always added paused, never switched on by themselves.
* If a plugin that an active recipe uses is deactivated or deleted, a warning names the recipes that will stop working, and the list of hooks is updated at once.

**Test before you trust it**

* "Test" in the editor shows what a recipe would do right now, without running anything: the trigger data (from the last real run, or sample values), which conditions match, and every step with its values filled in. Empty required fields and missing plugins are pointed out.
* Logs: a summary per recipe (runs, successes, failures, the last failure and why), every run with what happened or why it failed, filters by recipe and result, and each run step by step; "Run again with the same data" repeats a finished run of an active recipe.

**Email alerts**

Add one or more addresses in Settings and receive an email when an automation fails, including when a background job crashes or times out. Each recipe can add its own recipients or send a report after every run. Repeated identical errors are grouped.

== Security ==

This plugin lets a site act on its own, so it is built to do no more than the administrator who set it up could do by hand.

* Only administrators (users with `manage_options`) can see, create, change, run or delete recipes. Every form and request checks a nonce and the capability. Recipes are not reachable through the posts screen, the REST API or XML-RPC.
* Steps run with the rights of the administrator who last saved or activated the recipe, and steps that have a matching WordPress capability also check it (for example `update_plugins`, `update_core`, `activate_plugins`, `edit_post`, `promote_user`). If that user is no longer an administrator, the recipe stops. While a recipe runs it cannot save unfiltered HTML, even if its owner can. Sites that disallow file changes (`DISALLOW_FILE_MODS`) are respected. On a multisite network, some steps run only for recipes owned by a network administrator (super admin): see "Who can use it?" in the FAQ for the list. Switching a plugin on or off affects the current site only (never a plugin activated for the whole network).
* There is no way to run arbitrary PHP. The plugin adds no REST routes and no public AJAX actions, and accepts no requests from other sites.
* Data that comes from visitors (a form, a comment, an order) can only be used as content, as a single e-mail recipient, or as a numeric id. It can never choose what a step acts on: the option, hook, plugin, role, meta key, ability or REST method of a step are fixed when the recipe is saved, ids must be plain numbers, values placed in a URL or REST route are encoded so they cannot add a path or parameters. Text used by "Find and replace" is placed as plain text.
* No built-in step can give or take the administrator role (or any role with administrative capabilities), create a user with such a role or with a role that may save unfiltered HTML (such as editor), change a user's capabilities, sessions or application passwords, or change users, site settings, plugins or themes through the REST API. Core settings such as siteurl, home, users_can_register, default_role, active_plugins and the user roles cannot be changed, and WordPress' own life-cycle, login, install/uninstall and AJAX hooks cannot be run from a recipe. Names of settings and custom fields must be plain (letters, digits, _ - . :), so look-alike names cannot reach a protected one. What another plugin's own hook, ability or REST route does when an administrator chooses to run it is up to that plugin.
* WordPress' own authentication, password and password-reset, auth-cookie, e-mail and HTTP-request hooks cannot start a recipe (the plain "user logged in" and "user logged out" events can, without any password). Before trigger data is stored or sent, values under names such as "password", "token" or "secret", and keys inside links (for example a password-reset link), are replaced with "[hidden]". This is a safety net, not a guarantee for data another plugin passes under an unusual name.
* Recipes that update code, change settings or run other plugins' actions need an explicit confirmation before they are activated. Templates are added paused.
* Steps that subscribe someone to a mailing list keep each plugin's double opt-in unless the recipe author turns it off for new contacts, never subscribe again someone who unsubscribed or bounced, and handle the same address at most once every 15 minutes. Backups started by a recipe run at most once an hour per job. Text from visitors placed in SEO titles and descriptions cannot use the SEO plugin's variables, and text placed by "Find and replace" can never become a script link.
* Every recipe is signed with the site's security keys when it is saved on the editor screen. A recipe that was changed in any other way (directly in the database, for example) or saved before the keys changed is shown as "Needs review" and does not run until an administrator reviews and saves it.
* Recipes that start each other are stopped after a short chain, and bursts are capped: a recipe runs at most 20 times per page load or background job from an action hook (once from a filter hook), and 120 times per minute by default (filter `autoany_runs_per_minute`). Runs skipped this way are noted in the Logs (at most once every 10 minutes per recipe; extra calls of a filter hook are dropped silently).
* A run that waits in a "Wait" step is cancelled if the steps up to that Wait are changed in the meantime, so it never continues with steps it did not start with.

== Privacy ==

Recipes may use data from the event that started them (for example form fields, a comment or an order). That data is kept in the run log for the number of days chosen in Settings (30 by default) and is then deleted. Runs are executed by the bundled Action Scheduler library, which keeps its own short record of finished jobs (only the numbers of the recipe and run, never event data) for about a month, and of failed jobs for about three months. When the plugin is deleted, its recipes, run log, settings, hook list, scheduled jobs and leftover rollback copies are removed. The plugin adds a suggested paragraph to the site's privacy policy guide.

== External services ==

The plugin itself contacts no service of its own, has no account and sends no usage data. It sends data only where an administrator tells it to:

* **Webhook step**: sends the data chosen in the recipe (by default the trigger data, such as a post's title and URL, and the site's name and address) to the URL entered by the administrator, each time the recipe runs. The terms and privacy policy of the service behind that URL apply.
* **Telegram step**: sends the message written in the recipe to the chat you choose, through the Telegram Bot API (api.telegram.org), using the bot token you enter, when the recipe runs. [Telegram Terms of Service](https://telegram.org/tos), [Privacy Policy](https://telegram.org/privacy).
* **Update steps** use WordPress' own updater exactly like the Updates screen: api.wordpress.org and downloads.wordpress.org ([privacy policy](https://wordpress.org/about/privacy/)), or the update server a premium plugin or theme has registered for itself.
* **Site check after updates** requests the site's own home page and login page.
* **Steps for other plugins** (backups, scans, email marketing, forms, SEO, shops, memberships, courses, events, communities) only call that plugin's own functions on this site. Whatever that plugin then sends to its own or your chosen services (for example a backup to remote storage, or a confirmation email to a new subscriber) is governed by its settings and terms. Mailchimp for WP is only used as a trigger; nothing is sent to Mailchimp by this plugin.

Rollback copies are zip files with random names in wp-content/uploads/perforks-workflow-automations-rollback/. The folder is protected from web access on Apache and IIS (on other servers the random names are the protection). Each copy is deleted right after its update, and leftovers are removed by the daily cleanup.

== Installation ==

1. Install and activate the plugin.
2. Go to Workflow Automation → Recipes and start from a template, or choose Add recipe.
3. Pick when it runs, add the steps, press Test to see what it would do, then tick Active and save.
4. Add the addresses that should be told about failures in Workflow Automation → Settings.

== Frequently Asked Questions ==

= Who can use it? =

Administrators only (users with the `manage_options` capability).

On a multisite network, these steps run only for recipes owned by a network administrator (super admin); for other recipes the step fails and the Logs say why: updates of WordPress, plugins and themes; backups (UpdraftPlus, BackWPup, Duplicator) and Wordfence scans; changing WordPress or plugin settings; activating or deactivating plugins; creating users and changing roles; memberships, enrolments, member status and group membership (Paid Memberships Pro, Ultimate Member, Tutor LMS, LifterLMS, BuddyPress); running hooks, scheduled tasks, abilities and REST routes of other plugins; changing many posts at once; and adding redirects. All other steps (for example creating or editing a post, sending an e-mail, a webhook) run for the recipes of any site administrator. "Clear caches" empties the shared object cache only for a network administrator's recipe.

= Can a visitor make a recipe do something else through a form? =

No. What a visitor types can be used as content (the text of an email, the title of a post, the value of a field), never to choose which setting, hook, plugin, user role or custom field a step acts on. See the Security section.

= A recipe did not run for every event. Why? =

To protect the site from floods and loops, one recipe runs at most 120 times per minute from events and at most 20 times per page load or background job (a filter hook starts it at most once), and recipes that keep starting each other are stopped. The Logs note this (at most once every 10 minutes per recipe), except for the extra calls of a filter hook, which are dropped silently.

= Why is a recipe marked "Needs review"? =

Recipes are signed with the site's security keys when they are saved on the editor screen. A recipe created or changed in another way, or saved before the security keys (salts) were changed, is paused until an administrator opens it, checks it and saves it. Such a recipe cannot be activated or duplicated from the list.

= My webhook to an address on my own network is refused. Why? =

Webhooks use WordPress' safe HTTP functions, which refuse private and local addresses (for example a self-hosted n8n on 192.168.x.x or localhost) to protect the server. Use a public address, or allow the host with WordPress' `http_request_host_is_external` filter.

= Does the rollback also undo database changes? =

No. It puts back the files of the version that worked. If an update changed the database before it broke the site, take a full backup first: the template "Back up, then update" does that.

= Do schedules run exactly on time? =

They use Action Scheduler on top of WP-Cron, which runs when the site gets visits. For exact timing, add a server cron job that calls wp-cron.php every 5 minutes.

= Can I use it from the command line? =

Yes: `wp perforks-workflow-automations list`, `wp perforks-workflow-automations run <id>`, `wp perforks-workflow-automations template <key> --user=<admin> [--activate]` (`--activate` confirms that a template which changes the site may start right away), `wp perforks-workflow-automations log`, and `wp perforks-workflow-automations hooks scan|status|search|info`.

== Credits ==

Background jobs are run by [Action Scheduler](https://actionscheduler.org/) by Automattic (GPLv3), bundled in the vendor folder and loaded the standard way, so the newest copy on the site is used.

== Changelog ==

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release.
