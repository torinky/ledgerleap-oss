<p align="center">
  <img src="public/images/icon.svg" alt="LedgerLeap icon" width="112">
</p>

<h1 align="center">LedgerLeap</h1>

<p align="center">
  <strong>A ledger and document management system that balances findability, governance, and day-to-day usability.</strong>
</p>

<p align="center">
  Find records when needed ・ share safely by permission ・ preserve clear approval and change history
</p>

<p align="center">
  <a href="README.md">日本語</a> |
  <a href="README.en.md"><strong>English</strong></a> |
  <a href="https://torinky.github.io/LedgerLeap-oss/"><strong>🌐 Website (Japanese)</strong></a> |
  <a href="https://torinky.github.io/LedgerLeap-oss/presentations/2026-07-19/slides.html"><strong>Slides (Japanese)</strong></a> |
  <a href="#problems-ledgerleap-is-built-to-solve">Problems</a> |
  <a href="#benefits-by-persona">Personas</a> |
  <a href="#ui-preview">UI</a> |
  <a href="#quick-start">Quick Start</a>
</p>

<p align="center">
  <a href="https://github.com/sponsors/torinky"><img src="https://img.shields.io/badge/sponsor-30363D?style=for-the-badge&logo=GitHub-Sponsors&logoColor=#EA4AAA" alt="GitHub Sponsors"></a>
</p>

LedgerLeap is a web-based ledger and document management system for teams that need to **find records quickly, share them safely, and keep a clear audit trail**.

It is designed for organizations that want to move beyond paper, shared folders, spreadsheets, and email-driven operations without losing governance or day-to-day usability.

> **Project status**: alpha.
> The main planned features are in place, but features, screens, APIs, and the database schema may still change between releases.
> Changes are listed in the [CHANGELOG](CHANGELOG.md) (Japanese).

<p align="center"><em>This is the real My Portal screen, shown in both light mode and dark mode.</em></p>

| Light mode | Dark mode |
| --- | --- |
| <a href="https://torinky.github.io/LedgerLeap-oss/#try-portal"><img src="docs/assets/readme/my-portal-light.png" alt="LedgerLeap My Portal screenshot in light mode" width="100%"></a> | <a href="https://torinky.github.io/LedgerLeap-oss/#try-portal"><img src="docs/assets/readme/my-portal.png" alt="LedgerLeap My Portal screenshot in dark mode" width="100%"></a> |

## Problems LedgerLeap is built to solve

- Critical records can only be found by the person who created them
- PDF, Office files, scanned documents, and structured records are stored separately
- Access rules differ by team, project, or tenant
- Approval history and change reasons are hard to explain during audits
- Frontline teams need simple input flows, while administrators need control and traceability

## Benefits by persona

| Persona | What gets better | Backed by |
| --- | --- | --- |
| Frontline staff | Faster retrieval of records and attachments, less duplicate entry, more consistent data capture | Flexible ledger definitions, full-text search, record duplication |
| Team leaders / managers | Better visibility into pending work, approvals, and review status; easier handoff and decision-making | My Portal, workflows, notifications, related records |
| IT / administrators | Fine-grained access control and clearer visibility into who did what | Multi-tenancy, permissions, access visualization, activity logs |
| Audit / internal control / DX teams | Easier explanation of changes, approval paths, version differences, and external integration routes | Diff views, workflows, audit logs, API / MCP |

## Why LedgerLeap

- **Searchable after the fact**: Ledger data and attachments can be searched together, including content extracted from PDF, Office, and image-based files.
- **Adaptable to each business workflow**: Teams can define ledger fields for their own operations instead of forcing one rigid form on every process.
- **Governable without slowing down the field**: Tenant-, folder-, and role-based permissions work alongside activity tracking and approval workflows.
- **Designed for heavy file processing**: OCR and text extraction can run asynchronously so end users are not blocked by attachment analysis.
- **Ready for integration**: Public REST API and remote MCP contracts are available for external systems and LLM clients.

## Key capabilities

