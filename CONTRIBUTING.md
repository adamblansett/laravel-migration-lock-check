# Contributing to `adamblansett/laravel-migration-lock-check`

Thank you for your interest in contributing! This guide covers local setup, coding standards, and how to submit changes.

## Local Development Setup

1. Clone the repository and install dependencies:

   ```bash
   git clone https://github.com/adamblansett/laravel-migration-lock-check.git
   cd laravel-migration-lock-check
   composer install
   ```

2. Verify PHP syntax and run the test suite:

   ```bash
   find src tests config -name '*.php' -print0 | xargs -0 -n1 php -l
   vendor/bin/phpunit --testdox
   ```

3. Validate `composer.json`:

   ```bash
   composer validate --strict
   ```

## Coding Standards

- Target **PHP 8.2+** with `declare(strict_types=1);` at the top of every PHP file.
- Keep static analysis self-contained using PHP's built-in `PhpToken` tokenizer (no runtime database connection or migration execution required).
- Preserve backward compatibility for public service APIs (`MigrationLockAnalyzer`, `SarifFormatter`, `MigrationAuditReport`, `MigrationFinding`, and `migrate:lock-check`).
- Follow PSR-4 autoloading under `AdamBlansett\MigrationLockCheck\`.

## Adding or Updating Safety Rules

When proposing a new `LMIG-*` rule or improving detection on an existing rule:

1. Add or update unit fixtures under `tests/Fixtures/` covering both unsafe patterns and valid zero-downtime rewrites.
2. Add unit tests in `tests/Unit/` and Artisan command assertions in `tests/Feature/`.
3. Update `SarifFormatter` rule metadata if introducing a new rule ID.
4. Document the rule, severity, and safe rewrite in `README.md`.

## Pull Requests

- Keep pull requests focused on a single bug fix, rule improvement, or feature.
- Ensure all PHPUnit tests pass without warnings or risky tests (`failOnRisky="true"`, `failOnWarning="true"` in `phpunit.xml`).
- Update `CHANGELOG.md` when appropriate.
