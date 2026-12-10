# Security policy

## Supported versions

| Version | Supported |
|---|---|
| 0.1.x (latest) | Yes |
| Anything older | No: please update first |

## Reporting a vulnerability

**Please do not report security issues in public GitHub issues, discussions or the WordPress.org support forum.**

Report privately through GitHub: [**Report a vulnerability**](https://github.com/IvanLabs-com/geo-inspector/security/advisories/new) (Security tab → Advisories → Report a vulnerability). Only the maintainers can see the report.

Please include:

- the affected version and WordPress / PHP versions,
- the steps to reproduce, or a proof of concept,
- the impact you expect (for example: who can trigger it, what they gain),
- any suggested fix, if you have one.

## What to expect

- Acknowledgement within **3 working days**.
- An initial assessment within **7 days**, including whether we accept the report.
- A fix released as soon as practical, usually within **30 days** for confirmed issues, depending on severity.
- Credit in the release notes and the published advisory, unless you prefer to stay anonymous.

Please give us a reasonable time to fix the issue before disclosing it publicly. There is no paid bug bounty.

## Scope

In scope: the code in this repository, the released plugin zip, and how the plugin handles:

- API keys (encryption at rest, never sent to the browser),
- outbound requests to AI providers (endpoint policy and SSRF protection, local-address allowlist),
- the REST API (`geo-inspector/v1`: capability checks, nonces, per-user limits),
- content sent for audits, and stored audit results.

Out of scope: vulnerabilities in WordPress core, other plugins or themes, or the AI providers themselves (report those to their owners); issues that need an already compromised administrator account or server; missing security headers on the demo or documentation website.

## Security design notes

- Provider keys can live in `wp-config.php` constants or environment variables; otherwise they are stored encrypted with libsodium using a key derived from the site's secrets.
- Outbound endpoints must be HTTPS and resolve to public addresses unless an administrator explicitly allowlists local `host:port` pairs; the resolved IP is pinned for the request.
- Model output is validated against a JSON schema, and every quoted excerpt is checked against the article before it is shown.
