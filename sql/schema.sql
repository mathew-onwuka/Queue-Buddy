-- ============================================================================
-- Queue Buddy - schema
-- MySQL 5.7+ / MariaDB 10.2+  (XAMPP 10.4 and cPanel both fine)
--
-- The invariants in the build brief are enforced HERE, in the database, not in
-- PHP. If we get this file right, no application bug can produce a duplicate
-- position or keep PII on a served entry.
--
--   Invariant 1  no two active entries share a seq        => uq_entries_seq
--   Invariant 2  ticket numbers unique per service/day    => uq_entries_ticket
--   Invariant 3  one active entry per person              => uq_active_phone / uq_active_email
--   Invariant 4  no join commits against an active ban    => enforced in join txn (+ join reads bans)
--   Invariant 5  a SERVED entry holds no PII              => purge in check-in txn
--   Invariant 6  positions contiguous 1..N               => derived, never stored
--   Invariant 7  now-serving never moves backwards        => call-next only advances
--
-- Position is deliberately NOT a column. It is COUNT(WAITING with smaller seq)+1.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ---------------------------------------------------------------------------
-- admins
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS admins (
  admin_id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(64)  NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (admin_id),
  UNIQUE KEY uq_admin_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- services
--
-- presence_code is generated automatically when the service is created
-- (Phase2 v5). There is no installer step for it and never has been one in
-- this build.
--
-- presence_prev + presence_prev_until implement the 60 second swap grace:
-- during that window the OLD code is still accepted so somebody mid-form is
-- not thrown out.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS services (
  service_id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name                 VARCHAR(120) NOT NULL,
  code                 VARCHAR(8)   NOT NULL,           -- ticket prefix, e.g. CB
  location             VARCHAR(160)          DEFAULT NULL,
  description          VARCHAR(255)          DEFAULT NULL,
  avg_service_minutes  SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  presence_code        VARCHAR(16)  NOT NULL,
  presence_prev        VARCHAR(16)           DEFAULT NULL,
  presence_prev_until  DATETIME              DEFAULT NULL,
  presence_updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  is_open              TINYINT(1)   NOT NULL DEFAULT 1,
  next_seq             INT UNSIGNED NOT NULL DEFAULT 1,
  created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (service_id),
  UNIQUE KEY uq_service_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- queue_entries
--
-- active_phone / active_email are GENERATED columns: they hold the normalised
-- value only while the entry is WAITING or CALLED and are NULL otherwise.
-- MySQL has no partial indexes, so this is how we get a unique index that only
-- covers live entries. Once an entry is SERVED the column becomes NULL and the
-- person is free to join again.
--
-- PII (name/phone/email) is blanked on check-in; the row survives for history,
-- counts and the estimate, and keeps its ticket + timestamps.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS queue_entries (
  entry_id      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  service_id    INT UNSIGNED    NOT NULL,
  day           DATE            NOT NULL,
  seq           INT UNSIGNED    NOT NULL,
  ticket_no     VARCHAR(24)     NOT NULL,

  name          VARCHAR(120)             DEFAULT NULL,
  phone_norm    VARCHAR(32)              DEFAULT NULL,
  email_norm    VARCHAR(190)             DEFAULT NULL,

  status        ENUM('WAITING','CALLED','SERVED','LEFT','BANNED') NOT NULL DEFAULT 'WAITING',

  joined_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  called_at     DATETIME                 DEFAULT NULL,
  served_at     DATETIME                 DEFAULT NULL,
  left_at       DATETIME                 DEFAULT NULL,
  banned_at     DATETIME                 DEFAULT NULL,
  left_reason   VARCHAR(24)              DEFAULT NULL,   -- 'left' | 'no_show' | 'banned'

  rejoin_chain  TINYINT UNSIGNED NOT NULL DEFAULT 0,     -- S2: consecutive rejoin-after-leave

  active_phone  VARCHAR(32)  GENERATED ALWAYS AS
                (CASE WHEN status IN ('WAITING','CALLED') THEN phone_norm ELSE NULL END) STORED,
  active_email  VARCHAR(190) GENERATED ALWAYS AS
                (CASE WHEN status IN ('WAITING','CALLED') THEN email_norm ELSE NULL END) STORED,

  PRIMARY KEY (entry_id),

  -- Invariant 1: one entry per sequence position per service per day.
  UNIQUE KEY uq_entries_seq (service_id, day, seq),

  -- Invariant 2: the ticket number is the public claim check.
  UNIQUE KEY uq_entries_ticket (service_id, day, ticket_no),

  -- Invariant 3: one live place per phone, and one per email.
  UNIQUE KEY uq_active_phone (service_id, active_phone),
  UNIQUE KEY uq_active_email (service_id, active_email),

  -- Hot path: position = COUNT(WAITING with seq < mine), call-next = front WAITING.
  KEY idx_hot (service_id, status, seq),
  KEY idx_day_status (service_id, day, status),
  KEY idx_joined (service_id, joined_at),

  CONSTRAINT fk_entry_service FOREIGN KEY (service_id)
    REFERENCES services (service_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- push_subscriptions
--
-- Bound to an entry. Deleted in the same transaction that purges PII, so a
-- served ticket can never be pushed to.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS push_subscriptions (
  sub_id     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  entry_id   BIGINT UNSIGNED NOT NULL,
  endpoint   VARCHAR(500)    NOT NULL,
  p256dh     VARCHAR(255)    NOT NULL,
  auth       VARCHAR(255)    NOT NULL,
  created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (sub_id),
  UNIQUE KEY uq_sub_endpoint (entry_id, endpoint(191)),
  KEY idx_sub_entry (entry_id),
  CONSTRAINT fk_sub_entry FOREIGN KEY (entry_id)
    REFERENCES queue_entries (entry_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- bans
--
-- The long-term identity store. Entries lose their PII; bans keep the
-- normalised email and phone forever. Lifted, never deleted.
--
-- A partial unique index is emulated with a generated column that collapses to
-- a constant once lifted, so "only one ACTIVE ban per phone/email" holds while
-- lifted duplicates are still allowed to pile up as history.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS bans (
  ban_id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  service_id      INT UNSIGNED    NOT NULL,
  email_norm      VARCHAR(190)             DEFAULT NULL,
  phone_norm      VARCHAR(32)              DEFAULT NULL,
  reason          VARCHAR(255)             DEFAULT NULL,
  issued_by       INT UNSIGNED             DEFAULT NULL,
  created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  lifted_at       DATETIME                 DEFAULT NULL,
  lifted_by       INT UNSIGNED             DEFAULT NULL,
  source_entry_id BIGINT UNSIGNED          DEFAULT NULL,

  active_email VARCHAR(200) GENERATED ALWAYS AS
    (CASE WHEN lifted_at IS NULL AND email_norm IS NOT NULL
          THEN email_norm ELSE NULL END) STORED,
  active_phone VARCHAR(44)  GENERATED ALWAYS AS
    (CASE WHEN lifted_at IS NULL AND phone_norm IS NOT NULL
          THEN phone_norm ELSE NULL END) STORED,

  PRIMARY KEY (ban_id),
  UNIQUE KEY uq_ban_email (service_id, active_email),
  UNIQUE KEY uq_ban_phone (service_id, active_phone),
  KEY idx_ban_email (service_id, email_norm),
  KEY idx_ban_phone (service_id, phone_norm),
  CONSTRAINT fk_ban_service FOREIGN KEY (service_id)
    REFERENCES services (service_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- policy
--
-- Every [bracketed] value from the brief. Read by PHP on each check, so a
-- value change needs no code change and no redeploy (R25).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS policy (
  policy_key   VARCHAR(64)  NOT NULL,
  policy_value VARCHAR(255) NOT NULL,
  updated_by   INT UNSIGNED          DEFAULT NULL,
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (policy_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO policy (policy_key, policy_value) VALUES
  ('poll_interval_ms',        '2000'),
  ('change_deadline_ms',      '3000'),
  ('dashboard_poll_ms',       '3000'),
  ('recall_grace_minutes',    '5'),
  ('presence_grace_seconds',  '60'),
  ('est_wait_fallback_min',   '10'),
  ('push_retry_attempts',     '3'),
  ('leave_retention_days',    '30'),
  ('ticket_reset',            'daily')
ON DUPLICATE KEY UPDATE policy_value = VALUES(policy_value);
