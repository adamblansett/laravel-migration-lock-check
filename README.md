# `adamblansett/laravel-migration-lock-check`

Zero-downtime Laravel migration lock analyzer and CI safety guard for PostgreSQL and MySQL. Statically inspects Laravel migration files (`Schema::table`, `Schema::create`, Blueprint chains, `DB::statement`, and Eloquent/DB backfills) to catch `ACCESS EXCLUSIVE` locks, table rewrites, missing timeouts, unindexed foreign keys, and rolling-deploy hazards before they reach production.

> **Important Migration Safety Disclaimer (Test in Staging & Back Up First):**
> `laravel-migration-lock-check` is an automated migration lock-analysis aid provided **"as is"**, without warranty of any kind, under the MIT License. Static checks **do not guarantee zero-downtime safety or prevent data loss**; always test migrations in staging against representative schema/data volumes and maintain verified backups before running in production.
> **AI & Automated Output Notice:** AI models and automated tools can make mistakes—outputs may be inaccurate, incomplete, outdated, or hallucinated and do not constitute financial, investment, accounting, tax, legal, or other professional advice. Always verify results independently with a qualified professional before acting or relying on them.
> **No Liability (Use at Your Own Risk):** Neither the author nor any contributors shall be held liable for any direct, indirect, incidental, consequential, financial, or other damages, losses, penalties, or decisions arising from the use of or reliance on this software or its outputs.

---

## 60-Second Quickstart

```bash
composer require adamblansett/laravel-migration-lock-check
```

Optionally publish the configuration file (`config/migration-lock-check.php`):

```bash
php artisan vendor:publish --tag=migration-lock-check-config
```

Run the migration lock check locally or in CI:

```bash
php artisan migrate:lock-check --driver=pgsql --fail-on=critical
```

---

## Safety Rules (`LMIG-001` – `LMIG-008`)

| Rule ID | Severity | What It Detects | Safe Rewrite |
| :--- | :--- | :--- | :--- |
| `LMIG-001` | `critical` | Adding a non-nullable column in `Schema::table` without `->nullable()` or `->default(...)`. | Add `->nullable()`, backfill in batched jobs, then enforce `NOT NULL` safely (or provide `->default(...)`). |
| `LMIG-002` | `critical` | Column type/constraint alteration via `->change()` triggering table rewrites / `ACCESS EXCLUSIVE` locks. | Use expand-and-contract: add a new column, dual-write, backfill in batches, swap reads, then drop the old column later. |
| `LMIG-003` | `high` | DDL (`Schema::table`, `DB::statement`, `Schema::drop`, `Schema::rename`) missing a `lock_timeout` / `statement_timeout` (or MySQL `lock_wait_timeout`) guard. | Set `DB::statement("SET LOCAL lock_timeout = '2s'");` (or `SET SESSION lock_wait_timeout = 2` for MySQL) before DDL. |
| `LMIG-004` | `medium` | Foreign key (`->foreign(...)` or `->foreignId(...)->constrained()`) missing an accompanying `->index()` / `->unique()`. | Chain `->index()` on the column or add `$table->index('col')` to avoid sequential scans and parent lock contention. |
| `LMIG-005` | `high` | DML data backfill (`DB::table(...)->update(...)`, `Model::chunk(...)`, raw `UPDATE`/`INSERT`/`DELETE`) embedded in `up()`. | Move backfills into an idempotent queued job or Artisan command run outside schema migrations. |
| `LMIG-006` | `high` | Raw `CREATE INDEX` in PostgreSQL without `CONCURRENTLY` (or MySQL index creation without `ALGORITHM=INPLACE` / `LOCK=NONE` / `->algorithm('inplace')`). | Use `CREATE INDEX CONCURRENTLY` with `public $withinTransaction = false;` (or `->algorithm('inplace')` / `LOCK=NONE` on MySQL). |
| `LMIG-007` | `high` | Destructive `dropColumn`, `dropConstrainedForeignId`, `Schema::drop`, or `Schema::dropIfExists` in `up()` without an expand-contract safety annotation. | Deploy code removing all references first, then annotate with `// @expand-contract` or `// @migration-lock-ignore LMIG-007`. |
| `LMIG-008` | `high` | `renameColumn`, `$table->rename(...)`, or `Schema::rename(...)` breaking active application pods during rolling deployments. | Create the new column/table, dual-write & backfill, switch reads, then drop the old identifier in a follow-up release. |

