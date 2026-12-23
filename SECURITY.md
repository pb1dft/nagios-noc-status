# Security policy

## Supported versions

Only the latest commit on `main` is supported. Security fixes are not
backported to older versions.

## Reporting a vulnerability

Please do **not** open a public issue for a security problem.

Report it privately through GitHub instead:
[Report a vulnerability](https://github.com/pb1dft/nagios-noc-status/security/advisories/new)
(Security tab → *Report a vulnerability*).

Please include:

- what the problem is and how it can be abused (for example: reaching the API
  without authentication, injecting Nagios external commands, cross-site
  scripting in the dashboard)
- steps to reproduce, or a proof of concept
- the commit or version you tested

You will get a reply as soon as possible. Once a fix is ready, a security
advisory is published and you are credited, unless you prefer not to be.

## Keep your own details out of reports

Never put the following in an issue, pull request or report:

- your real `config.php`
- htpasswd files, user names or passwords
- the URL of your dashboard or your Nagios server
- screenshots that show your hosts and services

If you posted any of these by mistake, change the affected passwords and
remove the post.

## Code scanning

Every push and pull request is scanned with Semgrep (PHP, security audit and
secrets rules). Results appear under *Security → Code scanning*. Secret
scanning with push protection and Dependabot alerts are enabled as well.