- **Multi-tenant architecture** for logical isolation between organizations and projects
- **Flexible ledger definitions** with text, numbers, auto-numbering, attachments, and Markdown-capable fields
- **Hierarchical folders** for intuitive record organization
- **Japanese full-text search** powered by MySQL / Mroonga
- **Attachment analysis pipeline** using Apache Tika, OcrMyPDF, and PaddleOCR-VL
- **FileInspector drawer** for extracted text, processing status, and file history
- **Asynchronous file processing** through Redis and queue workers
- **Granular permissions and access visualization** across roles, organizations, and folders
- **Activity tracking and audit visibility** with scope and filter support
- **Approval workflows** including multi-step review, multiple approvers, and assignee recommendations
- **Record duplication** for repeatable reporting and data entry
- **Related records** found by identifier matching and semantic (RAG vector) search
- **CSV import with a preview** of every value that will change before anything is written
- **Version comparison and restore**, with a recorded reason (approved records cannot be restored)
- **Access from AI agents** over MCP, under the same permissions and activity history as people
- **Auto-linking** from identifiers in content to internal or external references
- **User-focused UI** with My Portal, grouped columns, display-level controls, and responsive design

### Coming soon

These features are not available yet.

- SAML SSO (LDAP / Active Directory sign-in is supported)
- Multi-factor authentication (MFA)
- IP address restrictions
- Encryption of stored data
- Automated backups
- CSV export of audit logs
- Tamper detection

## Target organizations and usage scenarios

- **Target organizations**: teams and departments that want better record keeping, search, sharing, and audit readiness
- **Typical users**:
  - frontline workers
  - team leaders
  - approvers
  - IT administrators
  - audit / internal control / DX stakeholders
- **Expected scale**:
  - users: from a few people to thousands
  - organizations / projects: hundreds
  - ledger definitions: thousands
  - ledger records: millions
- **Common use cases**:
  - operational logs, handover notes, customer records, and approval-driven forms
  - cross-team information sharing
  - audit-oriented record management with access control
  - migration from paper and attachment-heavy workflows to searchable digital records

## UI preview

Below is a **real ledger list screen** captured from the current demo dataset. It shows search, folder navigation, display-level controls, and list review in a single workflow. Both **light mode** and **dark mode** are included.

| Light mode | Dark mode |
| --- | --- |
| <a href="https://torinky.github.io/LedgerLeap-oss/#try-search"><img src="docs/assets/readme/ledger-list-light.png" alt="LedgerLeap ledger list screenshot in light mode" width="100%"></a> | <a href="https://torinky.github.io/LedgerLeap-oss/#try-search"><img src="docs/assets/readme/ledger-list.png" alt="LedgerLeap ledger list screenshot in dark mode" width="100%"></a> |

### Comparing versions

Changed values are highlighted next to the previous ones.

<a href="https://torinky.github.io/LedgerLeap-oss/#try-history"><img src="docs/assets/presentation/detail_diff_view.png" alt="Changed values shown next to the previous version" width="720"></a>

### Try it

