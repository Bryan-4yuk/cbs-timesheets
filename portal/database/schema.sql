-- =====================================================================
-- Casey Brown Services Inc. — Timesheet Portal
-- MySQL / MariaDB schema
--
-- Target : MariaDB 10.11 (GoDaddy cPanel), PHP 8.4
-- Charset: utf8mb4 / utf8mb4_unicode_ci
--
-- HOW TO RUN
--   1. phpMyAdmin -> select your database in the LEFT sidebar first
--   2. SQL tab -> paste this whole file -> Go
--
-- This script deliberately contains no CREATE DATABASE and no USE
-- statement, so it runs inside whichever database you have selected.
-- Run it once, on an empty database.
--
-- Tables are created parents-first so the foreign keys resolve.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 1;


-- ---------------------------------------------------------------------
-- clients — the companies whose sites CBS staff work on
-- ---------------------------------------------------------------------
CREATE TABLE clients (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    company_name    VARCHAR(150) NOT NULL,
    contact_person  VARCHAR(100) NOT NULL,
    contact_email   VARCHAR(150) NOT NULL,
    phone           VARCHAR(30)  NULL,
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                                 ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_clients_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- users — employees, supervisors, client contacts, admins
--
-- client_id scopes a role='client' user to their own company. Without
-- it there is no way to enforce "clients see only their timesheets".
-- is_active supports Module 5 "disable employees" — never DELETE a user
-- who has timesheets attached, disable them instead.
-- ---------------------------------------------------------------------
CREATE TABLE users (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    full_name       VARCHAR(100) NOT NULL,
    email           VARCHAR(150) NOT NULL,
    password_hash   VARCHAR(255) NOT NULL,
    role            ENUM('employee','supervisor','client','admin')
                    NOT NULL DEFAULT 'employee',
    client_id       INT          NULL,
    phone           VARCHAR(30)  NULL,
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    last_login_at   DATETIME     NULL,
    created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                                 ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_email (email),
    INDEX idx_users_role_active (role, is_active),
    CONSTRAINT fk_users_client
        FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- projects — a work site belonging to a client
-- ---------------------------------------------------------------------
CREATE TABLE projects (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    client_id        INT          NOT NULL,
    project_name     VARCHAR(150) NOT NULL,
    location_address VARCHAR(255) NOT NULL,
    is_active        TINYINT(1)   NOT NULL DEFAULT 1,
    created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                                  ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_projects_client_active (client_id, is_active),
    CONSTRAINT fk_projects_client
        FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- project_supervisors — which supervisor may review which project
--
-- The SRS gives supervisors scope "assigned department/project teams"
-- but provided no table to express it. Without this, any supervisor can
-- approve any timesheet.
-- ---------------------------------------------------------------------
CREATE TABLE project_supervisors (
    project_id   INT NOT NULL,
    supervisor_id INT NOT NULL,
    assigned_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (project_id, supervisor_id),
    INDEX idx_ps_supervisor (supervisor_id),
    CONSTRAINT fk_ps_project
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    CONSTRAINT fk_ps_supervisor
        FOREIGN KEY (supervisor_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- timesheets — one weekly period per employee
-- ---------------------------------------------------------------------
CREATE TABLE timesheets (
    id                     INT AUTO_INCREMENT PRIMARY KEY,
    employee_id            INT  NOT NULL,
    period_start_date      DATE NOT NULL,
    period_end_date        DATE NOT NULL,
    status                 ENUM('draft','submitted','supervisor_approved',
                                'client_approved','rejected')
                           NOT NULL DEFAULT 'draft',
    supervisor_id          INT      NULL,
    supervisor_approval_at DATETIME NULL,
    supervisor_notes       TEXT     NULL,
    client_approval_at     DATETIME NULL,
    submitted_at           DATETIME NULL,
    created_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP,

    -- one timesheet per employee per period; blocks accidental duplicates
    UNIQUE KEY uq_timesheet_period (employee_id, period_start_date),
    INDEX idx_timesheets_status (status),
    INDEX idx_timesheets_supervisor (supervisor_id, status),

    CONSTRAINT chk_timesheet_period CHECK (period_end_date >= period_start_date),
    CONSTRAINT fk_timesheets_employee
        FOREIGN KEY (employee_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_timesheets_supervisor
        FOREIGN KEY (supervisor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- timesheet_entries — one worked shift
--
-- DEVIATION FROM THE SRS, AND WHY:
-- The SRS specified work_date DATE + start_time TIME + end_time TIME.
-- That cannot represent a night shift: 22:00 -> 06:00 computes as
-- MINUS 16 hours. CBS staffs 24/7 industrial sites, so night shifts are
-- routine, not an edge case.
--
-- start_at / end_at are full DATETIMEs, so an overnight shift is just
-- 2026-08-21 22:00 -> 2026-08-22 06:00. work_date is kept separately as
-- the shift's *assigned* date, which is what payroll reports group by.
--
-- net_hours is written by the application, never by the user, and is
-- range-checked here as a backstop.
-- ---------------------------------------------------------------------
CREATE TABLE timesheet_entries (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    timesheet_id  INT NOT NULL,
    project_id    INT NOT NULL,
    work_date     DATE     NOT NULL,
    start_at      DATETIME NOT NULL,
    end_at        DATETIME NOT NULL,
    break_minutes INT      NOT NULL DEFAULT 0,
    net_hours     DECIMAL(5,2) NOT NULL,
    notes         TEXT     NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                            ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_entries_timesheet (timesheet_id),
    INDEX idx_entries_project_date (project_id, work_date),
    INDEX idx_entries_range (start_at, end_at),

    CONSTRAINT chk_entry_order   CHECK (end_at > start_at),
    CONSTRAINT chk_entry_break   CHECK (break_minutes >= 0 AND break_minutes <= 480),
    CONSTRAINT chk_entry_hours   CHECK (net_hours >= 0 AND net_hours <= 24),

    CONSTRAINT fk_entries_timesheet
        FOREIGN KEY (timesheet_id) REFERENCES timesheets(id) ON DELETE CASCADE,
    CONSTRAINT fk_entries_project
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- validation_flags — output of the Module 2 rules engine
--
-- The SRS described the flags but gave them nowhere to live. Persisting
-- them means the supervisor dashboard is a cheap query rather than a
-- re-run of every rule on every page load, and it leaves a record of
-- what was flagged and who cleared it.
-- ---------------------------------------------------------------------
CREATE TABLE validation_flags (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    timesheet_id INT NOT NULL,
    entry_id     INT NULL,
    flag_type    ENUM('overlapping_shift','missing_clock_out',
                      'excessive_hours','schedule_mismatch') NOT NULL,
    severity     ENUM('hard_error','warning','notice') NOT NULL DEFAULT 'warning',
    message      VARCHAR(255) NOT NULL,
    resolved_at  DATETIME NULL,
    resolved_by  INT      NULL,
    resolution_note TEXT  NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_flags_timesheet (timesheet_id, resolved_at),
    INDEX idx_flags_type (flag_type),

    CONSTRAINT fk_flags_timesheet
        FOREIGN KEY (timesheet_id) REFERENCES timesheets(id) ON DELETE CASCADE,
    CONSTRAINT fk_flags_entry
        FOREIGN KEY (entry_id) REFERENCES timesheet_entries(id) ON DELETE CASCADE,
    CONSTRAINT fk_flags_resolver
        FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- client_approvals — tokenized client sign-off
--
-- SECURITY, and the biggest change from the SRS:
--   * token_hash stores SHA-256 of the token, never the token itself.
--     A leaked database backup then cannot be used to approve anything.
--     PHP:  $raw = bin2hex(random_bytes(32));
--           $hash = hash('sha256', $raw);      // store this
--           link  = ...approve.php?token=$raw  // email this
--   * expires_at — the SRS token never expired. A permanent approval
--     link sitting in an inbox forever is a real liability.
--   * used_at / revoked_at — single use, and revocable.
-- ---------------------------------------------------------------------
CREATE TABLE client_approvals (
    id                      INT AUTO_INCREMENT PRIMARY KEY,
    timesheet_id            INT NOT NULL,
    client_id               INT NOT NULL,
    token_hash              CHAR(64) NOT NULL,
    expires_at              DATETIME NOT NULL,
    used_at                 DATETIME NULL,
    revoked_at              DATETIME NULL,
    action                  ENUM('approved','rejected') NULL,
    approver_name           VARCHAR(100) NULL,
    approver_title          VARCHAR(100) NULL,
    approver_signature_data MEDIUMTEXT   NULL,
    rejection_reason        TEXT         NULL,
    action_ip               VARCHAR(45)  NULL,
    action_taken_at         DATETIME     NULL,
    created_at              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uq_approval_token (token_hash),
    INDEX idx_approvals_timesheet (timesheet_id),
    INDEX idx_approvals_expiry (expires_at),

    CONSTRAINT fk_approvals_timesheet
        FOREIGN KEY (timesheet_id) REFERENCES timesheets(id) ON DELETE CASCADE,
    CONSTRAINT fk_approvals_client
        FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- login_attempts — brute-force throttling
--
-- Not in the SRS. A portal holding payroll data with no rate limiting
-- is a credential-stuffing target. Throttle on BOTH email and IP.
-- ---------------------------------------------------------------------
CREATE TABLE login_attempts (
    id           BIGINT AUTO_INCREMENT PRIMARY KEY,
    email        VARCHAR(150) NOT NULL,
    ip_address   VARCHAR(45)  NOT NULL,
    was_success  TINYINT(1)   NOT NULL DEFAULT 0,
    attempted_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_attempts_email_time (email, attempted_at),
    INDEX idx_attempts_ip_time (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- password_resets — hashed, expiring, single-use
-- ---------------------------------------------------------------------
CREATE TABLE password_resets (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT      NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at    DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_reset_token (token_hash),
    INDEX idx_reset_user (user_id),
    CONSTRAINT fk_reset_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------
-- audit_logs — immutable trail
--
-- user_id deliberately has NO foreign key. The log must survive the
-- deletion of the user it refers to; an FK would either block that
-- delete or rewrite history. Never UPDATE or DELETE rows in this table.
-- ---------------------------------------------------------------------
CREATE TABLE audit_logs (
    id              BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT          NULL,
    actor_label     VARCHAR(150) NULL COMMENT 'e.g. client token approver, who has no user row',
    action_type     VARCHAR(50)  NOT NULL,
    entity_affected VARCHAR(50)  NOT NULL,
    entity_id       INT          NOT NULL,
    description     TEXT         NOT NULL,
    ip_address      VARCHAR(45)  NOT NULL,
    user_agent      VARCHAR(255) NULL,
    created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_audit_entity (entity_affected, entity_id),
    INDEX idx_audit_user_time (user_id, created_at),
    INDEX idx_audit_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- =====================================================================
-- FIRST ADMIN ACCOUNT
--
-- Do NOT type a password into SQL. Generate a hash first, then paste it.
--
--   1. Make a throwaway file make_hash.php with:
--        <?php echo password_hash('YourStrongPassword', PASSWORD_BCRYPT,
--                                 ['cost' => 12]), "\n";
--   2. Open it once in the browser, copy the $2y$12$... string
--   3. DELETE make_hash.php from the server immediately
--   4. Uncomment and run the INSERT below with that hash
--   5. Log in and change the password
--
-- INSERT INTO users (full_name, email, password_hash, role, is_active,
--                    must_change_password)
-- VALUES ('Office Admin', 'you@example.com',
--         '$2y$12$REPLACE_WITH_YOUR_GENERATED_HASH', 'admin', 1, 1);
-- =====================================================================


-- =====================================================================
-- VERIFY — run after the script. Expect 11 tables.
--
--   SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
--   FROM information_schema.TABLES
--   WHERE TABLE_SCHEMA = DATABASE()
--   ORDER BY TABLE_NAME;
-- =====================================================================
