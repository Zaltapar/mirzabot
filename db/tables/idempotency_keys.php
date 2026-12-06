<?php
return [
    'create' => <<<SQL
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        idem_hash CHAR(64) NOT NULL,
        user_id VARCHAR(500) NULL,
        action VARCHAR(64) NULL,
        response MEDIUMTEXT NULL,
        created_at INT NOT NULL DEFAULT 0,
        UNIQUE KEY uniq_idem_hash (idem_hash)
        SQL,
    'columns' => [],
];
