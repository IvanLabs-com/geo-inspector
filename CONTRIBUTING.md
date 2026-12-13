# Contributing to GEO Inspector

Thanks for helping. Bug reports, fixes and documentation improvements are all welcome.

## Before you start

- **Security issues:** do not open a public issue. Follow [SECURITY.md](SECURITY.md).
- **Bugs and ideas:** open an issue with the matching template first, so we can agree on the approach before you write code.
- By contributing you agree that your contribution is licensed under GPL-2.0-or-later, the same as the project.
- Please follow the [Code of Conduct](CODE_OF_CONDUCT.md).

## Branches

| Branch | Purpose | How changes land |
|---|---|---|
| `main` | Released code, always shippable | Pull request from `dev` only, CI must pass |
| `dev` | Integration of finished work | Pull requests from feature branches |
| `feature/…`, `fix/…` | Your work | Branch off `dev` |

Open pull requests against **`dev`**, not `main`.

## Development setup

See [Development](README.md#development) in the README for the Incus-based environment. Short version:

```bash
.dev/provision.sh   # once
.dev/seed.sh        # fixture posts
.dev/test           # run the PHPUnit suite
.dev/build          # build the release zip
```

There is no JS build step. Use the WordPress script globals already used in `assets/js/`.

## Pull request checklist

- [ ] `.dev/test` passes, and new behaviour has tests.
- [ ] PHP follows the WordPress coding standards already used in `src/` (escaping on output, sanitising on input, capability checks and nonces on every write).
- [ ] New user-facing strings use the `geo-inspector` text domain, with translator comments for placeholders.
- [ ] No new outbound requests, tracking, ads, or referral/affiliate links. `.dev/build` refuses to build if it finds any, and the WordPress.org guidelines forbid them. The one exception: links to ivanlabs.com may carry `utm_*` campaign tags (built with `SettingsPage::ivanlabs_url()`), the same as Role-Coster's.
- [ ] `readme.txt` changelog updated if users will notice the change.

## Commit messages

Short imperative subject line (for example `Fix stale marker after autosave`), then a blank line and the why, if it isn't obvious.
