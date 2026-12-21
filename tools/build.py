"""Check the standalone source and package only reviewed distribution files."""
import argparse
import hashlib
import os
from pathlib import Path
import re
import subprocess
import tempfile
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED

ROOT = Path(__file__).resolve().parents[1]
SLUG = "wp-clone-backup"
PLUGIN = ROOT / SLUG
FILES = """admin/class-wpcb-admin.php
admin/views/page-backup.php
admin/views/page-clone.php
admin/views/page-restore.php
admin/views/page-settings.php
assets/css/admin.css
assets/icon.svg
assets/js/admin.js
includes/class-wpcb-ajax.php
includes/class-wpcb-backup.php
includes/class-wpcb-database.php
includes/class-wpcb-filesystem.php
includes/class-wpcb-logger.php
includes/class-wpcb-plugin.php
includes/class-wpcb-restore.php
includes/class-wpcb-search-replace.php
includes/class-wpcb-zip-writer.php
readme.txt
uninstall.php
wp-clone-backup.php""".splitlines()
TESTS = ["run.php", "backup-flow.php", "privacy.php", "database.php"]

# A targeted packaging check, not a substitute for reviewing source and history.
RULES = {
    "private material": r"-----BEGIN (?:RSA |EC |OPENSSH |DSA |ENCRYPTED )?PRIVATE KEY-----",
    "service credential": r"\b(?:gh[pousr]_[a-zA-Z0-9]{30,}|github_pat_[a-zA-Z0-9_]{45,}|sk-(?:ant-|proj-)?[a-zA-Z0-9_-]{24,}|AKIA[A-Z0-9]{16}|AIza[A-Za-z0-9_-]{34,})",
    "embedded login": r"(?i)https?://[^\s/@:]+:[^\s/@]+@",
    "literal credential": r"""(?i)\b(?:password|passwd|api[_-]?key|secret|access_token|db_password)\b["']?\s*(?:=>|=|:|,)\s*["'][A-Za-z0-9./+=_-]{8,}["']""",
    "personal path": r"(?i)/(?:Users|home)/[^/\s]+/",
    "external updater": r"(?i)WPCB_GITHUB_REPO|WPCB_Updater",
}

def require(ok, message):
    if not ok:
        raise SystemExit(message)

def review(path):
    require(not path.is_symlink() and path.is_file() and ROOT in path.resolve().parents,
            f"Invalid file {path.name}")
    data = path.read_bytes()
    require(b"\x00" not in data, f"Binary data in {path.name}")
    text = data.decode("utf-8")
    for label, pattern in RULES.items():
        if re.search(pattern, text):
            raise SystemExit(f"Review {label} in {path.relative_to(ROOT)}")
    return data

def check():
    require(not PLUGIN.is_symlink(), "Unexpected plugin symlink")
    actual = set()
    for path in PLUGIN.rglob("*"):
        require(not path.is_symlink(), "Symlink inside plugin")
        if path.is_file():
            actual.add(path.relative_to(PLUGIN).as_posix())
    require(actual == set(FILES), "Review changes to the plugin file list before packaging")
    payload = {name: review(PLUGIN / name) for name in FILES}
    payload["LICENSE"] = review(ROOT / "LICENSE")
    main = payload[SLUG + ".php"].decode()
    readme = payload["readme.txt"].decode()
    match = re.search(r"(?m)^ \* Version:\s+(\d+\.\d+\.\d+)$", main)
    require(match, "Plugin header version missing")
    version = match[1]
    require("define('WPCB_VERSION', '" + version + "');" in main, "Version constant mismatch")
    require("Stable tag: " + version in readme.splitlines(), "Readme version mismatch")
    require(len(readme.split("\n\n", 2)[1]) <= 150, "Short description too long")
    require("Text Domain:       " + SLUG in main, "Text domain mismatch")
    require("GPLv3 or later" in main and "GPLv3 or later" in readme, "License mismatch")
    require(b"GNU GENERAL PUBLIC LICENSE" in payload["LICENSE"], "License copy missing")
    php = [PLUGIN / name for name in FILES if name.endswith(".php")]
    php += sorted((ROOT / "tests").glob("*.php"))
    for path in php:
        if path.parent == ROOT / "tests":
            review(path)
        subprocess.run(["php", "-l", str(path)], check=True, stdout=subprocess.DEVNULL)
    subprocess.run(["node", "--check", str(PLUGIN / "assets/js/admin.js")], check=True)
    print(f"Syntax OK for {len(php)} PHP files and admin.js. Metadata and release inventory OK.", flush=True)
    for test in TESTS:
        subprocess.run(["php", "-d", "error_reporting=-1", "-d", "allow_url_fopen=0",
                        "-d", "disable_functions=gethostbynamel,dns_get_record",
                        str(ROOT / "tests" / test)], check=True)
    return version, payload

def package(version, payload):
    dist = ROOT / "dist"
    require(not dist.is_symlink(), "Unexpected output symlink")
    dist.mkdir(exist_ok=True)
    target = dist / f"{SLUG}-{version}.zip"
    with tempfile.TemporaryDirectory(dir=dist) as scratch:
        stage = Path(scratch) / target.name
        with ZipFile(stage, "w") as z:
            for name, data in sorted(payload.items()):
                item = ZipInfo(f"{SLUG}/{name}", (1980, 1, 1, 0, 0, 0))
                item.create_system = 3
                item.external_attr = 0o100644 << 16
                z.writestr(item, data, compress_type=ZIP_DEFLATED, compresslevel=9)
        with ZipFile(stage) as z:
            require(z.testzip() is None and len(z.namelist()) == len(payload), "Invalid archive")
            for name, data in payload.items():
                require(z.read(f"{SLUG}/{name}") == data, f"Content mismatch in {name}")
        os.replace(stage, target)
    print(hashlib.sha256(target.read_bytes()).hexdigest(), target.name)

if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--check", action="store_true", help="Run checks without writing an archive")
    args = parser.parse_args()
    ver, files = check()
    if not args.check:
        package(ver, files)
