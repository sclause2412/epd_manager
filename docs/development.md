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

`php artisan migrate --seed` runs the configured seeders. They create example
accounts and five test contents with their layouts, original content IDs,
administrator assignments, and black/red palettes. Existing test contents and
palettes are not overwritten on subsequent runs. The accounts use predictable
credentials and their passwords are reset on subsequent runs; use the seeders
only in a disposable development environment.

## Pending checks

**TODO:** add tests for the finished-rendering pipeline and MySQL/MariaDB
migrations.

**TODO:** update the content identifier migration test for the new-installation
schema; it currently refers to a migration that no longer exists.

**TODO:** add coverage for Display Preview,
including draft isolation, EPD2 pixel consistency, failure handling, access and
image privacy.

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
- `/elevation/confirm` — TOTP elevation prompt when required
- `/logical-colors` — logical color administration for elevated active administrators

The content overview shows the separately generated, reduced layout preview or
a placeholder if none exists. Saving a layout queues an update; display renders
do not update it. Column headings sort the table in either direction; base size
sorts by width and then height. Content settings allow editors to configure
dimensions and colors. Users with Delete but not Edit permission have
read-only access. The deletion button is disabled until deletion is implemented.
Scheduled rendering intervals are stored in minutes.

Administrators can add, edit and delete logical colors. Colors assigned to
content cannot be deleted; the deletion view lists those contents. A color
referenced by an element cannot be removed from its content. The editor
exposes preserved colors for inactive element settings under "Other stored
colors" so they can be replaced as well.
White cannot be deleted or renamed and remains `#FFFFFF`. Changing a protocol
name requires confirmation. Each save or
deletion requires a separate confirmation without another TOTP code. When
elevation is not active, opening the page starts the elevation flow.
The editor and display rendering use assigned logical colors and white.

## Elevation

Users with Admin or Setup permission and confirmed two-factor authentication can
elevate the current session from the main sidebar using a current TOTP code.
Losing both permissions ends elevation. Codes can only be used once,
including for sign-in; wait for a new code before elevating again. Users without two-factor
authentication are directed to the security settings. Elevation is bound to the
authenticated user and session, expires after 30 minutes, and can be ended
manually or by logging out. The `elevated` middleware protects logical color
administration and is preserved for subsequent Livewire requests on that route.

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

## Display performance checks

Stop queue workers, the scheduler, and display requests before running the
reset. This command removes finished renders, display variants, legacy render
files and their content metadata, as well as temporary content previews and
external-image entries from the database cache. Previously issued display
response IDs stop working. Uploaded images and overview previews are retained.
The reset requires a database cache store; it does not flush unrelated cache
entries or delete rendering error history. Press Enter to confirm interactively;
`--force` skips confirmation and is required for non-interactive execution:

```bash
ddev artisan performance:reset-render-cache
ddev artisan performance:benchmark-displays
```

The benchmark makes internal requests to both display endpoints using EPD2 v2
and each content's colors and dimensions. Until display API key authentication
is implemented, all active contents use the temporary test key.
It reports the elapsed time for each request and content, plus total wall time;
inactive contents are listed as skipped. Failures produce a nonzero exit code.
Network and web-server overhead are not measured. Run the reset first for a
cold-start measurement; the benchmark itself creates render and variant data.
