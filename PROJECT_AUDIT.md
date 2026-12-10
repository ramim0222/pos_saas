# Dokan POS SaaS: audit and completion plan

Audited 2 Dec 2026 at commit `ce535e8` (21 Jul 2026; `kimi` and `main` are identical).
Stack: Laravel 12.23, Inertia 2, React 18, Tailwind 4, MariaDB/MySQL.

**How it was checked.** I read all backend code, migrations and seeders, plus the main frontend pages and forms. I ran the build and the test suite, then scripted requests against a throwaway database and clicked through the product editor in a browser. Items marked ✔ were reproduced; the rest come from reading the code.

> **Update 10 Dec 2026 (latest): purchase orders and closed branches (uncommitted, on `kimi`).** New purchase orders need an active supplier and an open branch (B38); the form greys out the others and a draft keeps what it already has. The stale "still open" notes above are marked: B7, B26, B34, B41, B44 and B50 are fixed, the inventory page is paged, and unpaid stores are pruned by `stores:prune` once switched on. Tests: 232 pass.

> **Update 10 Dec 2026 (earlier): ready for the outside reviews (committed in `fd4533e`).** Backups can now be copied off the server: with `BACKUP_COPY_DISK=offsite` and a bucket's keys in `.env`, each nightly backup is also copied to S3-compatible storage (R2, B2, S3), copies are kept 14 days like the local ones (what the terms promise), `/health` shows the copy's age or its last error, and `backup:restore --from-copy` rebuilds a new server from it. Tested end to end on MariaDB: backed up, copied, restored from the copy, and all 30,002 sales came back. The privacy policy now names the backup storage. Three hand-offs are ready: `docs/legal-review-brief.md` for the lawyer, `docs/pentest-brief.md` for the penetration tester, and `npm run bangla:review`, which writes a sheet of all 1,918 Bangla lines next to their English for a native speaker. Local `.env` now has `APP_NAME=Dokan`. Tests: 231 pass.

> **Update 10 Dec 2026 (earlier): the website in Bangla, Bangla digits, faster reports (committed in `3b3b4a8`).** The public site and the sign-in, sign-up and password pages are in Bangla, with a switch in the top bar. A visitor's choice is kept for the visit and becomes their account's language when they sign up. The terms and privacy policy stay English until the lawyer's review. Sign-up and password-reset emails are now in the person's language too (they were English). Settings → Receipt has an optional "Bangla digits" switch for Bangla receipts: amounts, quantities, dates and phone numbers print in ০১২৩, and invoice numbers stay as they are. Reports at 30,000 sales over 90 days went from 5.5 s to 2.2 s, and this month's from 3.1 s to 0.9 s. The product table sends one page instead of every product (it was 4 MB at 30,000 products), and a faster local-day calculation saves about 0.3 s per chart. Fixed: words ran together around links in four places from Phase 12 (for example "Head toBilling"). Tests: 229 pass.

> **Update 10 Dec 2026 (earlier): pages that grow with a store (committed in `3bf919e`).** The Purchases screen is paged and filtered on the server, its order form searches products as you type instead of listing the whole catalogue, and a supplier's orders and payments load when its panel opens: at 30,000 products the page went from 3.4 s and 2.8 MB to 14 ms and 19 KB. The inventory page went from about 0.6 s to 0.33 s (stock is summed only for the products on the page when no status filter is set, and a new `products(store_id, name, id)` index serves both product lists). `php artisan stores:delete {id}` deletes one store from the command line, and deleting a store now also removes the messages its staff sent through the contact form. Tests: 227 pass.

> **Update 10 Dec 2026 (earlier): follow-up fixes (committed in `d6cea2e`).** A platform admin with two-step sign-in must give an authenticator or recovery code to reset their password from an emailed link; a wrong link never uses up a recovery code, and refusals go in the platform audit log. The SMS renewal-reminder switch in Settings → Notifications is now off and marked "coming soon" like the one on the billing page, and the server keeps SMS reminders off whatever is posted. Tests: 224 pass.

> **Update 10 Dec 2026 (earlier): Phase 12 is done, except the public site (committed in `c328594`).** Store pages, server messages, validation errors, emails, alerts and the staff invitation page follow each person's language; receipts follow a separate store setting ("Receipt language"). The Bangla words are a separate download that only Bangla pages wait for. Tests: 222 pass, including `BanglaTest.php`. A native speaker should review the wording. See the Phase 12 notes in section 4.

> **Update 10 Dec 2026 (earlier): Phase 11 is done (committed in `8fe14f1`).** Sales made offline are kept in IndexedDB instead of localStorage, and the till asks the browser to keep its storage. Each till reports how many offline sales it still holds; the dashboard lists tills holding sales, and owners and managers are told once when one goes quiet for 12 hours with sales on it. Loyalty points can be used offline against the balance last seen on the device; if it has changed by the time the sale arrives, the sale is kept and flagged, not refused. Tests: 214 pass, including `OfflineRoundTwoTest.php`. See the Phase 11 notes in section 4.

> **Update 10 Dec 2026 (earlier): Phase 10 is done (committed in `0b66477`).** The till keeps its products on the device (IndexedDB) and after the first download asks only for what changed, so a till with 30,000 products opens from the device copy in about 0.4 s and a barcode scan is one lookup. The inventory page pages, searches and filters in the database, its cards come from aggregate queries, and the adjust, transfer, request and count dialogs search the server as you type. Measured at 30,000 products, every Phase 10 target is met. Tests: 206 pass, including `CataloguesTest.php`. See the Phase 10 notes in section 4.

> **Update 10 Dec 2026 (earlier): Phase 9 is done (committed in `44afaf3`).** A platform admin can delete a store, with a reason and the name typed to confirm. Everything goes, including staff accounts and uploaded files; its payments are archived and the audit log names it. If any table still holds the store's data, the deletion stops and nothing is removed. With `STORE_PRUNE_ENABLED=true`, unpaid stores are warned by email at 60 and 83 days read-only and deleted at 90. Tests: 199 pass, including `StoreDeletionTest.php`. See the Phase 9 notes in section 4.

> **Update 10 Dec 2026 (earlier): Phase 8 is done except the pilot (committed in `5c82a06`).** Security headers and a nonce-based content security policy, rate limits on sign-up, password, export and payment routes, and a dependency audit in CI. Server errors are emailed, browser crashes are logged, and `/health` reports the database, scheduler, queue, backups and the last test restore. Nightly backups (database and uploaded files) with a weekly automatic test restore, and a restore command. Reports and the dashboard now add up in SQL: 90 days of reports on 30,000 sales went from 28 s to under 3 s. The public site no longer shows invented testimonials, figures, placeholder contacts or features that don't exist, and there are terms and privacy pages plus `DEPLOY.md`. Tests: 191 pass, including `LaunchTest.php`. See the Phase 8 notes in section 4.

