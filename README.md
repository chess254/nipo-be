# Nipo API — Backend

Event ticketing platform for East Africa (Kenya-first). Laravel 13 API +
Sanctum token auth, SQLite/Postgres, double-entry accounting ledger,
PDF fiscal documents, and a scheduled order/payout lifecycle.

The frontend lives in `repo/nipo-fe` (Next.js). This service is a
pure JSON API plus printable HTML/PDF documents.

---

## 1. Requirements

- PHP 8.3+ (developed on 8.5)
- Composer 2
- SQLite (dev default) or PostgreSQL/MySQL
- Node is **not** required for this repo

## 2. First-time setup

```bash
composer install
cp .env.example .env
php artisan key:generate

# Dev default is SQLite — just migrate + seed:
php artisan migrate --seed

# Or point .env at Postgres/MySQL first:
#   DB_CONNECTION=pgsql  DB_HOST=...  DB_DATABASE=...  DB_USERNAME=...  DB_PASSWORD=...
php artisan migrate:fresh --seed
```

Serve it:

```bash
php artisan serve            # http://127.0.0.1:8000
```

Health check: `GET /api/events` returns the public event catalog.

## 3. Demo accounts (from `DatabaseSeeder`)

| Role     | Email               | Password   |
|----------|---------------------|------------|
| Host     | host@nipo.demo      | password   |
| Admin    | admin@nipo.demo     | password   |
| Attendee | fan@nipo.demo       | password   |

Roles: `attendee`, `host`, `admin`. Self-registration only allows
`attendee`/`host` — admins are provisioned manually (seeder or tinker):

```bash
php artisan tinker --execute 'App\Models\User::where("email","you@x.com")->update(["role" => "admin"]);'
```

## 4. Environment variables

Copy `.env.example` → `.env`. Everything below the Laravel defaults
is Nipo-specific.

### Core / app

| Var | Purpose | Default |
|-----|---------|---------|
| `APP_URL` | Base URL — used in generated links | `http://localhost:8000` |
| `FRONTEND_URL` | Allowed CORS origin for the Next.js app | `http://localhost:3000` |
| `SANCTUM_STATEFUL_DOMAINS` | Domains allowed to use cookie auth | same as frontend |

### Database / cache / queue / session

| Var | Dev | Production |
|-----|-----|------------|
| `DB_CONNECTION` | `sqlite` | `pgsql` (recommended) |
| `SESSION_DRIVER` | `database` | `database` or `redis` |
| `CACHE_STORE` | `database` | `redis` |
| `QUEUE_CONNECTION` | `database` | `redis` |

With `database` drivers, run the worker for queued mail:

```bash
php artisan queue:work        # required for receipt/payout emails
```

### Mail (SMTP)

Receipts and payout-status emails are queued mailables. Dev default
`MAIL_MAILER=log` writes emails to `storage/logs/laravel.log` —
check there to "receive" mail locally.

Production (e.g. SES, Mailgun, Postmark, or plain SMTP):

```env
MAIL_MAILER=smtp
MAIL_HOST=...
MAIL_PORT=587
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS="noreply@yourdomain.com"
MAIL_FROM_NAME="Nipo"
```

### SMS / notifications

