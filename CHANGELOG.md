# Changelog

All notable changes to `qoliber/ucp` are listed here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow
[Semantic Versioning](https://semver.org/).

## [1.1.0] - Unreleased

The audit fixes of the SEO Suite review (2026-11), ported onto the work prepared after 1.0.0 (2026-10-13), and the
UCP MCP integration from the m2-ucp development repository (2026-11-26). Not tagged: held until the standalone package
is verified.

### Added

- **`Protocol::negotiateProfile()` is public**, so the optional `qoliber/ucp-mcp` transport negotiates the catalog
  capability from the same onboarded platform profiles as the REST endpoints. `qoliber/ucp-mcp` requires 1.1.

### Security

- **UCP no longer publishes a store whose guest catalog is narrowed by a permission system it cannot evaluate.** With
  Adobe Commerce category permissions or B2B shared catalogs enabled on a store, discovery and every catalog operation
  answer `404 catalog_restricted` instead of listing products those guests cannot see. Another private-catalog module
  can be added to the `restrictions` argument of `Qoliber\Ucp\Model\GuestCatalogPolicy` in `di.xml`.

### Fixed

- **The wrong kind of GID no longer resolves.** A Product GID of a child that is not visible on its own resolved to the
  parent's variant, and a Variant GID of a configurable reached the projection; both now return `not_found`. Every
  identifier UCP publishes still resolves, and a SKU resolves either way.
- **The `UCP-Agent` header is parsed as a full RFC 8941 Dictionary.** A conformant header whose other members quote a
  comma or the text `profile=` is no longer rejected; malformed fields, a profile that is not a String and repeated keys
  still return `invalid_profile_url`.
- **Platform profiles placed directly in `env.php` or `config.php` that are not a JSON object** (a list, a string, a
  number) are logged as an error naming the store, instead of silently rejecting every platform. An unset value is not
  logged.
- Product, variant and image URLs use the store's secure base URLs when a request reached the endpoint over HTTP.
- List fields reject `{}` instead of reading it as an empty list.
- A malformed `UCP-Agent`, `Request-Id` or `Content-Type` header value answers HTTP 400 (`invalid_profile_url`,
  `invalid_request_id` or `invalid_request`) instead of a server error written to the Magento log.

### Changed
- Released under the MIT licence; the source is public at https://github.com/qoliber/ucp

- **Variant options and option values carry the attribute option's stable `id`** next to the label, so values that
  share a label can be told apart. A selection may name the `id`; it is then matched by `id`, otherwise by name and
  label. A selection repeated identically counts once; two different values of one option are still refused.
- Category filters and product `categories` come from Magento's category product index: an anchor category matches
  its subcategories' products, and inactive categories and categories outside the store's root match nothing.
- Configurable parents, children, categories, catalog-rule prices and stock statuses load in shared batches: a search
  page of 30 configurables takes about 110 queries (the test budget is 150). Products without a fixed product tax
  value are found with one batched query.
- Every request is bounded by the 1,000-variant work budget: a product that cannot fit is reported with
  `catalog_request_limit` and search always advances through its cursor.
- Requires `laminas/laminas-http`, whose header exceptions the endpoints translate.

### Tests

- Unit: the guest catalog policy, the RFC 8941 parser, option value ids (a selection by `id` among values sharing a
  label), member order, two values of one option, availability signals under partial selection, profile values that
  are not a JSON object, selection validation (`id` type and length, identical repeats).
- Integration: `GuestCatalogPolicyTest` (restricted stores are never projected or advertised, through the real
  controllers and discovery), `testWrongGidKindDoesNotResolve`, selection on a real configurable by reversed members
  and by value `id`; existing detail tests expect the option value `id` in `selected` and `options`.

## [1.0.0] - 2026-10-09

### Added

- Discovery for AI shopping agents at `/.well-known/ucp`, following the UCP 2026-08-25 catalog specification.
- Catalog search, batch lookup and product detail with guest prices, localized product data, configurable variants, option selection and website stock.
- Merchant-maintained platform profiles: only onboarded agent platforms are served, and the module never fetches remote URLs.
- Lookups with more than 50 IDs return a `request_too_large` error.
- Unreadable platform profiles are written to the Magento log.

### Changed

- Settings moved to **Stores → Configuration → Qoliber → UCP Catalog**. Saved settings carry over.
- Products with more than 200 variants are skipped in search and lookup with a `catalog_complexity_limit` message instead of failing the whole response.
- Search and lookup show the first variant a shopper can buy.
- Product detail requested by variant ID shows every option value and selects that variant.
- Text search returns only products visible in search, as the storefront does.
- Discovery and catalog requests no longer start a PHP session.
- Catalog data loads in batches: a configurable product with 200 variants now costs about 20 database queries in search instead of more than 800.
- Parent and child stock statuses load in batches, including when every variant is out of stock.
- Requests project at most 1,000 variants. Search continues through a cursor; lookup reports IDs that exceed the budget with `catalog_request_limit`.
- Requires `magento/module-backend`, `magento/module-catalog-rule` and `magento/module-inventory-sales`.
- Fixed product tax pricing also requires `magento/module-weee` and `magento/module-quote`.

### Fixed

- Configurable variants are unavailable when their parent is out of stock.
- Prices include fixed product tax according to catalog display and VAT settings, before currency conversion and rounding.
- Numeric configurable option names remain strings in protocol responses and option selections.
- Search cursors accept equivalent filters regardless of JSON key order or category order and duplicates.
- Prices match checkout on PHP 8.4 and 8.5; some taxed prices were one cent too low.
- Guest prices use the tax class Magento applies to guests.
- Saving more than 64 KiB of platform profiles is refused instead of being silently cut off, which blocked every agent.
- Option selections match regardless of the order of `name` and `label` in the request.
- Product descriptions no longer contain Page Builder CSS or CMS directives, and an empty description falls back to the short description.
- `price_range` always covers every variant of the product.
- SKU lookups ignore letter case.
- Invalid requests return HTTP 400; problems with catalog data return HTTP 500 and are logged.
