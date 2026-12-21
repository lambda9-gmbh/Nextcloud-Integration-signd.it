# signd.it Integration

Nextcloud app for integrating with [signd.it](https://signd.it) — digitally sign PDF documents directly from your Nextcloud.

**Compatible with Nextcloud 33, 34 and 35.**

## Features

- **Start PDF signing** — Launch signature processes directly from the file browser context menu
- **Track status** — View signature status in the file sidebar (signers, progress)
- **Save finished PDFs** — Retrieve PDFs manually or automatically, including results of group signing processes
- **Process overview** — See all running and completed signature processes at a glance, with filtering, search, and sorting
- **Admin settings** — API key management via manual entry, login, or registration

## Requirements

- Nextcloud 33, 34 or 35
- PHP 8.2–8.5, subject to your Nextcloud version's requirements
- A [signd.it](https://signd.it) account (API key)

## Installation

1. Extract the app into your Nextcloud apps directory (`apps/integration_signd/`)
2. Enable the app in the Nextcloud admin panel or via CLI:
   ```bash
   occ app:enable integration_signd
   ```
3. Go to **Administration → signd.it** and enter your API key

## Usage

### Starting a signature process

1. Select a PDF file in the file browser
2. Choose **"Digitally sign"** from the context menu
3. The signd.it wizard opens — configure signers and start the process

### Saving finished PDFs

Automatic transfers are off by default. To enable them, configure Nextcloud cron and a signd.it server with the finished-documents API. In **Administration → signd.it → Automatic PDF transfers**, choose a fallback folder such as "Contracts/Finished" relative to each initiator's files. The app creates missing directories when needed.

By default, the app checks every five minutes and saves each new PDF as soon as it is available. You can include PDFs with rejected signatures or wait until the entire group is ready.

You can select **Also import previously completed PDFs** at any time. The next check includes matching PDFs still available on signd.it. The app remembers your choice when you change filters or re-enable transfers. Routine checks continue from the last saved position. Already queued transfers are retained.

The app saves the PDF beside the current source file. If the file was deleted, it uses the original folder by ID. If the folder cannot be identified or written to, the app uses the configured fallback. For manual saves before a fallback has been configured, it uses "signd.it" in the initiator's files. Older processes may lack the original folder ID.

The original name is followed by "_signed" or "_rejected", a short document ID for groups and a number if needed to avoid collisions. Only the initiator can save a PDF manually. Deleting a saved PDF does not trigger an automatic replacement.

Under **Automatic PDF transfers**, expand **Pending transfers** to see each document, its initiator, the last error or waiting status, the number of attempts and the next retry. Select **Transfer now** for a queued PDF or **Retry** after correcting a problem. Both actions affect only that document. Recovery depends on the PDF still being available on signd.it. The counter disappears when the queue is empty.

### Viewing status

- Open the **signd.it** tab in the file sidebar to see all signature processes for that file
- The link **"Show all processes"** leads to the overview page

### Overview page

- Accessible via the **signd.it** navigation entry
- Lists all signature processes with filters for status, date, search, and "Only mine"
- Detail sidebar with refresh, cancel, and download actions

## License

AGPL-3.0-or-later — see [LICENSE](LICENSE).

## Development

For development setup, build instructions, tests, and architecture details: [docs/development.md](docs/development.md)
