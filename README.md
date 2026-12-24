# Forever One: backend

REST API for **Forever One**, an ERP for small businesses: sales, purchases, stock, customers, suppliers, payments, an AI Copilot, OCR scanning, forecasts and a PDF report. The Flutter app (Android, web, desktop; English and French) is in [Forever_One](https://github.com/ayadimohamed25/Forever_One).

## Features

- **Sales and purchases** with per-company numbering (FAC-YYYY-NNNN, BC-YYYY-NNNN), line items, VAT, edits and PDF documents.
- **Stock**: products, categories, warehouses, stock movements, low-stock alerts.
- **Customers and suppliers**, with balances and history.
- **Payments**: partial and full, amount owed, overdue.
- **AI Copilot** (Google Gemini): answers questions from the company's own figures, in English or French. A built-in fallback answers when no key is set.
- **OCR scanner**: `POST /documents/scan` reads a photographed invoice, `POST /documents/confirm` saves it.
- **Forecasts**: stock coverage in days, dormant products, customer scoring (`/predictions/*`).
- **PDF report**: director's report (`/reports/director`), English or French.
- **Roles and permissions**: admin, finance, stock, commercial, employee, auditor. One matrix in `src/Core/Permissions.php`.
- **Audit log**, notifications, multi-company (every row belongs to a tenant).
- **EN/FR** messages and reports.

## Tech stack

PHP 8, MySQL/MariaDB (PDO), Apache (XAMPP), Composer: `firebase/php-jwt` (login tokens), `vlucas/phpdotenv` (config), `dompdf/dompdf` (PDF). Google Gemini for the Copilot and OCR.

## Install and run

1. Install [XAMPP](https://www.apachefriends.org/) (PHP 8, Apache, MariaDB) and [Composer](https://getcomposer.org/). Start Apache and MySQL.
2. Put this repo in `C:\xampp\htdocs\forever-one-backend`, then:

   ```bash
   composer install
   ```

3. Create an empty database in phpMyAdmin, for example `forever_one` (`utf8mb4`, `utf8mb4_unicode_ci`), then import the structure (tables, keys and indexes, no data):

   ```bash
   mysql -u root forever_one < database/schema.sql
   ```

   (Or use phpMyAdmin: Import, `database/schema.sql`.)
4. Create `.env` in the project root (it is git-ignored; never commit it):

   ```ini
   DB_HOST=localhost
   DB_NAME=forever_one
   DB_USER=root
   DB_PASS=
   JWT_SECRET=change-me-to-a-long-random-string
   GEMINI_API_KEY=
   GEMINI_MODEL=
   APP_ENV=local
   AI_FORCE_FALLBACK=
   ```

   `GEMINI_API_KEY` is optional: leave it empty and the Copilot uses its built-in fallback. Get a key from Google AI Studio to switch on Gemini. `GEMINI_MODEL` empty uses the default.

5. Bring the database up to date (safe to run any number of times), then load the demo company:

   ```bash
   php database/migrate.php
   php database/seed_demo.php
   ```

   It resets only the demo company ("Épicerie El Baraka"), keeps its users, and regenerates about 60 days of sales, purchases, payments and stock movements dated relative to today. Run it before every demo.

6. The API is now at `http://localhost/forever-one-backend/public/index.php/api/v1`. Point the app at it with `--dart-define=API_BASE_URL=...` (see the app README), or from Android emulators use the default `10.0.2.2`.

## Demo accounts

Created by `seed_demo.php`:

| Role | Email |
|---|---|
| Admin | `admin@elbaraka.tn` |
| Stock | `stock@elbaraka.tn` |
| Commercial (sales) | `ventes@elbaraka.tn` |

The demo password is defined at the top of `database/seed_demo.php`. Change it before any real use.

## Layout

| Path | What |
|---|---|
| `public/index.php` | Entry point. |
| `src/routes.php` | Every route. |
| `src/Controllers`, `Services`, `Repositories` | HTTP, business rules, SQL. |
| `src/Core/Permissions.php` | Role and permission matrix. |
| `database/schema.sql` | Database structure (no data). |
| `database/migrate.php` | Idempotent schema updates. |
| `tests/roles_check.php` | What each role may see and do, and a sale made by a sales rep. |
| `tests/follow_ups_check.php` | The Insights follow-up score (a fresh invoice ranks low, overdue debts rank high). |
| `database/seed_demo.php` | Demo data. |

## Tests

```
php tests/roles_check.php
php tests/follow_ups_check.php
php tests/seed_check.php      # the demo seed gives the same data on every run
php tests/revenue_check.php   # Home, Copilot and the director report agree on revenue (rolling 30 days)
```

The tests never touch the demo database. Each run drops and recreates a separate `forever_one_test` database (from `database/schema.sql`, then `migrate.php` and `seed_demo.php`), starts PHP's built-in web server on it for the HTTP checks, and refuses to run on any database whose name does not end in `_test`. Invoices in the demo database are numbered without gaps, so a test must not create or delete one there. `seed_demo.php` also resets the document counters, so the first invoice after a reseed follows the last seeded number. The seed is deterministic: every run gives the same sales, purchases, payments and stock, with dates ending today.
