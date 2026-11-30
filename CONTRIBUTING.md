# Contributing

Use a separate branch and PR for each accepted milestone. Start with the [implementation plan](MD/IMPLEMENTATION_PLAN.md) and [shared requirements](MD/SHARED_REQUIREMENTS.md). Report the exact tested revision, commands and evidence still required in the PR. Changes to the CORE pin, operation policy or economic semantics require explicit review.

PHP-00 contains documentation and repository hygiene. Run `git diff --check` and verify affected local links. PHP-01 and PHP-02 will add the offline contract verifier and Composer checks.

Build and test from the SDK checkout with pinned public inputs. Use synthetic fixtures and disposable services for local verification. Hosted writes require separate authorization. Keep workspace files, local agent instructions, private evidence and credentials outside tracked source and package archives.

Follow the [code of conduct](CODE_OF_CONDUCT.md). The project accepts changes under the [MIT license](LICENSE).
