# BeresSuite

**Free, Open-Source Invoicing Software for Freelancers, Startups & Small Businesses**

BeresSuite is a free, open-source invoicing application designed to help freelancers, startups, and small businesses manage their invoices, estimates, expenses, customers, and payments in one place.

Built upon the foundation of [Crater](https://github.com/crater-invoice-inc/crater), BeresSuite aims to modernize and improve the original application while preserving its simplicity and ease of use.

Our mission is to make invoicing and everyday financial administration accessible, reliable, and straightforward for growing businesses.

---

## Why BeresSuite?

- **Free & Open Source** — Manage your invoicing without mandatory subscription fees.
- **Simple Invoicing** — Create professional invoices and estimates.
- **Expense Tracking** — Keep track of business expenses.
- **Customer Management** — Organize customers and their billing information.
- **Payment Tracking** — Monitor paid and outstanding invoices.
- **Multiple Businesses** — Manage invoicing for more than one company.

---

## Technology Stack

- **Backend**: Laravel 12 (`^12.0`), PHP `^8.3`, Laravel Sanctum `^4.0`, Spatie Laravel Data `^4.23`, Laravel Auditing `^14.0`, Silber Bouncer, Pest `^3.0`
- **Frontend**: Vue 3 (`^3.5.45` Composition API), Pinia `^4.1.0`, Vite `^8.3.8`, Tailwind CSS `^4.3.5`, `vite-plugin-pwa` `^2.0.0`
- **Database**: MySQL / MariaDB (production), SQLite (testing & local dev)

---

## Platform Modernization Highlights

### Laravel 12 & Architecture Upgrade
- **Modern Laravel 12 Foundation**: Fluent routing, middleware aliases, and exception handling in `bootstrap/app.php`; consolidated policies, gates, and rate limiters in `AppServiceProvider`; modernized `App\` PSR-4 autoloading; and method-based Eloquent `casts()`.
- **Layered Monolith & DTOs**: Multi-entity workflows encapsulated in single-purpose invokable Actions (`app/Actions/`) backed by typed Spatie Laravel Data DTOs (`app/Data/`) and tested with Pest.
- **PWA-Ready Vue 3 SPA**: Upgraded to Vue 3.5, Pinia 4, Vite 8, and Tailwind CSS 4 with standalone web app manifest support and non-disruptive service worker update notifications (`PwaNotifier`).

### Speed & Performance Improvements
- **Consolidated Dashboard Queries**: Replaced iterative monthly dashboard loops with grouped SQL aggregations (`GROUP BY`) in `DashboardController`.
- **Composite Tenancy Indexes**: Added `company_id`-prefixed composite indexes across core transactional tables (`invoices`, `payments`, `expenses`, `estimates`).
- **Settings Memoization**: Added request-scoped in-memory static memoization for `Setting` and `CompanySetting` lookups (with automatic cache invalidation on writes and queued jobs).
- **N+1 Query Elimination**: Optimized list endpoints with eager loading (`with()`) and lean `*TableData` DTO transformations.
- **SPA Chunk Splitting & PWA Caching**: Route-level dynamic `import()` splitting minimizes initial bundle size, while Workbox precaches static build assets and enforces `NetworkOnly` on `/api/*`, `/pdf/*`, and receipt routes.

### Security Improvements
- **Company-Pinned, Ability-Scoped API Tokens**: Owners can issue, rotate, and revoke least-privilege Sanctum tokens (`:read` / `:write` abilities per domain) in **Admin Settings → API Tokens**, enforced fail-closed by `EnforceTokenAbilities` and `CompanyMiddleware`.
- **Rate Limiting & Session Hardening**: Added per-token API rate limiting (`api-token`), login throttling (`auth-login`), `SecurityHeaders` middleware (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`), and `scopeBindings()` on scoped customer routes.
- **Strict Eloquent Safety**: Enabled `Model::shouldBeStrict()` in non-production environments to catch lazy-loading, unfillable-attribute, and missing-attribute bugs early.
- **Transactional Audit Trails**: Financial entities (`Invoice`, `Estimate`, `Payment`, `Expense`, `Transaction`) and `CompanySetting` implement `owen-it/laravel-auditing` for user, IP, and before/after state attribution.
- **Hardened Attack Surface**: Permanently decommissioned the legacy in-app self-updater and runtime module installer endpoints to eliminate arbitrary file upload/write and extraction vectors.

---

## MCP & AI Assistant Integration

BeresSuite exposes a company-pinned, ability-scoped `/api/v1` REST surface and an OpenAPI 3.1 specification (`/api/v1/openapi.yaml`) that Model Context Protocol (MCP) servers and AI assistants (such as ChatGPT, Claude, Cursor, Codex, and CLI agents) can integrate with safely.

- **Authentication & Least-Privilege Scoping**: As a **Company Owner**, generate a dedicated Sanctum API token in **Admin Settings → API Tokens** (`/admin/settings/api-tokens`) with only the `:read` / `:write` abilities your integration needs (for example `customers:read`, `items:read`, `invoices:read`, `estimates:read`, `expenses:read`, `payments:read`, and optional `:write` abilities) plus an explicit `expires_at` expiration.
- **API Contract & Tenancy**: MCP integrations connect over `/api/v1` using `Authorization: Bearer <token>` and the pinned `company` header, with server-side tenant isolation (`CompanyMiddleware`), ability enforcement (`EnforceTokenAbilities`), and per-token rate limiting (`api-token`).

## Documentation

- **Quickstart & Landing Page**: [docs/index.html](docs/index.html)
- **OpenAPI 3.1 Specification**: Served from `/api/v1/openapi.yaml` (requires authentication with `company:read` unless `API_OPENAPI_PUBLIC=true`)

---

## Getting Started

### Prerequisites

- PHP >= 8.3
- Composer
- Node.js (^20.19.0 || >=22.12.0) & npm / yarn
- MySQL / MariaDB or SQLite

### Local Development Setup

1. **Clone the repository**:
   ```bash
   git clone https://github.com/DyanGalih/beressuite.git
   cd beressuite
   ```

2. **Install PHP dependencies**:
   ```bash
   composer install
   ```

3. **Install and build frontend assets**:
   ```bash
   npm install
   npm run build
   ```

4. **Environment setup**:
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   *(If using SQLite, create the database file before running the wizard: `touch database/database.sqlite`).*

5. **Serve the application**:
   ```bash
   php artisan serve
   ```
   *Note: For local development on `127.0.0.1:8000`, ensure `SESSION_DOMAIN=127.0.0.1` and `SANCTUM_STATEFUL_DOMAINS=127.0.0.1:8000` in `.env` so login cookies persist.*

6. **Complete Setup via Web Wizard**:
   Open `http://127.0.0.1:8000` in your browser. The onboarding wizard will verify server requirements, configure your database connection, run migrations, and guide you through creating your initial administrator account.

---

## Project Background & Attribution

BeresSuite is an independent modernization initiative based on the open-source Crater invoicing application.

We acknowledge and appreciate the original Crater maintainers and contributors whose work provides the foundation for this project:

- **Original Creator & Copyright**: © 2022 Crater Invoice, Inc.
- **Upstream Repository**: [crater-invoice-inc/crater](https://github.com/crater-invoice-inc/crater)
- **Special thanks to early contributors**:
  - [Birkhoff Lee](https://github.com/BirkhoffLee)
  - [Akaunting](https://github.com/akaunting/akaunting)
  - [Sebastian Cretu](https://github.com/sebastiancretu)
  - [Florian Gareis](https://github.com/TheZoker)

---

## License

BeresSuite is licensed under the **GNU Affero General Public License v3.0 (AGPL-3.0)**.  
See the [LICENSE](LICENSE) file for the full license text.
