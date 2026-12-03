-- Relay 1.1: personal-data consent log, long polling state, media relay, SLA reminders, Telegram linking.

-- 152-FZ: consent is a separate document; every acceptance is logged with the document version.
CREATE TABLE IF NOT EXISTS consents (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  contact_id  INT UNSIGNED NOT NULL,
  doc         VARCHAR(16) NOT NULL DEFAULT 'pd',   -- pd = consent to personal-data processing
  version     VARCHAR(16) NOT NULL,
  channel     ENUM('telegram','vk','web') NOT NULL,
  ip          VARCHAR(45) NULL,
  user_agent  VARCHAR(255) NULL,
  evidence    VARCHAR(255) NOT NULL DEFAULT '',    -- button / checkbox / command that expressed the consent
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at  DATETIME NULL,
  KEY idx_contact (contact_id, doc),
  CONSTRAINT fk_cs_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE contacts
  ADD COLUMN IF NOT EXISTS consent_version VARCHAR(16) NULL AFTER banned_until,
  ADD COLUMN IF NOT EXISTS pending_text TEXT NULL AFTER consent_version,           -- first message held until consent
  ADD COLUMN IF NOT EXISTS pending_attachments JSON NULL AFTER pending_text;

ALTER TABLE tickets
  ADD COLUMN IF NOT EXISTS sla_notified_at DATETIME NULL AFTER first_reply_at,
  ADD COLUMN IF NOT EXISTS last_customer_at DATETIME NULL AFTER sla_notified_at;

UPDATE tickets t SET last_customer_at = (SELECT MAX(m.created_at) FROM messages m WHERE m.ticket_id = t.id AND m.author = 'contact')
 WHERE last_customer_at IS NULL;

-- outbox can carry media (Telegram copyMessage / VK attachment strings)
ALTER TABLE outbox
  ADD COLUMN IF NOT EXISTS payload JSON NULL AFTER body;

-- link = connect a Telegram account to an existing panel account
ALTER TABLE invites
  MODIFY purpose ENUM('invite','setup','link') NOT NULL DEFAULT 'invite';

CREATE TABLE IF NOT EXISTS kv (
  k          VARCHAR(64) PRIMARY KEY,
  v          TEXT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Background jobs (AI answers, voice, transcription, heavy media) so chat handlers return in milliseconds.
CREATE TABLE IF NOT EXISTS jobs (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind        VARCHAR(32) NOT NULL,
  payload     JSON NOT NULL,
  run_after   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  locked_at   DATETIME NULL,
  done_at     DATETIME NULL,
  error       VARCHAR(255) NULL,
  KEY idx_due (done_at, run_after)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Team: public number (#007) and a generated avatar seed for every agent.
ALTER TABLE agents
  ADD COLUMN IF NOT EXISTS number SMALLINT UNSIGNED NULL AFTER id,
  ADD COLUMN IF NOT EXISTS avatar_seed VARCHAR(32) NULL AFTER number,
  ADD COLUMN IF NOT EXISTS signature VARCHAR(160) NULL AFTER avatar_seed;

UPDATE agents SET number = id WHERE number IS NULL;
UPDATE agents SET avatar_seed = LOWER(HEX(RANDOM_BYTES(6))) WHERE avatar_seed IS NULL;

-- Reply templates: categories, triggers, step-by-step playbooks, variables, usage stats.
ALTER TABLE macros
  ADD COLUMN IF NOT EXISTS category VARCHAR(40) NOT NULL DEFAULT 'general' AFTER title,
  ADD COLUMN IF NOT EXISTS shortcut VARCHAR(32) NULL AFTER category,
  ADD COLUMN IF NOT EXISTS description VARCHAR(255) NULL AFTER shortcut,
  ADD COLUMN IF NOT EXISTS steps TEXT NULL AFTER body,
  ADD COLUMN IF NOT EXISTS close_after TINYINT(1) NOT NULL DEFAULT 0 AFTER steps,
  ADD COLUMN IF NOT EXISTS uses INT UNSIGNED NOT NULL DEFAULT 0 AFTER close_after,
  ADD COLUMN IF NOT EXISTS sort SMALLINT NOT NULL DEFAULT 100 AFTER uses;

ALTER TABLE agents ADD UNIQUE KEY IF NOT EXISTS uq_agent_number (number);
ALTER TABLE macros ADD UNIQUE KEY IF NOT EXISTS uq_macro_shortcut (shortcut);