---

## Artisan CI Usage

```bash
# Scan default database/migrations directory with human-readable table output
php artisan migrate:lock-check

# Scan a custom path for MySQL and emit JSON for CI pipelines
php artisan migrate:lock-check --path=database/migrations --driver=mysql --json

# Grandfather legacy migrations prior to a baseline filename in CI
php artisan migrate:lock-check --after=2026_01_01_000000_foo.php --fail-on=high

# Emit SARIF 2.1.0 JSON for GitHub Code Scanning
php artisan migrate:lock-check --driver=pgsql --sarif > migration-locks.sarif

# Fail CI (exit code 1) if any critical or high finding is detected
php artisan migrate:lock-check --driver=pgsql --fail-on=high
```

### Command Options

- `--path=` — Path to a migration file or directory (defaults to `database/migrations`).
- `--driver=` — Target database driver: `pgsql` or `mysql` (defaults to `config('migration-lock-check.driver', 'pgsql')`).
- `--after=` — Lexical migration filename cutoff (e.g. `2026_01_01_000000_foo.php`). Only migration filenames strictly after this cutoff are analyzed, allowing legacy migrations to be grandfathered during CI adoption.
- `--json` — Output a machine-readable JSON audit report.
- `--sarif` — Output a SARIF 2.1.0 JSON report (`LMIG-001`–`LMIG-008`) compatible with GitHub Code Scanning. Cannot be combined with `--json`.
- `--fail-on=` — Exit with status `1` when any finding meets or exceeds the threshold (`critical`, `high`, `medium`, `low`). Exits `0` when omitted or when no finding meets the threshold.

### Inline Suppression & Configuration

Suppress an intentional expand-and-contract drop or specific rule inline:

```php
// @expand-contract Verified zero reads/writes across all production pods
$table->dropColumn('legacy_token');

// @migration-lock-ignore LMIG-003
Schema::table('small_lookup', function (Blueprint $table): void {
    $table->string('label')->nullable();
});
```

Or ignore rules globally in `config/migration-lock-check.php`:

```php
return [
    'driver' => env('MIGRATION_LOCK_CHECK_DRIVER', 'pgsql'),
    'require_lock_timeout' => env('MIGRATION_LOCK_CHECK_REQUIRE_LOCK_TIMEOUT', true),
    'ignored_rules' => ['LMIG-004'],
];
```

### GitHub Actions Examples

#### Fail CI on New Migrations (Grandfathering Legacy History)

```yaml
- name: Check Laravel migration locks
  run: |
    php artisan migrate:lock-check \
      --driver=pgsql \
      --after=2026_01_01_000000_foo.php \
      --fail-on=high
```

#### Upload SARIF 2.1.0 Results to GitHub Code Scanning

```yaml
permissions:
  contents: read
  security-events: write

steps:
  - uses: actions/checkout@v4

  - name: Generate migration lock SARIF report
    run: |
      php artisan migrate:lock-check \
        --driver=pgsql \
        --after=2026_01_01_000000_foo.php \
        --sarif > migration-locks.sarif

  - name: Upload SARIF to GitHub Code Scanning
    uses: github/codeql-action/upload-sarif@v3
    with:
      sarif_file: migration-locks.sarif
      category: laravel-migration-lock-check

  - name: Enforce migration lock gate
    run: |
      php artisan migrate:lock-check \
        --driver=pgsql \
        --after=2026_01_01_000000_foo.php \
        --fail-on=high
```

---

## Companion Tools

Pair static Laravel migration linting with PostgreSQL/MySQL SQL and live incident diagnostics:

- [`pg-migration-guard-mcp`](https://github.com/adamblansett/pg-migration-guard-mcp) — Static PostgreSQL DDL & raw SQL migration guard via CLI and MCP server.
- [`ai-dba-mcp`](https://github.com/adamblansett/ai-dba-mcp) — Read-only PostgreSQL & MySQL live lock-tree analysis, bloat/index-health inspection, and `EXPLAIN (FORMAT JSON)` diagnostics.

---

## License

MIT © 2026 [Adam Blansett](https://github.com/adamblansett)
