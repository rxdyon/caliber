-- Relay 2.2: animated cards, AI triage of new tickets.
ALTER TABLE cards ADD COLUMN IF NOT EXISTS tg_anim_id VARCHAR(255) NULL AFTER tg_file_id;
ALTER TABLE tickets ADD COLUMN IF NOT EXISTS ai_summary VARCHAR(300) NULL;
ALTER TABLE tickets ADD COLUMN IF NOT EXISTS sentiment TINYINT NULL COMMENT '-2 angry … 2 happy';
ALTER TABLE tickets ADD COLUMN IF NOT EXISTS ai_tags VARCHAR(160) NULL;
