# Release notes

## 1.3.2 · Release candidate

The standalone build uses the same plugin folder and data model as 1.3.1. Finish active transfers before switching versions. Take a separate recovery copy first.

- Installation and updates use a local ZIP. The private repository updater and its configuration have been removed.
- Direct transfers use public HTTPS sources on the standard port. The client refuses redirects, checks byte ranges and stops if writing a chunk fails. Upload a ZIP when a direct pull is unavailable.
- The plugin filters common credential fields and URLs in diagnostics. Database import failures report a file position instead of copying database error text.
- Completed backup records omit their temporary download URL. A transfer still needs to retain its source URL while active. Restore start notifications omit that URL.
- Turkish recovery instructions now distinguish source accounts from the destination administrator. Site maintainers can review suggested privacy text in WordPress.
- The standalone checks exercise archive handling, recovery, transfer privacy, SQL import checkpoints and cancellation. See [the release checklist](docs/RELEASE.md) for checks requiring a live WordPress test instance.

## 1.3.1

Added cancellation for running and interrupted backup jobs, with cleanup scoped to the selected job.
