#!/usr/bin/env python3
"""Verify exact Direct package files and install all three distribution routes."""

import argparse
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import shutil
import stat
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[1]
PACKAGE = "vat-engine/sdk"
ROOT_FILES = {"composer.json", "README.md", "LICENSE", "CHANGELOG.md", "SECURITY.md"}
RUNTIME_FILES = {"src/Platform.php", "src/Generated/Schema.php", "src/Generated/OperationPolicy.php"} | {
    f"src/Wire/{name}.php" for name in
    ("JsonDocument", "Model", "ResponseMode", "SchemaValidator", "WireCodec", "WireException")
} | {
    f"src/Transport/{name}.php" for name in (
        "Adapter", "BaseUrl", "CurlAdapter", "Failure", "Invocation", "Options",
        "Request", "Response", "ResponseCollector", "Transport", "TransportException", "WebResolverProfile",
    )
} | {
    f"src/Client/{name}.php" for name in (
        "Circuit", "Client", "ClientException", "Environment", "HttpFailure",
        "ReplayPolicy", "ResilienceOptions", "Scope", "TrustedBinding", "WorkerResolverBudget",
    )
} | {
    "src/ApiResponse.php", "src/Download.php", "src/Dto/Record.php", "src/PreparedDownload.php",
    "src/Internal/OperationClient.php", "src/Internal/Paginator.php", "src/Internal/SupplyReferences.php",
} | set(json.loads((ROOT / "scripts/core-api-files.json").read_text()))
ENV = {
    **os.environ,
    "COMPOSER_DISABLE_NETWORK": "1",
    "COMPOSER_NO_INTERACTION": "1",
    "GIT_TERMINAL_PROMPT": "0",
}


def run(*args, cwd=ROOT, capture=False, env=ENV):
    return subprocess.run(
        args, cwd=cwd, env=env, check=True, stdout=subprocess.PIPE if capture else None,
    ).stdout


def tracked_package(revision):
    paths = run("git", "ls-tree", "-r", "--name-only", revision, capture=True).decode().splitlines()
    return {
        path: run("git", "show", f"{revision}:{path}", capture=True)
        for path in paths if path in ROOT_FILES | RUNTIME_FILES
        or PurePosixPath(path).parent.as_posix() == "src/Generated/Model" and path.endswith(".php")
    }


def check_zip(path, expected, rooted):
    with zipfile.ZipFile(path) as archive:
        entries = [item for item in archive.infolist() if not item.is_dir()]
        if rooted and len({PurePosixPath(item.filename).parts[0] for item in entries}) != 1:
            raise ValueError(f"{path.name} does not have a single VCS archive prefix")
        observed = set()
        for item in entries:
            parts = PurePosixPath(item.filename).parts
            if item.filename.startswith("/") or ".." in parts or "\\" in item.filename:
                raise ValueError(f"unsafe archive entry in {path.name}")
            name = "/".join(parts[1:] if rooted else parts)
            if stat.S_ISLNK(item.external_attr >> 16) or name in observed or name not in expected:
                raise ValueError(f"unexpected archive entry {name}")
            if archive.read(item) != expected[name]:
                raise ValueError(f"changed archive bytes for {name}")
            observed.add(name)
        if observed != expected.keys():
            raise ValueError(f"missing archive paths: {sorted(expected.keys() - observed)}")
    print(f"{path.name}: {len(observed)} exact files, SHA-256 {hashlib.sha256(path.read_bytes()).hexdigest()}", flush=True)


