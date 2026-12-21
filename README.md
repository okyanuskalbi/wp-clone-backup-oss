# WP Clone & Backup

[Türkçe](README.tr.md) · [Developer hooks](docs/EXTENDING.md) · [Contributing](CONTRIBUTING.md) · [Security](SECURITY.md)

Back up a WordPress site to a local ZIP, restore selected components or move the site to another installation. The plugin splits long jobs across requests and saves progress so they can resume on hosts with short execution limits. It runs without a third-party account or an external storage service.

**Release candidate 1.3.2** · WordPress 5.0+ · PHP 7.2+ · GPL-3.0-or-later

[Release notes](CHANGELOG.md) · [Staging checklist](docs/RELEASE.md) · [Recovery report template](docs/RECOVERY-REPORT.md)

## Run a recovery drill

Start on an isolated WordPress installation with test data. The admin interface uses Turkish labels. You need an account with `manage_options` by default.

1. In **Plugins → Add New → Upload Plugin**, choose `wp-clone-backup-1.3.2.zip`, then install and activate it. For a source checkout, copy only [wp-clone-backup/](wp-clone-backup/) into `wp-content/plugins/`. Install updates manually.
2. Open **Clone & Backup → Ayarlar** (settings). Check the storage directory, available disk space, hosting quota and exclusions. Allow space for both the archive and temporary database files.
3. In **Yedekle** (backup), select the components and click **Yedeklemeyi Başlat**. Keep the tab open. If interrupted, return to the panel and use **Devam Et** when offered.
4. Download the finished ZIP with **İndir** and keep a protected copy off the server. The plugin checks the manifest and entry count. Use the next step to check that you can recover the site.
5. On a second disposable installation, open **Geri Yükle** (restore). Upload the ZIP, or select an existing local archive. Restore only the components you intend to replace. Verify administrator access, media, page links, plugin settings and a representative record from the database.

> **Restoring can overwrite the destination database and files.** Save a separate, tested copy of the destination first. A database restore imports source users. Select **Bu sitenin yönetici girişini koru** to retain the current destination administrator’s login as well. Use only archives from a source you trust.

## What the ZIP covers

| Selection | Scope |
| --- | --- |
| Database | Tables matching the WordPress table prefix. Review shared databases before exporting. |
| Files | Selected plugins, themes, uploads and other eligible files under `wp-content`, subject to exclusions. |
| Separate recovery plan | WordPress core, root-level `wp-config.php`, server configuration and data held by external services. Some host-specific drop-ins are skipped during restore. |

Full Multisite network recovery is unsupported. For a busy store, pause writes during the final export so orders and files stay in sync. Use 64-bit PHP on both hosts for packages over 2 GB. Host quotas, file permissions and upload limits still apply.

## Move a site without a browser upload

On the source, use **Klonla / Taşı → Taşıma Paketi Oluştur**. On the destination, open the same tab, paste the temporary link and select **Bu siteye klonla**. The destination server retrieves the package in chunks. Keep the link private. Anyone with a valid link can download the backup.

For a direct transfer, use an HTTPS link that resolves to a public address without redirects. For private networks or offline work, move the ZIP securely and upload it through **Geri Yükle**.

During database migration, the plugin adjusts site URLs and handles serialized values. Check widgets, menus and generated assets after the move. If an interrupted restore leaves safe mode active, keep the site isolated and retry with a known-good archive. Disabling safe mode can expose a partially restored site.

## Storage, retention and privacy

- Archives are **unencrypted**. They can include user data, uploaded documents and sensitive plugin settings. Protect the ZIP, temporary files, job records and diagnostic logs accordingly.
- The usual location is `wp-content/uploads/wpcb-backups/`. Prefer a dedicated writable directory outside the web root. Set `WPCB_BACKUP_DIR` to its absolute path in `wp-config.php` and verify the effective path in **Ayarlar**. Confirm that direct web access is blocked, especially on servers that ignore `.htaccess`.
- Scheduling is off by default. Enable daily or weekly WP-Cron runs in **Ayarlar** and check that jobs finish on low-traffic sites. Retention defaults to ten local backups. A limit of zero disables automatic pruning.
- Deactivation keeps existing archives. Uninstall also keeps them unless you explicitly enable archive deletion. Review the storage directory separately after removal.

## For developers

Use the [hook reference](docs/EXTENDING.md) to record completion metrics or integrate storage. Read the [contribution guide](CONTRIBUTING.md) before submitting changes and the [security policy](SECURITY.md) before reporting sensitive issues.

Licensed under the [GNU General Public License](LICENSE), version 3 or later.
