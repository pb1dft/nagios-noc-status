# Nagios NOC Status

A lightweight web dashboard for displaying Nagios host/service status and acknowledging active problems.

## Features

- Nagios host and service status dashboard
- Host/service problem filtering
- Basic Authentication through Apache or Nginx
- Nagios acknowledgement through the external command interface
- Optional persistent acknowledgement comments
- Uses the authenticated web user as the Nagios acknowledgement author

## Screenshots

### NOC Status Dashboard

![NOC Status Dashboard](docs/main.png)

### Acknowledge Problem

![Acknowledge Problem](docs/ack.png)

## Requirements

- Nagios Core
- Apache or Nginx
- PHP with PHP-FPM when using Nginx
- Access to the Nagios status file
- Permission to write to the Nagios external command file
- An htpasswd file containing the users allowed to access the dashboard

## Repository layout

```text
nagios-noc-status/
├── .github/
│   ├── dependabot.yml
│   └── workflows/
│       ├── semgrep.yml
│       └── tests.yml
├── api/
│   ├── noc-ack/index.php
│   ├── noc-auth/index.php
│   ├── noc-notifications/index.php
│   ├── noc-recheck/index.php
│   └── noc-status/index.php
├── config/
│   ├── apache/
│   │   └── nagios-noc-status.conf.example
│   ├── nginx/
│   │   └── nagios-noc-status.conf.example
│   └── config.php.example
├── docs/
│   └── INSTALL.md
├── tests/
│   ├── ApiTestCase.php
│   ├── router.php
│   └── *Test.php
├── composer.json
├── composer.lock
├── phpunit.xml.dist
├── index.html
├── LICENSE
├── README.md
├── SECURITY.md
└── .gitignore
```

## Configuration

Nagios-specific paths should not be hard-coded throughout the application.

The recommended approach is to provide a single application configuration file, for example:

```text
config/config.php
```

This configuration should contain environment-specific values such as:

- Nagios status file
- Nagios external command file
- Other local deployment settings

Example:

```php
<?php
declare(strict_types=1);
/*
 * Nagios status.dat file.
 */
define(
    'NAGIOS_STATUS_FILE',
    '/var/spool/nagios/status.dat'
);


/*
 * Nagios external command pipe.
 */
define(
    'NAGIOS_COMMAND_FILE',
    '/var/spool/nagios/cmd/nagios.cmd'
);
?>
```

Do **not** commit production-specific secrets or credentials to Git. If the configuration contains sensitive or environment-specific information, keep the real file outside the repository or provide a `.example` file instead.

> The current source files may still contain the legacy Nagios paths. Before production deployment, centralize these values in the application configuration and update the scripts to load that configuration.

## Tests

The API endpoints have end-to-end tests in [`tests/`](tests/), written with
[PHPUnit](https://phpunit.de/) and installed with [Composer](https://getcomposer.org/).

Each test class copies `api/` to a temporary directory with its own
`config.php`, starts PHP's built-in web server on it and sends real HTTP
requests. The Nagios `status.dat` is generated per test and the Nagios command
pipe is replaced by a plain file, so the tests check the HTTP status, the JSON
response and the exact external command that was written. Nothing touches a
real Nagios installation.

Requirements: PHP 8.3 or newer with the `dom`, `mbstring`, `xml` and
`xmlwriter` extensions, and Composer.

```sh
composer install
composer test          # or: vendor/bin/phpunit
```

Without PHP or Composer on the machine, the official container images work too:

```sh
podman run --rm -v "$PWD":/app:Z -w /app docker.io/library/composer:2 composer install
podman run --rm -v "$PWD":/app:Z -w /app docker.io/library/php:8.3-cli vendor/bin/phpunit
```

GitHub Actions ([`.github/workflows/tests.yml`](.github/workflows/tests.yml)) runs
the tests on PHP 8.3, 8.4, 8.5 and 8.6 for every push and pull request.
Dependabot keeps PHPUnit and the pinned actions up to date.

## Web server configuration

Example configurations are provided for:

- Apache: `config/apache/nagios-noc-status.conf.example`
- Nginx: `config/nginx/nagios-noc-status.conf.example`

Both examples use the Nagios htpasswd file for HTTP Basic Authentication.
The dashboard and its read-only API stay open (for wall screens and kiosks);
acknowledging, rechecking and changing notifications need a login. The API only
trusts the user the web server has verified (`REMOTE_USER`), so the web-server
rules are what protects these actions: see
[INSTALL.md](docs/INSTALL.md#5-configure-basic-authentication) for the
per-endpoint table.

Adjust the following for your environment:

- `ServerName`
- document root
- PHP-FPM socket when using Nginx
- Nagios htpasswd file location
- TLS/HTTPS configuration

See [INSTALL.md](docs/INSTALL.md) for the complete setup procedure.

## Security

The dashboard should be served over HTTPS in production.

The Nagios command file must not be located inside the web document root.

The web server user needs the minimum permissions required to access the Nagios status information and submit external commands.

Found a security problem? Please report it privately, see [SECURITY.md](SECURITY.md).

## Notification changes

Logged-in users can switch Nagios' global notifications off (with a reason)
and back on. Every change is recorded twice:

- **nagios.log**: the API sends `DISABLE_NOTIFICATIONS;<user>;Notifications disabled: <reason>`
  and `ENABLE_NOTIFICATIONS;<user>`. Nagios ignores the arguments of these commands
  but logs the whole line as `EXTERNAL COMMAND: ...` when `log_external_commands=1`
  is set in `nagios.cfg` (the default).
- **Audit log**: the API itself logs `notifications DISABLED by <user>, reason: <reason> (from <ip>)`
  and `notifications ENABLED by <user> (from <ip>)` to syslog/journald
  (`journalctl -t nagios-noc-status`), or to the file set as `NOC_AUDIT_LOG`
  in `config.php`.

## Acknowledgements

The dashboard supports non-persistent and persistent acknowledgement comments.

By default, an acknowledgement is submitted as non-persistent. The user can explicitly select **Persistent acknowledgement** in the acknowledgement dialog when required.

## License

See [LICENSE](LICENSE).
