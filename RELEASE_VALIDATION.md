# Release validation

## 1.1.0 merged with the UCP MCP integration (unreleased, not tagged)

Validation date: 2026-11-29. Branch `merge-ucp-1.1.0-20261129`, installed through a Composer path repository next to
`qoliber/ucp-mcp` in the AI Readiness Suite application: Mage-OS 4.0.0 (Magento 2.4.9), PHP 8.4, developer mode,
PHPUnit 12.5, no catalog.

| Check | Result |
| --- | --- |
| Unit suite | 179 tests and 442 assertions passed on PHP 8.4 |
| `qoliber/ucp-mcp` unit suite against this tree | 65 tests and 194 assertions passed |
| Storefront | The AI Readiness Audit of the default store view, with UCP and UCP MCP enabled, passed its UCP profile and MCP Server Card checks; the Protocol interceptor that UCP MCP's plugin needs is generated |

Not rerun on the merged tree: the integration suite, PHP 8.1, 8.2, 8.3 and 8.5, PHPStan, the coding standards and the
catalog checks against real products. The 2026-11-23 record below covers the tree before the merge.

## 1.1.0 (unreleased, not tagged)

Validation date: 2026-11-23. The package was installed from an export of this branch's commit through a Composer path
repository into a Mage-OS 2.2.2 (Magento 2.4.8-p4) application with PHP 8.3, MySQL 8.0, OpenSearch 2.19.4 and Smile
ElasticSuite 2.12.2.2 as the search engine, next to the Qoliber SEO Suite 2.10.1 modules and the Luma sample data.

| Check | Result |
| --- | --- |
| Composer manifest | `composer validate --strict` passed; the package's requirements resolved in the application |
| DI compilation | `setup:di:compile` passed with the package installed |
| Unit suite from the installed package | 179 tests passed on PHP 8.3 and 8.4. PHP 8.5: one error raised by Mage-OS 2.2.2's own catalog module (a deprecated `(double)` cast), which does not support 8.5. PHP 8.1 and 8.2: every file passes `php -l`; the application's dependencies need 8.3, so the suite was not run there |
| Native integration suite from the installed package | 86 tests and 1,086 assertions passed, none skipped, including the offline UCP schema contracts, fixed product tax, request budgets, multi-website stock and price parity |
| PHPStan level 8 (no baseline) | no errors beyond the ones the same environment reports for the 2026-10-13 tree, which lacks the Magento PHPStan extension (generated factories and magic methods) |
| Magento Coding Standard and PHPCompatibility 8.1+ | no errors or warnings |
| PSR-12 | 31 errors, all in the multi-line condition formatting the code already used (34 before this change) |

Live checks on the storefront over HTTPS, as a guest with a cached platform profile:

- Discovery answers 200 without a `Set-Cookie` header. Catalog POSTs start no PHP session; Magento's page cache sets
  its `private_content_version` cookie on every frontend POST, as it did in 1.0.0.
- A lookup of a variant SKU returns its configurable with `price_range` covering every variant (2200..3000 USD after
  one variant was repriced), that variant featured with `inputs` `exact`, and option values with their `id`.
- Search pages of 5 resume through the cursor without overlap; `limit` 51 answers 400 and a lookup of 51 IDs answers
  400 `request_too_large`.
- A `UCP-Agent` whose other member quotes a comma and `profile=` is accepted; a repeated `profile` key answers 400
  `invalid_profile_url`.

Not covered here: Chromium browser checks, licensed Adobe Commerce with category permissions or shared catalogs (the
guest catalog policy is tested with a stand-in module flag), production latency and gateway rate limits.

## 1.0.0

Package: `qoliber/ucp` 1.0.0. Validation date: 2026-10-10.

Native integration checks ran on MageOS 3.5.0 (Magento 2.4.9), PHP 8.4.26 and OpenSearch 2.19.4. PHP 8.1 and 8.2 unit checks used an isolated MageOS 1.0.6 runtime; PHP 8.3 through 8.5 used the current application dependencies. Browser checks ran on Luma on 2026-10-09, before the final code changes of 2026-10-10.

| Check | Result |
| --- | --- |
| Unit suite on PHP 8.1, 8.2, 8.3, 8.4 and 8.5 | 129 tests and 221 assertions passed per interpreter |
| Native integration suite | 79 tests and 989 assertions passed |
| Chromium admin, protocol and storefront checks | 21 tests passed on 2026-10-09; not rerun after the 2026-10-10 changes |
| Pinned UCP schema bundle | 48 schemas verified; 7 validator tests passed |
| PHPStan | Level 8 passed without a baseline or ignored errors |
| Magento Coding Standard, PSR-12 and PHPCompatibility | Passed without code errors or warnings |
| Rector, PHPMD, native XML schemas and DI compilation | Passed |
| Composer manifest | Strict validation passed |
| Standalone package autoload | Optimized PSR-4 generation passed on 2026-10-09; tests excluded from the production classmap |
| Composer dependency resolution | Dry run passed on 2026-10-09 against the locked MageOS 3.5.0 application dependencies; requirements unchanged since |

Regression coverage checks configurable parent stock restrictions, fixed product tax with guest VAT and currency conversion, numeric option names, equivalent-filter cursors, a 1,000-variant request work budget, anchor and inactive category filters, secure URLs on plain HTTP requests, and JSON list shapes. A repeated 200-variant all-out-of-stock lookup measured 25 SQL queries. A search page of 30 configurables measured about 110 queries, and a lookup of their variant IDs about 110. The load fixtures enforce 40 queries for configurable search, lookup and detail and 150 for the 30-configurable requests. With FPT enabled, a 50-product search whose products have no FPT value adds at most 2 queries.

The package uses the Qoliber author conventions, declares its runtime dependencies, and points to its source repository. The Magento application and QA tool manifests belong to the development project and are excluded from the standalone module repository.

Temporary integration databases and search indexes were removed after verification. Browser teardown restored the original product, store, admin, role and 2FA counts and configuration hash.

This evidence covers the environments listed above. Production latency, throughput and gateway rate limits require deployment checks. Other Magento versions, licensed Adobe Commerce, Hyvä, ElasticSuite and private-catalog adapters require their own integration qualification.
