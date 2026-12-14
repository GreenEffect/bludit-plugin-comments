# Contributing

Thank you for your interest in this plugin. Bug reports, translations, documentation fixes and code contributions are all welcome.

## Reporting a bug or requesting a feature

Open an [issue](https://github.com/GreenEffect/bludit-plugin-comments/issues/new/choose) using the matching template. For a bug, include the plugin, Bludit and PHP versions, your theme, and the steps to reproduce it.

Security issues must not be reported in public issues: see the [security policy](SECURITY.md).

## Pull requests

1. Fork the repository and create a branch from `dev` (`fix/...` or `feature/...`).
2. Keep each pull request focused on one change, with one logical change per commit.
3. Write commit messages in English, as a short title in the imperative mood (for example `Fix date format in notification emails`).
4. Open the pull request against the **`dev`** branch. `main` only receives releases.

## Guidelines

- Follow the existing code style. The plugin has no external dependencies besides the bundled ALTCHA widget: please keep it that way.
- Every user-facing string goes through the language files. When you add or change a key, update `languages/en.json`, `languages/fr_FR.json`, `languages/cs_CZ.json` and `languages/de_DE.json` (English text is fine in `cs_CZ.json` or `de_DE.json` if you do not speak the language).
- Do not weaken moderation, CSRF checks, role checks or the anti-spam protection.
- Add an entry to `CHANGELOG.md` under the version being prepared. The maintainer updates the French changelog.

## Testing

There is no automated test suite. Before opening a pull request, check on a Bludit 3.x site:

- posting a comment, with and without moderation;
- publishing and deleting comments in the Moderation tab;
- enabling and disabling comments on a page (Pages tab and page editor);
- the settings page saves correctly;
- no PHP warnings in the error log (`php -l` on the files you changed).

## License

By contributing, you agree that your contributions are distributed under the [CC BY-SA 4.0](LICENSE) license of the project.
