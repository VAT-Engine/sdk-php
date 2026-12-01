#!/usr/bin/env python3
"""Build a reproducible Composer candidate and qualify its offline installation."""

import argparse
from datetime import datetime, timezone
import hashlib
import json
from pathlib import Path
import shutil
import stat
import tarfile
import tempfile
import zipfile

from check_distribution import ENV, PACKAGE, ROOT, check_zip, install, run, tracked_package


COMPOSER_VERSION = "2.11.3"
CANDIDATE_VERSION = "0.1.0-RC1"
ARCHIVE_NAME = "vat-engine-sdk-0.1.0-RC1.zip"


def build(base, exported, composer, env):
    base.mkdir()
    source = base / "source"
    source.mkdir()
    with tarfile.open(exported, "r:") as archive:
        archive.extractall(source, filter="data")
    run(composer, "archive", "--format=zip", f"--dir={base}", f"--file={ARCHIVE_NAME[:-4]}",
        "--no-plugins", "--no-scripts", cwd=source, env={
            **env, "COMPOSER_HOME": str(base / "composer"),
        })
    return base / ARCHIVE_NAME


def normalize_composer_zip(archive, expected, epoch):
    check_zip(archive, expected, rooted=False)
    canonical = archive.parent / "normalized" / ARCHIVE_NAME
    canonical.parent.mkdir()
    timestamp = datetime.fromtimestamp(epoch, timezone.utc).timetuple()[:6]
    with zipfile.ZipFile(archive) as source, zipfile.ZipFile(canonical, "x") as target:
        for name in sorted(expected):
            entry = zipfile.ZipInfo(name, date_time=timestamp)
            entry.create_system = 3
            entry.external_attr = (stat.S_IFREG | 0o644) << 16
            target.writestr(entry, source.read(name), compress_type=zipfile.ZIP_STORED)
    return canonical


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--revision", default="HEAD")
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--composer", default="composer")
    parser.add_argument("--php", default="php")
    parser.add_argument("--profile", default="current", choices=["minimum", "current"])
    args = parser.parse_args()
    args.output = args.output.resolve()
    outputs = [ARCHIVE_NAME, "candidate.json", "SHA256SUMS"]
    if any((args.output / name).exists() for name in outputs):
        raise SystemExit("Candidate output already exists. Use a fresh directory.")

    revision = run("git", "rev-parse", "--verify", f"{args.revision}^{{commit}}", capture=True).decode().strip()
    tree = run("git", "rev-parse", f"{revision}^{{tree}}", capture=True).decode().strip()
    epoch = run("git", "show", "-s", "--format=%ct", revision, capture=True).decode().strip()
    env = {**ENV, "TZ": "UTC", "LC_ALL": "C", "SOURCE_DATE_EPOCH": epoch, "COMPOSER_ROOT_VERSION": CANDIDATE_VERSION}
    composer = run(args.composer, "--version", "--no-ansi", env=env, capture=True).decode().splitlines()[0]
    if composer.split()[0:3] != ["Composer", "version", COMPOSER_VERSION]:
        raise SystemExit(f"Use pinned Composer {COMPOSER_VERSION} for qualification.")
    php = run(args.php, "-r", "echo PHP_VERSION;", env=env, capture=True).decode()
    expected = tracked_package(revision)
    contract = run("git", "show", f"{revision}:contract/openapi.yaml", capture=True)
    with tempfile.TemporaryDirectory(prefix="vat-php-candidate-") as directory:
        base = Path(directory)
        exported = base / "source.tar"
        run("git", "archive", "--format=tar", f"--output={exported}", revision)
        first = normalize_composer_zip(build(base / "one", exported, args.composer, env), expected, int(epoch))
        second = normalize_composer_zip(build(base / "two", exported, args.composer, env), expected, int(epoch))
        check_zip(first, expected, rooted=False)
        check_zip(second, expected, rooted=False)
        payload = first.read_bytes()
        if payload != second.read_bytes():
            raise SystemExit("The two clean Composer archive builds differ.")
        sha256 = hashlib.sha256(payload).hexdigest()
        package = json.loads(expected["composer.json"])
        metadata = {k: package[k] for k in ("name", "type", "require", "autoload")}
        metadata.update(version=CANDIDATE_VERSION, dist={
            "type": "zip", "url": first.as_uri(), "reference": revision,
            "shasum": hashlib.sha1(payload, usedforsecurity=False).hexdigest(),
        })
        consumer = install(base, "exact-candidate", {"type": "package", "package": metadata},
                           revision, args, expected, version=CANDIDATE_VERSION)
        run(args.php, str(ROOT / "tests/consumer/outage.php"), cwd=consumer)
        manifest = {
            "package": PACKAGE, "candidateVersion": CANDIDATE_VERSION, "file": ARCHIVE_NAME,
            "sha256": sha256, "sha512": hashlib.sha512(payload).hexdigest(),
            "sourceCommit": revision, "sourceTree": tree, "sourceDateEpoch": int(epoch),
            "openapiSha256": hashlib.sha256(contract).hexdigest(), "files": len(expected),
            "composer": composer, "php": php, "consumerProfile": args.profile,
            "archiveFormat": "ZIP_STORED with UTC Git commit timestamps and 0644 file modes",
        }
        args.output.mkdir(parents=True, exist_ok=True)
        with (args.output / ARCHIVE_NAME).open("xb") as destination, first.open("rb") as source:
            shutil.copyfileobj(source, destination)
        with (args.output / "candidate.json").open("x") as destination:
            json.dump(manifest, destination, indent=2)
            destination.write("\n")
        with (args.output / "SHA256SUMS").open("x") as destination:
            destination.write(f"{sha256}  {ARCHIVE_NAME}\n")
        print(json.dumps(manifest), flush=True)


if __name__ == "__main__":
    main()
