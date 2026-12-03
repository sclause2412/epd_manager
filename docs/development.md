# Development

Follow [CONTRIBUTING.md](../CONTRIBUTING.md) for the development setup and
contribution workflow. When using DDEV, follow [DDEV.md](../DDEV.md): its
container commands take precedence over host commands below.

The application uses PHP 8.4, Laravel 13, Livewire 4, Flux UI, Tailwind CSS 4,
Vite, and Pest 5. The example configuration uses SQLite by default; MySQL or
MariaDB can also be configured for development. The test configuration uses
in-memory SQLite. Eloquent models, including users, use ULIDs; foreign-key
column types must match the referenced ULIDs.

For local development, `composer run dev` starts the development services.
Alternatively, run these in separate terminals:

```bash
php artisan serve
npm run dev
php artisan schedule:work
```

`php artisan migrate --seed` runs the configured seeders. The seeder creates
example accounts with predictable credentials and resets their passwords on
subsequent runs; use it only in a disposable development environment.

## Web routes

- `/` — welcome page
- `/dashboard` — authenticated, verified dashboard
- `/login` and `/register` — authentication and registration
- `/settings/profile`, `/settings/appearance`, `/settings/security` — profile,
  appearance, and security settings
- `/contents` — content overview for authorized users
- `/contents/{content}/editor` — edit content elements
- `/contents/{content}/settings` — content settings
- `/setup` — setup overview for assigned contents

## Elevation

Users with Admin or Setup permission and confirmed two-factor authentication can
elevate the current session from the main sidebar using a current TOTP code.
Losing both permissions ends elevation. Codes can only be used once,
including for sign-in; wait for a new code before elevating again. Users without two-factor
authentication are directed to the security settings. Elevation is bound to the
authenticated user and session, expires after 30 minutes, and can be ended
manually or by logging out. The `elevated` middleware alias is available for
future routes that require step-up authentication, and is preserved for
subsequent Livewire requests on those routes. Sensitive actions are not
implemented by this foundation step.

## Checks

```bash
php artisan test --compact
php artisan test --compact --filter SomeTestName
composer lint
composer test
```

`composer lint` formats and refactors using the configured tools.
`composer test` runs the configured quality checks and test suite.
If frontend changes do not appear, run `npm run dev` or rebuild with
`npm run build`.
