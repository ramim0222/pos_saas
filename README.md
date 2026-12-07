# Dokan

Point of sale and inventory software for shops in Bangladesh. Store owners can manage products, stock across branches, purchases, sales, customers, staff, and their subscription (billed through bKash).

**Status:** in development. See [PROJECT_AUDIT.md](PROJECT_AUDIT.md) for what is finished, known issues, and the plan.

## Stack

- Laravel 12 (PHP 8.2+), MySQL / MariaDB
- Inertia 2 + React 18, Tailwind CSS 4, GSAP, Recharts
- Pest for tests

## Local setup

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
# create an empty MySQL database named pos_saas (or change DB_DATABASE in .env)
php artisan migrate --seed   # the seeder adds demo data; it refuses to run in production
php artisan storage:link
composer run dev             # Laravel server, queue worker, logs and Vite together
```

## Tests and build

```bash
php artisan test
npm run build
```

Tests run against an in-memory SQLite database (see `phpunit.xml`). GitHub Actions runs both on every push and pull request (`.github/workflows/ci.yml`).

## Where things live

| Area | Code |
| --- | --- |
| Store admin pages | `resources/js/Pages/Admin`, `app/Http/Controllers/Admin` |
| Shared admin UI | `resources/js/Components/Admin`, `resources/js/Layouts/AdminLayout.jsx` |
| Marketing site | `resources/js/Pages/Front`, `resources/js/Components/Front` |
| Stock | `stock_levels` holds current stock; every change writes a `stock_movements` row |

## Billing note

Online bKash checkout is not live yet. Stores renew by sending a manual bKash payment and submitting the transaction ID on the Billing page.
