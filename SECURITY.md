# Security and data handling

Use this release candidate only in a disposable test environment until you have completed a recovery drill.

## Report a concern privately

If the repository offers **Security → Report a vulnerability**, use that private form. If it is unavailable, ask the maintainer for a private channel in a public issue without posting details. Include the plugin and platform versions, affected feature, expected behavior and a minimal example made with synthetic data.

Never attach a real site backup, database dump, signed link, hosting screenshot, credentials, server paths or an unreviewed log. Do not test on a site without permission.

## Protect recovery data

- Treat each ZIP as a copy of your site. It is not encrypted. Use a dedicated, access-controlled directory outside the web root and a protected independent copy. Test server rules using a harmless marker file before adding real data.
- Use HTTPS for administration and transfers. A temporary link can grant access to the entire archive. Server and proxy logs may contain that link. Do not send it through public support channels.
- Inspect file and database selections. Backups can contain personal data, plugin configuration, account records and credentials stored by other plugins. Diagnostic filtering cannot guarantee a log contains no sensitive information.
- Only restore archives from a trusted source. A restore can replace executable files, accounts and database content. Keep a rollback copy of the destination. Recheck administrator access, domain settings and integrations in isolation.
- If a link or archive is exposed, restrict access to the affected copy, assess what it contained and rotate any affected credentials through their issuers. Moving a local file does not retract a copy that was already downloaded.

## Maintenance scope

Report issues against the current candidate. No support window, incident response time or independent audit is promised. See [release checks](docs/RELEASE.md) before distributing a build.
