# Contributing

The installable plugin lives in [wp-clone-backup/](wp-clone-backup/). Keep fixtures synthetic and changes small enough to review. Use the [private reporting guidance](SECURITY.md) for security-sensitive findings.

## Run the checks

From the project root, use Python 3.9+, Node.js and PHP CLI with the ZIP extension. The local checks use no external services or credentials.

```sh
python3 tools/build.py --check
python3 tools/build.py
```

The first command runs syntax checks, standalone PHP fixtures, metadata consistency checks and a targeted scan of the release files. The second also creates the installable archive under `dist/` and prints its SHA-256 digest. The installer is built from an explicit list. Review additions to that list as carefully as code changes.

## Send a change

1. Explain the problem with a small, synthetic example. Give WordPress and PHP versions and the relevant environment limits.
2. Add a regression test for the intended behavior. Verify that a failed or cancelled job leaves earlier good backups intact.
3. Keep administrator checks and request verification in place. Escape output, validate server inputs and avoid logging personal or access data.
4. Document effects on existing archives, interrupted jobs and storage. Include the manual recovery checks actually performed.
5. Submit source changes under GPL-3.0-or-later. Omit generated ZIPs, data exports, installation settings and real-world logs.

For an independent extension, prefer [the documented hooks](docs/EXTENDING.md) over modifications to the job engine. A good first contribution is a reproducible restore result on a fresh test installation with a non-default database prefix.