Click a screenshot above to open the same scene on the introduction page, where you can operate a sample screen.
The [slides](https://torinky.github.io/LedgerLeap-oss/presentations/2026-07-19/slides.html) explain each feature. Both are in Japanese.

| Scene | Sample screen | Slide |
| --- | --- | --- |
| My Portal | [Try](https://torinky.github.io/LedgerLeap-oss/#try-portal) | [Read](https://torinky.github.io/LedgerLeap-oss/presentations/2026-07-19/slides.html#slide-portal) |
| Search | [Try](https://torinky.github.io/LedgerLeap-oss/#try-search) | [Read](https://torinky.github.io/LedgerLeap-oss/presentations/2026-07-19/slides.html#slide-search) |
| Reading documents | [Try](https://torinky.github.io/LedgerLeap-oss/#try-read) | [Read](https://torinky.github.io/LedgerLeap-oss/presentations/2026-07-19/slides.html#slide-read) |
| CSV import | [Try](https://torinky.github.io/LedgerLeap-oss/#try-import) | [Read](https://torinky.github.io/LedgerLeap-oss/presentations/2026-07-19/slides.html#slide-import) |
| Comparing and restoring versions | [Try](https://torinky.github.io/LedgerLeap-oss/#try-history) | [Read](https://torinky.github.io/LedgerLeap-oss/presentations/2026-07-19/slides.html#slide-governance) |
| Access rights | [Try](https://torinky.github.io/LedgerLeap-oss/#try-access) | [Read](https://torinky.github.io/LedgerLeap-oss/presentations/2026-07-19/slides.html#slide-governance) |
| Related records | [Try](https://torinky.github.io/LedgerLeap-oss/#try-related) | - |

## Documentation guide

| Goal | Document |
| --- | --- |
| Introduction page (Japanese) | [LedgerLeap website](https://torinky.github.io/LedgerLeap-oss/) |
| Introduction slides (Japanese) | [Features, benefits, and rollout](https://torinky.github.io/LedgerLeap-oss/presentations/2026-07-19/slides.html) |
| Main developer documentation hub | [docs/README.md](docs/README.md) |
| Public REST API / remote MCP contract | [docs/api/README.md](docs/api/README.md) |
| Development environment setup details | [docs/development/environment-setup.md](docs/development/environment-setup.md) |
| End-user navigation overview | [My Portal and Navigation](docs/getting-started/portal-and-navigation.md) |
| Public search contract | [Search API](docs/api/search-api.md) |

> Public AI / automation entry points are intentionally concentrated under **`docs/api/`**.

## Quick Start

### Development environment setup

For full setup instructions, see:

- [Developer Documentation (`docs/README.md`)](docs/README.md)
- [Environment Setup Details (`docs/development/environment-setup.md`)](docs/development/environment-setup.md)

**Quick setup:**

```bash
# Clone the repository
git clone https://github.com/torinky/LedgerLeap-oss.git ledgerleap
cd ledgerleap

# Setup (automatically detects your environment)
./bin/setup.sh
```

The setup script will:

- build Docker containers
- install Composer and NPM dependencies
- run database migrations
- detect ARM64 / AMD64 automatically
- apply GPU-related settings based on `.env`

### First sign-in

There are no users right after setup.
Run one of the following, then sign in at `http://localhost`.

**Start from an empty space**

```bash
./vendor/bin/sail artisan app:setup-tenant main "Head office" you@your-company.example
```

`main` is the space ID used in URLs.
`Head office` is the space name, and the last value is the administrator's email address.
The command asks for the administrator's name and password.

**Try it with sample data**

```bash
./vendor/bin/sail artisan db:seed --class=DemoMinimalSeeder
```

The command prints the accounts and passwords when it finishes.
Both are public values.
Do not load this data on a server that other people can reach.

### Manual Composer installation

If you need Composer dependencies before starting Sail:

Reference: https://laravel.com/docs/sail#installing-composer-dependencies-for-existing-projects

```bash
docker run --rm \
  -u "$(id -u):$(id -g)" \
  -v $(pwd):/var/www/html \
  -w /var/www/html \
  laravelsail/php84-composer:latest \
  composer install --ignore-platform-reqs
```

## Technical summary

- **Language / framework**: PHP 8.4, Laravel 13
- **Database**: MySQL / MariaDB, Mroonga
- **Frontend**: Livewire 4, Alpine.js, Tailwind CSS 4, DaisyUI 5, Mary UI, Filament
- **Core foundations**:
  - multi-tenancy: `stancl/tenancy`
  - permissions: `spatie/laravel-permission`
  - activity log: `spatie/laravel-activitylog`
  - attachment analysis: Apache Tika, OcrMyPDF, PaddleOCR-VL
  - API authentication: Laravel Sanctum
- **Development environment**: Laravel Sail (Docker)

For architecture and API / MCP details, see [docs/README.md](docs/README.md) and [docs/api/README.md](docs/api/README.md).

## License

LedgerLeap is open-sourced software licensed under the [MIT license](LICENSE).

## Credit

- Japanese Wordnet (v1.1) © 2009-2011 NICT, 2012-2015 Francis Bond and 2016-2022 Francis Bond, Takayuki Kuribayashi
  https://bond-lab.github.io/wnja/index.en.html
- Japanese Wordnet (Japanese site)
  https://bond-lab.github.io/wnja/index.ja.html
- Japanese spelling variant dictionary "TANSI" Ver. 1.1.0 © 2009 Koumei_S, derived from NAIST Japanese Dictionary © 2008 Nara Institute of Science and Technology
  https://koumeis.hatenablog.jp/entry/20090319/1237485617
- License texts of the bundled dictionaries: [Japanese Wordnet](database/wordnet_data/LICENSE), [TANSI](database/tansi/LICENSE)
