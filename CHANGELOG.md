# Changelog

All notable changes to `adamblansett/laravel-migration-lock-check` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.0] - 2026-12-29

### Added

- Added `.github/workflows/release-verify.yml` to run strict `composer validate`, PHP syntax linting, and PHPUnit across PHP 8.2, 8.3, and 8.4 on published releases and manual dispatch.

### Changed

- Tagged `v0.2.0` release for Packagist version synchronization (no `version` key in `composer.json`).

## [0.1.0] - 2026-12-08

### Added

- Static PHP token analyzer (`MigrationLockAnalyzer`) for Laravel migrations targeting PostgreSQL (`pgsql`) and MySQL (`mysql`).
- Eight zero-downtime migration safety rules (`LMIG-001` through `LMIG-008`):
  - `LMIG-001`: Non-nullable column added in `Schema::table` without `->nullable()` or `->default(...)`.
  - `LMIG-002`: Column alteration via `->change()` risking table rewrites and `ACCESS EXCLUSIVE` locks.
  - `LMIG-003`: DDL migrations missing a `lock_timeout` / `statement_timeout` / `lock_wait_timeout` guard.
  - `LMIG-004`: Foreign key definitions missing an accompanying `->index()` or `->unique()`.
  - `LMIG-005`: Embedded DML data backfills (`DB::table()->update()`, `Model::chunk()`, raw `UPDATE`/`INSERT`/`DELETE`) inside `up()`.
  - `LMIG-006`: Blocking index creation without `CONCURRENTLY` (PostgreSQL) or `ALGORITHM=INPLACE` / `LOCK=NONE` / `->algorithm('inplace')` (MySQL).
  - `LMIG-007`: Destructive `dropColumn`, `dropConstrainedForeignId`, `Schema::drop`, or `Schema::dropIfExists` without `@expand-contract` or `@migration-lock-ignore`.
  - `LMIG-008`: In-place `renameColumn`, `$table->rename()`, or `Schema::rename()` breaking rolling deployments.
- Artisan command `php artisan migrate:lock-check` with `--path=`, `--driver=`, `--after=`, `--json`, `--sarif`, and `--fail-on=` options.
- `MigrationLockAnalyzer::analyzeDirectory()` and lexical `--after=` migration filename filtering to grandfather legacy migrations in CI.
- `SarifFormatter::toSarif()` generating valid SARIF 2.1.0 JSON reports with rule metadata for `LMIG-001`–`LMIG-008` for GitHub Code Scanning.
- Inline comment suppression (`@expand-contract`, `@safe-drop`, `@migration-lock-ignore`) and publishable `config/migration-lock-check.php`.
- Orchestra Testbench unit and feature test suite.
