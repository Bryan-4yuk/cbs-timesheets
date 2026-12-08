<?php
/**
 * Application configuration — Casey Brown Services Timesheet Portal
 *
 * Business rules live here, not scattered through the code, so they can
 * be corrected in one place when the client confirms them.
 *
 * Safe to share. Contains no credentials.
 */

declare(strict_types=1);

if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

// ---------------------------------------------------------------------
// Identity
// ---------------------------------------------------------------------
// Legal name is "Casey Brown Services Inc." but the domain has no "inc".
// Showcase copy: contact details below are placeholders.
const APP_NAME       = 'CBS Timesheets';
const APP_LEGAL_NAME = 'Casey Brown Services Inc.';
const APP_DOMAIN     = 'example.com';
const APP_BASE_URL   = 'https://example.com/portal';

// ---------------------------------------------------------------------
// Company details printed on invoices (as on the CBS paper invoices)
// ---------------------------------------------------------------------
const CO_NAME    = 'CASEY BROWN SERVICE INC';
const CO_ADDRESS = '100 Example Street, Edmonton, Alberta, Canada';
const CO_EMAIL   = 'office@example.com';
const CO_TEL     = '780-555-0100';
const CO_OFFICE  = '780-555-0101';
const CO_TAGLINE = 'HSE · Oil and Gas';
const CO_CURRENCY = 'CAD';

// ---------------------------------------------------------------------
// Time
// ---------------------------------------------------------------------
// Alberta. Handles MST/MDT automatically — never hard-code an offset.
const APP_TIMEZONE = 'America/Edmonton';

// The CBS paper timesheet and the client invoices run Sunday to Saturday.
// ISO day number: 1 = Monday … 7 = Sunday. Used for period_start_date.
const WEEK_STARTS_ON = 7;

// ---------------------------------------------------------------------
// Overtime — Alberta Employment Standards ("8/44 rule")
// ---------------------------------------------------------------------
// Neither Bao nor the client knew the rule, so this follows Alberta law
// rather than the SRS, which said daily-over-8 only and would have
// under-reported overtime for anyone on long weeks.
//
// Overtime = the GREATER of:
//     daily  : hours worked beyond 8 in a day
//     weekly : hours worked beyond 44 in a week
// It is NOT the sum of the two — that double-counts.
//
// CONFIRM WITH CLIENT: some industrial employers run an averaging
// agreement for 10- and 12-hour shift rotations, which changes this.
const OT_DAILY_THRESHOLD_HOURS  = 8.0;
const OT_WEEKLY_THRESHOLD_HOURS = 44.0;
const OT_MULTIPLIER             = 1.5;

// How hours are split for display and invoices.
//   'none'    every hour is billed at the client's rate, as on the CBS
//             invoices (12-hour days, 0 OT). Chosen by the client, Dec 2026.
//   'alberta' the 8/44 rule above.
const OT_MODE = 'none';

// ---------------------------------------------------------------------
// Validation thresholds (SRS Module 2)
// ---------------------------------------------------------------------
const FLAG_MISSING_CLOCKOUT_HOURS = 14;   // shift open longer than this
const FLAG_EXCESSIVE_DAILY_HOURS  = 12;
const FLAG_EXCESSIVE_WEEKLY_HOURS = 50;
const FLAG_SCHEDULE_DRIFT_MINUTES = 30;   // needs a master schedule table

const MAX_SHIFT_HOURS   = 24;
const MAX_BREAK_MINUTES = 480;

// ---------------------------------------------------------------------
// Client approval tokens
// ---------------------------------------------------------------------
// 14 days: long enough to survive a site manager's holiday, short enough
// that a forwarded email is not a permanent approval key.
const CLIENT_TOKEN_TTL_DAYS   = 14;
const CLIENT_TOKEN_BYTES      = 32;   // 64 hex chars
const CLIENT_TOKEN_MAX_TRIES  = 10;   // per IP per hour

// ---------------------------------------------------------------------
// Authentication
// ---------------------------------------------------------------------
// Staff may create their own account, but it stays 'pending' and cannot
// sign in until an admin approves it on the People page. The admin can
// still create accounts directly.
const ALLOW_SELF_REGISTRATION = true;

const PASSWORD_MIN_LENGTH  = 12;
const BCRYPT_COST          = 12;
const LOGIN_MAX_ATTEMPTS   = 5;      // per email AND per IP
const LOGIN_LOCKOUT_MINUTES = 15;
const SESSION_IDLE_MINUTES = 30;
const RESET_TOKEN_TTL_HOURS = 2;

// ---------------------------------------------------------------------
// Workflow
// ---------------------------------------------------------------------
// A rejected timesheet returns to 'draft' so the employee can correct
// and resubmit it. History is preserved in audit_logs; the sheet is not
// cloned, so its id stays stable for the client's records.
const REJECTED_REOPENS_FOR_EDIT = true;

// ---------------------------------------------------------------------
// Email
// ---------------------------------------------------------------------
// Send from the mailbox that actually exists on this hosting account.
// PHP mail() on shared hosting is routinely junked — use authenticated
// SMTP. Enable DKIM in the GoDaddy dashboard before going live.
const MAIL_FROM_ADDRESS = 'office@example.com';
const MAIL_FROM_NAME    = 'Casey Brown Services Inc.';
const MAIL_SMTP_HOST    = 'localhost';
const MAIL_SMTP_PORT    = 587;

// ---------------------------------------------------------------------
// Environment
// ---------------------------------------------------------------------
// 'production' suppresses error output to the browser. Never ship 'dev'.
const APP_ENV = 'production';

date_default_timezone_set(APP_TIMEZONE);

if (APP_ENV === 'production') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
}