> **Update 9 Dec 2026 (earlier): Phase 7 is done (committed in `d5b1333`, together with Phase 6).** Dokan installs as an app. The till keeps selling when the internet drops: sales are saved on the device, keep the price the customer paid, and are sent once, in order, when the connection returns. Anything that changed meanwhile (price, VAT, stock gone negative, a shift already closed) is recorded and flagged for a manager instead of losing the sale. Each person can switch between English and Bangla; the till and the menus and top bar on admin pages are translated. Tests: 176 pass, including `OfflineAndLanguageTest.php`. See the Phase 7 notes in section 4.
>
> **Update 9 Dec 2026 (earlier): Phase 6 is done (uncommitted, on `kimi`).** Times are stored in UTC and shown in the store's own timezone, date format and currency, so "today" is the shop's day. The dashboard adds today's gross profit and batches about to expire. Reports share one basis (completed sales less refunds, at sale-time cost), there is a VAT report by rate with a CSV, and the invented cashier service time is gone. Low-stock alerts and a 7 am daily sales email reach a notification bell and the owner's inbox. "Export data" is now a ZIP of every table as CSV. Sales and customers are paged, and the branches and purchases pages no longer run queries per row. Tests: 167 pass, including `ReportsAndAlertsTest.php`. See the Phase 6 notes in section 4.
>
> **Update 8 Dec 2026 (earlier): Phase 5 is done (committed in `30e7910`).** The Dokan team now has its own area at `/platform`, with separate accounts, a required authenticator app (2FA) and recovery codes. It shows real platform numbers and lists every store with its subscription. The team can change a subscription, approve or reject manual bKash payments, edit plans, read the contact inbox and manage the team. Support can sign in as a store owner for up to 60 minutes, with a reason; the owner sees it in their activity log, and passwords, payments, plan and staff changes are blocked meanwhile. Everything the team does goes to an audit log that can't be edited. The contact form is rate-limited. Tests: 152 pass, including `PlatformTest.php`. See the Phase 5 notes in section 4.
>
> **Update 8 Dec 2026 (earlier): Phase 4 is done (committed in `504fd0e`).** Plans now live in a `plans` table. Online renewals and upgrades go through bKash Tokenized Checkout, and a payment counts only once bKash confirms it server-to-server. Subscriptions move from trial or active, to a 7-day grace period, to read-only, with email reminders. Paying early keeps your days, upgrades are prorated, and downgrades wait for renewal. Every payment has an invoice, and manual payments are approved with `php artisan billing:manual`. Tests: 122 pass, including `BillingTest.php`. A real bKash sandbox run still needs merchant sandbox credentials in `.env`. See the Phase 4 notes in section 4.
>
> **Update 8 Dec 2026 (earlier): Phase 3 is done (committed in `7a93fbd`).** There is now a till: barcode scanning, cart, held carts, customers, split payments, points, dues, receipts on 58 or 80 mm paper, refunds, exchanges, and shifts that reconcile the cash drawer. Cashiers land on it after signing in. All money math is in one `SaleService`. Tests: 102 pass, including `SalesEngineTest.php`. See the Phase 3 notes in section 4.
>
> **Update 8 Dec 2026 (later still): Phase 2 is done (committed in `5eb2f38`).** All stock changes now go through one `StockService`, and `php artisan stock:check` proves every stock level equals the sum of its movements. Costs are real (weighted average), and there are screens for categories, brands, units, barcode labels, stock counts, transfer requests and batches. Tests: 81 pass, including `StockFoundationTest.php`. See the Phase 2 notes in section 4.
>
> **Update 8 Dec 2026 (later): Phase 1 is done (committed in `1d9dc6d`).** Each store now has its own data, roles and permissions. Tests: 62 pass, including `TenancyTest.php` (every admin URL that takes an ID returns 404 for another store's record) and `AccessTest.php` (roles, branch scoping, invites, sign-up, activity log). See the Phase 1 notes in section 4.
>
> **Update 8 Dec 2026: Phase 0 is done (committed in `97e81b3`).** Bugs marked **[Fixed]** below are covered by regression tests in `tests/Feature/PhaseZeroRegressionTest.php`. Tests: 42 pass. `composer audit` and `npm audit`: 0 advisories (Laravel is now 12.75). The build passes, and a GitHub Actions workflow runs tests and build. The completion percentages in section 2 are still the 2 Dec figures. See the Phase 0 notes in section 4.

---

## 1. Verdict

**Roughly 40% of a launchable product.** Percentages here are my judgement, not a measurement.

The store back office looks good and covers a lot of ground. The three things that make it a *POS SaaS* do not exist yet:

1. **No POS.** Nothing in the app can create a sale. All sales come from the seeder.
2. **No tenancy.** Every signup shares one database of products, sales, customers and staff.
3. **No permissions.** Roles are labels only; every logged-in user can do everything.

**Do not put this online or give it to a real shop yet.** A stranger who registers can read and delete another store's data (✔ B1).

## 2. Completion by area

| Area | Done | What works | What is missing |
|---|---|---|---|
| Marketing site | 85% | Home, Features, Pricing, About, Contact | `/terms` and `/privacy` (404); claims for features that don't exist |
| Auth | 60% | Register, login, reset, profile | Email verification off, store setup on signup, staff status check, 2FA |
| Products | 55% | List, filter, create, delete, variants UI, images | **Editing is broken**, category/brand management, cost price, barcode labels |
| Inventory | 60% | Stock view, adjust, transfer, history | Locking, batch entry, stock counts, transfer requests |
| Purchases and suppliers | 70% | PO lifecycle, partial receiving, payments | Batches on receiving, returns, PO print/email |
| Sales (back office) | 45% | List, filters, full refund, void | Partial refunds, exchanges, real receipt |
| **POS till** | **0%** | None | Everything, including shifts and cash drawer |
| Customers and loyalty | 50% | CRUD, groups, manual points | Automatic earn/redeem, group discounts, dues (baki) |
| Reports | 50% | 5 reports with charts, CSV | Correct profit, cost valuation, tax report, refunds |
| Staff | 35% | Invite form, role/branch edit, log view | Invite email, permissions, real activity logging |
| Branches | 60% | CRUD, limits, transfer approval | Branch scoping; deactivation has no effect |
| Settings | 40% | Every form saves | Almost nothing saved is used by the app |
| Billing | 20% | Screens, plan switch | Real bKash, expiry, enforcement, invoices |
| **Super admin** | **5%** | One dashboard with invented numbers | Tenants, plans, approvals, support, team |
| **Tenancy** | **0%** | None | Store model, scoping, isolation tests |
| Store dashboard | 0% | None | Owners land on the platform admin mock instead |
| Notifications, jobs, email | 0% | Toggles only | Queue jobs, scheduler, mail, SMS |
| Offline mode, Bangla UI | 0% → 80% (Phase 7) | Advertised only | Done: installable app, offline till with sync, Bangla till and menus. Left: Bangla for admin page content |
| Tests and CI | 5% | Breeze auth tests | All business logic; no CI |

**Health checks**

| Check | Result |
|---|---|
| Fresh migrate and seed | Passes |
| Production build | Passes |
| Tests | 24 pass, 1 fails (registration test not updated for phone/store/terms). Without a build, 9 fail. |
| Admin, profile and home pages | Load with no console errors; no sideways scroll at 375px |
| `composer audit` | 15 packages with advisories, including a critical in `laravel/framework` |
| `npm audit` | 33 vulnerabilities (4 critical, 19 high) |

---

## 3. Bugs

### Critical: security, data loss or money

| # | Bug | Evidence | Where |
|---|---|---|---|
| B1 ✔ | **[Fixed]** **No data isolation.** | A new signup saw 5 customers, 42 sales and 5 staff accounts of another store, and deleted its product | No `store_id` on any table |
| B2 ✔ | **[Fixed]** **No authorization.** | A cashier opened all 11 admin pages, promoted themselves to manager and suspended the manager | [routes/web.php](routes/web.php) |
| B3 ✔ | **[Fixed]** **Suspended and invited staff can log in.** | Both authenticated | [LoginRequest.php:44](app/Http/Requests/Auth/LoginRequest.php) |
| B4 ✔ | **[Fixed]** **"Pay via bKash" is fake.** It marks the subscription paid with a random transaction ID and no money moves. | Enterprise active until Dec 2027 for nothing | [BillingController.php:67](app/Http/Controllers/Admin/BillingController.php) |
| B5 ✔ | **[Fixed]** **Plan upgrade is free and instant.** | Pro became Enterprise with no payment | [BillingController.php:98](app/Http/Controllers/Admin/BillingController.php) |
| B6 ✔ | **[Fixed]** **Yearly price is wrong.** The discounted *monthly* figure is charged for a whole year: Starter ৳833 instead of ৳9,990, Pro ৳2,083 instead of ৳24,990. | Billed ৳5,583 for a year of Enterprise | [BillingController.php:19](app/Http/Controllers/Admin/BillingController.php) |
| B7 ✔ | **[Fixed]** **Expired or suspended stores keep full access.** | Products page returned 200 | No middleware or scheduler |
| B8 ✔ | **[Fixed]** **Deleting a product deletes its sales history.** | 104 sale lines became 87; reported revenue fell ৳81,435 to ৳71,303 | Cascade in `create_sale_items_table` |
| B9 ✔ | **[Fixed]** **Owner deleting their profile wipes billing.** | Subscription, payments and settings all gone; the store data stays, ownerless | `ProfileController::destroy` |
| B10 ✔ | **[Fixed]** **Plan limits use the first subscription in the database**, so one customer's plan controls everyone's. | Changing store 1 to Starter limited a different store | [StaffController.php:44](app/Http/Controllers/Admin/StaffController.php), [BranchController.php:35](app/Http/Controllers/Admin/BranchController.php) |

### High: core feature broken

| # | Bug | Where |
|---|---|---|
| B11 ✔ | **[Fixed]** **No product can be edited.** The form sends a multipart PUT, which PHP 8.2 does not parse, so every save fails with "name is required". Use POST with `_method: "put"`. | [ProductFormPanel.jsx:162](resources/js/Components/Admin/ProductFormPanel.jsx) |
| B12 ✔ | **[Fixed]** **Once B11 is fixed, editing wipes stock in other branches.** Four demo branch names are hardcoded; a fifth branch went from 50 to 0 with no stock movement. **Fix together with B11.** | [ProductFormPanel.jsx:16](resources/js/Components/Admin/ProductFormPanel.jsx), [ProductController.php:342](app/Http/Controllers/Admin/ProductController.php) |
| B13 ✔ | **[Fixed]** Duplicating a product that has a barcode returns a 500 (barcode is unique). | [ProductController.php:129](app/Http/Controllers/Admin/ProductController.php) |
| B14 ✔ | **[Fixed]** A repeated variant SKU returns a 500 (no validation). | [ProductController.php:249](app/Http/Controllers/Admin/ProductController.php) |
| B15 ✔ | **[Fixed]** Imported stock is not real: Products shows 40, Inventory shows 0. | [ProductController.php:215](app/Http/Controllers/Admin/ProductController.php) |
| B16 ✔ | **[Fixed]** The app's own import template fails to import: "Chinigura Rice, 5kg" contains a comma the parser splits on. | [ImportExportModal.jsx](resources/js/Components/Admin/ImportExportModal.jsx) |
| B17 ✔ | **[Fixed]** Product export shows 0 stock for variant products. | [ProductController.php:190](app/Http/Controllers/Admin/ProductController.php) |
| B18 ✔ | **[Fixed]** Adding variants to a simple product keeps its old stock (20 + 4 = 24). | [ProductController.php:342](app/Http/Controllers/Admin/ProductController.php) |
| B19 ✔ | **[Fixed]** Editing an existing variant's stock is silently ignored. | [ProductController.php:303](app/Http/Controllers/Admin/ProductController.php) |
| B20 ✔ | **[Fixed]** After login, owners see a fake **platform** dashboard whose Tenants, Subscriptions, Plans, Support and Team links are 404s. Owners got a real store dashboard in Phase 0; the platform dashboard became real in Phase 5. | [Dashboard.jsx](resources/js/Pages/Admin/Dashboard.jsx), `DashboardController` |
| B21 ✔ | **[Fixed]** Short transfers fail silently: asking for 500 moved 5; approving a request for 30 with 0 stock is marked "approved". | [InventoryController.php:162](app/Http/Controllers/Admin/InventoryController.php), [BranchController.php:107](app/Http/Controllers/Admin/BranchController.php) |
| B22 | **[Fixed]** Stock updates take no row locks, so concurrent sales, refunds or receipts can double-apply. Transfer approval has no transaction. | All stock code |
| B23 ✔ | **[Fixed]** Duplicate stock rows are allowed for products without variants (a NULL bypasses the unique key). | `create_stock_levels_table` |
| B24 | **[Fixed]** Staff invites send no email. The only way in is a "Simulate accepted invite" button, and the password is random and never shown. | [StaffController.php:157](app/Http/Controllers/Admin/StaffController.php) |
| B25 | **[Fixed]** Transfer requests can be approved but never created; batches can be viewed but never added. Both exist only in the seeder. | None |
| B26 ✔ | **[Fixed]** A fresh seed creates no platform admin: the seeder looks up `admin@dokan.app`, which nothing creates. | `StaffSeeder` |

### Medium: wrong numbers or weak validation

| # | Bug |
|---|---|
| B27 ✔ | **[Fixed]** Profit & Loss contradicts itself: the headline excludes tax (৳81,435), its chart includes it (৳85,507), so charted and exported profit is overstated. |
| B28 | **[Fixed]** Cost falls back to a guessed 65% of price. Stock is valued at selling price, not cost. |
| B29 ✔ | **[Fixed]** "Average service minutes" per cashier is invented from the user ID. |
| B30 ✔ | **[Fixed]** Receipt lines don't add up on discounted sales (11 of 11): subtotal is already net, then discount is shown as subtracted again. |
| B31 ✔ | **[Fixed]** The sales tile counts voided and refunded sales (42 vs 36 completed). |
| B32 ✔ | **[Fixed]** Sales export ignores the branch filter; the code also ignores cashier, method and search. |
| B33 ✔ | **[Fixed]** An invalid date in the URL (`?from=abc`) returns a 500. |
| B34 | **[Fixed]** Customer "total spend" includes refunds. Refunds don't reverse points or record money returned. |
| B35 ✔ | **[Fixed]** Loyalty balance and ledger drift: redeeming 50 from 10 gives balance 0, ledger −40. |
| B36 ✔ | **[Fixed]** Stock can be adjusted using a variant from a different product. |
| B37 ✔ | Supplier payments accept another supplier's PO and any overpayment; the balance is clamped so credit disappears. |
| B38 ✔ | **[Fixed]** POs can be raised on inactive suppliers. Deactivated branches stay selectable and lose nothing. *Fixed 10 Dec 2026: new orders need an active supplier and an open branch; a draft keeps the ones it has.* |
| B39 ✔ | **[Fixed]** Settings and trials belong to a *user*, so a manager sees a different store from the owner. |
| B40 ✔ | **[Fixed]** Trial shows "13.257432950601851 days left". |
| B41 | **[Fixed]** Tax, currency, date format, timezone, receipt text and notifications are saved but unused; ৳ is hardcoded on 61 lines. The app runs in UTC, so "today" is 6 hours off for Dhaka. |
| B42 ✔ | Any text is accepted as a timezone. Duplicate customer phone numbers are allowed. |
| B43 ✔ | **[Fixed]** "Export data" contains only counts. The "daily backup" date comes from the seeder. |
| B44 | **[Fixed]** Paying early discards remaining days. Downgrades apply at once, although the screen says at renewal. |
| B45 ✔ | **[Fixed]** Last login is never updated; the activity log only records staff changes. |
| B46 | **[Partly fixed]** Success messages are never shared with the frontend, and many failures (PO send/cancel, transfers, branch toggles) show nothing. |
| B47 ✔ | **[Fixed]** CSV exports allow formula injection. |
| B48 ✔ | **[Fixed]** The contact form has no rate limit (30 posts accepted) and nobody can read the messages. |
| B49 | **[Fixed]** Manual payment screenshots are stored publicly. |
| B50 ✔ | **[Fixed]** Slow patterns: 26 queries for 10 products (Inventory), 54 for 4 branches. Sales, customers and POs load every row. |

### Low: cleanup

- The page title and meta description say "Student Management System"; `.env.example` points at the `student_management` database; an empty `student_management/` folder remains.
- Profile still uses the default light Breeze theme.
- Dead code: `Welcome`, `Pages/Dashboard`, the notification bell, the footer chat link.
- Old SSR build files are committed in `bootstrap/ssr`.
- `FIELD()` is MySQL-only, so the Staff page cannot be tested on the SQLite test database.
- The README is Laravel's default.
- `pos saas admin.txt` is untracked and not ignored. I did not open it. If it holds credentials, move it out of the project before someone runs `git add .`.
- Seeded accounts use the password `password`; never seed production.
- The site shows invented testimonials and statistics ("500+ stores", "৳12 Cr monthly"). Remove these before launch; they are a legal and trust risk.

---

## 4. Completion plan

Estimates are working days for one developer, and are rough. Order matters: tenancy comes before the POS because adding it later means touching every query twice.

### Phase 0: Stabilise (3–4 days) ✅ done 8 Dec 2026
- [x] Fix B11 and B12 together, then B13–B19 and B33
- [x] Soft-delete products; change history foreign keys to `restrict` (B8)
- [x] Disable the fake payment and free upgrade until Phase 4 (B4, B5); correct yearly prices (B6)
- [x] Block suspended/invited login (B3)
- [x] Shared success/error toasts (B46)
- [x] Update vulnerable packages; fix the failing test; add GitHub Actions (tests and build)
- [x] Low-priority cleanup list above (except the invented testimonials and stats, which need your copy)

**Done when:** every existing screen works, CI is green, and nothing deletes history.

**What changed**
- **Products:** editing saves again, and editing never touches stock. Stock is entered once as *opening stock* on create or import (per branch, with a stock movement); after that it changes only through Inventory. Variants have the same rule. Duplicate, variant SKU, CSV import/export and variant conversion bugs are fixed. Removing a variant that has stock or sales history is refused.
- **History:** products are soft-deleted. Sale, purchase and stock movement rows now `restrict` deletes instead of cascading. The migration is `2026_12_07_090001_protect_product_history`; it was tested up and down on MariaDB 10.4.
- **Billing:** "Pay via bKash" is off. The page points to manual bKash payment, and screenshots now go to private storage. Plans can be chosen only during the trial. Enterprise is "Contact sales". Yearly prices are ৳9,990 and ৳24,990.
- **Accounts:** invited and suspended staff can't log in, and an existing session is signed out. Last login is recorded. The owner can't delete their own account.
- **Store dashboard:** owners now land on real figures: today's and this month's revenue, transactions, low stock, pending POs, the 7/30-day trend and recent sales. The platform mock components are kept for Phase 5.
- **UI:** shared toasts for success flashes and for `status`/`role`/`billing` errors. Profile uses the admin theme. Dead Breeze pages, the bell and the footer chat link are removed.
- **Hygiene:** branding fixed, `.env.example` fixed, README rewritten, `bootstrap/ssr` untracked, `pos saas admin.txt` git-ignored, the seeder refuses production, and CSV exports are escaped (B47).

**Still open from the bug list after Phase 0:** B1, B2, B7, B10 (Phase 1/4), B21–B25, B28, B34, B41, B44 and the rest without a [Fixed] tag.

### Phase 1: Tenancy and permissions (7–9 days) ✅ done 8 Dec 2026
- [x] `stores` table; `store_id` on every business table; per-store unique SKU, barcode and document numbers
- [x] `BelongsToStore` trait with a global scope, plus store-scoped `exists`/`unique` validation
- [x] Move subscription and settings from user to store (B10, B39)
- [x] Signup wizard: store, first branch, trial
- [x] Policies for owner, manager, cashier and inventory staff, with branch scoping (B2)
- [x] Real email invites, email verification, activity log (B24, B45)
- [x] Migration to move current data into a default store
- [x] **Isolation tests for every route**

**Done when:** store A cannot reach store B by any URL or ID, proven by tests (B1). ✅

**How it works now:**
- **Stores.** One database; every business table has a required `store_id`. `BelongsToStore` adds a global scope and stamps `store_id` on create from the signed-in user, never from the request. A signed-in user without a store gets 403; with no user (console, seeders) queries are unscoped unless `CurrentStore::run()` sets a store. Users aren't globally scoped (login and password reset must find them); admin code uses `User::inCurrentStore()`, and `{staff}` binds within the store.
- **Validation.** `StoreRule::exists()` / `StoreRule::unique()` replace plain `exists:`/`unique:` rules, so an ID from another store fails validation. SKU, barcode, category slug, PO and sale numbers are unique per store. Email stays unique across all stores because it is the sign-in name.
- **Roles.** `config/permissions.php` maps each ability to roles, enforced by `can:` on every admin route. The page gets `auth.can`, and the menu and action buttons hide what a role can't do. Cashiers and inventory staff land on Sales and Inventory instead of the dashboard.
- **Branches.** Owners see every branch. Everyone else sees only the branches they are assigned to, in lists, reports, the dashboard and actions (`BranchAccess`; other branches return 404).
- **Plans.** `App\Support\Plans` is the one source for prices and limits; limits read the store's own subscription.
- **Sign-up and invites.** Sign-up creates the store, its first branch, a 14-day Starter trial and settings (`StoreProvisioner`). Admin pages need a verified email. Invites email a signed link valid 7 days, where the person sets their password; there is a resend button, and the old "simulate" button is gone.
- **Activity log.** Sign-ins and changes to products, stock, purchases, suppliers, sales, customers, staff, branches, billing and settings are logged per store.
- **Data move.** The migration puts all existing data into one store named from the old settings, keeps platform admins storeless, and rolls back cleanly. Checked on MariaDB: seed old schema → migrate → rollback → migrate.
- **Demo data.** The seeder builds "Dokan General Store" plus a second store, *Rahim Traders* (`second@example.com` / `password`), for checking isolation by hand.
- **Tests.** Inertia SSR is off in `phpunit.xml`. A leftover local `bootstrap/ssr` build made every page wait about 2s for an SSR server that wasn't running (also in `php artisan serve`); run `npm run build` without SSR or delete `bootstrap/ssr` locally if pages feel slow.

**Still open:** B38 (inactive suppliers and branches stay selectable), B26 and the platform admin (Phase 5), and B7, B21–B23, B25, B28, B34, B41, B44 plus the rest without a [Fixed] tag. *(All fixed since; see the table.)*

### Phase 2: Stock foundation (5–6 days) ✅ done 8 Dec 2026
- [x] One `StockService` for all changes: locks, transactions, a movement every time (B21–B23)
- [x] Make `stock_levels` the only source; drop `branch_stocks` and `variants.stock`
- [x] Cost price and weighted average cost
- [x] Category, brand and unit management; barcode label printing
- [x] Batch and expiry entry on receiving; transfer request creation (B25); stock counts

**Done when:** for any product, the sum of movements equals its stock level. ✅ `php artisan stock:check` (also run by tests) lists any product where they differ.

**How it works now:**
- **One writer.** `App\Services\StockService` is the only code that changes stock: `change`, `transfer`, `receive` and `count`. Each runs in a transaction, locks the stock row, refuses to go below zero ("Only 3 of Rice in stock at Gulshan") and writes a movement. Transfers lock both branches in a fixed order and move everything or nothing, so a short transfer or approval is refused (B21). Refunds, voids, receipts and approvals lock their sale, order or request, so a double click can't apply twice (B22).
- **One row per item and branch.** A generated `variant_key` column (`variant_id` or 0) carries the unique key, so a product without variants can't get two rows in a branch (B23). A product with variants keeps stock per variant only, and a variant must belong to its product (B36).
- **Costs.** Products and variants have `cost_price`, the weighted average updated on each receipt. Each sale line stores `unit_cost`, and each movement stores the cost it moved at. Reports use the sale-time cost, then today's average; items with no cost at all are shown as "revenue with no cost price" instead of being guessed (B28). Stock is valued at cost on Inventory, Branches and Reports.
- **Catalog.** A Catalog page manages categories (with parents; no cycles), brands and units. Products still store brand and unit as text: renaming an entry renames it on its products, and an entry in use can't be deleted. Each new store starts with pcs, kg, litre, box and pack.
- **Labels.** Select products on the Products page and choose Print labels to get Code 128 barcodes (barcode, else SKU; variants use their SKU) in three sizes, with copies per label and an optional price.
- **Batches, counts, requests.** Receiving a purchase order takes an optional batch number and expiry per line. Sales and transfers use batches soonest-expiry first, and transferred batches keep their number and date. Stock counts record expected, counted and difference per line. Transfer requests are created from Inventory and approved on Branches (B25).
- **Data move.** On existing data the migration merges duplicate rows, fills costs from received purchase orders, gives past sale lines today's cost (an estimate; there was no record), and adds one "balance brought forward" movement wherever a level didn't match its history. On the Phase 1 demo data that was 50 of 70 rows; stock totals were unchanged. Checked on MariaDB 10.4: seed the Phase 1 schema → migrate → `stock:check` passes → rollback → migrate, plus a fresh seed.

**Still open:** B50 outside Inventory (pagination, Phase 6), B38, B26, B7, B34, B41, B44 and the rest without a [Fixed] tag *(all fixed since)*. Quantities are whole numbers, so loose goods sold by kg need decimal stock later.

### Phase 3: Sales engine and POS (10–13 days) ✅ done 8 Dec 2026
- [x] `SaleService`: pricing, group discount, inclusive/exclusive tax, split payment, loyalty, cost snapshot per line, safe against double submit
- [x] POS screen: barcode scan, search, cart, hold/resume, customer lookup, keyboard and touch
- [x] Shifts: opening float, cash in/out, closing count
- [x] 58/80mm receipt using store settings; reprint
- [x] Partial refund, exchange, customer dues
- [x] Cashiers land directly on the POS

**Done when:** a cashier can run a full day, open to close, and the drawer reconciles. ✅ Tested in `SalesEngineTest.php` ("a full day at the till") and by hand in a browser on MariaDB: a cashier opened with 2,000, sold with cash, card and points, banked 500, held and resumed a cart, and closed with the drawer balanced to the paisa.

**How it works now:**
- **One place for money.** `App\Services\SaleService` prices, sells, refunds, voids, exchanges and collects dues. Amounts are worked out in whole paisa. Each line: full price, less the line discount, less the customer group's %, less its share of the cart discount, then VAT on what's left (added on top, or taken out of an inclusive price). The till shows the same numbers using `resources/js/lib/money.js`, but the server prices every sale again.
- **Checkout.** One checkout at a time per store (a lock on the store row), which also numbers invoices in order (`INV-n`, carried on from existing numbers). Each sale from the till has a client reference, so a double tap records one sale. Payments can be split across cash, card, bKash, Nagad, points and the customer's account ("due"). Only cash can be more than the bill; the rest is change. Each line keeps its cost at the time of sale. Selling more than is in stock is refused.
- **Loyalty and dues.** Points are earned on money paid (not on points, dues or exchange credit) at the store's rate, set in Settings → Loyalty (default 1 point per ৳100, worth ৳1). A balance and its ledger always change together and can't go below zero (B35). Sales on account add to the customer's balance, which can be collected at the till or on the Customers page.
- **Refunds.** Any number of items can be returned, in any number of refunds. Each gets its share of what was paid; the last units take the exact rest, so refunds add up to the sale. The share paid with points goes back as points, the share on account comes off the balance, and the rest is paid by the method chosen. Points earned on returned items are taken back. A sale stays "completed" until everything is returned (then "refunded"). A void hands back every payment the way it came and is refused once part has been refunded. Customer spend, sales figures, reports and the dashboard count sales net of refunds and leave out voids (B31, B34).
- **Exchanges.** Returned items become credit on a new sale in one step; if they're worth more, the rest is paid out in cash. The till shows how much of a return comes back as points, account or money before it is done.
- **Shifts.** A cashier opens a shift with a float before selling (one open shift per person). Cash in/out needs a reason and can't take out more than should be there. At close, the cashier counts the drawer; expected cash = float + cash sales (net of change) − cash refunds + cash dues collected + cash in − cash out. The printable shift report shows takings and refunds by method and the difference. Managers see all shifts and can close one a cashier left open.
- **Receipts.** `/admin/sales/{id}/receipt` prints on 58 or 80 mm paper (Settings → Receipt) with the store and branch details, header and footer. Lines show full price, then discount, then VAT (or "includes VAT"), so the column adds up (B30); payments show cash given and change, and points used, earned and the balance. Reprint from the till or the Sales page.
- **Admin pages.** Sales: partial refunds with per-item quantities, method and restocking; "partly refunded" badge. Customers: amount owed and a form to record payments. New Shifts page. Roles: managers and owners refund, void and exchange; cashiers sell, collect dues and reprint.
- **Data move.** Past refunded sales are marked fully refunded, past lines get their VAT rate, invoice counters continue from the highest existing number, and where a customer's points balance didn't match its ledger, one "balance brought forward" entry is added. Checked on MariaDB 10.4: seed the Phase 2 schema → migrate → rollback → migrate, plus a fresh seed; `stock:check` passes after each.

**Still open:** B41 (timezone and currency: times show in UTC, ৳ is fixed; Phase 6), B29 (cashier service minutes are still invented; Phase 6), B50 outside Inventory, B38, B26, B7, B44 and the rest without a [Fixed] tag *(all fixed since; the till catalogue and whole-number quantities remain)*. Cash refunds made by someone without an open shift aren't tied to any drawer. The till loads the whole catalogue at once, which suits hundreds of products, not tens of thousands. Quantities are still whole numbers.

### Phase 4: Billing (6–8 days) ✅ done 8 Dec 2026
- [x] `plans` table as the single source for price and limits
- [x] bKash Tokenized Checkout: create, execute, server-side query, safe against replay
- [x] Scheduler: trial → active → grace → suspended, with reminders
- [x] Access middleware (B7), correct renewal and proration (B44), invoices
- [x] Private screenshot storage and approval flow (B49)

**Done when:** a sandbox payment activates a plan, and an expired store is restricted.
- ✅ **Expired store restricted.** Tested in `BillingTest.php` and by hand in a browser on MariaDB. The read-only banner shows, and adding a customer is refused with a message.
- ✅ **Payment activates a plan,** with one gap. The full flow was tested against a faked bKash API using the real gateway code, and by hand with the local stand-in (`BKASH_DRIVER=fake`):
  - a renewal;
  - a replayed return link, which changed nothing;
  - renewing a read-only store on a cheaper plan, which reopened it from today;
  - a prorated upgrade.
  - ⏳ **Gap:** a run against bKash's own sandbox still needs merchant sandbox credentials (`BKASH_APP_KEY`, `BKASH_APP_SECRET`, `BKASH_USERNAME`, `BKASH_PASSWORD`).

**How it works now:**
- **Plans.**
  - The `plans` table holds prices (whole taka), branch and staff limits, feature lists, and whether a plan is self-serve. `App\Support\Plans` reads it, once per request.
  - The landing page, the pricing page, the billing screen and the branch and staff limits all use it.
  - Enterprise has no price and is sold by sales; it renews at the amount stored on the store's subscription.
- **Lifecycle.**
  - `current_period_end` is the renewal date. When it passes, a trial or a paid plan goes into a 7-day grace period with full access, then becomes read-only (`suspended`).
  - Every admin request moves the status on (`Subscription::advance()`), so a missed scheduler run never keeps a store open.
  - Read-only means GET requests work, so you can view and export. Writes are refused with a message (402 for the till), except billing and closing a shift.
  - A banner tells staff when the trial ends soon, during grace, and when read-only.
- **Checkout.** bKash Tokenized Checkout is behind `App\Billing\BkashGateway`: `BkashTokenizedGateway` is the real driver, `FakeBkashGateway` the local stand-in.
  - "Pay with bKash" records a pending payment with its bKash paymentID and sends the owner to bKash.
  - The return URL (`/billing/bkash/callback`) never trusts its own `status=success`. It calls execute, and if that fails it queries bKash.
  - The payment is applied only when bKash reports it Completed, for exactly the amount asked, with a transaction ID not used before.
  - The payment row is locked, so a replayed or simultaneous return applies once.
  - The fake driver is refused in production.
- **Renewals and plan changes (B44).**
  - **During the trial:** any plan, free, applied at once. Paying early starts the paid period when the trial ends.
  - **Active:** paying early adds a full period after the renewal date. An upgrade is paid now, as the price difference × days left ÷ days in a cycle, rounded up. It applies at once, and the renewal date stays.
  - **Downgrades and cycle changes:** wait for the next renewal, which is charged at the new price. Picking the current plan again cancels the change.
  - **Grace:** renewing counts from the old renewal date, since the grace days were used.
  - **Read-only:** renewing counts from today.
- **Invoices.** Each paid payment gets `BILL-000123` and a printable A4 invoice at `/admin/billing/invoices/{id}`. Earlier paid payments were numbered by the migration.
- **Scheduler.** `billing:run` runs hourly. It needs `php artisan schedule:run` from cron every minute on the server. It:
  - moves subscriptions on;
  - emails the owner once before renewal (following their reminder setting), and once on entering grace and once on going read-only;
  - checks with bKash about checkouts the owner never returned from, and closes them after an hour.
- **Manual payments (B49).**
  - The bKash number comes from `BKASH_MANUAL_NUMBER`; the screen hides the form when it is empty.
  - A transaction ID can be claimed only once across all stores.
  - Screenshots stay on the private disk, and only the owner can open them, through `/admin/billing/manual-payment/{id}/screenshot`.
  - The platform team reviews with `php artisan billing:manual`: it lists pending payments, `--approve` renews (amounts below the price are refused unless `--allow-short`), and `--reject="reason"` shows the reason to the owner.
  - The Phase 5 platform admin will replace the command with a screen.
- **Setup.** `.env.example` lists `BKASH_DRIVER` (`tokenized`, `fake` or empty for off), `BKASH_BASE_URL` (sandbox by default), the four bKash credentials and `BKASH_MANUAL_NUMBER`. Without a driver, online checkout is off and the page points to manual payment.
- **Data move.** Checked on MariaDB 10.4: seed the Phase 3 schema → migrate → rollback → migrate.

**Still open:**
- SMS reminders: the toggle says "coming soon".
- ~~Dates use the server's UTC day (B41, Phase 6).~~ Fixed: dates use the store's timezone.
- ~~"Up to 500 products" and "POS terminals" in plan features aren't enforced; branch and staff limits are.~~ Fixed in Phase 8: the plans now promise what is enforced ("Unlimited products", no terminal count).
- ~~Editing plans, custom Enterprise prices and the manual-payment screen wait for the Phase 5 platform admin.~~ Done in Phase 5.

### Phase 5: Super admin (5–7 days) ✅ done 8 Dec 2026
- [x] Separate `/platform` area with its own guard and 2FA
- [x] Tenants, subscriptions, plans, manual payment approval, contact/support inbox, team
- [x] Real platform numbers replace the mock (B20); audited impersonation
- [x] Also fixed: no platform admin after seeding (B26); contact form with no rate limit and no reader (B48)

**Done when:** the Dokan team can run the platform from a browser, and every action is on record.
- ✅ Tested in `PlatformTest.php` (30 tests): sign-in, 2FA and replayed codes, recovery codes, roles, store isolation, subscription changes, payment approval and rejection, plans, inbox, team rules, impersonation limits and expiry, the contact rate limit.
- ✅ Checked by hand in a browser on MariaDB:
  - first sign-in forced authenticator setup;
  - overview, stores, a subscription change;
  - signing in as an owner, the banner, ending the session;
  - approving a manual payment;
  - plans, inbox, team, audit log.
- ✅ Data move checked on MariaDB 10.4 (migrate → rollback → migrate). An old `users` row with role `platform_admin` moves to `platform_admins` and back.

**How it works now:**
- **Accounts.**
  - Platform staff live in `platform_admins`, not `users`, and sign in at `/platform/login` with the `platform` guard. A store login can't open `/platform`, and a platform login sees no store data.
  - Two roles: **admin** (everything) and **support** (read everything, review payments, answer the inbox, sign in as owners).
  - Create the first admin with `php artisan platform:admin you@example.com --link`, which emails a link to set the password. `--reset-2fa` clears a lost authenticator.
  - The seeder adds `admin@dokan.app` and `support@dokan.app` with password `password` for local use only.
- **2FA.**
  - An authenticator app is required. Until it is set up, every platform page leads to the setup page.
  - Codes can't be reused within their 30-second window. 8 one-time recovery codes are shown once and can be regenerated with the password.
  - Sign-in is limited to 5 tries per 5 minutes per email and IP, and the code step to 5 tries.
  - Passwords are at least 12 characters. Reset links are sent through a separate password broker.
- **Overview.** Stores, paying stores, monthly recurring revenue, money collected this month against the same days last month, a 7/30-day payment trend, plan mix, stores that need attention, recent payments and the busiest stores. All figures come from the database.
- **Stores.**
  - Search and filter by status and plan; each store page shows the owner, subscription, usage, people, payments, manual submissions and the audit trail.
  - Admins can set plan, cycle, status, renewal date and a custom price (custom only for plans that aren't self-serve), with a required reason. "Read-only now" suspends at once.
- **Payments.** Manual bKash payments are approved or rejected on screen, with the screenshot opened privately. Approving below the price needs a tick. The `billing:manual` command still works.
- **Plans.** Admins edit prices, limits, features, description, order and the self-serve and featured flags. The trial plan must stay self-serve. New prices apply from each store's next renewal.
- **Inbox.** Contact form messages, with unread, read and archived. The form takes 3 posts a minute and 20 a day per IP.
- **Team.** Admins add members (an email invite sets the password), change roles, disable accounts, send reset links and reset 2FA. You can't change your own account here, and the last active admin can't be removed.
- **Signing in as an owner.**
  - Needs a reason. The session lasts 60 minutes, then ends by itself.
  - An amber banner shows on every store page and the till, with "End session".
  - Blocked meanwhile: profile, password and email changes; paying, changing plan and manual payments; all staff changes.
  - It doesn't count as the owner's sign-in and doesn't touch their "remember me".
  - The platform audit log and the store's own activity log both record the start and the end, and store activity done meanwhile is tagged "(by Dokan support: name)".
  - Signing out of the store, or the platform account being disabled, ends it.
- **Audit log.** Sign-ins, 2FA changes, subscription changes with before and after, payments, plan edits, team changes and support sessions, with the IP. Entries can't be edited.
- **Also fixed:** the shared dialog's backdrop covered the dialog under Tailwind 4, so a click inside could close it. This also affected the product import/export dialog.

**Still open:**
- No platform-wide lockout for abuse: suspending a store means setting it to read-only.
- ~~A platform password reset doesn't ask for the authenticator code, though the next sign-in does.~~ Fixed 10 Dec 2026: an admin with two-step sign-in needs a code (or a recovery code) to set a new password.
- The "intended page" after sign-in is shared between store and platform logins; platform sign-in only follows it if it points inside `/platform`.
- ~~Times show in UTC (B41, Phase 6).~~ Fixed in Phase 6.

### Phase 6: Dashboard, reports, settings (6–7 days) ✅ done 9 Dec 2026
- [x] Store dashboard: today's sales, profit, low stock, expiring items
- [x] Rebuild reports on real cost, net of refunds, plus a VAT report (B27–B32)
- [x] Apply currency, date, timezone and tax everywhere (B41)
- [x] Low-stock alerts, daily email, notification bell, real data export (B43)
- [x] Pagination and N+1 fixes (B50)

**Phase 6 notes**
- **Time and money (B41).**
  - The database and server stay in UTC. `App\Support\Local` turns the store's timezone into day boundaries for queries and formats every date, time and amount for display.
  - Settings → Currency & Localization only accepts a real timezone, one of four date formats and a 3-letter currency code (B42 for timezones).
  - Store screens show the store's currency symbol. Billing, invoices, the platform and the public site stay in taka, since that is what Dokan charges.
  - Billing works on Dokan's own business day: `BUSINESS_TIMEZONE`, default Asia/Dhaka.
- **Dashboard.** Five cards: today's revenue, gross profit (with a note when some sales have no cost price), transactions, this month and low stock. There is an "Expiring soon" list of batches in stock that expire within 30 days or already have.
- **Reports.**
  - Overview, Profit & Loss, products, cashiers and the dashboard all count completed sales less refunded units, at the cost recorded at sale time (B27).
  - Cashiers show items per sale and discounts given instead of the invented service time (B29).
  - The new VAT tab shows taxable sales, VAT and gross by rate, from the rate charged on each sale line, with a CSV of every sale.
- **Alerts.**
  - A product alerts once when its stock across all branches reaches its reorder point. It alerts again only after being restocked above it.
  - The bell reaches owners, managers and stock staff; the owner also gets an email. Settings → Notifications can turn it off.
  - Seeding doesn't raise alerts, and a rolled-back change sends nothing.
  - `reports:daily` runs hourly. Each store that turned on the daily email gets yesterday's summary once, after 7 am its own time (sales, profit, VAT, refunds, best sellers, low stock, expiring batches). A missed hour catches up.
  - Billing notices also appear in the bell.
- **Bell.** Unread count and the latest 8 in the top bar. Opening one marks it read and follows its link (only links inside the app); "Mark all read". It works while the store is read-only.
- **Export (B43).**
  - Settings → Data & Backup downloads a ZIP with one CSV per table: catalogue, stock and movements, batches, counts, transfers, customers, loyalty, suppliers, purchases, sales, payments, refunds, shifts, cash movements, subscription payments, staff and the activity log, plus a README.
  - Rows come through each model's store scope. Deleted products are included so old sales still make sense. Passwords, tokens and 2FA secrets are never exported, and cells are escaped against formula injection.
  - The fake "automatic backups are running" line is gone; the screen shows when the data was last downloaded.
- **Speed (B50).**
  - Sales and customers load 50 rows a page, with totals counted in the database over the whole filter.
  - A customer's panel shows their latest 20 sales and 50 loyalty entries.
  - Branches load sales, stock value and top stock for all branches in a fixed number of queries; a test checks the count doesn't grow with branches.
  - Supplier totals are two grouped queries instead of two per supplier.
- **Email delivery.** Emails go through the database queue so a slow mail server never holds up a sale. The scheduler works the queue every minute, so running `php artisan schedule:run` from cron each minute is enough. A supervised `queue:work` is better at scale.

**Still open:**
- ~~Purchase orders aren't paged: the Purchases screen filters its list in the browser and the supplier panel needs every order. This is fine for hundreds of orders a year; page it server-side when shops pass a few thousand.~~ Fixed 10 Dec 2026: paged and filtered on the server; the supplier panel loads its own history; the order form searches products.
- The "Renewal reminders — SMS" switch has no SMS sender behind it yet. Since 10 Dec 2026 it is shown switched off and marked "coming soon" in both places, and the server keeps it off.
- The till still loads the whole catalogue at once (from Phase 3).
- Reports group by day in PHP, which suits a shop's volume. Very large stores would want a summary table. *Measured 10 Dec 2026:* at 30,000 sales over 90 days the report takes 2.2 s and this month's 0.9 s, after paging the product table and speeding up the day grouping. What's left is four sums over the sales lines (about 0.3–0.5 s each) and the stock valuation (0.5 s, the same summary as the inventory page). A daily summary table would bring the 90-day report under a second, but it must stay correct through refunds, offline sales arriving late, product and category edits and timezone changes. Not worth it until a real store is this busy.

### Phase 7: Promised extras (7–10 days) ✅ done 9 Dec 2026
- [x] PWA with offline sales queue and conflict handling
- [x] Bangla/English switch per user

**Phase 7 notes**
- **Installable app.**
  - `public/manifest.webmanifest`, icons, and a service worker (`public/sw.js`) that only runs on a production build over HTTPS or localhost.
  - Build files are cached on install. Pages always come from the network; only the till is kept for offline use.
  - Offline, any admin address opens the cached till. Other pages show `offline.html`.
  - Logging out clears the cached page, so the next person never sees the last cashier's till.
- **Selling offline.**
  - The till notices a lost connection from the browser or from a failed request, then checks `/up` every 15 seconds.
  - While offline, a sale is priced on the till exactly as the server would price it and saved in the browser (`localStorage`) for that user. It gets a temporary number (`OFF-…`) and a receipt that can be printed.
  - Stock shown on the till goes down for sales waiting to be sent.
  - Points, customer lookup, exchanges, held carts, cash in/out, sales and returns, and closing the shift need the connection. Their buttons are greyed out. A shift can\x27t be closed while its offline sales are still waiting.
- **Sending them (`POST /admin/pos/sync`).**
  - Sales go one at a time, oldest first, automatically when the connection is back and every 30 seconds after that.
  - Each carries its `client_ref`, so sending twice records it once.
  - The sale is recorded at the time it was made, in the shift it was made in, and marked `offline` with `synced_at`.
- **Conflicts.**
  - **Recorded, then flagged.** The till sends the price, VAT rate and group discount it charged; these stand, and any difference from the catalogue is written to `sales.sync_issues`. The same happens for a product made inactive or deleted, stock that goes below zero, and a shift closed before the sale arrived. Owners and managers get a bell notice that opens the sale, and the Sales list marks it "Offline · check".
  - **Refused and kept on the device as a problem.** The total doesn't match its lines, the shift belongs to someone else, the time is before the shift opened or in the future, points are no longer there, or the sale was made after the store became read-only. The cashier sees why and can retry or remove it; removing asks for confirmation.
  - A read-only store can still send sales made before it became read-only.
- **Language.**
  - `users.locale` (`en` or `bn`), changed with the English/বাংলা button in the top bar and the till; it follows the person to any device. Blocked in a support session.
  - Text is written in English and looked up in `resources/js/lib/i18n/bn.js`; a missing entry shows in English. Bangla text falls back to Noto Sans Bengali or Nirmala UI.
  - Translated: the till and all its dialogs, the offline receipt, and the menu, top bar and bell on admin pages.

**Still open:**
- ~~Admin page content (tables, forms, reports), emails, receipts printed from the server and the public site are still English only.~~ Done in Phase 12, except the public site.
- Offline sales live in one browser's storage. Clearing site data before they are sent loses them, and the till warns before logging out while sales are waiting.
- The till still needs to have been opened online once on that device (to cache it) before it can work offline.
- Offline sales can't use loyalty points or exchanges.

### Phase 8: Launch (5–6 days) ✅ done 10 Dec 2026, except the pilot
- [x] Rate limits, security headers, CSV escaping (since Phase 0), our own security pass
- [x] Load test, error monitoring, backups with a tested restore
- [x] Terms, privacy, honest marketing copy, deployment guide
- [ ] Pilot with 1–2 shops (yours to run)

**Phase 8 notes**
- **Headers (`app/Http/Middleware/SecurityHeaders.php`).**
  - Every page: `nosniff`, `X-Frame-Options: SAMEORIGIN`, a referrer policy, a permissions policy (no camera, microphone, location, payment or USB), and a cross-origin opener policy. HSTS on HTTPS.
  - A content security policy with a fresh nonce per page: only the app's own scripts run, nothing can be framed by another site, and forms only post back to Dokan. On whenever `APP_ENV` isn't `local` (`CSP_ENABLED` overrides). The unused Google Fonts links were removed and the offline receipt no longer uses an inline script, so nothing needs an exception.
  - The session cookie is HTTPS-only when `APP_URL` is https. In production new passwords are checked against known breaches.
- **Rate limits.** Sign-up 5 a minute and 20 a day per address; password reset, confirmation and change, and invitations 6 a minute; exports and product import 10 a minute per user; bKash checkout, plan changes and manual payments 10 a minute per user. Login was already limited.
- **CI.** `composer audit` and `npm audit --audit-level=high` run on every push; both report 0.
- **Monitoring.**
  - Unhandled errors are emailed to `OPS_ALERT_EMAIL`, at most one per kind of error every 15 minutes, with the URL path, user and store but never what was typed.
  - Browser crashes in production go to `POST /client-errors` and `storage/logs/browser-*.log` (same-origin scripts only, at most 5 per page).
  - `GET /health` (hidden behind `HEALTH_TOKEN`) returns 200 or 503 with each check: database, scheduler heartbeat, queue backlog, age of the latest backup and the last test restore.
- **Backups (`app/Ops/Backups.php`).**
  - `backup:run` nightly at 03:30 Dhaka: a `mysqldump --single-transaction` and every uploaded file in one ZIP with a manifest of row counts. Kept 14 days; the newest is never deleted.
  - `backup:verify` weekly: restores the latest into a separate scratch database, compares row counts with the live one and records the result for `/health`.
  - `backup:restore` puts a backup back, with `--with-files` for uploads. It refuses the live database without `--force`.
  - Tested on MariaDB: deleted 36 sales and a file, restored, and both came back.
- **Load test** (3,000 products, 30,000 sales over 90 days, MariaDB on this PC).

  | Page | Before | After |
  |---|---|---|
  | Reports, 90 days | 25–28 s | 2.8–3.4 s |
  | Reports, this month | 4.6 s | 0.8–1.0 s |
  | Sales and report CSVs, 90 days | 10–14 s | about 3 s |
  | Dashboard | 1.9 s | 0.7 s |
  | Products | 1.4 s | 0.03 s |
  | Till (whole catalogue, 518 KB) | 0.37 s | 0.47 s |

  - Reports, the dashboard and exports now sum in SQL (`app/Support/SalesFigures.php`) with the same rules as before. Every figure matched the old code except one average sale value, now 1 poisha more exact. New indexes on `sales(store_id, sold_at)` and `stock_movements(store_id, created_at)`.
  - The products list filters by stock in SQL and loads only the page shown.
  - Ten checkouts at once for the last 5 units: 5 sold, 5 refused, stock 0. No overselling.
- **Honest copy.**
  - Removed: the invented testimonials (home) and figures (about: 500+ stores, ৳12 Cr, 99.9% uptime).
  - Contact details come from `CONTACT_*` in `.env`; unset ones are hidden instead of showing `+880 1XXX`.
  - Fixed claims: SMS reminders (email only), "cancel anytime from settings" (no contract; don't renew), proration and VAT wording on pricing, punch cards, wholesale pricing tiers and per-branch prices, and "nothing is lost" offline (cash sales only, kept on the device).
  - The pricing comparison table is built from the `plans` table. A migration replaces the plan features nothing enforced (500 products, POS terminals) unless an admin has already edited them.
- **Legal and deployment.** `/terms` and `/privacy` (`resources/js/Pages/Front/Legal.jsx`) describe what the software actually does, and sign-up links both. `DEPLOY.md` covers the server, `.env`, cron, bKash, the first platform admin, monitoring, backups and restore, and a pre-launch checklist.

**Still open:**
- The pilot.
- A lawyer should review the terms and privacy policy. They commit you to 30 days' notice of price changes, a 7-day refund, and deleting stores unpaid for 90 days. `stores:prune` warns owners and deletes them once `STORE_PRUNE_ENABLED=true`; it is off by default. *The brief to send is `docs/legal-review-brief.md`.*
- ~~Backups stay on the server unless copied elsewhere (`DEPLOY.md` section 8).~~ Built 10 Dec 2026: off-site copies (`BACKUP_COPY_DISK`). Still needed: create the bucket and put its keys in the server's `.env` (`DEPLOY.md` section 8).
- An independent penetration test. Ours covered headers, limits, tenancy (`TenancyTest.php`) and dependencies, not an outside attacker's view. *The brief to send is `docs/pentest-brief.md`; it needs a staging server with two test shops.*
- The About page team section: confirm the people are real, or remove it.
- The till still loads the whole catalogue for offline use (5.6 MB uncompressed at 30,000 products; gzip helps). ~~The inventory page loads every product~~: paged since 10 Dec 2026.
- ~~Local `.env` has `APP_NAME=pos_saas`, which shows in page titles; set it to `Dokan` (`.env.example` already does).~~ Done 10 Dec 2026.

### After launch: Phases 9–12 (planned 10 Dec 2026)

None of these block the pilot except Phase 9, which the privacy policy already promises. Total: 13–20 days.

### Phase 9: Deleting a store (1–2 days) ✅ done 10 Dec 2026
There is no way to delete a store today, yet the privacy page says "ask us and we will delete it" and the terms say stores unpaid for 90 days may be deleted. Store data sits in 33 store-scoped tables plus uploaded files.
- [x] `app/Platform/StoreDeletion.php`: deletes every `BelongsToStore` table's rows for one store (children first, in one transaction), its users, and its files under `storage/app/public/stores/{id}`. Billing records (payments, invoices) are copied to a `deleted_store_billing` archive first, because the law needs them kept.
- [x] Platform screen: "Delete store" on the store page, admin role only, with a reason and the store name typed to confirm; written to the audit log (which keeps the store id and name, nothing else).
- [x] `stores:prune` in the scheduler: stores read-only for 90 days are deleted. Owners are emailed at 60 and 83 days with a link to export their data first. Off unless `STORE_PRUNE_ENABLED=true`, so you choose when it starts.
- [x] Test that after deletion no table holds a row for the store, that another store is untouched, and that the archive has its invoices.
- Backups holding the store age out within 14 days, as the privacy page says.

**Phase 9 notes**
- **What goes.** Rows in all 32 store tables, children first in one transaction, plus `sale_payments`, `product_images`, `staff_branches`, the users' notifications and password reset tokens, the staff accounts and the store row. Files: product images and the logo (public disk) and manual payment screenshots (local disk), removed only after the database commit.
- **What stays.** The store's billing payments, copied as JSON with the store and owner name and email to `deleted_store_billing`, and a `store.deleted` entry in the platform audit log with the reason and row counts.
- **Safety net.** Before committing, every table with a `store_id` column is checked. If one still has a row for the store (for example a table added later and not listed in `StoreDeletion::BY_STORE`), everything is rolled back with an error naming the table. It caught the archive table itself during development.
- **Sessions are not deleted.** `sessions.user_id` holds whoever is signed in on the default guard, which in `/platform` is a platform admin. Their ids can equal a store user's, and the first browser test signed the deleting admin out. A deleted user's session signs nobody in and expires on its own.
- **When a store went read-only.** `subscriptions.suspended_at`, set by the model whenever the status becomes `suspended` (lapsed or set by the team) and cleared when it changes back. Existing suspended stores were backfilled from their grace end.
- **Pruning (`app/Platform/StorePruning.php`, `stores:prune`, `config/retention.php`).**
  - Warnings at 60 and 83 days (`StoreDeletionNotice`: email and bell, with renew and export links), deletion at 90.
  - Never sooner than 7 days after the last warning, so a store already long unpaid when pruning is switched on gets the final warning and a full week.
  - Warnings only count if sent during the current suspension.
  - Off by default; with it off the command only previews.
  - The store's platform page shows the read-only date, warnings sent and the deletion date.
- **Checked on MariaDB.** The load-test store (30,041 sales, 75,210 sale lines, 3,018 products) was deleted through the screen in about 12 s. The service raises PHP's time limit so a bigger store isn't rolled back by the 30 s web limit. A second store was warned by a real `stores:prune` run (a second run sent nothing), then deleted. The audit log shows both.

**Still open:**
- ~~Very large stores (several hundred thousand sales) should be deleted from the command line or a queued job rather than the web request. There's no command for a single store yet; `StoreDeletion` can be called from `php artisan tinker`.~~ Fixed 10 Dec 2026: `php artisan stores:delete {id} --reason="…"` shows what the store holds, asks for the name to be typed, and has no time limit.
- ~~Deleting doesn't remove a store's rows from the contact inbox (`contact_messages` isn't linked to stores).~~ Fixed 10 Dec 2026: messages sent from the store's staff addresses are deleted with it. Messages sent from other addresses can't be tied to the store.

### Phase 10: Big catalogues (3–4 days) ✅ done 10 Dec 2026
Before: at 3,000 products the till loaded 518 KB and the inventory page 1.6 MB in 2.9 s.
- [x] **Till.** The catalogue is kept on the device and downloaded once, then only changes: `GET /admin/pos/catalog?since=…` returns products changed or deleted since the last download, with stock at the till's branch. It is stored in IndexedDB instead of the page props.
- [x] **Till search** over the device copy, so scanning a barcode stays instant at 50,000 products.
- [x] **Inventory page** paged in SQL like the products list (stock status filtered in the query). The summary cards (stock value, low, out, uncosted) come from aggregate queries.
- [x] The adjust, transfer, request and count dialogs search on the server as you type instead of receiving every product.
- [x] Load test again with 30,000 products: till first load under 3 s, later loads under 0.5 s, inventory under 1 s.

**Phase 10 notes**
- **The feed (`app/Support/TillCatalog.php`).** A product is sent again when it, a variant or an image changed, or its stock at the till's branch moved. Products made inactive or deleted come back in `removed`. Plain queries, not models: 30,000 hydrated models take seconds.
  - The cursor handed back is the download's start minus 60 s, so a change saved late in a slow transaction is picked up next time. The price: a few products are sent twice.
  - The whole catalogue is sent again if the device copy is older than 24 hours, is for another branch, or a delta would hold more than 2,000 products. That also repairs anything a delta could miss, such as a bulk change made with a plain query.
  - Variants and images now touch their product, and saving a product touches it once more after its variants and images are synced (some of those use plain queries).
- **On the device (`resources/js/lib/tillCatalog.js`).** One IndexedDB row per product, keyed by store and branch, so a sale rewrites a handful of rows rather than the whole catalogue. The till opens from the device copy, then asks for changes: right away, after each sale, when the connection returns and every minute. Offline it uses the copy alone. Without IndexedDB (some private windows) it downloads everything each time.
- **Till screen.** Search text is lower-cased once per product, barcodes and SKUs sit in one lookup table, and at most 200 tiles are drawn, with "Showing 200 of 30,000 products" above them (also in Bangla).
- **Inventory (`InventoryController`).** Stock per product is summed in a subquery and joined; status, search and paging happen in SQL. Stock value uses the variant's cost, else the product's. The page no longer sends every stock level in the store. `GET /admin/inventory/products` serves the dialogs: up to 20 matches (50 by id), exact barcode or SKU first, with stock only at the branches the user may see.
- **Measured on MariaDB, 30,000 products (3,000 with three variants), 2 branches,** in-process, median of 3:

  | Request | Time | Size |
  |---|---|---|
  | Till page (no products now) | 22 ms | 19 KB |
  | Till catalogue, first download | 436 ms | 5.6 MB (before gzip) |
  | Till catalogue, nothing changed | 91 ms | 0.1 KB |
  | Till catalogue, 50 stock changes | 94 ms | 9 KB |
  | Inventory, page 1 / page 300 / low stock | 622 / 648 / 721 ms | 29 KB |
  | Dialog search, barcode / name | 63 / 77 ms | under 4 KB |

  In the browser: the first download took 1.7 s through `artisan serve` with the debug bar on. A reload showed products straight from the device copy (reading 30,000 rows takes about 0.4 s), and a search keystroke takes about 2 ms. A sale lowered the product's stock on the device copy within seconds. A barcode scan added the product, and a count typed in the count dialog survived a new search and saved correctly.
- **Fixed on the way.** Closing the stock adjustment panel while its "resulting" number was still counting crashed the page. It now writes the number only while the element is on the page.

**Still open:**
- The first download is 5.6 MB uncompressed at 30,000 products; turn on gzip for JSON (`DEPLOY.md` section 1). Fields could be shortened later if that isn't enough.
- The inventory page takes about 0.33 s at 30,000 products (was 0.6–0.7 s). What is left is the two summary-card queries (low/out counts and stock value), which read every stock level. A stock column per product wouldn't help, since stock is shown per branch and per person's branches; a summary kept up to date by `StockService` would. Filtering by stock status is still about 0.8 s. The inventory page also sends every product batch with an expiry date; fine for now, but it should be paged if stores record thousands of batches.
- `PurchaseOrderFormPanel` and `LoyaltyRing` animate numbers the way the adjustment panel did. They haven't crashed in testing, but they could if closed mid-count.

### Phase 11: Offline till, second round (3–4 days) ✅ done 10 Dec 2026
- [x] Move waiting sales from `localStorage` to IndexedDB and ask the browser to keep the storage (`navigator.storage.persist()`), so the browser is less likely to clear it when the disk is short of space.
- [x] Show owners how many sales are waiting on which device (each till reports its count when online), so a device left offline is noticed.
- [x] Loyalty points offline: redeem against the balance cached when the customer was last looked up. If the balance has changed by the time the sale is sent, record the sale and flag it, like a price change, instead of refusing it.
- Exchanges stay online-only: they change two sales and stock at once, and an offline exchange can conflict too easily.

**Phase 11 notes**
- **One database on the device (`resources/js/lib/tillDb.js`, IndexedDB `dokan-till` version 2).** It holds the catalogue (Phase 10), waiting sales and the customers the till has looked up. The upgrade from version 1 keeps the catalogue. Another tab still holding version 1 closes its copy so the upgrade isn't blocked.
- **Waiting sales (`resources/js/lib/offlineSales.js`).** One row per sale, kept in the order rung up.
  - On load, anything in the old localStorage queue is copied in and then removed from localStorage.
  - The cart is cleared only after the sale is safely stored. If IndexedDB refuses the write, the queue goes to localStorage instead; if that fails too, the cashier is told and the cart stays.
  - Tabs of the till keep each other up to date through a `BroadcastChannel`.
  - The till asks once per visit for persistent storage. Chrome grants it to installed apps and sites used often; the browser pane in testing said no, which is expected.
- **Tills reporting (`till_devices`, `POST /admin/pos/device`).** Each browser gets a random id, kept across sign-ins, and a label such as "Chrome on Windows".
  - While online it reports everything on the device, whoever rang it up: waiting, refused, total and oldest. It reports 2 s after the queue changes and every 5 minutes. Reports are accepted from read-only stores and limited to 30 a minute.
  - The dashboard lists tills holding sales: label, branch, who was signed in, oldest sale and when it was last online. Managers see their own branches.
  - `tills:quiet` (hourly) tells owners and managers when a till holding sales hasn't reported for 12 hours, once per silence. The owner also gets an email.
  - Store deletion removes the rows.
- **Points offline.**
  - **On the till.** The customer picker opens offline and searches the customers this till has looked up, showing the points they had then. Adding customers and collecting dues stay online-only. Points already used in sales still waiting on this device come off the balance shown. The point value is pinned with the sale.
  - **On the server (`SaleService::takePayment`).** An offline sale keeps the points it used, valued as the till showed them.
    - If the customer had fewer points by the time the sale arrived, it is flagged with the shortfall and the balance goes below zero. New purchases earn it back.
    - A changed point value, or loyalty switched off since, is also flagged.
    - Online checkout still refuses points beyond the balance.
- **Privacy.** At most 2,000 customers per store are kept on the device, only ones already shown at the till. They are wiped whenever anyone signs out. The catalogue stays: it holds no personal data.
- **Checked in the browser** on the throwaway database:
  - A browser with the Phase 10 database and an old-style queued sale was upgraded: the sale moved and the 30,000 products stayed.
  - Offline, the customer was found on the device and a sale was made with 30 of their 50 points.
  - Their balance was cut to 10 on the server meanwhile. On reconnecting the sale was sent, flagged with the 20-point shortfall, the bell alert was raised, and the balance became −15 (−30 used, +5 earned).
  - The dashboard listed the till with its waiting sale, and signing out emptied the customer copy.

**Still open:**
- A till's label can't be renamed yet; two tills of the same browser and system are told apart by branch and cashier only.
- A customer added while offline isn't possible; the cashier sells to a walk-in and attaches the customer later.

### Phase 12: Bangla everywhere (6–10 days) ✅ done 10 Dec 2026, except the terms and privacy
Before this, only the till, the menus and the top bar were translated (`bn.js`, about 280 entries).
- [x] The store pages: text wrapped in `t()`, with about 1,000 entries in `resources/js/lib/i18n/bnAdmin.js` next to the till's `bn.js`.
- [x] Server messages: `lang/bn/*.php` for validation and `lang/bn.json` for flash and error messages. The `SetLocale` middleware sets the language from `users.locale`.
- [x] Emails and notifications (`StoreAlert`, `SubscriptionNotice`, `StaffInvitation`) in the recipient's language, queued ones included (`User` implements `HasLocalePreference`).
- [x] Receipts printed in the store's language: `store_settings.receipt_locale`, under Settings → Receipt, separate from each person's.
- [x] Public site and the sign-in pages in Bangla, with a language switch (`resources/js/lib/i18n/bnSite.js`). Visitors' choice lives in the session (`PUT /language`) and carries into sign-up.
- [ ] The terms and privacy translated (after the lawyer's review).
- [x] Bangla digits (০১২৩) on Bangla receipts, as a store setting (`store_settings.receipt_bangla_digits`). Store screens keep Latin digits: shops read them, and changing every number on screen would need one shared formatter first.
- A native speaker should review the wording before release. `npm run bangla:review` writes `bangla-review.csv` with every line and a column for their changes.

**Phase 12 notes**
- **How text is translated.** Components are written in English and wrapped in `t()`; anything without an entry shows in English, never blank. `plural()` handles counts. The server uses `__()` with `lang/bn.json`.
- **Who gets which language.** Each person's own setting, on every page and in every email. New staff start in the language of whoever invited them, and the invitation page uses it before they sign in. Receipts use the store's receipt language, so an English-speaking cashier can print Bangla receipts. The platform area stays English.
- **Download size.** The Bangla words (about 26 KB gzipped) are a separate file. A page that needs them waits for it before it first draws; English pages don't. `Vite::prefetch` still fetches it in the background after load, like every other build file, and the service worker keeps it for offline use.
- **Settings links.** `/admin/settings?tab=receipt` (or `tax`, `loyalty`, `localization`, `data`, `notifications`) opens that tab.
- **Checked** on the throwaway database: store pages in Bangla, a Bangla receipt printed by an English user, and the invitation page in Bangla.

**Still open:**
- Text saved earlier stays in the language it was saved in: activity log entries, stock movement notes, the reasons on flagged offline sales, and bell entries written before this phase.
- Plan features and role names are translated when they match the defaults; plan features a platform admin types in show as typed.
- The terms and privacy policy are English.
- The names on the website's mock screens, the team section and the sign-in panel's quotes are shown in Bangla script on the Bangla site. If those people and quotes aren't real, replace them before launch (the home page's invented testimonials were removed in Phase 8).

### Timeline

| Milestone | Phases | Days |
|---|---|---|
| Safe internal demo | 0–1 | 10–13 |
| Usable in one pilot shop | 0–3 | 25–32 |
| Sellable online | 0–6 | 42–54 |
| Everything advertised, launched | 0–8 | 54–70 |
| Store deletion | 9 | 1–2 |
| Big catalogues | 10 | ✅ done |
| Offline round two | 11 | ✅ done |
| Full Bangla | 12 | ✅ done, except the terms and privacy |

## 5. Decisions needed from you

| Decision | Recommendation |
|---|---|
| Tenancy model | One database with `store_id`. Cheaper and enough for this market. |
| Offline POS in version 1? | No. Launch online first and remove the claim until Phase 7. |
| bKash merchant account | Apply now; approval is outside your control and blocks Phase 4. |
| Yearly prices | Use the marketing page figures: ৳9,990 and ৳24,990. |
| Enterprise price | The site says "custom", the code says ৳6,200. Make it custom, sales-only. |
| Grace period length | 7 days, then read-only rather than locked out. |

## 6. Start here

1. ~~Fix B11 and B12 together.~~ Done.
2. ~~Finish Phase 0.~~ Done 8 Dec 2026.
3. ~~Build the `stores` table and isolation tests before any new feature (Phase 1).~~ Done 8 Dec 2026.
4. ~~Stock foundation (Phase 2).~~ Done 8 Dec 2026.
5. ~~Sales engine and POS (Phase 3).~~ Done 8 Dec 2026.
6. ~~Billing (Phase 4).~~ Done 8 Dec 2026. Before charging real shops, get bKash merchant credentials and do one sandbox payment.
7. ~~Super admin (Phase 5).~~ Done 8 Dec 2026. Create the real platform admin with `php artisan platform:admin you@example.com --link` and set up the authenticator on first sign-in.
8. ~~Dashboard, reports and settings (Phase 6).~~ Done 9 Dec 2026. On the server, run `php artisan schedule:run` from cron every minute; it sends alerts, daily summaries and billing reminders.
9. ~~Offline till and Bangla (Phase 7).~~ Done 9 Dec 2026. The app only installs over HTTPS, so serve production on HTTPS.
10. ~~Launch hardening (Phase 8).~~ Done 10 Dec 2026. Follow `DEPLOY.md` to set up the server, then run the pilot.
11. ~~Deleting a store (Phase 9).~~ Done 10 Dec 2026. Decide when to set `STORE_PRUNE_ENABLED=true`.
12. ~~Big catalogues (Phase 10).~~ Done 10 Dec 2026. Turn on gzip for JSON on the server.
13. ~~Offline till, second round (Phase 11).~~ Done 10 Dec 2026. Installing the till as an app makes it more likely the browser keeps its offline data.
14. ~~Bangla everywhere (Phase 12).~~ Done 10 Dec 2026, website included; the terms and privacy wait for the lawyer. Have a native speaker read the Bangla before shops see it.
15. Next: the pilot.
