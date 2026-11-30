# Contributing to qoliber/ucp

Thank you for helping. This package is part of Qoliber's open-source [AI Readiness Suite](https://github.com/qoliber/ai-readiness-suite) for Magento 2 and Mage-OS.

## Report a problem

Open an [issue](https://github.com/qoliber/ucp/issues/new/choose) with your Magento or Mage-OS version, PHP version, the package version (`composer show qoliber/ucp`), what you did, what you expected and what happened. Logs from `var/log/` help. Do not report security problems in a public issue: see [SECURITY.md](SECURITY.md).

## Propose a change

1. Fork the repository and create a branch from `main`.
2. Make the change, with tests (see below), and add a line under `## [Unreleased]` in `CHANGELOG.md` in [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) format.
3. Open a pull request that says what changes for a store owner and why. Keep one concern per pull request.

## Code style

- PHP 8 with `declare(strict_types=1);`, constructor property promotion with `private readonly` dependencies, and no `final` classes, so Magento's interception and proxies keep working.
- Magento coding standard: `vendor/bin/phpcs --standard=Magento2 <changed files>` from a Magento root.
- Each PHP file starts with the project's header block naming the MIT licence.
- Depend on Magento's service contracts and declare every Magento module you use in `composer.json` and `etc/module.xml`.

## Tests

Tests live in `Test/` and run from a Magento installation that has this package installed (for example through a Composer path repository pointing at your clone):

```bash
vendor/bin/phpunit --bootstrap dev/tests/unit/framework/bootstrap.php vendor/qoliber/ucp/Test/Unit
```

Integration and Playwright suites, where the package has them, are described in its README. A change to behaviour needs a test that fails without it.

## Licence

By contributing you agree that your contribution is licensed under the [MIT licence](LICENSE.md) of this project.
