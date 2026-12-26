# PHP Invoice Generator

A self-hosted PHP 8.2 + SQLite invoice app with client management, PDF downloads, CSV exports, AI invoice auto-fill, and CRM client sync.

## Features

- Single-admin login, CSRF protection, business profile, logo, and invoice defaults
- Client management with CRM REST API sync (add/update clients by email)
- Invoice drafts with line items, discounts, tax, sequential numbers, and status lifecycle
- Google Gemini AI invoice auto-fill from PDF, JPEG, PNG, WebP, or GIF uploads
- PDF invoice downloads and CSV export
- Dashboard totals for outstanding, paid this month, and overdue invoices

## Requirements

- PHP 8.2 or newer and Composer 2
- PHP extensions: `pdo_sqlite`, `mbstring`, `dom`, `xml`, `gd`
- Writable `storage/` directory

## Quick start

```bash
composer install
cp .env.example .env
php -r "echo password_hash('your-password', PASSWORD_DEFAULT), PHP_EOL;"
php -S localhost:8000 -t public public/index.php
```

On Windows, use `Copy-Item .env.example .env` and `& .\vendor\bin\phpunit tests`.

Open `http://localhost:8000` and log in with `ADMIN_EMAIL` and the password matching `ADMIN_PASSWORD_HASH`. The SQLite database is created automatically.

## Environment variables

| Variable | Required | Default | Description |
| --- | --- | --- | --- |
| `APP_URL` | Yes | None | Full application URL, used for URL and cookie security decisions. |
| `DB_PATH` | Yes | None | SQLite path; relative paths resolve from the project root. Use `:memory:` only for tests. |
| `ADMIN_EMAIL` | Yes | None | Admin login email. |
| `ADMIN_PASSWORD_HASH` | Yes | None | Password hash from `password_hash()`. Wrap it in single quotes in `.env`. |
| `MAX_LOGO_KB` | No | `2048` | Maximum logo upload size in kilobytes. |
| `EXTRACTION_API_URL` | No | Gemini 2.5 Flash `generateContent` endpoint | Full Google Gemini REST endpoint used for invoice auto-fill. |
| `EXTRACTION_API_KEY` | No | None | Gemini API key. Auto-fill is disabled when empty. |
| `CRM_API_URL` | No | None | CRM REST endpoint that returns a JSON client list. |
| `CRM_API_KEY` | No | None | CRM Bearer token. Sync is disabled unless both CRM variables are set. |

AI auto-fill accepts PDF and common image uploads (JPEG, PNG, WebP, GIF) up to 10 MB. CRM sync reads clients by email and creates or updates matching local records.

## Privacy note

AI invoice auto-fill uploads the selected invoice file to Google's Gemini API for extraction. This feature is disabled unless `EXTRACTION_API_KEY` is set.

## Main routes

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` / `POST` | `/login` | Login form and authentication |
| `POST` | `/logout` | Logout |
| `GET` | `/dashboard`, `/dashboard/export.csv` | Dashboard and CSV export |
| `GET` / `POST` | `/clients` | Client list and creation |
| `POST` | `/clients/sync` | Sync clients from the CRM API |
| `GET` / `POST` | `/invoices` | Invoice list and draft creation |
| `POST` | `/invoices/extract` | AI invoice auto-fill from an uploaded file |
| `GET` | `/invoices/{id}/pdf` | Download invoice PDF |
| `GET` / `POST` | `/settings` | Business settings and logo |

## Tests

```bash
vendor/bin/phpunit tests
```

## Deployment notes

- Set the document root to `public/`, or rewrite all requests to `public/index.php`.
- Use HTTPS and set `APP_URL` to the final HTTPS URL.
- Keep `.env`, `src/`, `vendor/`, `templates/`, `database/`, and `storage/` outside the web root.
- Make `storage/` and `storage/logos/` writable and back them up regularly.