**Not yet integrated.** Current notifications are email-only
(order receipt on payment, payout paid/rejected). If you add SMS
(e.g. Africa's Talking or Twilio for M-Pesa-adjacent OTPs), the natural
insertion points are:

- `OrderService::confirmPayment()` — alongside the `OrderReceipt` mailable
- `PayoutService::pay()` / `reject()` — alongside `PayoutStatus`

Recommended pattern: a `NotificationChannels\SmsChannel` +
`SmsSender` contract so the provider is swappable, with env keys like
`SMS_PROVIDER`, `SMS_API_KEY`, `SMS_SENDER_ID`. Keep SMS behind a
feature flag (`SMS_ENABLED=false` default) until the provider contract
is settled.

### Payment providers

**M-Pesa (Daraja) is integrated.** When `MPESA_*` env vars are set,
placing an order fires a real STK push via `App\Services\MpesaService`
(OAuth token → `stkpush`, shortcode identified by `BusinessShortCode`).
Safaricom then POSTs the result to `MPESA_CALLBACK_URL`
(`POST /api/webhooks/mpesa`, public, no auth) which resolves the order
by `CheckoutRequestID` and runs the same
`OrderService::confirmPayment()` path as the dev confirm endpoint —
ledger, tickets, receipt email all fire identically.

When `MPESA_*` are unset the platform falls back to the **simulated**
flow: orders are created `pending`, then
`POST /api/orders/{id}/confirm { outcome: success|failure }` settles
them — this is the dev stand-in for the webhook.

Env vars: `MPESA_CONSUMER_KEY`, `MPESA_CONSUMER_SECRET`,
`MPESA_SHORTCODE`, `MPESA_PASSKEY`, `MPESA_ENV` (`sandbox`|`production`),
`MPESA_CALLBACK_URL` (must be publicly reachable HTTPS in production —
use a tunnel like ngrok for local testing). Airtel Money remains
simulated-only (`airtel_money` provider uses the dev confirm path).

### Auth / password reset

`POST /api/forgot-password { email }` → always 200 (no account
enumeration) and emails a reset link via `ResetPasswordNotification`,
which points at `{FRONTEND_URL}/reset-password?token=…&email=…`.
`POST /api/reset-password { email, token, password, password_confirmation }`
completes it (Laravel password broker; tokens expire per
`auth.passwords.users.expire`, default 60 min). A successful reset
deletes all of the user's Sanctum tokens — existing sessions die.
Set `FRONTEND_URL` to the deployed Next.js origin in production.

### Accounting / fees

All editable at runtime by an admin via `GET|PUT /api/admin/settings`,
or seeded from env on first deploy (DB overrides win afterwards):

| Env var | Meaning | Default |
|---------|---------|---------|
| `NIPO_COMMISSION_PERCENT` | Platform cut of each sale | `5` |
| `NIPO_PROCESSOR_FEE_PERCENT` | Estimated M-Pesa cost borne by platform | `1.5` |
| `NIPO_VAT_PERCENT` | VAT on commission (KRA remittance) | `16` |
| `NIPO_PAYOUT_HOLD_DAYS` | Days after last session before payouts unlock | `7` |
| `NIPO_COMPANY_NAME` | Seller name on fiscal docs | `Nipo Ltd` |
| `NIPO_COMPANY_KRA_PIN` | KRA PIN on tax invoices | — |
| `NIPO_COMPANY_ADDRESS` | Address on fiscal docs | — |
| `ACCOUNTING_LOCKED_THROUGH` | Period lock — entries dated ≤ this are rejected (`YYYY-MM-DD`) | empty |

The chart of accounts is seeded automatically on first posting —
see `app/Support/ChartOfAccounts.php` for the plain-English guide.

## 5. Scheduler (cron — required in production)

Two scheduled commands; without cron, pending orders never expire and
payouts never auto-settle.

```cron
* * * * * cd /path/to/nipo-be && php artisan schedule:run >> /dev/null 2>&1
```

| Command | Cadence | What it does |
|---------|---------|--------------|
| `orders:expire-pending` | every 15 min | Fails pending orders older than the 15-min reserve TTL, freeing ticket inventory |
| `payouts:settle-due` | daily | Auto-creates + pays + settles host payouts for events past the hold period |
| `accounting:recognize-revenue` | daily | Moves deferred commission (2400 → 4000) for ended events (accrual mode) |

Verify with `php artisan schedule:list`.

## 6. Queue worker (required for email)

```bash
php artisan queue:work --tries=3
# or under supervisor/systemd for production
```

Receipt (`OrderReceipt`) and payout (`PayoutStatus`) mailables are
sent after transactions commit. In tests they're faked with
`Mail::fake()`.

## 7. Architecture map

```
routes/api.php
├── auth          register/login/logout/me        (Sanctum tokens)
├── events        CRUD + /mine (host dashboard aggregates)
│   └── {event}/  accounts · ledger · reports/* · statement · expenses · payouts
├── payouts       admin queue: list/pay/reject
├── admin         reports (platform-wide) · journal-entries · settings
└── orders        place · confirm · refund · chargeback · receipt · credit-note

app/Services
├── OrderService      order lifecycle + inventory reservation (row locks)
├── LedgerService     double-entry posting, sale split, refunds, reversals
├── AccountingService trial balance / P&L / aged payables / CSV (per-currency)
├── PayoutService     payout requests, hold period, auto-settle
└── EventService      event + tier + session sync

app/Support
├── ChartOfAccounts   10-account chart (auto-seeded)
├── LedgerLine        debit/credit DTO
├── Settings          DB-backed runtime overrides of config()
└── Qr                SVG QR codes for receipt verification (no GD needed)

app/Models (accounting)
├── Account / JournalEntry / JournalLine   immutable once posted
├── Refund                                  partial refunds + chargebacks
├── Payout                                  destination, settle_after
└── PlatformSetting                         admin-editable overrides
```

### Money flow (KES 10,000 sale @ 5% / 1.5% / 16% defaults)

```
DR 1000 Collections            9,850   (gross − processor fee)
DR 5000 Processing Fees          150
   CR 1100 Host Payable        9,500   (gross − commission)
   CR 4000 Commission            420   (commission − VAT)
   CR 2300 VAT Payable            80
```

- Unique `(reference, type)` constraint → a sale/refund/payout can
  only post to the ledger once, even under retries.
- Posted entries and lines are immutable; corrections use
  `POST /api/admin/journal-entries/{id}/reverse`.
- Period lock via `accounting.locked_through` rejects backdated entries.
- Per-event "books" are filtered views of the platform ledger —
  every journal line carries `event_id` (+ `session_id` for day-scoped
  reporting). Reports always group by currency; mixed currencies are
  never summed.

### Revenue recognition & VAT treatment (admin settings)

- **`accounting.revenue_recognition`** — `cash` (default): commission
  posts straight to `4000 Commission Revenue` at sale. `accrual`:
  commission sits in `2400 Unearned Commission` until the event ends,
  then `accounting:recognize-revenue` (scheduled daily) moves it to
  `4000` — proper accrual accounting. Refunds always reverse whichever
  account the original sale credited.
- **`accounting.vat_inclusive`** — `exclusive` (default): VAT is added
  on top of commission (`vat = commission × rate`). `inclusive`: the
  commission figure already contains VAT — it is backed out instead
  (`vat = commission × rate/(100+rate)`).

### Payout float (account 1200)

Payouts are two-step so "approved" and "money actually left" are
distinct ledger facts:

```
admin approves:   DR 1100 Host Payable   CR 1200 Payouts in Transit
admin settles:    DR 1200 Payouts in Transit   CR 1000 Collections
```

`POST /api/payouts/{id}/pay` → `processing` (in transit);
`POST /api/payouts/{id}/settle` → `paid`. `payouts:settle-due`
auto-settles eligible balances through both steps.

## 8. Documents

| Doc | Endpoint | Formats |
|-----|----------|---------|
| Receipt (fiscal invoice + QR) | `GET /api/orders/{id}/receipt` | HTML, `?format=pdf` |
| Credit note (refunds/chargebacks) | `GET /api/orders/{id}/credit-note` | HTML, `?format=pdf` |
| Settlement statement | `GET /api/events/{id}/statement?from=&to=` | HTML, `?format=pdf` |
| Trial balance CSV | `GET /api/admin/reports/trial-balance.csv` | CSV |

PDFs are generated with dompdf (`barryvdh/laravel-dompdf`). The QR on
receipts encodes the invoice number for gate scanning.

## 8b. Gate check-in & wristbands

Every paid order issues **one `Ticket` row per unit** at payment
confirmation (`CheckInService::issueTickets`), each with a unique
`TKT-…` code. Attendees see one QR per person under "Show gate passes"
on `/tickets`.

**Gate flow** (host or admin only — `/my-events/{id}/gate` in the UI):

1. First entry: scan the **ticket QR** → `POST /api/events/{id}/checkin`
   `{ ticket_code, gate?, device? }` → `admitted` + attendee name/tier.
2. Staff bind a wristband: `POST /api/events/{id}/tickets/band`
   `{ ticket_code, band_code }` — band codes come from a pre-printed
   pool (`POST /api/events/{id}/bands/generate { count, color? }`).
3. Exit & re-entry: scan the **band** →
   `POST /api/events/{id}/checkin/band { band_code }` → admitted.
   No checkout scan needed — an active band *is* the proof of entry.

**Rules enforced server-side:**

- Only `paid` orders produce valid tickets; pending/failed/refunded
  can't check in (`unpaid` / `void` rejections).
- A rescan of the same ticket within **60s** is rejected as
  `duplicate_scan` (gate bump/accidental double-tap); later scans are
  admitted and counted as **re-entries**.
- Bands: `unassigned` pool codes can't admit anyone; `active` bands
  admit via their bound ticket; `deactivated`/`void` reject with
  `band_inactive`. One band binds to exactly one ticket — it can't be
  rebound.
- Full refunds void the order's tickets **and** deactivate their bands
  (`CheckInService::voidForOrder`).
- Every scan — admitted *and* rejected — is logged in `check_ins` with
  `scanned_by`, `device`, `gate`, `result`, `reject_reason`.

**Reports:**

- `GET /api/events/{id}/attendance` — tickets issued/valid/void,
  unique attendees, total/admitted/rejected scans, re-entries,
  per-session breakdown.
- `GET /api/events/{id}/checkins` — live feed of recent scans.
- `GET /api/events/{id}/bands?status=` — band pool status.
- `POST /api/events/{id}/bands/{band}/deactivate` — kill a lost band.
- `GET /api/events/{id}/attendees` — host attendee list: every paid
  order with buyer, contact, tier, session, attendee names, total and
  per-order check-in count. `?format=csv` streams a spreadsheet.
  (Host/admin only.)

**Per-ticket attendee names:** buyers can optionally supply one name
per ticket at checkout (`attendee_names` on `POST /api/orders` —
all-or-nothing, must match quantity). Names land on
`tickets.attendee_name` at issue time and drive the gate display
("Welcome, Jane") plus the attendees list/CSV.

Design note: there is deliberately **no checkout/exit scan** — without
an exit signal the system can't distinguish "inside" from "left and
returned". Re-entry is allowed by design; fraud patterns (same ticket
two gates seconds apart) are visible in `check_ins` for review.

