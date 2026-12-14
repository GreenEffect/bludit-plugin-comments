# Changelog

**English** | [Français](CHANGELOG.fr.md)

All notable changes to this plugin are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Setting "Comments enabled by default": new pages, and pages whose comments were never switched on or off, follow it. Static pages are not affected. Off by default, so existing sites keep their current behavior.
- German translation, based on the one contributed by Toby Sutor (#11) and completed with the strings added since.

### Changed

- The plugin description in `metadata.json` is now in English.

## [1.4.1] - 2026-12-14

### Security

- Plugin settings are only synchronized when the settings form is saved, after Bludit's role and CSRF checks.
- Admin actions (moderation, per-page toggle, SMTP test) check the user's role.
- ALTCHA challenges expire after 20 minutes and can only be used once (replay protection).
- JSON data files are locked and written atomically, so that simultaneous requests cannot corrupt them.

### Added

- Email notification to the administrator for every new comment, pending or published, with a link to the moderation page.
- Unsubscribe link in notification emails (signed link and confirmation page), plus `List-Unsubscribe` and one-click unsubscribe headers.
- Configurable date format for comments on the site (PHP `date()` syntax, translated month and day names).
- Setting for the number of items per page in the Moderation and Pages tabs.
- Page search in the Moderation and Pages tabs (title or URL, ignoring case and accents).
- Enable or disable comments on all filtered pages at once.
- Failed notification emails are written to the PHP error log, without the recipient address.

### Changed

- The per-page comments toggle in the page editor is now a Bludit custom field (*Custom* tab), instead of a panel added with JavaScript that could conflict with other plugins.
- Pages in the Moderation tab are sorted by pending comments, then by publication date.
- Comment block CSS works better with themes (`width: auto`, adjusted margins). When the block is added through `siteBodyEnd`, its width is limited and it is centered.
- The SMTP connection test uses the same code as real sending.
- The sender email setting explains that most providers require the SMTP account address.
- Admin JavaScript strings, the sidebar badge, the Markdown hints of the comment form and the ALTCHA widget are now translated.

### Fixed

- Subscribers are now notified of new comments when moderation is disabled (previously only when a comment was approved).
- Notification excerpts no longer cut multi-byte characters, and authors are no longer notified of their own comment.
- SMTP username and password containing special characters were HTML-escaped by Bludit on save.
- Settings could differ between the administration, the site and the runtime copy.
- Page titles with non-ASCII characters were shown with `_` in the Moderation tab and in notification emails.
- Autosaved pages are excluded by type instead of by title, which depended on the Bludit language.
- Czech translation (missing accents, typo in the ALTCHA description).

### Upgrade notes

- No migration is needed. New settings use their default values.
- The per-page toggle is now in the page editor's *Custom* tab. The existing per-page settings are kept.

## [1.3.1] - 2026-04-28

### Security

- Admin AJAX actions (moderate, delete, per-page toggle, SMTP test) are protected by a CSRF token.
- The redirection after a comment is submitted is checked, to prevent open redirects through `page_url`.

### Fixed

- Runtime settings (`minCommentLength`, `maxCommentLength`, `requireApproval`) are read consistently during `init()`.
- Remaining hardcoded French strings in the views are translated (published badge, date separator, Markdown tooltip).

## 1.3.0 - 2026-04-28

### Added

- ALTCHA algorithm selection in the settings (SHA-256, SHA-384, SHA-512).
- Configurable comment display order (ascending or descending).
- Email notifications for replies to comments (requires SMTP).
- Pending comments badge on the comments link of the admin sidebar.
- Optional notice in the settings when an update is available.
- Czech translation.

### Changed

- The ALTCHA HMAC key is stored in the plugin settings instead of a file that could be reached by URL.

### Fixed

- CSS and JS paths use `$this->directoryName()`, so the plugin works whatever its folder name.
- Translation of the minimum and maximum length settings.
- The settings hint now says that the save button is at the top of the page.

## [1.2.1] - 2026-04-17

### Added

- Translation layer: English by default, French when the site language is French.
- Front-end and admin messages are translated, including JavaScript feedback.

### Fixed

- `rateLimitSeconds` and `commentsPerPage` settings were not applied at runtime.
- Fatal error on hosts without the `mbstring` extension.
- Detection of the Bludit language.
- The Moderation tab only lists pages where comments are enabled.

## 1.2.0 - 2026-04-17

### Added

- Bilingual README, version badges, `SECURITY.md` and `CONTRIBUTING.md`.
- Maintainer information.

## 1.1.0 - 2026-04-17

### Added

- `commentsPerPage` setting for the pagination of comments on the site.
- `README.md` and CC BY-SA 4.0 `LICENSE`.

### Fixed

- The admin form was submitted when switching tabs.
- Rate limiting did not use the `rateLimitSeconds` value. `0` now disables it.

[Unreleased]: https://github.com/GreenEffect/bludit-plugin-comments/compare/v1.4.1...dev
[1.4.1]: https://github.com/GreenEffect/bludit-plugin-comments/compare/v1.3.1...v1.4.1
[1.3.1]: https://github.com/GreenEffect/bludit-plugin-comments/compare/v1.2.1...v1.3.1
[1.2.1]: https://github.com/GreenEffect/bludit-plugin-comments/releases/tag/v1.2.1
