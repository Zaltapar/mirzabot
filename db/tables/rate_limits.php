<?php
return [
    'create' => <<<SQL
        bucket VARCHAR(40) NOT NULL,
        identifier_hash CHAR(64) NOT NULL,
        identifier VARCHAR(191) NULL,
        window_start INT NOT NULL,
        hits INT NOT NULL DEFAULT 0,
        PRIMARY KEY (bucket, identifier_hash)
        SQL,
    'columns' => [],
];
