-- Central database only (manager_main). Apply before releasing the recorder.
-- Existing text messages and the tenant schemas are unchanged.
CREATE TABLE IF NOT EXISTS chat_message_audio (
  id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel ENUM('support', 'internal') NOT NULL,
  chat_id INT NOT NULL DEFAULT 0,
  tenant_id INT NOT NULL,
  sender_user_id INT NOT NULL,
  mime_type VARCHAR(32) NOT NULL,
  audio_data MEDIUMBLOB NOT NULL,
  support_message_id INT DEFAULT NULL,
  internal_message_id INT DEFAULT NULL,
  expires_at DATETIME DEFAULT NULL,
  created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_audio_support_message (support_message_id),
  UNIQUE KEY uq_audio_internal_message (internal_message_id),
  KEY idx_audio_expiry (expires_at),
  KEY idx_audio_sender (sender_user_id, expires_at),
  CONSTRAINT fk_audio_support_message FOREIGN KEY (support_message_id) REFERENCES support_chats_messages (id) ON DELETE CASCADE,
  CONSTRAINT fk_audio_internal_message FOREIGN KEY (internal_message_id) REFERENCES internal_chat_messages (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
