-- Everything the desk puts into (or reads from) the staff chats, so /clean can remove it later.
-- chat_id < 0 → Telegram group, chat_id > 2e9 → VK conversation. kind: 0 service noise, 1 ticket traffic.
CREATE TABLE IF NOT EXISTS chat_trail (
  chat_id    BIGINT NOT NULL,
  message_id BIGINT NOT NULL,
  thread_id  BIGINT NULL,
  ticket_id  INT UNSIGNED NULL,
  kind       TINYINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (chat_id, message_id),
  KEY idx_trail_ticket (ticket_id),
  KEY idx_trail_time (chat_id, kind, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO chat_trail (chat_id, message_id, ticket_id, kind)
  SELECT chat_id, message_id, ticket_id, 1 FROM staff_links;
