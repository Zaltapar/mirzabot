<?php

return [
    'create' => <<<SQL
        hash CHAR(64) PRIMARY KEY,
        expires_at INT NOT NULL,
        INDEX idx_widget_replay_expires (expires_at)
        SQL,
    'columns' => [
        ['expires_at', null, 'INT NOT NULL'],
    ],
];
