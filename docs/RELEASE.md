# Release checks for 1.3.2

The source tree is a release candidate. The local suite uses WordPress stand-ins and small archives. A simulated ZIP64 threshold checks encoding with small fixtures. It cannot establish compatibility with a real database, the WordPress dashboard or a multi-gigabyte transfer.

## Build and inspect

1. Run `python3 tools/build.py` in a clean checkout and compare the printed digest with a second build using the same tools.
2. Inspect the ZIP listing. Expect a single `wp-clone-backup/` directory with the plugin files and the GPL. No test fixtures, private updates, repository metadata or backup archives belong in the installer.
3. Inspect the package for sensitive or environment-specific data. Pattern matching is only a first pass.
4. On a disposable WordPress installation, install the ZIP and run [Plugin Check](https://wordpress.org/plugins/plugin-check/). Review static and runtime findings and keep the results private until sanitized.

## Test on independent sites

Use two isolated single-site installations with different database prefixes, domains and a synthetic dataset. Disable outbound business integrations. Never connect a production database. Record versions, selected components, data size, file counts, duration and measured result.

| Test | Passing outcome |
| --- | --- |
| Install and activate | The dashboard opens as an administrator. A lower-privilege user cannot run backup actions. No external account is requested. |
| Backup and cancel | First create a valid archive. Interrupt a second job, resume and cancel it. The earlier archive remains readable. |
| Restore | Upload the first ZIP to the destination. Verify record counts, media bytes, serialized widgets, paths, login and site URLs. Check each administrator preservation choice separately. |
| Transfer | Use the direct HTTPS source link. Verify that progress resumes after an interruption. Check clean failure for an expired link and a server that cannot deliver the whole file. |
| Scheduling and retention | Run the scheduled job with the browser closed. Confirm pruning respects the chosen limit and that disabled scheduling stays disabled. |
| Failure recovery | Use a disposable low-quota environment. A failed write must not be reported as success. Recover the independent destination copy. |
| Data storage | Confirm the server denies access to a harmless marker in the storage directory. Review privacy guidance and test uninstall behavior with disposable files. |

## Before a directory submission

Confirm ownership, an available name and the final slug before submitting. Keep the folder, main filename and text domain aligned. Add a verified WordPress.org contributor handle and a `Tested up to` value based on the tested release. Validate the [readme](https://wordpress.org/plugins/developers/readme-validator/) and review the [directory guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/). The release candidate intentionally makes no claim of directory approval or tested WordPress compatibility.

## Record evidence

Use [the recovery report](RECOVERY-REPORT.md) for each drill. Publish only redacted results with permission. Distinguish independent use from maintainer tests, and downloads from active installations.