## 9. Testing

```bash
php artisan test          # PHPUnit feature suite (~106 tests)
vendor/bin/pint           # Laravel Pint formatting
```

Tests use `RefreshDatabase` + SQLite in-memory; mail is faked.

## 10. Production checklist

- [ ] `APP_ENV=production`, `APP_DEBUG=false`
- [ ] Postgres (`DB_CONNECTION=pgsql`) + run migrations
- [ ] `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `SESSION_DRIVER=redis`
- [ ] Queue worker + cron `schedule:run` under supervisor
- [ ] Real SMTP (`MAIL_MAILER=smtp`) — receipts depend on it
- [ ] `FRONTEND_URL` + `SANCTUM_STATEFUL_DOMAINS` → production domain
- [ ] Set `NIPO_*` accounting envs **or** configure via admin UI
- [ ] Set `NIPO_COMPANY_KRA_PIN` before issuing fiscal invoices
- [ ] HTTPS everywhere; tokens are bearer (no cookies needed for API)
- [ ] Backup `database/` (SQLite) or managed DB snapshots (Postgres)

## 11. API conventions

- Auth: `Authorization: Bearer <token>` from `POST /api/login`
- Errors: `{ "message": "..." }` with 422/403/404 semantics
- Pagination: `?page=&per_page=` → `{ data: [...], links, meta }`
- Money: decimals as numbers, currency ISO code on every order/payout
