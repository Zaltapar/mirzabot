<?php

/**
 * Receipt duplicate-detection columns on `Payment_report`: Telegram file
 * identifiers, photo SHA-256, perceptual hash (+ algo/version), normalized
 * text hash/preview, duplicate-match metadata, override metadata, and the
 * reserved Phase 3 `receipt_ocr_hash` (always null in Phase 1).
 *
 * Columns only — the matching normal indexes are applied by `applyIndexes`
 * after migrations (see db/indexes.php); there is deliberately no unique
 * constraint on any receipt fingerprint, so duplicate rows stay insertable
 * and flag-only. No backfill: historical rows carry no fingerprints.
 *
 * Idempotent: an INFORMATION_SCHEMA.COLUMNS guard runs per column and each
 * ALTER is wrapped with scoped error logging, like 028. Running twice is a
 * no-op. (A prepared SHOW COLUMNS ... LIKE ? guard is not placeholder-safe:
 * MySQL rejects it with SQLSTATE 42000 / 1064.)
 */
return static function (PDO $pdo, Schema $schema): void {
    $run = static function (string $scope, string $sql) use ($pdo): void {
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            error_log("[db:migration:receipt_duplicate_detection:$scope] " . $e->getMessage());
        }
    };

    if (!$schema->tableExists('Payment_report')) {
        return;
    }

    $columns = [
        'receipt_type' => 'VARCHAR(10) NULL',
        'receipt_fp_status' => 'VARCHAR(16) NULL',
        'receipt_file_unique_id' => 'VARCHAR(191) NULL',
        'receipt_file_id' => 'VARCHAR(512) NULL',
        'receipt_sha256' => 'CHAR(64) NULL',
        'receipt_phash' => 'CHAR(16) NULL',
        'receipt_phash_algo' => 'VARCHAR(32) NULL',
        'receipt_phash_version' => 'VARCHAR(16) NULL',
        'receipt_text_hash' => 'CHAR(64) NULL',
        'receipt_text_preview' => 'VARCHAR(512) NULL',
        'receipt_duplicate_of_order_id' => 'VARCHAR(80) NULL',
        'receipt_duplicate_match_type' => 'VARCHAR(20) NULL',
        'receipt_duplicate_distance' => 'INT NULL',
        'receipt_duplicate_detected_at' => 'VARCHAR(200) NULL',
        'receipt_duplicate_override_by' => 'VARCHAR(64) NULL',
        'receipt_duplicate_override_at' => 'VARCHAR(200) NULL',
        'receipt_ocr_hash' => 'CHAR(64) NULL',
    ];

    foreach ($columns as $column => $type) {
        try {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS '
                . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $stmt->execute(['Payment_report', $column]);
            $exists = (int) $stmt->fetchColumn() > 0;
        } catch (Throwable $e) {
            error_log("[db:migration:receipt_duplicate_detection:Payment_report:$column] " . $e->getMessage());
            continue;
        }
        if (!$exists) {
            $run("Payment_report:$column", "ALTER TABLE Payment_report ADD `$column` $type");
        }
    }
};
