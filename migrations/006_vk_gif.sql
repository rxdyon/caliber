-- Relay 2.3: looping GIF copies of cards for VK (uploaded once, reused by hash).
ALTER TABLE cards ADD COLUMN IF NOT EXISTS vk_doc VARCHAR(120) NULL AFTER vk_photo;
