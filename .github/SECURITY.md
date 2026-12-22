# Reporting problems with FGSync for Oblio

FGSync for Oblio is an independent integration. Oblio.eu doesn't develop or support it, so send reports
about this plugin here, not to Oblio.

## Security issues

Report vulnerabilities privately through GitHub:
https://github.com/rwkyyy/fgsync-oblio/security/advisories/new

Don't post them in a public issue, the WordPress.org forum or anywhere else public. If you get no answer
within 14 days, email the WordPress.org plugin team at plugins@wordpress.org, as described in
https://developer.wordpress.org/plugins/wordpress-org/plugin-security/reporting-plugin-security-issues/

Include the plugin version, the steps to reproduce, and what an attacker gains (which role or no login
needed). Only the latest release gets security fixes.

## Bugs and performance problems

Open an issue at https://github.com/rwkyyy/fgsync-oblio/issues or post in the WordPress.org forum at
https://wordpress.org/support/plugin/fgsync-oblio/

Attach the diagnostics report from FGSync → Stare („Diagnoză rapidă”, „Copiază”). It
contains no API key, account email, CIF or personal data. For slow pages or requests, say which page or
action, how long it takes, and how many orders and products the shop has.

Agents can read the same links from the `support` field of the `fgsync-oblio/get-status` ability.
