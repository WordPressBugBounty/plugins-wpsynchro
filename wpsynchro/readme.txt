=== WP Synchro – The Ultimate WordPress Migration Tool ===
Contributors: wpsynchro
Donate link: https://daev.tech/wpsynchro/?utm_source=wordpress.org&utm_medium=referral&utm_campaign=donate
Tags: migrate, clone, files, database, migration, backup, sync, staging, development, wordpress migration, site migration, move wordpress, transfer wordpress
Requires at least: 5.8
Tested up to: 7.2
Stable tag: 1.17.0
Requires PHP: 7.4
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl-3.0

WordPress migration plugin to easily migrate, clone, backup, and synchronize your WordPress site, including database, media, plugins, themes, and files. Perfect for moving WordPress sites between development, staging, and production environments.

== Description ==

**WP Synchro is the ultimate WordPress migration plugin for professionals and agencies.**

Easily migrate, clone, backup, and synchronize your WordPress site, including database, media, plugins, themes, and custom files. WP Synchro is designed for fast, secure, and customizable migrations between local, staging, and production environments.

**Key Features (Free):**
* One-click WordPress database migration (pull/push)
* Search/replace in database data (supports serialized data)
* Local database search/replace with case-sensitive rules, dry runs, and live before-and-after previews
* Handles migration of database table prefixes between sites
* Database backup before migration
* Select specific database tables or migrate all
* Automatic cache clearing after migration for popular cache plugins
* Secure, encrypted data transfer – no third-party servers
* Set up once, run multiple times – perfect for development, staging, and production

**PRO Features:**
* File migration: media, plugins, themes, custom files/folders
* Only migrate changed files for faster sync
* User confirmation before making file changes
* Customize migrations down to a single file or folder
* Support for basic authentication (.htaccess)
* Email notifications on migration success or failure
* WP CLI command for scheduled migrations (cron)
* 14-day free trial for PRO features

**Typical Use Cases:**
* Move or clone WordPress sites between servers or hosts
* Push local development or staging sites to production
* Pull a copy of a live site for debugging or development
* Keep staging and production in sync
* Back up your WordPress site

== Quick Start ==

