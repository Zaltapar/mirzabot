<?php

return [
    'create' => <<<SQL
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        id_user VARCHAR(200) NOT NULL,
        actor_id VARCHAR(200) NOT NULL DEFAULT '0',
        amount BIGINT NOT NULL,
        balance_before BIGINT NOT NULL,
        balance_after BIGINT NOT NULL,
        source VARCHAR(30) NOT NULL,
        reason VARCHAR(255) NULL,
        ref_id VARCHAR(80) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_balancelog_user_time (id_user(100), created_at)
        SQL,
];