def install(base, route, repository, revision, args, expected, version="dev-qualification"):
    consumer = base / route
    consumer.mkdir()
    profile = [] if args.profile == "current" else ["--prefer-lowest"]
    subject = {
        "repositories": [repository, {"packagist.org": False}],
        "require": {PACKAGE: version},
        "config": {"allow-plugins": False},
    }
    (consumer / "composer.json").write_text(json.dumps(subject))
    shutil.copyfile(ROOT / "tests/consumer/smoke.php", consumer / "smoke.php")
    prefer = "--prefer-source" if route == "source" else "--prefer-dist"
    env = {**ENV, "COMPOSER_HOME": str(consumer / ".composer")}
    if route == "source":
        # Composer's no-network mode also refuses an uncached local Git source.
        # Packagist is disabled and Git can use only the disposable file repository.
        env.pop("COMPOSER_DISABLE_NETWORK")
        env["GIT_ALLOW_PROTOCOL"] = "file"
    run(args.composer, "update", "--no-plugins", "--no-scripts", "--no-dev", "--no-audit",
        prefer, *profile, cwd=consumer, env=env)
    run(args.composer, "check-platform-reqs", "--no-dev", cwd=consumer, env=env)
    lock = json.loads((consumer / "composer.lock").read_text())
    if [package["name"] for package in lock["packages"]] != [PACKAGE] or lock["packages-dev"]:
        raise ValueError("the Direct package unexpectedly installed dependencies")
    if lock["packages"][0]["source" if route == "source" else "dist"]["reference"] != revision:
        raise ValueError("the consumer resolved a different source revision")
    package = consumer / "vendor" / PACKAGE
    paths = [path for path in package.rglob("*") if path.is_file() and ".git" not in path.relative_to(package).parts]
    observed = {path.relative_to(package).as_posix() for path in paths}
    for path, data in expected.items():
        if (package / path).read_bytes() != data:
            raise ValueError(f"installed package has changed bytes for {path}")
    if route == "source":
        source_paths = set(run("git", "ls-tree", "-r", "--name-only", revision, capture=True).decode().splitlines())
        if observed != source_paths:
            raise ValueError("source install added or omitted tracked files")
    elif observed != expected.keys():
        raise ValueError("installed dist file list differs from the archive allowlist")
    run(args.php, "smoke.php", cwd=consumer)
    run(args.php, str(ROOT / "tests/consumer/reference-https.php"), cwd=consumer)
    print(f"Verified {route} using the {args.profile} consumer profile", flush=True)
    return consumer


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--vcs-zip", type=Path, required=True)
    parser.add_argument("--profile", choices=["minimum", "current"], required=True)
    parser.add_argument("--revision", default="HEAD")
    parser.add_argument("--composer", default="composer")
    parser.add_argument("--php", default="php")
    args = parser.parse_args()
    revision = run("git", "rev-parse", "--verify", f"{args.revision}^{{commit}}", capture=True).decode().strip()
    expected = tracked_package(revision)
    if not (ROOT_FILES | RUNTIME_FILES) <= expected.keys():
        raise ValueError("incomplete Direct file allowlist")
    check_zip(args.vcs_zip, expected, rooted=True)
    with tempfile.TemporaryDirectory(prefix="vat-sdk-distribution-") as directory:
        base = Path(directory)
        bare = base / "source.git"
        run("git", "init", "--bare", "--initial-branch=qualification", str(bare))
        run("git", "push", "--no-verify", str(bare), f"{revision}:refs/heads/qualification")
        clean = base / "archive-source"
        run("git", "clone", "--no-hardlinks", str(bare), str(clean))
        for name in ("AGENTS.md", "src/.env.local", "src/synthetic.key", "evidence/local.txt",
                     "vendor/dev.php", "packages/durable/placeholder.php"):
            canary = clean / name
            canary.parent.mkdir(exist_ok=True, parents=True)
            canary.write_text("Synthetic exclusion marker\n")
        archive = base / "composer-direct.zip"
        run(args.composer, "archive", "--format=zip", f"--dir={base}", "--file=composer-direct",
            "--no-plugins", "--no-scripts", cwd=clean)
        check_zip(archive, expected, rooted=False)
        config = json.loads(expected["composer.json"])
        for route, artifact in [("composer-archive", archive), ("vcs-dist", args.vcs_zip.resolve())]:
            package = {key: config[key] for key in ("name", "type", "require", "autoload")}
            package.update(version="dev-qualification", dist={
                "type": "zip", "url": artifact.as_uri(), "reference": revision,
                "shasum": hashlib.sha1(artifact.read_bytes(), usedforsecurity=False).hexdigest(),
            })
            install(base, route, {"type": "package", "package": package}, revision, args, expected)
        install(base, "source", {"type": "git", "url": bare.as_uri()}, revision, args, expected)


if __name__ == "__main__":
    main()
