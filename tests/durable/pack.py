#!/usr/bin/env python3
"""Build a standalone offline Composer consumer of all three physical ZIPs."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import zipfile


ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "scripts"))

from build_candidate import ARCHIVE_NAME, build, normalize_composer_zip  # noqa: E402
from check_distribution import tracked_package  # noqa: E402

RC1_SHA256 = "b415a00a56504052137518706387ba3dcc64a00af0a3fcbcf535cc528e1b9969"
DIRECT_REVISION = "027383f3d7cffaf4218c4c772880fcfcd0d0d895"
PACKAGES = ("durable", "durable-postgres")


def run(*command, cwd=ROOT, env=None):
    subprocess.run(command, cwd=cwd, env=env, check=True)


def package_repository(archive, version):
    with zipfile.ZipFile(archive) as zip_file:
        manifest = json.loads(zip_file.read("composer.json"))
    return {"type": "package", "package": {
        **{key: manifest[key] for key in ("name", "type", "require", "autoload")},
        "version": version,
        "dist": {
            "url": archive.as_uri(),
            "type": "zip",
            "shasum": hashlib.sha1(archive.read_bytes(), usedforsecurity=False).hexdigest(),
        },
    }}


def pack(name, work, composer, env):
    source = ROOT / "packages" / name
    staged = work / name
    staged.mkdir()
    # Explicitly stage only the intended distribution files, even in a dirty source directory.
    expected = {"composer.json", "LICENSE", "README.md"}
    expected.update(path.relative_to(source).as_posix() for path in (source / "src").glob("*.php"))
    if name == "durable-postgres":
        expected.update({"migrations/001.sql", "migrations/002.sql"})
    for entry in sorted(expected):
        path = source / entry
        if not path.is_file() or path.is_symlink():
            raise SystemExit(f"Unsupported package file {entry}")
        destination = staged / entry
        destination.parent.mkdir(exist_ok=True)
        shutil.copyfile(path, destination)
    run(composer, "validate", "--strict", cwd=staged, env=env)
    run(composer, "archive", "--format=zip", f"--dir={work}", f"--file={name}",
        "--no-plugins", "--no-scripts", cwd=staged, env=env)
    archive = work / f"{name}.zip"
    with zipfile.ZipFile(archive) as zip_file:
        actual = [entry.filename for entry in zip_file.infolist() if not entry.is_dir()]
        if sorted(actual) != sorted(expected):
            raise SystemExit(f"{name} archive file set changed")
        for entry in actual:
            if zip_file.read(entry) != (source / entry).read_bytes():
                raise SystemExit(f"{name} archive member changed: {entry}")
    print(f"{archive.name} sha256={hashlib.sha256(archive.read_bytes()).hexdigest()}", flush=True)
    return archive


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("work", type=Path)
    parser.add_argument("--direct-archive", type=Path)
    args = parser.parse_args()
    work = args.work.resolve()
    work.mkdir(parents=True)
    composer = os.environ.get("PHP09_COMPOSER", "composer")
    env = {**os.environ, "COMPOSER_HOME": str(work / "composer-home"),
           "COMPOSER_DISABLE_NETWORK": "1", "COMPOSER_NO_INTERACTION": "1", "COMPOSER_ALLOW_SUPERUSER": "1"}

    direct = args.direct_archive
    if direct is None:
        exported = work / "direct.tar"
        run("git", "archive", "--format=tar", f"--output={exported}", DIRECT_REVISION)
        direct = normalize_composer_zip(
            build(work / "direct", exported, composer, {**env, "COMPOSER_ROOT_VERSION": "0.1.0-RC1"}),
            tracked_package(DIRECT_REVISION),
        )
    direct = direct.resolve()
    if direct.name != ARCHIVE_NAME or hashlib.sha256(direct.read_bytes()).hexdigest() != RC1_SHA256:
        raise SystemExit("Direct archive differs from accepted RC1")
    with zipfile.ZipFile(direct) as zip_file:
        if any(name.startswith(("packages/", "migrations/")) for name in zip_file.namelist()):
            raise SystemExit("Direct archive contains durable components")

    archives = [pack(name, work, composer, {**env, "COMPOSER_ROOT_VERSION": "0.1.0-alpha.1"}) for name in PACKAGES]
    repos = [package_repository(direct, "0.1.0-RC1")]
    repos.extend(package_repository(archive, "0.1.0-alpha.1") for archive in archives)
    consumer = work / "consumer"
    consumer.mkdir()
    (consumer / "composer.json").write_text(json.dumps({
        "require": {"vat-engine/durable-postgres": "0.1.0-alpha.1"},
        "minimum-stability": "alpha",
        "repositories": [*repos, {"packagist.org": False}],
        "config": {"allow-plugins": False},
    }))
    run(composer, "install", "--no-plugins", "--no-scripts", "--prefer-dist", cwd=consumer, env=env)
    run(composer, "check-platform-reqs", cwd=consumer, env=env)
    for archive, repository in zip([direct, *archives], repos, strict=True):
        package = repository["package"]["name"]
        installed = consumer / "vendor" / package
        with zipfile.ZipFile(archive) as zip_file:
            files = [entry.filename for entry in zip_file.infolist() if not entry.is_dir()]
            if any(not (installed / name).is_file()
                   or (installed / name).read_bytes() != zip_file.read(name) for name in files):
                raise SystemExit(f"Consumer did not install exact archive bytes: {package}")
    print(f"Installed exact Direct RC1 {RC1_SHA256} and both opt-in ZIPs offline", flush=True)


if __name__ == "__main__":
    main()
