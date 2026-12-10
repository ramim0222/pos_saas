# Deploying Dokan

A checklist for putting Dokan on a production server. It assumes one Linux
server (Ubuntu 22.04 or later) running Nginx, PHP-FPM and MySQL/MariaDB. Read
it all once before starting.

## 1. Server

- PHP 8.2+ with extensions: `bcmath ctype curl dom fileinfo gd intl mbstring openssl pdo_mysql tokenizer xml zip`
- MySQL 8 or MariaDB 10.6+ (the app also runs on 10.4)
- The `mysql` and `mysqldump` client tools (for backups)
- Composer 2, and Node 20+ only on the machine that builds the frontend
- Nginx (or Apache) with a TLS certificate. Let's Encrypt via certbot is fine.
- Compression on for JSON as well as HTML (Nginx: `gzip on; gzip_types application/json text/css application/javascript;`).
  A till's first catalogue download is about 190 bytes per product before compression (5.6 MB at 30,000 products).
- Time zone does not matter: the app stores UTC and converts to each store's zone.

Create a database and a user that can only reach it:

```sql
CREATE DATABASE dokan CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE dokan_restore_check CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'dokan'@'localhost' IDENTIFIED BY '<a long random password>';
GRANT ALL ON dokan.* TO 'dokan'@'localhost';
GRANT ALL ON dokan_restore_check.* TO 'dokan'@'localhost';
-- backup:run uses --routines and --single-transaction:
GRANT PROCESS ON *.* TO 'dokan'@'localhost';
```

`dokan_restore_check` is the scratch database the weekly test restore
overwrites. Never point it at the live database.

## 2. Code

```bash
git clone <repo> /var/www/dokan && cd /var/www/dokan
composer install --no-dev --optimize-autoloader
npm ci && npm run build          # or build elsewhere and copy public/build
cp .env.example .env && php artisan key:generate
```

The web server's document root is `/var/www/dokan/public`. `storage/` and
`bootstrap/cache/` must be writable by the PHP-FPM user.

## 3. `.env` for production

| Setting | Value |
|---|---|
| `APP_NAME` | `Dokan` (shown in page titles and emails) |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false`. Never `true` in production: it shows secrets on error pages. |
| `APP_URL` | `https://your-domain` (https makes the session cookie HTTPS-only) |
| `DB_*` | the database and user above |
| `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION` | `database` (defaults) |
| `MAIL_*` | a real SMTP or API mail provider. Set `MAIL_FROM_ADDRESS` to an address on your domain. |
| `CONTACT_*` | your real email, phone, WhatsApp and address. Empty ones are hidden. |
| `OPS_ALERT_EMAIL` | where server errors and failed backups are emailed |
| `HEALTH_TOKEN` | a long random string (see section 7) |
| `BACKUP_ENABLED` | `true` |
| `BACKUP_LOCAL_ROOT` | a directory outside the app, e.g. `/var/backups/dokan` |
| `BACKUP_VERIFY_DATABASE` | `dokan_restore_check` |
| `BKASH_*` | see section 6 |
| `DEBUGBAR_ENABLED` | `false` (the debug bar is a dev dependency, so `--no-dev` removes it anyway) |

The content security policy is on whenever `APP_ENV` isn't `local`; leave
`CSP_ENABLED` unset. HSTS is sent automatically on HTTPS requests.

Then:

```bash
php artisan migrate --force
php artisan storage:link
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

Run the three cache commands again after every deploy.

## 4. Scheduler (one cron line)

Everything recurring, including sending queued emails, runs from the scheduler:

```cron
* * * * * cd /var/www/dokan && php artisan schedule:run >> /dev/null 2>&1
```

Run it as the PHP-FPM user (e.g. `crontab -u www-data -e`). It runs:

| Task | When |
|---|---|
| `queue:work --stop-when-empty` | every minute (emails, notifications) |
| heartbeat for `/health` | every minute |
| `billing:run` (renewals, reminders, bKash settlement) | hourly |
| `reports:daily` (owners' daily email) | hourly, each store's 7 am |
| `backup:run` | 03:30 Dhaka time (21:30 UTC) |
| `backup:verify` (test restore) | Mondays 04:30 Dhaka time |
| `stores:prune` (only with `STORE_PRUNE_ENABLED=true`) | 10:00 Dhaka time |

No separate queue worker or supervisor is needed.

## 5. First platform admin

```bash
php artisan platform:admin you@your-domain --name="Your Name"
```

It asks for a password (or use `--link` to email a set-password link). The
admin signs in at `/platform/login` and must set up two-factor authentication
before anything else.

## 6. bKash

1. Get Tokenized Checkout credentials from bKash (merchant account).
2. Test with the sandbox first:
   `BKASH_DRIVER=tokenized`, `BKASH_BASE_URL=https://tokenized.sandbox.bka.sh/v1.2.0-beta`,
   plus `BKASH_APP_KEY`, `BKASH_APP_SECRET`, `BKASH_USERNAME`, `BKASH_PASSWORD`.
3. Go live by switching `BKASH_BASE_URL` to `https://tokenized.pay.bka.sh/v1.2.0-beta`
   and the live credentials. Run `php artisan config:cache` afterwards.
4. `BKASH_MANUAL_NUMBER` is the number owners send money to by hand. Approve
   those payments at `/platform` or with `php artisan billing:manual`.

