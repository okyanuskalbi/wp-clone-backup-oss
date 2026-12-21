# Extending WP Clone & Backup

[English guide](../README.md) · [Türkçe kılavuz](../README.tr.md) · [Security](../SECURITY.md)

Register callbacks in a separate site plugin. Keep them active in both admin and cron requests. Each backup can span many requests, so local variables from one step are unavailable in later steps. A restore can also change which plugins load on the next request.

## Record the most recent backup

This example saves the completion time and archive size in a single WordPress option. It does not store the path, download link or job state. Save it as a PHP file in a separate plugin directory and activate it on a test site.

```php
<?php
/**
 * Plugin Name: Local backup status
 * License: GPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

add_action(
    'wpcb_backup_completed',
    static function ( $result ) {
        if ( ! isset( $result['size'] ) || ! is_numeric( $result['size'] ) ) {
            return;
        }

        update_option(
            'local_backup_latest',
            array(
                'completed_utc' => gmdate( 'c' ),
                'bytes'         => (int) $result['size'],
            ),
            false
        );
    },
    10,
    1
);
```

Run a manual backup. On a test site with WP-CLI, use `wp option get local_backup_latest --format=json` to compare the recorded byte count with the ZIP size. Run another backup and confirm the same option updates. To remove the example, deactivate the sample plugin and delete only its `local_backup_latest` option.

The callback records archive creation. Verify recovery by restoring a copy on a separate installation. A later database restore can roll the option back to an earlier value.

## Actions

The arguments below follow the order passed to `do_action()`. Set the fourth argument of `add_action()` to the number your callback uses. Accept only the arguments you need.

| Hook | Arguments | When it runs |
| --- | --- | --- |
| `wpcb_backup_started` | `$id, $state` | The job has been saved, before the first scan step. |
| `wpcb_backup_scanned` | `$bytes, $state` | The size check has passed. The byte count includes an estimate for the selected database. |
| `wpcb_backup_completed` | `$result, $zip_path, $state` | The archive has passed structural checks and local retention has run. |
| `wpcb_backup_failed` | `$error, $state` | A running backup step ends in an error. |
| `wpcb_restore_started` | `$id, $state` | A restore or remote transfer job has been created. The archive might still be downloading. |
| `wpcb_restore_completed` | `$result, $state` | Restore processing has finished. Review `$result['errors']` and verify the destination. |
| `wpcb_restore_failed` | `$error, $state` | A running restore step ends in an error. |

Initial validation can reject a request before a job starts. A timeout can interrupt PHP before a failure action runs. Monitor the age of the last verified backup independently.

## Filters

Return the original value when your integration has nothing to change. Test changes to the file and table selection against a full recovery drill.

| Hook | Arguments | Expected return |
| --- | --- | --- |
| `wpcb_backup_dir` | `$dir, $default` | Dedicated writable absolute directory, preferably outside the web root. Keep it stable across requests. |
| `wpcb_backup_components` | `$components, $exclude` | Array of component names from `database`, `plugins`, `themes`, `uploads`, `others`. |
| `wpcb_backup_size_allowed` | `$allowed, $bytes, $state` | Boolean `true` to continue or a safe message string to stop. Respect earlier rejections. |
| `wpcb_manifest` | `$manifest, $state` | Manifest array. Preserve existing fields and use a unique name for any extra metadata. |
| `wpcb_backup_tables` | `$tables, $state` | Array of table names. Include only tables you are authorized to copy and restore. |

## Storage integrations

1. Keep the completion callback short. For large archives, enqueue work on a trusted local queue and return. A callback runs inside the job request and can delay or interrupt it.
2. Verify the file is still present in the expected storage directory when the worker runs. Account for retention, retries and duplicate delivery. Keep an independent copy until you have tested recovery.
3. Pass only the metadata the worker needs. The result can contain a signed download URL. Job state can include absolute paths and private data. Never publish those values or place a full payload in a log.
4. Keep storage integration failures separate from archive status. Record a successful remote copy only after verifying the stored object.

The call sites live in [backup](../wp-clone-backup/includes/class-wpcb-backup.php), [restore](../wp-clone-backup/includes/class-wpcb-restore.php) and [filesystem](../wp-clone-backup/includes/class-wpcb-filesystem.php). Treat internal state fields as implementation details.