1. Install WP Synchro on both source and destination WordPress sites.
2. Activate the plugin via the Plugins menu.
3. Create a new migration job in WP Synchro.
4. Select what to migrate: database, files, or both.
5. Run the migration and watch your site move!
6. Rerun the same migration anytime with one click.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/wpsynchro` directory, or install the plugin through the WordPress plugins screen directly.
2. Install WP Synchro on both sites involved in the migration.
3. Activate the plugin through the 'Plugins' screen in WordPress.
4. Configure migration settings in WP Synchro > Setup.
5. Add your first migration job and configure it.
6. Run the migration.
7. Enjoy fast, easy migrations and repeat as needed.

== Frequently Asked Questions ==

= How do I migrate my WordPress site with WP Synchro? =

Install WP Synchro on both sites, create a migration job, select what to migrate (database, files, or both), and run the migration. See the Quick Start section above.

= Can I move my WordPress site to a new host or domain? =

Yes! WP Synchro handles migrations between any WordPress sites, including different hosts or domains. It automatically updates URLs and handles database table prefixes.

= Does WP Synchro support file migration? =

Yes, file migration (media, plugins, themes, custom files) is available in the PRO version.

= Is my data secure during migration? =

Yes, all data is transferred directly between your sites and is encrypted. No third-party servers are involved.

= Can I schedule migrations? =

Yes, with the PRO version you can use the built-in WordPress scheduling or you can use WP CLI to schedule migrations via cron or other triggers.

= Does WP Synchro support multisite? =

Not yet. Multisite support is planned for a future release.

= Where can I get support or report bugs? =

Contact us at <support@daev.tech>.

== Screenshots ==

1. Overview of plugin, where you start and delete migration jobs
2. Add/edit screen for setting up a migration job
3. Plugin setup screen
4. WP Synchro performing a database migration

== Support & Documentation ==

For detailed documentation and support, visit [WP Synchro Documentation](https://daev.tech/wpsynchro/docs).

== Changelog ==

= 1.17.0 =
 * Security: Reject pull-only tokens for file cleanup and limit deletion to locations approved on the destination site.
 * Security: Reject pull-only tokens for database backup writes and restrict backup files to the plugin's backup directory.
 * Security: Display migration diagnostics as text so markup from remote sites cannot run in the admin log viewer.
 * Feature: Export migration settings as copyable JSON and import them as a new, unscheduled migration from the Migrations overview.
 * Feature: Search and replace text in the local database without running a migration. Select tables, reorder case-sensitive or case-insensitive rules, and see before-and-after values inline during a dry or live run.
 * Improvement: Updated the admin UI's JavaScript dependencies and switched frontend builds to Vite.
 * Improvement: Tables with composite, text, UUID, binary or unique keys are now read by key, so inserted and deleted rows no longer shift the other rows during transfer. A warning is shown for tables without a usable key
 * Bugfix: Limited the deactivation feedback dialog to 600px wide.
 * Bugfix: WordPress can now check the plugin's WordPress 5.8 and PHP 7.4 minimum requirements before activation.
 * Bugfix: Retrying a file-index request after a dropped connection no longer skips the entire batch.
 * Bugfix: File transfers no longer stall on a very small PHP request limit or silently complete when a partially copied source file can no longer be read.
 * Bugfix: Failed migrations release the remote transfer slot when reachable, and optional cache cleanup failures are reported as warnings.
 * Bugfix: Optional usage reporting no longer waits for a response before starting a migration.
 * Bugfix: Compatibility mode keeps WP Synchro loaded when it is network-activated on WordPress Multisite.
 * Bugfix: File cleanup preserves excluded files inside target-only folders and reports deletion failures instead of marking them complete.
 * Bugfix: Database finalization keeps failed steps pending and no longer drops a live table if its replacement is missing.
 * Bugfix: Empty responses and hosting error pages are reported instead of being mistaken for successful migration requests.
 * Bugfix: A temporary connection or proxy failure no longer aborts a migration when the request retry succeeds.
 * Bugfix: Retrying a file transfer no longer duplicates file chunks, and empty files correctly replace existing content.
 * Bugfix: Fixed that rows with a zero or negative primary key were not transferred
 * Bugfix: Fixed that database backup could repeat the same rows, if a table grew during the backup
 * Bugfix: Preserve saved migrations and replacement rules when upgrading older database versions
 * Bugfix: Fixed collation adaptation for MariaDB versions before 11.4.5
 * Bugfix: Migrations from MariaDB to MySQL now adapt the default UCA 14 collations for three- and four-byte UTF-8 tables and views.
 * Bugfix: Database views now follow table prefix changes and adapt known collations for the target database
 * Bugfix: Fixed database migration and backup of tables with unsupported column types, such as UUID, INET, VECTOR and GEOMCOLLECTION

= 1.16.3 =
 * Hotfix: Fix that the MU plugin was not loading on sites installed in a subdirectory
 * Hotfix: Improve security of the MU plugin, so other plugins are only disabled on requests handled by WP Synchro

= 1.16.2 =
 * Hotfix: Fix CVE-2026-41558, which allowed for authentication bypass on pages, such as wp-login.php supplied by other plugins (such as 2fa plugins)
 * Hotfix: Improve handling and security of transfer token to prevent misuse (thanks to Trang Si Hoang for reporting this)
 * Hotfix: Improve memory handling during database backup to make it more unlikely to hit memory limits

= 1.16.1 =
 * Hotfix: Add missing file for database backup functionality, which was enabled in the free version

= 1.16.0 =
 * Improvement: Add an onboarding guide to help newcomers understand the terminology
 * Improvement: Add a wizard to help create simple migrations
 * Improvement: Make database backups available in the free version
 * Improvement: Make the migrations run in a modal popup instead of its own page
 * Change: Bump supported WordPress version to 7.1
 * Change: Bump minimum PHP version to 7.4

= 1.15.0 =
 * Improvement: Give warning when the source database contains tables that are not prefixed with the site's prefix
 * Improvement: Add button in "Logs" to remove any temporary tables that WP Synchro have left behind in a failing migration
 * Change: Bump supported WP up to 7.0

= 1.14.0 =
 * Bugfix: Fix a minor translation loading timing, where the plugin updater would use translation before it was loaded
 * Change: Bump supported WP up to 6.9

= 1.13.0 =
 * Bugfix: Optimize the handling of database queries, which no longer has the same tendency to cause sort buffer errors in certain conditions
 * Bugfix: When verifying migrations, give better debug information when it fails, instead of a generic JS message

= 1.12.0 =
 * Improvement: Extend cron scheduling system, so migrations can be run at intervals automatically without user intervention and without WP CLI
 * Improvement: Prevent unwanted background update from PRO version to FREE version for some users
 * Improvement: Make it possible to only delete a single log from the "Logs" menu, instead of all or nothing
 * Improvement: Make it possible to download the database backup from a pull migration in "Logs" menu
 * Bugfix: No longer use ini_restore() native PHP function, because some hosting does not allow it

= 1.11.5 =
 * Bugfix: Fix links for usage reporting dialog, leading to a non-existing page

** Only showing the last few releases - See rest of changelog in changelog.txt or in menu "Changelog" **
