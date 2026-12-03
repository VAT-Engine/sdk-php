# Contributing

## Verify the SDK

Use a security-patched x86-64 PHP 8.3–8.6 runtime. CI uses Composer 2.11.3. Install the pinned development dependencies and run the same checks as CI. The transport tests use ext-curl, ext-openssl, ext-zlib and the OpenSSL command-line tool to create disposable loopback TLS peers.

```sh
composer validate --strict
composer install --no-scripts --no-plugins
composer check-platform-reqs
composer audit --locked
php vendor/bin/phpcs
php vendor/bin/phpstan analyse --no-progress
php -d zend.exception_ignore_args=0 vendor/bin/phpunit
```

On Linux, the lifecycle probe stalls and releases the threaded resolver in one PHP process. It logs monotonic return times, procfs resource snapshots and cleanup through verified loopback HTTPS recovery. It uses a C compiler and avoids real DNS traffic.

```sh
bash tests/support/check-dns-deadline.sh
```

With the [pinned Python dependencies](contract/tools/requirements.txt) installed, these commands run without backend or registry access.

```sh
python3 -B contract/tools/contract.py verify
python3 -B -m unittest discover -s contract/tools -v
python3 -B scripts/generate.py --check
python3 -B scripts/generate-core.py --check
```

Regenerate with `python3 -B scripts/generate.py` and review the diff. The contract, fixtures and generator are available in a Git clone. GitHub's VCS dist ZIP and Composer ZIP are deliberately limited to the Direct package.

To qualify the package, download the GitHub VCS ZIP for the exact checkout commit via the GitHub API. Then use that ZIP and a clean source checkout for the three independent Composer installs. Use `minimum` on PHP 8.3 and `current` on PHP 8.6. The install phase is offline. Each installed reference adapter makes one verified HTTPS call to a disposable loopback peer generated with OpenSSL.

```sh
revision=$(git rev-parse HEAD)
gh api "repos/VAT-Engine/sdk-php/zipball/$revision" > /tmp/sdk-php-vcs-dist.zip
python3 -B scripts/check_distribution.py \
  --revision "$revision" --profile minimum --vcs-zip /tmp/sdk-php-vcs-dist.zip
```

Use a separate branch and PR for each accepted milestone. Start with the [implementation plan](MD/IMPLEMENTATION_PLAN.md) and [shared requirements](MD/SHARED_REQUIREMENTS.md). Report the exact tested revision, commands and evidence still required in the PR. Changes to the CORE pin, operation policy or economic semantics require explicit review.

Run `git diff --check`, verify affected documentation links and lint the [executable examples](examples/README.md).
Exercise changed examples with an installed archive and synthetic data before review. Keep the generated
CORE reference and the public guides consistent with the pinned method signatures.

README, CHANGELOG, SECURITY and each optional package README are distribution inputs. If those
files change, compare complete member inventories and hashes against the previously approved ZIPs.
Build the replacement candidate twice and verify an offline installation. Record its own exact
source and checksums for review. Keep historical archive identities unchanged.

Build and test from the SDK checkout with pinned public inputs. Use synthetic fixtures and disposable services for local verification. Hosted writes require separate authorization. Keep workspace files, local agent instructions, private evidence and credentials outside tracked source and package archives.

Follow the [code of conduct](CODE_OF_CONDUCT.md). The project accepts changes under the [MIT license](LICENSE).
