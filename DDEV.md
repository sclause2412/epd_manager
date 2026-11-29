# DDEV Development

Use this guide for Laravel projects that run with DDEV.

These instructions apply to both people and coding assistants. In a DDEV project, Composer, npm, PHP, and Artisan commands must run inside the DDEV environment. Do not run them directly on the host, even if host versions are installed.

These rules take precedence over plain `composer`, `npm`, `php`, or `php artisan` examples in the project's other documentation.

## Start the project

Run DDEV commands from the Laravel project root:

```bash
ddev start
ddev describe
```

If DDEV is not installed, the project cannot start, or a DDEV command fails, report the error and resolve the DDEV issue. Do not retry the same Composer, npm, PHP, or Artisan command directly on the host.

## Run project commands through DDEV

Use DDEV's command wrappers:

| Do not run directly on the host | Run through DDEV |
| --- | --- |
| `composer install` | `ddev composer install` |
| `composer require ...` | `ddev composer require ...` |
| `composer lint` | `ddev composer lint` |
| `composer test` | `ddev composer test` |
| `npm ci` | `ddev npm ci` |
| `npm install ...` | `ddev npm install ...` |
| `npm run build` | `ddev npm run build` |
| `php artisan migrate` | `ddev artisan migrate` |
| `php artisan test` | `ddev artisan test` |
| `php artisan key:generate` | `ddev artisan key:generate` |

Pass the remaining arguments unchanged. For example:

```bash
ddev composer require --dev phpstan/phpstan
ddev npm install --save-dev prettier
ddev artisan test --filter SomeTestName
```

For other PHP or Node.js commands, use DDEV's container execution rather than the host executable:

```bash
ddev exec php -v
ddev exec vendor/bin/phpstan
ddev exec node --version
```

For Laravel projects where the `ddev artisan` wrapper is unavailable, use `ddev exec php artisan ...`. Never fall back to host `php artisan`.

## Run coverage tests

Coverage tests in DDEV require the PCOV PHP extension. Add the following entry to `.ddev/config.yaml`:

```yaml
webimage_extra_packages: ['php${DDEV_PHP_VERSION}-pcov']
```

In `.ddev/php/php.ini`, add the following setting. Create the file if it does not exist:

```ini
opcache.jit = disable
```

When using a coding assistant, it may install and configure PCOV before running coverage tests.

## When using a coding assistant

Use `ddev composer`, `ddev npm`, and `ddev artisan` (or `ddev exec` where appropriate) for every relevant command. If a DDEV command fails, report and investigate that failure. Do not silently retry with `composer`, `npm`, `php`, or `php artisan` on the host.

File edits and Git commands can be performed normally on the host; commands that execute the project's PHP or Node.js runtime must use DDEV.
