-- Central database only. Additive and safe to reapply. No tenant migrations.
CREATE TABLE IF NOT EXISTS push_settings (
 id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
 subject VARCHAR(255) NOT NULL,
 public_key VARCHAR(100) NOT NULL,
 private_key VARCHAR(100) NOT NULL,
 manager_url VARCHAR(500) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_subscriptions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 tenant_id INT NOT NULL,
 user_id INT NOT NULL,
 endpoint TEXT NOT NULL,
 endpoint_hash CHAR(64) CHARACTER SET ascii NOT NULL,
 p256dh VARCHAR(100) NOT NULL,
 auth VARCHAR(40) NOT NULL,
 user_agent VARCHAR(255) NOT NULL DEFAULT '',
 active TINYINT(1) NOT NULL DEFAULT 1,
 created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 modified DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uk_push_endpoint (endpoint_hash),
 KEY idx_push_context (tenant_id, user_id, active),
 CONSTRAINT fk_push_subscription_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
 CONSTRAINT fk_push_subscription_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_campaigns (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 title VARCHAR(100) NOT NULL,
 body VARCHAR(600) NOT NULL,
 target_path VARCHAR(500) NOT NULL DEFAULT '',
 filters_json LONGTEXT NOT NULL,
 status ENUM('draft','queued','completed','cancelled') NOT NULL DEFAULT 'draft',
 scheduled_at DATETIME DEFAULT NULL,
 queued_at DATETIME DEFAULT NULL,
 created_by INT DEFAULT NULL,
 created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 modified DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 CONSTRAINT fk_push_campaign_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_deliveries (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 campaign_id BIGINT UNSIGNED NOT NULL,
 subscription_id BIGINT UNSIGNED DEFAULT NULL,
 tenant_id INT NOT NULL,
 user_id INT NOT NULL,
 status ENUM('pending','sending','accepted','failed','skipped') NOT NULL DEFAULT 'pending',
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 locked_at DATETIME DEFAULT NULL,
 sent_at DATETIME DEFAULT NULL,
 clicked_at DATETIME DEFAULT NULL,
 error VARCHAR(255) DEFAULT NULL,
 UNIQUE KEY uk_push_delivery (campaign_id, subscription_id),
 KEY idx_push_pending (status, available_at),
 KEY idx_push_delivery_context (tenant_id, user_id),
 CONSTRAINT fk_push_delivery_campaign FOREIGN KEY (campaign_id) REFERENCES push_campaigns(id) ON DELETE CASCADE,
 CONSTRAINT fk_push_delivery_subscription FOREIGN KEY (subscription_id) REFERENCES push_subscriptions(id) ON DELETE SET NULL,
 CONSTRAINT fk_push_delivery_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
 CONSTRAINT fk_push_delivery_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
