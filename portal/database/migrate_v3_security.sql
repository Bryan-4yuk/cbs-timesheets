-- =====================================================================
-- CBS Timesheets — database safety rules (December 2026)
--
-- The PHP code already checks every value. These rules make the
-- database itself refuse impossible values too, so a bug, a bad
-- import or an attacker who gets past the code can't store them.
--
-- Safe to run more than once: each rule is skipped if it exists.
-- Run AFTER migrate_v2.sql. phpMyAdmin -> SQL tab -> paste -> Go.
--
-- If one statement fails with "constraint ... is violated", a row
-- already breaks that rule: tell Bryan which one, the others still apply.
-- =====================================================================

SET NAMES utf8mb4;

-- Hours on one line of a timesheet
ALTER TABLE timesheet_entries
    ADD CONSTRAINT IF NOT EXISTS chk_entry_hours CHECK (net_hours >= 0 AND net_hours <= 24);
ALTER TABLE timesheet_entries
    ADD CONSTRAINT IF NOT EXISTS chk_entry_break CHECK (break_minutes >= 0 AND break_minutes <= 480);
ALTER TABLE timesheet_entries
    ADD CONSTRAINT IF NOT EXISTS chk_entry_order CHECK (end_at > start_at);

-- A week runs forwards
ALTER TABLE timesheets
    ADD CONSTRAINT IF NOT EXISTS chk_week_order CHECK (period_end_date >= period_start_date);

-- Client billing
ALTER TABLE clients
    ADD CONSTRAINT IF NOT EXISTS chk_client_rate CHECK (hourly_rate IS NULL OR (hourly_rate >= 0 AND hourly_rate <= 10000));
ALTER TABLE clients
    ADD CONSTRAINT IF NOT EXISTS chk_client_gst CHECK (gst_rate >= 0 AND gst_rate <= 100);
ALTER TABLE clients
    ADD CONSTRAINT IF NOT EXISTS chk_client_invno CHECK (next_invoice_no >= 1);

-- Jobs
ALTER TABLE projects
    ADD CONSTRAINT IF NOT EXISTS chk_project_rate CHECK (hourly_rate IS NULL OR (hourly_rate >= 0 AND hourly_rate <= 10000));
ALTER TABLE projects
    ADD CONSTRAINT IF NOT EXISTS chk_project_break CHECK (default_break_minutes >= 0 AND default_break_minutes <= 480);

-- Invoices: figures can't go negative
ALTER TABLE invoices
    ADD CONSTRAINT IF NOT EXISTS chk_invoice_money CHECK (hours >= 0 AND rate >= 0 AND subtotal >= 0 AND gst >= 0 AND total >= 0);
ALTER TABLE invoices
    ADD CONSTRAINT IF NOT EXISTS chk_invoice_period CHECK (period_end >= period_start);

-- People: no blank names or emails
ALTER TABLE users
    ADD CONSTRAINT IF NOT EXISTS chk_user_name CHECK (CHAR_LENGTH(TRIM(full_name)) >= 2);
ALTER TABLE users
    ADD CONSTRAINT IF NOT EXISTS chk_user_email CHECK (email LIKE '%_@_%._%');

-- One-off clean-up of old security records (the portal keeps them tidy from now on)
DELETE FROM login_attempts  WHERE attempted_at < NOW() - INTERVAL 90 DAY;
DELETE FROM password_resets WHERE expires_at   < NOW() - INTERVAL 7 DAY;
