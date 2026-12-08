# Security Policy

## Supported Versions

| Version | Supported |
| :--- | :--- |
| `0.1.x` | Yes |

## Scope

`adamblansett/laravel-migration-lock-check` performs **static analysis** on Laravel migration PHP source files using `PhpToken::tokenize()`. It does **not** include, evaluate, or execute migration files, and it does **not** connect to live database instances.

## Reporting a Vulnerability

If you discover a security issue (for example, a denial-of-service / pathological parser edge case or unsafe CLI/SARIF output escaping), please report it privately rather than opening a public GitHub issue:

- **Preferred:** Use GitHub Security Advisories at <https://github.com/adamblansett/laravel-migration-lock-check/security/advisories/new>.
- Include a minimal reproduction migration snippet, PHP version, and expected vs. actual behavior.

You can expect an initial acknowledgment within 72 hours and a coordinated fix/release timeline once verified.
