# Contributing

Thank you for contributing to this project. Please follow the guidelines below when opening an issue or submitting a pull request.

## Table of Contents

- [Development Setup](#development-setup)
  - [IDE Recommendation](#ide-recommendation)
  - [PHP Recommendation](#php-recommendation)
- [Branching and Workflow](#branching-and-workflow)
- [Commit Messages](#commit-messages)
- [Pull Requests](#pull-requests)
- [Code Style](#code-style)
- [Tests](#tests)
- [Security](#security)
- [Questions](#questions)

## Development Setup

When using DDEV, follow [DDEV.md](DDEV.md); its container commands take
precedence over the host commands below.

```bash
# Clone the project
git clone <repository URL>
cd <project directory>

# Install PHP dependencies
composer install

# Copy the environment file and generate the application key
cp .env.example .env
php artisan key:generate

# Prepare the default SQLite database and run migrations
touch database/database.sqlite
php artisan migrate

# Generate IDE helper files (optional)
composer run ide-helper

# Install Node dependencies and build assets
npm ci
npm run build
```

For MySQL or MariaDB, configure the `DB_*` values in `.env` and create the
database instead of preparing the SQLite file.

To start the development stack (application server, queue worker, and Vite):

```bash
composer run dev
```

### IDE Recommendation

For VS Code, consider installing:

- Laravel extension
- PHP Tools by DEVSENSE
- PHP Intelephense

### PHP Recommendation

To generate code coverage reports, install and enable Xdebug with coverage support. For example:

```ini
xdebug.mode = coverage
```

## Branching and Workflow

Create a feature or fix branch from the project's default branch:

```bash
git checkout main
git checkout -b feature/your-feature-name
# Or, for a fix:
git checkout -b fix/short-description
```

Open a pull request against `main` when the changes are ready, and
follow the repository's configured review and merge requirements.

## Commit Messages

Use clear, imperative commit messages:

```text
Add user authentication
Fix server information response
Refactor synchronization job retry handling
```

Avoid vague messages such as `fix stuff`, `WIP`, or `update`.

## Pull Requests

- Keep pull requests focused on one concern.
- Reference the related issue where applicable (for example, `Closes #42`).
- Explain how the changes were tested.
- Ensure the configured checks pass before requesting review.

## Code Style

This project uses Laravel Pint for PHP formatting and Prettier with the Blade plugin for Blade files.

Apply the configured refactoring and formatting tools:

```bash
composer lint
```

Run the configured checks without applying formatting changes:

```bash
composer test
```

`composer test` includes the configured Rector dry run, PHP formatting check, Pest coverage and type-coverage checks, and PHPStan analysis.

## Tests

Tests are written with Pest. The default test configuration uses an in-memory SQLite database.

Run the test suite:

```bash
php artisan test
```

Run a specific test file or filter:

```bash
php artisan test --filter YourTestName
```

- Add or update tests for new features and bug fixes.
- Feature tests live in `tests/Feature/`; unit tests live in `tests/Unit/`.
- Do not delete or disable existing tests without discussion.

## Security

Do not open a public issue to report a security vulnerability. Follow the process described in `SECURITY.md`.

## Questions

For questions that are not suitable for an issue, contact the project maintainers through the project's usual communication channel.
