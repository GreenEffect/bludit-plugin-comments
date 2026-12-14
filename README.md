<p align="center"><img src="assets/logo.svg" alt="Bludit Plugin Comments logo" width="200"></p>

# Bludit Plugin Comments

**English** | [Français](README.fr.md)

![Version](https://img.shields.io/badge/version-1.4.1-blue)
![Bludit](https://img.shields.io/badge/Bludit-3.x-5b32a3)
![License](https://img.shields.io/badge/license-CC%20BY--SA%204.0-lightgrey)

A self-hosted comment system for [Bludit](https://www.bludit.com) 3.x. Comments are stored as JSON files: no database and no third-party service. It includes moderation, ALTCHA anti-spam, CSRF protection and email notifications.

![Comment form on a page](screenshot.png)

## Features

**On the site**

- Comment form with name, comment and an optional email address to be notified of follow-up comments.
- Light Markdown: `**bold**`, `*italic*`, `` `code` ``, `[link](https://…)`.
- ALTCHA proof-of-work anti-spam (no captcha to solve). Challenges expire and can only be used once.
- CSRF protection, per-IP rate limiting, and minimum/maximum comment length.
- Pagination, display order (newest or oldest first) and a configurable date format.
- Interface available in English, French, Czech and German, based on the site language.

**In the administration**

- Moderation tab: publish or delete comments, delete all pending comments, clear a page.
- Pages tab: enable or disable comments per page, search pages, and enable or disable all filtered pages at once.
- Per-page toggle also available in the page editor (*Custom* tab).
- Pending comments count in the sidebar.
- Configurable number of items per page in both tabs.
- Optional update check (once a day).

![Moderation tab](assets/screenshots/moderation.png)

![Pages tab](assets/screenshots/pages.png)

**Email notifications (optional, SMTP)**

- The administrator is notified of every new comment, pending or published.
- Commenters who asked for it are notified of new replies on the page. Every email has a signed unsubscribe link and the `List-Unsubscribe` headers (one-click unsubscribe).
- SMTP connection test from the settings page. Sending failures are written to the PHP error log, without the recipient address.

## Requirements

- Bludit 3.x
- PHP 7.4 or later (tested with PHP 8.3). The `mbstring` extension is recommended but not required.
- An SMTP account, only if you use email notifications.

## Installation

1. Download the [latest release](https://github.com/GreenEffect/bludit-plugin-comments/releases) and extract it to `bl-plugins/bl-plugin-comments/`.
2. In the Bludit administration, go to **Settings → Plugins** and enable **Plugin Comments**.
3. Open the plugin settings, then enable comments on the pages of your choice (**Pages** tab or page editor).

The comment block is added at the end of the page through the `pageEnd` hook. If your theme does not call this hook, the block is added at the end of the page body instead (`siteBodyEnd`).

## Configuration

| Setting | Default | Description |
|---|---|---|
| Moderation before publishing | On | New comments are hidden until you publish them. |
| Comments enabled by default | Off | State of new pages and of pages whose comments were never switched on or off. Static pages are not affected. |
| Minimum / maximum comment length | 10 / 1000 | Number of characters allowed. |
| Delay between two comments (seconds) | 300 | Cooldown per IP address. `0` disables it. |
| Comments displayed per page | 10 | Pagination on the site. |
| Comment display order | Newest first | Or oldest first. |
| Comment date format | *(empty)* | PHP [`date()`](https://www.php.net/manual/en/datetime.format.php) syntax, with translated month and day names, for example `j. n. Y H:i`. Empty keeps the default format (`29/04/2026 at 11h51`). |
| Items per page in administration | 10 | 5, 10, 20, 50 or 100, for the Moderation and Pages tabs. |
| Altcha anti-spam algorithm | SHA-256 | SHA-256, SHA-384 or SHA-512. |
| SMTP settings | Off | Host, port, encryption (none, TLS, SSL), authentication, sender. Most providers require the sender address to be the SMTP account address. |
| Administrator notification email | *(empty)* | Receives an email for every new comment. Empty disables it. |
| Check for updates | Off | Shows a notice in the settings when a new version is available. |

## Data storage

The plugin uses two folders in `bl-content/databases/`:

- `plugins/bl-plugin-comments/db.php`: the plugin settings, managed by Bludit like any other plugin.
- `bl-plugin-comments/`: the comments (one folder per page), the per-page settings, rate limits, used ALTCHA challenges and the update check cache.

The data is kept outside the plugin workspace on purpose: Bludit deletes the workspace when a plugin is disabled, and the comments would be lost. Include this folder in your backups.

## Known limitations

- **Full-page caches** (Cachy, hosting cache, reverse proxy, CDN): a cached page contains the form security token of the first visitor, so other visitors' comments are rejected. Exclude the pages that have comments from the cache (with Cachy: the `cache_exclude` setting).
- New comments appear after a page reload: the form is not submitted in the background (AJAX).

## Upgrading

Replace the plugin files with those of the new version. Your comments and settings are kept, because they are stored outside the plugin folder. See the [changelog](CHANGELOG.md) for the notes of each version.

## Contributing

Bug reports, translations and pull requests are welcome. Please read the [contributing guide](CONTRIBUTING.md) first. To report a security issue, follow the [security policy](SECURITY.md) and do not open a public issue.

## Use of AI

- The project logo was created with ChatGPT.
- A security audit of the code was carried out with Claude. The resulting fixes were reviewed and tested by the maintainer.

## License

[Creative Commons Attribution-ShareAlike 4.0 International](LICENSE). The bundled [ALTCHA](https://altcha.org) widget (`js/vendor/altcha.min.js`) is distributed under its own MIT license.

## Maintainer

[Green Effect](https://www.green-effect.fr) · contact@green-effect.fr
