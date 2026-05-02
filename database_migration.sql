-- ╔══════════════════════════════════════════════════════════════════╗
-- ║  EduSchedule — Database Migration v2.0                         ║
-- ║  Run this on your EXISTING eduschedule database                ║
-- ║  Safe: Only ALTER TABLE (no DROP), adds new table              ║
-- ╚══════════════════════════════════════════════════════════════════╝

USE eduschedule;

-- ─────────────────────────────────────────────────────
--  1. Add video meeting + google calendar to BOOKING
-- ─────────────────────────────────────────────────────
ALTER TABLE BOOKING
  ADD COLUMN IF NOT EXISTS meeting_link      VARCHAR(512) DEFAULT NULL COMMENT 'Jitsi Meet room URL',
  ADD COLUMN IF NOT EXISTS google_event_id  VARCHAR(255) DEFAULT NULL COMMENT 'Google Calendar event ID',
  ADD COLUMN IF NOT EXISTS whatsapp_sent    TINYINT(1)   NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS email_sent       TINYINT(1)   NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS reminder_30_sent TINYINT(1)   NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS reminder_10_sent TINYINT(1)   NOT NULL DEFAULT 0;

-- ─────────────────────────────────────────────────────
--  2. Add contact info to STUDENT
-- ─────────────────────────────────────────────────────
ALTER TABLE STUDENT
  ADD COLUMN IF NOT EXISTS phone     VARCHAR(20) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS whatsapp  VARCHAR(20) DEFAULT NULL COMMENT 'WhatsApp number (with country code)';

-- ─────────────────────────────────────────────────────
--  3. Add contact info to FACULTY (already has phone,
--     add whatsapp for completeness)
-- ─────────────────────────────────────────────────────
ALTER TABLE FACULTY
  ADD COLUMN IF NOT EXISTS whatsapp  VARCHAR(20) DEFAULT NULL;

-- ─────────────────────────────────────────────────────
--  4. New table: NOTIFICATION_LOG
-- ─────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS NOTIFICATION_LOG (
    log_id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id  INT UNSIGNED NOT NULL,
    channel     ENUM('email','whatsapp')                                                               NOT NULL,
    type        ENUM('booking_confirmed','reminder_30min','reminder_10min','cancelled','rescheduled')  NOT NULL,
    recipient   VARCHAR(150) DEFAULT NULL COMMENT 'Email or phone number',
    sent_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status      ENUM('sent','failed')   NOT NULL DEFAULT 'sent',
    error_msg   TEXT         DEFAULT NULL,

    PRIMARY KEY (log_id),
    INDEX idx_notif_booking  (booking_id),
    INDEX idx_notif_type     (type),
    INDEX idx_notif_sent_at  (sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────────────
--  5. New table: GOOGLE_TOKENS (store per-user OAuth)
-- ─────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS GOOGLE_TOKENS (
    token_id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_role     ENUM('faculty','student','admin') NOT NULL,
    user_ref_id   INT UNSIGNED NOT NULL,
    access_token  TEXT         NOT NULL,
    refresh_token TEXT         DEFAULT NULL,
    expires_at    DATETIME     DEFAULT NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (token_id),
    UNIQUE KEY uq_user_token (user_role, user_ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────────────
--  6. Verify migration
-- ─────────────────────────────────────────────────────
SELECT 'MIGRATION v2.0 COMPLETE' AS status;
SELECT TABLE_NAME, CREATE_TIME FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'eduschedule' ORDER BY CREATE_TIME;
