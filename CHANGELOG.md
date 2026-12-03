# Changelog

All notable changes to `andojoks/folio-studio-php` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the package follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.1.0] — 2026-12-03

### Added

- **Document options + presets** (`Folio\DocOptions`, identical names/values
  in folio-studio-js, folio-studio-builder and folio-studio-php):
  `validation` (`strict` | `lenient`), `pagination` (`auto` | `off`),
  `onOverflow` (`error` | `warn` | `clip`) and `missingFont`
  (`error` | `warn`), selectable via a `preset` (`strict`, `lenient`,
  `single-page`, `draft`); any explicitly passed option overrides the
  preset. Accepted on `Folio::fromTemplate()`, `Spec::buildDoc()` and the
  `Folio` constructor (and through `FolioFactory`). `Folio::warnings()` and
  `Folio::isOverflowed()` report what happened.
- **Auto-pagination** in `Spec::buildDoc()`: with `pagination: 'auto'`
  (the default) tables continue onto new pages (header repeats), text
  blocks taller than a page split across pages, and other overflowing
  elements move whole to the next page. With `pagination: 'off'`, overflow
  is governed by `onOverflow`; a single unbreakable element taller than a
  page is governed by `onOverflow` even with pagination on.
- **Strict validation**: NaN/infinite data values, missing required element
  fields, wrong-typed geometry, bad grade codes (report-card totals outside
  0–100, transcript grades outside A–F) and missing `{{placeholder}}` data
  in SVG templates throw named `Folio validation error: …` errors in strict
  mode; lenient mode coerces with a warning instead.
- **Missing-font handling**: `missingFont: 'error'` throws
  `Folio missing font: …` when a requested family is not registered at all;
  `'warn'` falls back to a registered font and records a warning
  (`Font\Registry::$missingFont`, `::$warnings`).
- **CI workflow** (`.github/workflows/ci.yml`): runs `php tests/run.php`
  on PHP 8.1/8.2/8.3 for every push and pull request.
- **Designer-specs documentation** in the README (project/element schema,
  `raw`, `defaultFonts`) and a document-options section.

### Fixed

- `Binder::lookup()` now splits `[n]` array-index segments
  (`{{signatories[0].name}}`, `{{companyLines[0]}}`,
  `{{billTo.lines[2]}}`), matching the JS engine (was silently empty).
- **Gradient/clip id scoping**: ids are now `lg{docId}-{n}` from a
  process-wide document sequence (mirroring the JS engine's `docSeq` /
  `_uid()`), so two SVGs embedded in one HTML page no longer collide on
  `lg1` (the certificate-gold-steals-the-header bug).
- **Spec gaps** (vs the builder's `js/model.js`): added the `path` element
  type, the `points` branch for custom-shape polygons, the `pattern` paint
  case (tile items replayed via `Canvas::pattern()`), and `cx`/`cy`/`r`
  on radial gradients. `Spec::newProject()` now includes `assets: []`,
  and `Spec::newElement()` deep-merges a partial `text` override instead
  of replacing the whole text object.
- **Remote-image offline behaviour**: template image assets that cannot be
  loaded (unreachable remote URL, missing file) are now skipped instead of
  failing the whole document (`Kit::safeImage()` guards every template
  image call). Verified offline with an unreachable logo URL.
- **README fixes**: the `Spec::buildDoc()` example now passes
  `['defaultFonts' => true]` (without it, laying out any text threw
  "No fonts registered"); the JS engine path is corrected to
  `folio-studio-js/src`; the test count is updated; the PHP/JS
  remote-image difference is documented (see README).

### Changed

- Removed the dead PHPUnit require-dev entry and `test-phpunit` script —
  the whole suite is the zero-dependency `tests/run.php`.
- `tests/` and `examples/` are excluded from the Packagist tarball
  (`.gitattributes` export-ignore + `composer.json` `archive.exclude`).

## [1.0.0] — 2026-12-02

- Initial Packagist release: builder API, SVG templates, designer specs,
  Blade/Laravel integration, PDF + SVG export, zero runtime dependencies.
