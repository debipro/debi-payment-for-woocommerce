# Debi Payment for WooCommerce

Official Debi payment gateway integration for WooCommerce.

This document is the **contributor / developer** README. End-user installation
and support documentation lives in [`README.txt`](README.txt), which is the
canonical file consumed by the [WordPress.org plugin
directory](https://wordpress.org/plugins/).

> The current plugin source (`debi-payment-for-woocommerce.php`, `debi.php`,
> `class-debipro-payment-gateway.php`, `uninstall.php`) is being rewritten on top of the
> `debi-php` and `debi-js` SDKs. The infrastructure in this branch
> (`refactor`) is the foundation for that rewrite. The scaffolding is
> intentionally lightweight and is not yet wired to publish anything.

---

## Requirements

- [Docker](https://www.docker.com/) (Desktop on macOS/Windows, Engine on Linux)
- [Node.js](https://nodejs.org/) 20+
- [Composer](https://getcomposer.org/) 2+
- PHP 7.4+ on the host (only for running PHPCS / PHPUnit locally; the
  workbench itself ships its own PHP via Docker)

## Quick start (single-site, the daily driver)

```bash
git clone https://github.com/debipro/debi-payment-for-woocommerce.git
cd debi-payment-for-woocommerce
git checkout refactor

# One-time install
composer install
npm install

# Boot the local WordPress + WooCommerce + Debi workbench
npm start
```

When `npm start` finishes:

- WordPress runs at **http://localhost:8888**
- wp-admin at **http://localhost:8888/wp-admin** (login: `admin` / `password`)
- The seeder has created 1 customer + 3 plain WC products and enabled the
  Debi gateway in sandbox mode.

Useful commands:

| Command | What it does |
|---|---|
| `npm start` | Start the single-site workbench |
| `npm stop` | Stop containers (data persists) |
| `npm run reset` | Destroy volumes and re-start from scratch |
| `npm run seed` | Re-run the seeder against the running env |
| `npm run shell` | Drop into a bash shell inside the WP container |
| `npm run lint` | Run PHPCS against `bin/` and `tests/` |
| `npm run lint:fix` | Auto-fix what PHPCBF can |
| `npm test` | Run the PHPUnit unit suite on the host (Brain Monkey, no WordPress) |
| `npm run test:integration` | Run the suite inside the wp-env `tests-cli` container (for future WP/WC integration tests) |

## Testing

Two layers, kept deliberately separate so each runs against the right toolchain:

- **Unit tests** (`tests/unit/`, Brain Monkey) do **not** boot WordPress. Run them
  on the host with the project's pinned PHPUnit — this is what `npm test`
  (`composer test`) and CI do. No Docker required, fast and deterministic.
- **Integration tests** (real WP/WC, when they land) belong inside the wp-env
  `tests-cli` container via `npm run test:integration`.

> [!IMPORTANT]
> Don't run the unit suite through `tests-cli`: that container ships its own
> global PHPUnit (for the WordPress core test framework), which shadows the
> plugin's pinned PHPUnit 9.6 and fails on the 9.6-style `phpunit.xml.dist`
> (`Call to undefined method PHPUnit\Framework\TestSuite::empty()`). Always let
> the unit suite use the vendored binary via `composer test`.

## Multisite profile

Your first real customer runs WordPress multisite, so we keep a first-class
multisite profile available behind opt-in commands:

```bash
npm run start:multisite
```

When this finishes:

- The multisite network runs at **http://localhost:8888**
- Network admin at **http://localhost:8888/wp-admin/network/**
- WooCommerce and Debi are **network-activated**
- Two subsites exist: `/shop-one/` and `/shop-two/`
- Each site (root + 2 subsites) has the same baseline seed data

Stop/reset commands mirror the single-site ones: `npm run stop:multisite`,
`npm run reset:multisite`.

### How profile switching works under the hood

`wp-env` does not accept a `--config` flag — it always reads `.wp-env.json`
from the current directory and, if present, merges `.wp-env.override.json`
on top of it.

We exploit that override hook:

- `.wp-env.json` is the committed single-site baseline.
- `.wp-env.multisite.json` is the committed multisite profile.
- `.wp-env.override.json` is **transient** (git-ignored).
- `npm start` removes any leftover override, then starts.
- `npm run start:multisite` copies the multisite profile into
  `.wp-env.override.json`, then starts.
- `npm stop` / `npm run stop:multisite` both remove the override on the
  way out, so the next start defaults to single-site.

Because both profiles use the same Docker project, **only one profile
runs at a time** (port 8888 in either case). To switch, stop the running
profile first; the cached containers/images are reused, so the swap is
fast.

## Repository layout

```text
debi-payment-for-woocommerce/
├── debi-payment-for-woocommerce.php   # plugin entry (placeholder — being rewritten)
├── debi.php                           # placeholder
├── class-debipro-payment-gateway.php  # placeholder
├── uninstall.php                      # placeholder
├── languages/                         # translations
├── README.txt                         # WordPress.org-facing readme
├── README.md                          # this file
│
├── .wp-env.json                       # default workbench (single-site)
├── .wp-env.multisite.json             # opt-in multisite profile
├── package.json                       # npm: wp-env + wp-scripts (dev only)
├── composer.json                      # composer: PHPCS / PHPUnit (dev only)
├── lib/debi-php/                      # vendored [debi/debi-php](https://packagist.org/packages/debi/debi-php) (shipped)
├── phpcs.xml.dist                     # WordPress + PHPCompatibility ruleset
├── phpunit.xml.dist                   # smoke test config
├── .distignore                        # what NOT to ship to WordPress.org
│
├── bin/                               # dev-only — excluded from release ZIP
│   ├── sync-debi-php.sh               # refresh lib/debi-php from a Packagist tag
│   ├── seed.php                       # idempotent seeder (auto-detects multisite)
│   └── fixtures.json                  # declarative seed data
│
├── tests/                             # dev-only — excluded from release ZIP
│   ├── bootstrap.php
│   └── unit/SmokeTest.php
│
└── .github/workflows/
    ├── ci.yml                         # PHPCS + PHPUnit + Plugin Check
    └── release.yml                    # tag-driven: WP.org SVN + GitHub Releases
```

## Updating the Debi PHP SDK

Runtime uses the **vendored** copy under `lib/debi-php/` (custom autoloader; no
Composer `vendor/` in the wordpress.org ZIP). Transport goes through
`WpDebiHttpClient` → `wp_remote_request`, so the SDK never needs its PSR-17/18
`DefaultClient` stack.

Do **not** hand-edit `lib/debi-php`. Sync from a published tag:

```bash
npm run sync:debi-php -- 0.2.1   # or: bin/sync-debi-php.sh 0.2.1
# omit the version to take the latest stable on Packagist
```

Then run `npm test`, commit the `lib/debi-php` diff, and drop any temporary
call-site workarounds the new SDK already fixes.

## Release pipeline

`.github/workflows/release.yml` runs on `v*` tags (and `workflow_dispatch`):

1. Build the distributable ZIP (`npm run package` / `.distignore`)
2. `10up/action-wordpress-plugin-deploy` to WordPress.org SVN
3. `softprops/action-gh-release` with the same ZIP

Before tagging: bump `Version` / `Stable tag`, set `Tested up to` current, and
confirm Plugin Check is green on the tag.

## Contributing

1. Branch off `main`.
2. `npm run lint && npm test` should be green before opening a PR.
3. CI runs PHPCS, PHPUnit, and the
   official [Plugin Check](https://wordpress.org/plugins/plugin-check/)
   action. A full WP-version + single/multisite matrix lands together with
   real integration tests in the rewrite.

## License

GPL-2.0-or-later — see [`README.txt`](README.txt) for full terms.
