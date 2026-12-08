<?php

return [
    'create' => <<<SQL
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id VARCHAR(200) NOT NULL,
        ip VARCHAR(64) NOT NULL,
        code_hash VARCHAR(255) NOT NULL,
        attempts INT UNSIGNED NOT NULL DEFAULT 0,
        expires_at BIGINT NOT NULL,
        created_at BIGINT NOT NULL,
        used_at BIGINT NULL,
        INDEX idx_agent_login_user (user_id, created_at),
        INDEX idx_agent_login_ip (ip, created_at),
        INDEX idx_agent_login_created (created_at)
        SQL,
];