Never set `BKASH_DRIVER=fake` on a public server. It approves payments without bKash.

## 7. Monitoring

- **Uptime.** Point an uptime monitor (UptimeRobot, Better Stack, etc.) at
  `https://your-domain/health?token=<HEALTH_TOKEN>` every 5 minutes. It returns
  200 when the database, scheduler, queue, latest backup and last test restore
  are all fine, and 503 with the failing check otherwise. Without the right
  token it answers 404.
- **Errors.** Unhandled server errors are emailed to `OPS_ALERT_EMAIL`, at most
  one email per kind of error every 15 minutes. They are also in `storage/logs/laravel.log`.
  Browser crashes are logged to `storage/logs/browser-*.log`.
- **Stock integrity.** `php artisan stock:check` confirms every stock level
  matches its movement history. Run it after any manual database work.

## 8. Backups and restore

Nightly `backup:run` writes `dokan-YYYYMMDD-HHMMSS.zip` (database dump plus
uploaded files) to the backup disk and deletes backups older than 14 days. The
weekly `backup:verify` restores the latest one into `dokan_restore_check`,
compares row counts with the live database, and records the result for `/health`.

**Copy backups off the server.** A backup on the same disk doesn't survive
losing the server. With `BACKUP_COPY_DISK=offsite`, each backup is also copied
to S3-compatible cloud storage (Cloudflare R2, Backblaze B2, AWS S3, Wasabi,
DigitalOcean Spaces). Copies are kept `BACKUP_COPY_KEEP_DAYS` (14) days, which is what
the terms and privacy policy promise; change those before keeping them longer.

1. Create a **private** bucket, for example `dokan-backups`. R2 and B2 cost a few
   taka a month at this size (about 4 MB per backup at 30,000 sales).
2. Create an access key limited to that bucket, with read, write and delete.
3. Add to `.env`:

   ```dotenv
   BACKUP_COPY_DISK=offsite
   BACKUP_OFFSITE_ENDPOINT=https://<account-id>.r2.cloudflarestorage.com   # leave empty for AWS S3
   BACKUP_OFFSITE_REGION=auto                                              # AWS: e.g. ap-south-1
   BACKUP_OFFSITE_BUCKET=dokan-backups
   BACKUP_OFFSITE_KEY=...
   BACKUP_OFFSITE_SECRET=...
   ```

4. Run `php artisan config:cache && php artisan backup:run`. It should end
   with "Copied to offsite." `/health` then shows `backup_copy`.

A failed copy doesn't undo the local backup: `backup:run` exits with an error,
the error is reported, and `/health` turns red until a copy succeeds.

The ZIPs hold every store's data, including password hashes. Keep the bucket
private and the key out of anything shared.

Restoring after a disaster:

```bash
php artisan down
php artisan backup:restore --list                        # pick a backup
php artisan backup:restore dokan-20261214-213000.zip --force --with-files
php artisan up
```

On a new server (the old one and its backups are gone), set up `.env` with
the same `BACKUP_OFFSITE_*` keys and add `--from-copy` to both commands:
`php artisan backup:restore --from-copy --list`, then
`php artisan backup:restore <file> --from-copy --force --with-files`.

To look at old data without touching the live store, restore into another database:
`php artisan backup:restore <file> --database=dokan_inspect`.

Tills that were offline at the time of a restore will sync their queued sales
once they reconnect. Check `stock:check` afterwards.

## 9. Deleting stores

- **On request.** Platform → Stores → the store → *Delete store*. Admins only;
  it asks for a reason and the store name typed out. Everything goes: records,
  staff accounts, uploaded files. Its payments are copied to the
  `deleted_store_billing` table first (financial records must be kept), and the
  audit log keeps who deleted which store and why. Ask the owner to export their
  data first (Settings → Export data). It cannot be undone except by restoring a
  backup into a separate database.
- **Unpaid stores.** With `STORE_PRUNE_ENABLED=true`, `stores:prune` runs
  daily: the owner is emailed when the store has been read-only for 60 and 83
  days, and it is deleted at 90, never sooner than 7 days after the last
  warning. Paying stops the clock. Preview what it would do at any time with
  `php artisan stores:prune --dry-run` (with pruning off, it always only
  previews). Each store's page shows its read-only date, warnings and deletion
  date.

## 10. Before opening to the public

- [ ] Have a lawyer review `/terms` and `/privacy`
  (`resources/js/Pages/Front/Legal.jsx`). They are plain-language drafts that
  describe what the software does. The policy points (30 days' notice of price
  changes, deleting stores unpaid for 90 days, the 7-day refund) are commitments
  you must be willing to honour.
- [ ] Fill in `CONTACT_*` with real details.
- [ ] Decide when to switch on `STORE_PRUNE_ENABLED` (the terms say unpaid stores "may" be deleted after 90 days).
- [ ] Check the About page team section shows real people, or remove it.
- [ ] Register a test store, run a sale, pay a renewal through bKash sandbox.
- [ ] Confirm `/health?token=…` returns 200 a day after setup (needs one backup).
- [ ] Trigger a test error and confirm the alert email arrives.
- [ ] Run a pilot with one or two real shops before wider launch.

## Updating

```bash
php artisan down
git pull && composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan up
```

Take a backup first (`php artisan backup:run`) if the update has migrations.
