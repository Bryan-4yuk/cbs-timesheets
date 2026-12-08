-- =====================================================================
-- CBS Timesheets — upgrade to v2 (December 2026)
--
-- Adds, never removes. Safe to run on the live database, which
-- already holds the v1 tables (schema.sql), and safe to run again:
-- every step is skipped if it is already there. Existing rows keep working:
-- every new column has a default or allows NULL.
--
-- HOW TO RUN (GoDaddy cPanel)
--   1. phpMyAdmin -> Export the CBS database first (a backup).
--   2. Select the CBS database in the left sidebar.
--   3. SQL tab -> paste this whole file -> Go.
--
-- What it adds
--   users     : account_status (self sign-up waits for admin approval),
--               position (job title printed on the timesheet)
--   clients   : billing address, hourly rate, GST rate, next invoice no.
--   projects  : project number, site, position, rate override and the
--               usual shift (start, end, break, days) used to auto-fill
--   invoices  : one row per invoice, with the figures frozen at issue
-- =====================================================================

SET NAMES utf8mb4;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS account_status ENUM('active','pending','declined')
        NOT NULL DEFAULT 'active' AFTER is_active,
    ADD COLUMN IF NOT EXISTS position VARCHAR(100) NULL AFTER phone,
    ADD INDEX IF NOT EXISTS idx_users_status (account_status);

ALTER TABLE clients
    ADD COLUMN IF NOT EXISTS address          VARCHAR(255)  NULL AFTER phone,
    ADD COLUMN IF NOT EXISTS hourly_rate      DECIMAL(8,2)  NULL AFTER address,
    ADD COLUMN IF NOT EXISTS gst_rate         DECIMAL(5,2)  NOT NULL DEFAULT 5.00 AFTER hourly_rate,
    ADD COLUMN IF NOT EXISTS next_invoice_no  INT           NOT NULL DEFAULT 1 AFTER gst_rate;

ALTER TABLE projects
    ADD COLUMN IF NOT EXISTS project_number        VARCHAR(50)  NULL AFTER project_name,
    ADD COLUMN IF NOT EXISTS site_location         VARCHAR(150) NULL AFTER location_address,
    ADD COLUMN IF NOT EXISTS position_title        VARCHAR(100) NULL AFTER site_location,
    ADD COLUMN IF NOT EXISTS hourly_rate           DECIMAL(8,2) NULL AFTER position_title,
    ADD COLUMN IF NOT EXISTS default_start         TIME         NULL AFTER hourly_rate,
    ADD COLUMN IF NOT EXISTS default_end           TIME         NULL AFTER default_start,
    ADD COLUMN IF NOT EXISTS default_break_minutes INT          NOT NULL DEFAULT 30 AFTER default_end,
    -- 0 = Sunday … 6 = Saturday, comma separated
    ADD COLUMN IF NOT EXISTS default_days          VARCHAR(20)  NOT NULL DEFAULT '0,1,2,3,4,5,6' AFTER default_break_minutes;

CREATE TABLE IF NOT EXISTS invoices (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    client_id       INT           NOT NULL,
    invoice_number  INT           NOT NULL,
    timesheet_id    INT           NOT NULL,
    project_id      INT           NOT NULL,
    employee_id     INT           NOT NULL,
    issue_date      DATE          NOT NULL,
    period_start    DATE          NOT NULL,
    period_end      DATE          NOT NULL,
    hours           DECIMAL(7,2)  NOT NULL,
    rate            DECIMAL(8,2)  NOT NULL,
    gst_rate        DECIMAL(5,2)  NOT NULL,
    subtotal        DECIMAL(10,2) NOT NULL,
    gst             DECIMAL(10,2) NOT NULL,
    total           DECIMAL(10,2) NOT NULL,
    created_by      INT           NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_invoice_client_no (client_id, invoice_number),
    UNIQUE KEY uq_invoice_timesheet_project (timesheet_id, project_id),
    INDEX idx_invoices_client (client_id),
    CONSTRAINT fk_invoices_client    FOREIGN KEY (client_id)    REFERENCES clients(id)    ON DELETE RESTRICT,
    CONSTRAINT fk_invoices_timesheet FOREIGN KEY (timesheet_id) REFERENCES timesheets(id) ON DELETE RESTRICT,
    CONSTRAINT fk_invoices_project   FOREIGN KEY (project_id)   REFERENCES projects(id)   ON DELETE RESTRICT,
    CONSTRAINT fk_invoices_employee  FOREIGN KEY (employee_id)  REFERENCES users(id)      ON DELETE RESTRICT,
    CONSTRAINT fk_invoices_creator   FOREIGN KEY (created_by)   REFERENCES users(id)      ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Staff can ask the office to reopen a week they already submitted.
-- ---------------------------------------------------------------------
ALTER TABLE timesheets
    ADD COLUMN IF NOT EXISTS reopen_requested_at DATETIME     NULL AFTER submitted_at,
    ADD COLUMN IF NOT EXISTS reopen_reason       VARCHAR(255) NULL AFTER reopen_requested_at;
