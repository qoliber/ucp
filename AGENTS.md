# AGENTS.md

Guidance for AI coding agents and assistants working on this repository.

`qoliber/ucp` is a Magento 2 / Mage-OS module, part of Qoliber's open-source [AI Readiness Suite](https://github.com/qoliber/ai-readiness-suite), which makes a store readable, searchable and shoppable by AI agents. [README.md](README.md) describes what it does and how it is configured; read it before changing behaviour.

## Rules

- PHP `declare(strict_types=1);`, `private readonly` constructor properties, no `final` classes, so Magento's interception and proxies keep working. Each PHP file keeps the header block naming the MIT licence.
- Respect the PHP and Magento range in `composer.json`: code must parse and run on the oldest PHP version it allows.
- Storefront responses must stay correct behind Magento's full-page cache and Varnish: vary on what changes a response, and invalidate cached data when the entity behind it changes, including through mass actions and imports.
- Declare every Magento module the code uses in `composer.json` and `etc/module.xml`.
- Behaviour changes need an entry in `CHANGELOG.md` and an update to the documentation.

## Tests

Run the tests from a Magento root with this package installed:

```bash
vendor/bin/phpunit --bootstrap dev/tests/unit/framework/bootstrap.php vendor/qoliber/ucp/Test/Unit
```

Other suites in `Test/` are described in the README. The suite's integration tests in [qoliber/ai-readiness-suite](https://github.com/qoliber/ai-readiness-suite/tree/main/tests/playwright) check that every agent surface agrees on the catalog; run them after changes that affect what agents see.
