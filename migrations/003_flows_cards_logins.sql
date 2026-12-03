-- Relay 2.1: multi-level bot scenario, picture cards, private Telegram topics, customer sign-in via Telegram / VK.

-- Scenario tree: menu → submenu → answer / ticket form / AI / link / action. Edited in the panel.
CREATE TABLE IF NOT EXISTS flow_nodes (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  parent_id   INT UNSIGNED NULL,
  slug        VARCHAR(40) NULL,
  kind        ENUM('menu','answer','ticket','ai','link','action') NOT NULL DEFAULT 'menu',
  emoji       VARCHAR(16) NOT NULL DEFAULT '',
  title       VARCHAR(80) NOT NULL,
  title_en    VARCHAR(80) NULL,
  body        TEXT NULL,            -- HTML (b, i, a, code) shown on the screen
  body_en     TEXT NULL,
  category    VARCHAR(20) NULL,     -- ticket nodes: category of the created ticket
  target      VARCHAR(255) NULL,    -- link nodes: URL; action nodes: tickets | lang | terms | human | ai
  tone        VARCHAR(12) NOT NULL DEFAULT 'violet', -- card colour
  sort        SMALLINT NOT NULL DEFAULT 100,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  views       INT UNSIGNED NOT NULL DEFAULT 0,
  helped      INT UNSIGNED NOT NULL DEFAULT 0,
  escalated   INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_flow_slug (slug),
  KEY idx_parent (parent_id, sort),
  CONSTRAINT fk_flow_parent FOREIGN KEY (parent_id) REFERENCES flow_nodes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Where the customer is in the scenario and which bot message shows the current screen (edited in place).
ALTER TABLE contacts
  ADD COLUMN IF NOT EXISTS flow_node INT UNSIGNED NULL AFTER awaiting,
  ADD COLUMN IF NOT EXISTS screen_msg_id BIGINT NULL AFTER flow_node,
  ADD COLUMN IF NOT EXISTS flow_path VARCHAR(255) NULL AFTER screen_msg_id;

-- More ticket categories for the scenario; a private topic per ticket in the customer's Telegram chat.
ALTER TABLE tickets
  MODIFY category ENUM('question','bug','complaint','ai','payment','account','idea') NOT NULL DEFAULT 'question',
  ADD COLUMN IF NOT EXISTS customer_topic_id BIGINT NULL AFTER staff_card_id,
  ADD COLUMN IF NOT EXISTS flow_path VARCHAR(255) NULL AFTER subject;

-- Rendered picture cards: Telegram file_id / VK attachment are reused, so a card is uploaded once.
CREATE TABLE IF NOT EXISTS cards (
  hash        CHAR(40) PRIMARY KEY,
  kind        VARCHAR(20) NOT NULL,
  tg_file_id  VARCHAR(255) NULL,
  vk_photo    VARCHAR(120) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Customer sign-in on the site: the site shows a deep link, the bot confirms, the browser picks the session up.
CREATE TABLE IF NOT EXISTS customer_logins (
  token       CHAR(32) PRIMARY KEY,
  poll_key    CHAR(32) NOT NULL,
  channel     ENUM('telegram','vk') NULL,
  contact_id  INT UNSIGNED NULL,
  status      ENUM('pending','confirmed','used','denied') NOT NULL DEFAULT 'pending',
  ip          VARCHAR(45) NULL,
  user_agent  VARCHAR(255) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at  DATETIME NOT NULL,
  CONSTRAINT fk_cl_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_sessions (
  id          CHAR(64) PRIMARY KEY,   -- sha256 of the cookie value
  contact_id  INT UNSIGNED NOT NULL,
  ip          VARCHAR(45) NULL,
  user_agent  VARCHAR(255) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_cs_contact (contact_id),
  CONSTRAINT fk_cs2_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- VK support chat: agents linked to VK, ticket cards in the VK conversation.
ALTER TABLE agents
  ADD COLUMN IF NOT EXISTS vk_id BIGINT NULL AFTER telegram_id;
ALTER TABLE agents ADD UNIQUE KEY IF NOT EXISTS uq_agent_vk (vk_id);
ALTER TABLE tickets
  ADD COLUMN IF NOT EXISTS vk_staff_cmid BIGINT NULL AFTER customer_topic_id;
ALTER TABLE invites
  MODIFY purpose ENUM('invite','setup','link','vklink') NOT NULL DEFAULT 'invite';
ALTER TABLE messages
  MODIFY via ENUM('telegram','vk','web','panel','staff_chat','staff_vk','system') NOT NULL;
