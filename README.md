# CBS Timesheets

**Hours in. Invoices out.** A staff timesheet, approval and invoicing system built for
**Casey Brown Services Inc.**, an HSE (health, safety and environment) consultancy in
Edmonton, Alberta that places safety staff on oil & gas and construction sites.

Designed and built by [HOVERCODE](https://hovercode.vercel.app) (Bryan Ayuk), 2026.

> **About this repository.** This is a portfolio copy of the portal running in production for
> the client, shown with their permission. Every person, client, project and amount in the
> screenshots is **fictional demo data** (see `demo/seed_demo.php`), and the company's contact
> details in the code are placeholders.
It is a working business system, not a template: staff log their shifts from the site on
their phone, the office approves them, and the same data becomes the client invoice, the
signed timesheet and the monthly earnings figures.

![Admin dashboard](docs/screenshots/03_dashboard-admin.png)

---

## The problem it solves

Before the portal, hours came in by text message and paper sheets, were re-typed into a
spreadsheet, then re-typed again into an invoice and a timesheet document for the client.
Every step was a chance to lose a day or mistype a rate.

Now there is one record per person per week:

```
Staff log the week  →  Office approves  →  Invoice + timesheet PDF  →  Earnings by month
   (phone, on site)      (or returns it)      (one click, CBS format)     (per client and job)
```

---

## Features

### For staff (on the phone)

- **Their week on one screen.** Sunday to Saturday, a 24-hour shift chart, hours and days
  logged, and the week's status at a glance.
- **One-click fill.** Each job has a usual shift (for example 05:30 – 18:00, 30-minute
  break). "Fill my usual week" fills every day; staff only change the days that differ.
- **Submit, then locked.** A submitted week can't be edited. If something is wrong, staff
  **ask the office to reopen it** with a short reason; they can withdraw the request.
- **History and downloads.** Every past week with its status, and a **PDF of any week's
  timesheet** in the client's format.
- **Install as an app.** It is a PWA: add to home screen, opens full screen, and shows an
  offline notice when there is no signal on site.

| Staff week (desktop) | Phone |
| --- | --- |
| ![Staff week](docs/screenshots/11_staff-week.png) | ![Phone week](docs/screenshots/12_phone-week.png) |

### For the office (admin)

- **People.** Every account in one place: role, position, latest week (hours, days,
  status), last sign-in, password reset, deactivate. A **"Waiting for you"** card holds
  new **account requests** (approve or decline) and **timesheets to approve**.
- **Review.** The week day by day with automatic checks (missing clock-out, very long
  days, over 50 hours a week). Approve, or return it for edit with a note; the employee is
  emailed either way. Reopen requests are handled from the same page.
- **Clients & jobs.** Each client's address, hourly rate, GST rate and next invoice number;
  each job's project number, site, position and usual shift; supervisors per job.
- **Invoices.** Approved weeks appear as "ready to invoice". One click creates the invoice
  with the next number for that client, and **Save as PDF gives page 1 = invoice,
  page 2 = signed weekly timesheet**, in the format the client already accepts.
- **Earnings.** Total earned per **month**, per **client and job**, and per **person**:
  hours, rate, labour, GST, total, and how much is already invoiced versus still to bill.
  Filter to approved weeks only, step through years, export CSV.
- **Reports.** Hours and payroll by person and date range, with CSV export.
- **Team this week.** On the dashboard: who is working this week, hours so far, last day
  worked, which client, and who is not working.
- **Notifications.** A bell in the top bar lists what needs attention (new account
  requests, weeks to approve, reopen requests, weeks ready to invoice). It refreshes every
  minute and pops a small notice when something new arrives, without reloading the page.

| People and approvals | Notifications |
| --- | --- |
| ![People](docs/screenshots/05_people-and-approvals.png) | ![Notifications](docs/screenshots/04_notifications.png) |

| Review a week | Earnings |
| --- | --- |
| ![Review](docs/screenshots/10_review-timesheet.png) | ![Earnings](docs/screenshots/09_earnings.png) |

| Clients & jobs | Invoices |
| --- | --- |
| ![Clients](docs/screenshots/06_clients-and-jobs.png) | ![Invoices](docs/screenshots/07_invoices.png) |

### The invoice PDF (two pages, one file)

| Page 1: invoice | Page 2: weekly timesheet |
| --- | --- |
| ![Invoice](docs/screenshots/08a_invoice-page1.png) | ![Timesheet](docs/screenshots/08b_timesheet-page2.png) |

Labour is rounded to the cent first and GST is charged on the rounded labour, so the
totals always match a calculator. The amount is also written out in words. Page 1 prints
portrait on Letter, page 2 landscape, from the browser's own Save as PDF: no PDF library.

### Sign-in and sign-up

| Sign in | Request an account |
| --- | --- |
| ![Sign in](docs/screenshots/01_sign-in.png) | ![Create account](docs/screenshots/02_create-account.png) |

New staff request an account themselves; nobody can sign in until an admin approves it.

---

## Who can do what

| Action | Employee | Supervisor | Admin |
| --- | :---: | :---: | :---: |
| Log and submit their own week | ✓ | ✓ | ✓ |
| Download their own timesheet PDF | ✓ | ✓ | ✓ |
| Ask to reopen a submitted week | ✓ | ✓ | (reopens directly) |
| Approve or return weeks | | jobs they supervise | everyone |
| Download another person's timesheet | | jobs they supervise | ✓ |
| Approve account requests, change roles, reset passwords | | | ✓ |
| Clients, jobs, rates, invoices, earnings | | | ✓ |
| Reports | | their team | everyone |

There can be more than one admin; any admin can approve requests and weeks. Supervisors
never approve their own week. Every refused attempt is written to the audit log.

---

## Built to be safe

- **Passwords:** bcrypt (cost 12), 12-character minimum, lockout after 5 failed attempts
  per email and per IP for 15 minutes, single-use reset links that expire in 2 hours.
- **Sessions:** rotated at sign-in, 30-minute idle timeout (background refreshes don't
  count as activity), one active session per person.
- **Requests:** CSRF token on every form, prepared statements for every query, strict
  Content-Security-Policy (no inline scripts), security headers, `.htaccess` deny rules on
  config, includes and database folders.
- **Data:** an append-only audit log of approvals, role changes, invoices and refused
  access. Live database credentials are never in the repository.
- **Offline:** the service worker caches styles and scripts but never stores pages with
  personal data.

---

## Tech

Plain **PHP 8.4**, **MariaDB 10.11**, HTML, CSS and vanilla JavaScript. No framework, no
build step, no npm packages in production. It runs on ordinary shared hosting (GoDaddy
cPanel) at almost no cost to the client.

| Path | What it is |
| --- | --- |
| `portal/dashboard.php` | Home for every role (team this week, what's waiting) |
| `portal/timesheet.php`, `history.php`, `sheet.php` | Staff week, past weeks, printable timesheet |
| `portal/people.php`, `review.php`, `approvals.php` | Accounts, requests and approvals |
| `portal/projects.php` | Clients and jobs |
| `portal/invoices.php`, `invoice.php` | Invoice list and the two-page invoice document |
| `portal/earnings.php`, `reports.php` | Earnings by month/client/person, hours reports, CSV |
| `portal/notifications.php` | JSON feed for the notification bell |
| `portal/includes/` | Auth, security, layout, mail, notifications, timesheet document |
| `portal/assets/` | `portal.css`, `portal.js`, `doc.css` (print), logo |
| `portal/database/` | `schema.sql` (fresh install), `migrate_v2.sql` (upgrade) |
| `portal/sw.js`, `manifest.webmanifest` | PWA |
| `assets/brand/` | App icons and the 3D logo mark |
| `demo/seed_demo.php` | Fictional demo data used for the screenshots |

Settings live in `config/config.php`: week start day (Sunday), overtime mode (bill every
hour at the client rate, or Alberta's 8/44 rule), self sign-up on or off, validation
thresholds.

## Run it locally

Needs PHP 8.2+ with `pdo_mysql`, and MariaDB 10.6+ (the migration uses MariaDB's `ADD COLUMN IF NOT EXISTS`).

```bash
# 1. Database: schema, upgrade, then fictional demo data
mysql -u root -e "CREATE DATABASE cbs_demo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root cbs_demo < portal/database/schema.sql
mysql -u root cbs_demo < portal/database/migrate_v2.sql
php demo/seed_demo.php "mysql:host=127.0.0.1;dbname=cbs_demo" root "" logins.txt

# 2. Point the app at it
cp portal/config/db.example.php portal/config/db.php   # then set DB_NAME, DB_USER, DB_PASS

# 3. Serve the repository root
php -S 127.0.0.1:8040 -t .
```

Open `http://127.0.0.1:8040/portal/` and sign in with a login from `logins.txt`
(admin, supervisor or employee). The seed makes random passwords each time.

On Apache the `.htaccess` files also block direct access to config, includes, database
files and docs; the PHP built-in server ignores them, so use it for local trials only.

## Licence

Shown as portfolio work. The code is © HOVERCODE and Casey Brown Services Inc.; all rights
reserved. The CBS name and logo belong to Casey Brown Services Inc.

---

Built by **HOVERCODE**: websites, and the systems behind the business.
