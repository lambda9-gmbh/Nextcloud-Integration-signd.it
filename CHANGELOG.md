# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html),
and the requirements of the [Nextcloud Appstore Metadata specification](https://nextcloudappstore.readthedocs.io/en/latest/developer.html#changelog).

## 2.3.0

### Added

- Optional automatic PDF transfers via Nextcloud background jobs (#22777). Administrators can set the interval, fallback folder, rejection policy and group behavior, and choose at any time whether to import earlier results.
- Expandable list of pending PDF transfers with per-document retries, error details, attempt counts and retry times in the admin settings.
- Saved locations and links for individual PDFs in the file sidebar and process overview.

### Changed

- Manual and automatic transfers use the initiator's current permissions and follow moved files by ID. They preserve existing files and distinguish rejected and grouped results.
- The internal action for saving a PDF now uses POST. Only the initiator can request a save.
- Cleanup preserves signing records when the source disappears before delivery.

## 2.2.0

### Added

- Nextcloud 35 support (NC 33-34 still supported)

## 2.1.0

### Added

- Nextcloud 34 support (NC 33 still supported)

## 2.0.0

### Changed

- Nextcloud 33 support (dropped NC 30–32)
- Requires PHP 8.2+

## 1.0.0

Initial release of the signd.it Integration for Nextcloud.

### Added

- Admin settings for API key management, login, and registration
- "Digitally sign" file action for PDFs with sidebar tab showing process status, signers, and actions
- Overview page with process list, filters, sorting, and detail sidebar
- PDF download of signed documents
- Translations: en, de, es, fr, it, pt, da, pl
- Supported Nextcloud versions: 30, 31, 32
