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

## Use Vite

To expose the Vite development server through DDEV, add the following to `.ddev/config.yaml`:

```yaml
web_extra_exposed_ports:
  - name: vite
    container_port: 5173
    http_port: 5172
    https_port: 5173
```

Create `.ddev/vite.config.ddev.js` with the following content. Keep it inside `.ddev/` so the machine-specific configuration is not versioned:

```javascript
import baseConfig from '../vite.config.js';

export default {
    ...baseConfig,

    server: {
        ...baseConfig.server,

        host: '0.0.0.0',
        port: 5173,
        strictPort: true,

        origin: `${process.env.DDEV_PRIMARY_URL_WITHOUT_PORT}:5173`,

        cors: {
            origin: /https?:\/\/([A-Za-z0-9\-\.]+)?(\.ddev\.site)(?::\d+)?$/,
        },
    },
};
```

To let `ddev npm run dev` automatically use this configuration, add this function to `~/.bashrc`:

```bash
ddev() {
    if [[ "$1" == "npm" && "$2" == "run" && "$3" == "dev" && -f ".ddev/vite.config.ddev.js" ]]; then
        command ddev npm run dev -- --config .ddev/vite.config.ddev.js
    else
        command ddev "$@"
    fi
}
```

Reload the shell configuration after saving:

```bash
source ~/.bashrc
```

Then, from the project root, start Vite with:

```bash
ddev npm run dev
```

## Use Laravel Boost MCP

Laravel Boost's MCP server runs `php artisan boost:mcp`. With DDEV, run it inside the web container.
First detect if the ddev is running on Windows in WSL - if so take the configuration for WSL specific settings below.

For GitHub Copilot in VS Code, `boost:install` normally creates `.vscode/mcp.json`; update its `laravel-boost` entry under `servers`:

```json
{
  "servers": {
    "laravel-boost": {
      "command": "ddev",
      "args": [
        "artisan",
        "boost:mcp"
      ]
    }
  }
}
```

Other MCP clients may use a project-root `.mcp.json` with `mcpServers` instead:

```json
{
  "mcpServers": {
    "laravel-boost": {
      "command": "ddev",
      "args": [
        "artisan",
        "boost:mcp"
      ]
    }
  }
}
```

If the MCP client runs on Windows while DDEV is installed in WSL, use this `laravel-boost` entry instead. Keep it under `servers` in `.vscode/mcp.json`, or under `mcpServers` in `.mcp.json`, as appropriate:

```json
{
  "command": "wsl.exe",
  "args": [
    "-d",
    "DDEV",
    "--cd",
    "/path/to/project",
    "ddev",
    "artisan",
    "boost:mcp"
  ]
}
```

Replace `DDEV` with the WSL distro in which the `ddev` command is available, and provide the project's Linux path (not its Windows path). If the editor's MCP client already runs inside WSL, use the direct `ddev` configuration instead. Boost's `boost:install` or `boost:update` may regenerate the client's MCP configuration; check that the command still runs Boost through DDEV afterward.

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
