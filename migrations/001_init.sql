-- Relay · database schema (MariaDB 10.6+ / MySQL 8)

CREATE TABLE IF NOT EXISTS agents (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(80)  NOT NULL,
  login         VARCHAR(64)  NULL UNIQUE,
  password_hash VARCHAR(255) NULL,
  role          ENUM('agent','manager','admin','owner') NOT NULL DEFAULT 'agent',
  telegram_id   BIGINT NULL UNIQUE,
  vk_id         BIGINT NULL UNIQUE,
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  lang          CHAR(2) NOT NULL DEFAULT 'ru',
  last_seen_at  DATETIME NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS contacts (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  channel      ENUM('telegram','vk','web') NOT NULL,
  external_id  VARCHAR(64) NOT NULL,
  name         VARCHAR(120) NOT NULL DEFAULT '',
  username     VARCHAR(64)  NULL,
  lang         CHAR(2) NOT NULL DEFAULT 'ru',
  mode         ENUM('human','ai') NOT NULL DEFAULT 'human',
  awaiting     VARCHAR(32) NULL,          -- expected input: question / bug / complaint
  banned_until DATETIME NULL,
  is_blocked   TINYINT(1) NOT NULL DEFAULT 0, -- the user blocked the bot
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at DATETIME NULL,
  UNIQUE KEY uq_channel_ext (channel, external_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tickets (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  public_id       CHAR(8) NOT NULL UNIQUE,
  contact_id      INT UNSIGNED NOT NULL,
  category        ENUM('question','bug','complaint','ai') NOT NULL DEFAULT 'question',
  status          ENUM('open','pending','closed') NOT NULL DEFAULT 'open',
  priority        TINYINT NOT NULL DEFAULT 0,
  subject         VARCHAR(160) NOT NULL DEFAULT '',
  assignee_id     INT UNSIGNED NULL,
  staff_topic_id  BIGINT NULL,            -- forum topic in the staff group
  staff_card_id   BIGINT NULL,            -- ticket card message in the staff group
  rating          TINYINT NULL,           -- 1..5 score after closing
  first_reply_at  DATETIME NULL,
  last_message_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  closed_at       DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_status (status, last_message_at),
  KEY idx_contact (contact_id),
  CONSTRAINT fk_t_contact  FOREIGN KEY (contact_id)  REFERENCES contacts(id) ON DELETE CASCADE,
  CONSTRAINT fk_t_assignee FOREIGN KEY (assignee_id) REFERENCES agents(id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ticket_id   INT UNSIGNED NOT NULL,
  author      ENUM('contact','agent','ai','system') NOT NULL,
  agent_id    INT UNSIGNED NULL,
  body        TEXT NOT NULL,
  via         ENUM('telegram','vk','web','panel','staff_chat','system') NOT NULL,
  attachments JSON NULL,
  delivered   TINYINT(1) NOT NULL DEFAULT 1,
  is_internal TINYINT(1) NOT NULL DEFAULT 0,  -- private note, never sent to the customer
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ticket (ticket_id, id),
  CONSTRAINT fk_m_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
  CONSTRAINT fk_m_agent  FOREIGN KEY (agent_id)  REFERENCES agents(id)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- bot messages in the staff group → ticket (a reply to any of them goes to the customer)
CREATE TABLE IF NOT EXISTS staff_links (
  chat_id    BIGINT NOT NULL,
  message_id BIGINT NOT NULL,
  ticket_id  INT UNSIGNED NOT NULL,
  PRIMARY KEY (chat_id, message_id),
  CONSTRAINT fk_sl_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- invite: join the team with a role; setup: one-time link to set a panel password
CREATE TABLE IF NOT EXISTS invites (
  token       CHAR(32) PRIMARY KEY,
  purpose     ENUM('invite','setup') NOT NULL DEFAULT 'invite',
  role        ENUM('agent','manager','admin') NULL,
  agent_id    INT UNSIGNED NULL,
  created_by  INT UNSIGNED NULL,
  used_by     INT UNSIGNED NULL,
  expires_at  DATETIME NOT NULL,
  used_at     DATETIME NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS moderation (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  chat_id     BIGINT NOT NULL,
  user_id     BIGINT NOT NULL,
  user_name   VARCHAR(120) NOT NULL DEFAULT '',
  action      ENUM('warn','mute','kick','ban','unban') NOT NULL,
  reason      VARCHAR(255) NOT NULL DEFAULT '',
  minutes     INT NULL,
  agent_id    INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_user (chat_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS macros (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title      VARCHAR(80) NOT NULL,
  body       TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  k          VARCHAR(64) PRIMARY KEY,
  v          TEXT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- outgoing messages that failed on the first try, plus broadcasts
CREATE TABLE IF NOT EXISTS outbox (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  channel     ENUM('telegram','vk') NOT NULL,
  peer        VARCHAR(64) NOT NULL,
  body        TEXT NOT NULL,
  message_id  BIGINT UNSIGNED NULL,
  attempts    TINYINT NOT NULL DEFAULT 0,
  last_error  VARCHAR(255) NULL,
  send_after  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at     DATETIME NULL,
  KEY idx_queue (sent_at, send_after)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agent_id   INT UNSIGNED NULL,
  action     VARCHAR(48) NOT NULL,
  details    VARCHAR(500) NOT NULL DEFAULT '',
  ip         VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  k          VARCHAR(96) PRIMARY KEY,
  hits       INT NOT NULL,
  reset_at   INT UNSIGNED NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS updates_seen (  -- webhook de-duplication
  k          VARCHAR(64) PRIMARY KEY,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

INSERT IGNORE INTO macros (title, body) VALUES
 ('Приветствие', 'Здравствуйте! Меня зовут {agent}, я помогу. Опишите, пожалуйста, подробнее, что случилось.'),
 ('Нужны детали', 'Пришлите, пожалуйста, скриншот и примерное время, когда это произошло — так разберёмся быстрее.'),
 ('Передали разработчикам', 'Спасибо! Передал(а) разработчикам, вернусь с ответом, как только будет решение.'),
 ('Решено', 'Готово, всё должно работать. Если что-то ещё — просто напишите в этот чат.');

-- AI assistant conversations before a human gets involved
CREATE TABLE IF NOT EXISTS ai_turns (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  contact_id INT UNSIGNED NOT NULL,
  role       ENUM('user','assistant') NOT NULL,
  content    TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_contact (contact_id, id),
  CONSTRAINT fk_ai_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
