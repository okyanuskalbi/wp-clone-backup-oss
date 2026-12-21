=== WP Clone & Backup ===
Tags: backup, restore, migration, cloning, zip
Requires at least: 5.0
Requires PHP: 7.2
Stable tag: 1.3.2
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Back up WordPress to a local ZIP, restore selected data and move a site over HTTPS. No external account is required.

== Description ==

WP Clone & Backup helps you move or recover a single WordPress site on a host with limited request times. The admin screens are in Turkish.

* Choose the database, plugins, themes, uploads or other files in wp-content.
* Save progress between requests during backup and remote transfer. Cancel a running backup without removing earlier completed archives.
* Schedule daily or weekly backups with WP-Cron. The default retention limit is ten local archives.
* Restore a trusted local ZIP or transfer it directly between sites over HTTPS.
* Update site addresses during database migration, including URLs in serialized settings.
* Connect a separate plugin to backup and restore events.

A ZIP does not include a standard root-level wp-config.php, WordPress core or your web server configuration. Keep those separately. Full network recovery for Multisite is unsupported. Use 64-bit PHP for large packages. Check your hosting quota and upload limits. Database import runs in one request and can still hit a timeout.

= Before restoring =

Use a disposable staging site for the first recovery drill. Take a separate backup of the destination. A database restore replaces tables and user records. Select 'Bu sitenin yönetici girişini koru' to preserve your current destination login. Only load backups you trust. Check media, settings and access before changing any live site.

= Privacy and storage =

ZIP files are unencrypted. A database backup may contain personal information, user records and private settings. Protect local archives, logs, temporary files and job records. Keep an independent copy off the host.

By default the plugin writes to wpcb-backups under the uploads directory. Prefer a dedicated folder outside the web root using WPCB_BACKUP_DIR. Verify that direct requests to stored files are blocked. Do not rely on .htaccess on a server that ignores it.

The plugin does not use a vendor account, analytics service or separate update server. When an administrator requests a transfer, the destination contacts the supplied source over HTTPS and downloads the ZIP. A signed transfer link grants temporary access to the entire archive. Keep it confidential. The URL can appear in server access logs and is kept in job data while downloading.

== Installation ==

1. Upload the plugin ZIP under Plugins > Add New > Upload Plugin and activate it.
2. Open Clone & Backup > Ayarlar. Check the path, free space and retention.
3. Open Yedekle, select components and start a backup. Keep the tab open for a manual job.
4. Download a copy and test it on an isolated destination through Geri Yükle.

== Frequently Asked Questions ==

= Can I use it without an API key? =

Yes. Storage and scheduling use the local installation. You need administrator access to the sites you manage.

= What if the destination cannot reach the source? =

Use a direct public HTTPS URL on the standard port without redirects or embedded login details. If a private network, proxy or transfer limit interferes, download a trusted ZIP and upload it through Geri Yükle.

= What happens when I uninstall? =

Deactivation stops scheduling. Uninstall keeps archives unless you explicitly enabled their deletion. Review custom storage and independent copies separately.

= How do I check a scheduled backup? =

Confirm that WP-Cron runs, inspect the archive list and periodically restore a copy in staging. A successful archive check alone cannot confirm database or application recovery.

== Changelog ==

= 1.3.2 =
* Remove the private updater. Distribute a self-contained package.
* Restrict remote pulls to direct public HTTPS sources, verify transfer ranges and reject incomplete writes.
* Reduce sensitive diagnostic data and add suggested privacy text.
* Clarify the transfer and restore instructions in the Turkish admin interface.

= 1.3.1 =
* Add cancellation for running and interrupted backup jobs.

== Upgrade Notice ==

= 1.3.2 =
Direct pulls now require public HTTPS without redirects. Finish any active migration first. Use local ZIP upload on private networks.
