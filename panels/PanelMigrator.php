<?php

/**
 * panel_migrate engine: move one invoice's service from its current panel to
 * another configured panel through the ManagePanel layer only.
 *
 * Safety invariants (spec §6.4):
 *  - the source user is removed only after the DB switch succeeds (except the
 *    explicit same-server/same-URL paths),
 *  - the DB switch happens only after the target copy is verified,
 *  - cleanup deletes only users this attempt created (token-linked),
 *  - invoice updates are by id_invoice only, never by username.
 *
 * All SQL is SQLite/MySQL portable (PHP-bound timestamps, no LIMIT in UPDATE).
 */

function panelMigrateInboundsNonEmpty($inbounds): bool
{
    if (is_array($inbounds)) {
        return !empty($inbounds);
    }
    if (!is_string($inbounds)) {
        return false;
    }
    $trimmed = trim($inbounds);
    if ($trimmed === '' || $trimmed === '{}' || $trimmed === '[]' || strtolower($trimmed) === 'null') {
        return false;
    }
    $decoded = json_decode($trimmed, true);
    if (is_array($decoded)) {
        return !empty($decoded);
    }
    return true;
}

function panelMigratePairAllowed(array $srcPanel, array $tgtPanel): array
{
    $srcType = strtolower(trim((string) ($srcPanel['type'] ?? '')));
    $tgtType = strtolower(trim((string) ($tgtPanel['type'] ?? '')));

    if ($srcType === 'manualsale' || $tgtType === 'manualsale') {
        return [false, 'manualsale_blocked'];
    }

    $unsupported = ['wgdashboard', 'mikrotik', 'ibsng', 'mirza_agent'];
    if (in_array($srcType, $unsupported, true) || in_array($tgtType, $unsupported, true)) {
        return [false, 'unsupported_type'];
    }

    $known = ['marzban', 'marzneshin', 'x-ui_single', 'hiddify', 'rebecca', 'nexora', 'wg_mate'];
    if (!in_array($srcType, $known, true) || !in_array($tgtType, $known, true)) {
        return [false, 'unsupported_type'];
    }

    $tgtStatus = isset($tgtPanel['status']) ? trim((string) $tgtPanel['status']) : '';
    if ($tgtStatus !== '' && $tgtStatus !== 'active') {
        return [false, 'target_disabled'];
    }

    if ($srcType === $tgtType) {
        return [true, ''];
    }

    $family = ['marzban', 'marzneshin'];
    if (in_array($srcType, $family, true) && in_array($tgtType, $family, true)) {
        return [true, ''];
    }

    if (!panelMigrateInboundsNonEmpty($tgtPanel['inbounds'] ?? null)) {
        return [false, 'target_no_inbounds'];
    }

    return [true, ''];
}

function panelMigrateInvoiceEligible(array $invoice): array
{
    $eligible = ['active', 'sendedwarn', 'send_on_hold', 'end_of_time', 'end_of_volume', 'disabled', 'disablebyadmin'];
    $status = (string) ($invoice['Status'] ?? '');
    if (in_array($status, $eligible, true)) {
        return [true, ''];
    }
    return [false, 'status_blocked'];
}

class PanelMigrator
{
    /** @var ManagePanel */
    private $panel;
    /** @var PDO */
    private $pdo;
    /** @var callable|null */
    private $logger;
    /** @var callable|null */
    private $notifier;

    public function __construct(ManagePanel $panel, PDO $pdo, ?callable $logger = null, ?callable $notifier = null)
    {
        $this->panel = $panel;
        $this->pdo = $pdo;
        $this->logger = $logger;
        $this->notifier = $notifier;
    }

    private function log(string $message): void
    {
        if ($this->logger !== null) {
            try {
                ($this->logger)('mirza panel_migrate: ' . $message);
            } catch (Throwable $e) {
                error_log('mirza panel_migrate: ' . $message);
            }
            return;
        }
        error_log('mirza panel_migrate: ' . $message);
    }

    private function fetchInvoice($idInvoice): ?array
    {
        try {
            $stmt = $this->pdo->prepare("SELECT * FROM invoice WHERE id_invoice = ? LIMIT 1");
            $stmt->execute([(string) $idInvoice]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            $this->log('fetchInvoice failed for ' . (string) $idInvoice . ': ' . $e->getMessage());
            return null;
        }
    }

    private function fetchPanelByName($namePanel): ?array
    {
        try {
            $stmt = $this->pdo->prepare("SELECT * FROM marzban_panel WHERE name_panel = ? LIMIT 1");
            $stmt->execute([(string) $namePanel]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            $this->log('fetchPanelByName failed: ' . $e->getMessage());
            return null;
        }
    }

    private function fetchPanelByCode($codePanel): ?array
    {
        try {
            $stmt = $this->pdo->prepare("SELECT * FROM marzban_panel WHERE code_panel = ? LIMIT 1");
            $stmt->execute([(string) $codePanel]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            $this->log('fetchPanelByCode failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Target product row: same code_product at the target (or /all), else same
     * name_product, else null (caller falls back to the usertest code).
     */
    private function resolveTargetProductRow(array $invoice, array $tgtPanel): ?array
    {
        $tgtName = (string) ($tgtPanel['name_panel'] ?? '');
        try {
            $code = trim((string) ($invoice['code_product'] ?? ''));
            if ($code !== '') {
                $stmt = $this->pdo->prepare("SELECT * FROM product WHERE code_product = ? AND (Location = ? OR Location = '/all') LIMIT 1");
                $stmt->execute([$code, $tgtName]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    return $row;
                }
            }
            $name = trim((string) ($invoice['name_product'] ?? ''));
            if ($name !== '') {
                $stmt = $this->pdo->prepare("SELECT * FROM product WHERE name_product = ? AND (Location = ? OR Location = '/all') LIMIT 1");
                $stmt->execute([$name, $tgtName]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    return $row;
                }
            }
        } catch (Throwable $e) {
            $this->log('target product resolve failed: ' . $e->getMessage());
            return null;
        }
        return null;
    }

    private function resolveTargetProductCode(array $invoice, array $tgtPanel, ?array $productRow = null): string
    {
        if ($productRow === null) {
            $productRow = $this->resolveTargetProductRow($invoice, $tgtPanel);
        }
        $code = trim((string) ($productRow['code_product'] ?? ''));
        return $code !== '' ? $code : 'usertest';
    }

    private function pairNeedsInbounds(array $srcPanel, array $tgtPanel): bool
    {
        $srcType = strtolower(trim((string) ($srcPanel['type'] ?? '')));
        $tgtType = strtolower(trim((string) ($tgtPanel['type'] ?? '')));
        if ($srcType === $tgtType) {
            return false;
        }
        $family = ['marzban', 'marzneshin'];
        return !(in_array($srcType, $family, true) && in_array($tgtType, $family, true));
    }

    private function targetInboundsOk(array $srcPanel, array $tgtPanel): bool
    {
        if (!$this->pairNeedsInbounds($srcPanel, $tgtPanel)) {
            return true;
        }
        return panelMigrateInboundsNonEmpty($tgtPanel['inbounds'] ?? null);
    }

    private function remainingBytes($dataLimit, $usedTraffic): int
    {
        if ($dataLimit === null || !is_numeric($dataLimit) || (int) $dataLimit === 0) {
            return 0;
        }
        $used = is_numeric($usedTraffic) ? (int) $usedTraffic : 0;
        return max(0, (int) $dataLimit - $used);
    }

    /**
     * Read-only preview: no writes of any kind.
     *
     * @return array{ok:bool,reason:string,source_status:?string,username:?string,remaining_bytes:?int,expire:?int,target_product_code:?string,same_url_rebind:bool,same_url_diff_type:bool,target_inbounds_ok:bool}
     */
    public function preview($id_invoice, $targetCode): array
    {
        $out = [
            'ok' => false,
            'reason' => '',
            'source_status' => null,
            'username' => null,
            'remaining_bytes' => null,
            'expire' => null,
            'target_product_code' => null,
            'same_url_rebind' => false,
            'same_url_diff_type' => false,
            'target_inbounds_ok' => false,
        ];

        $invoice = $this->fetchInvoice($id_invoice);
        if ($invoice === null) {
            $out['reason'] = 'invoice_not_found';
            return $out;
        }
        $out['username'] = (string) ($invoice['username'] ?? '');

        $srcPanel = $this->fetchPanelByName($invoice['Service_location'] ?? '');
        $tgtPanel = $this->fetchPanelByCode($targetCode);

        if ($srcPanel !== null && $tgtPanel !== null) {
            $srcUrl = trim((string) ($srcPanel['url_panel'] ?? ''));
            $tgtUrl = trim((string) ($tgtPanel['url_panel'] ?? ''));
            if ($srcUrl !== '' && $srcUrl === $tgtUrl) {
                if ((string) ($srcPanel['type'] ?? '') === (string) ($tgtPanel['type'] ?? '')) {
                    $out['same_url_rebind'] = true;
                } else {
                    $out['same_url_diff_type'] = true;
                }
            }
        }

        if ($srcPanel === null || $tgtPanel === null) {
            $out['reason'] = 'incompatible_pair';
            return $out;
        }
        if ((string) ($srcPanel['code_panel'] ?? '') === (string) ($tgtPanel['code_panel'] ?? '') && (string) ($srcPanel['name_panel'] ?? '') === (string) ($tgtPanel['name_panel'] ?? '')) {
            $out['reason'] = 'incompatible_pair';
            $out['target_inbounds_ok'] = $this->targetInboundsOk($srcPanel, $tgtPanel);
            return $out;
        }

        $productRow = $this->resolveTargetProductRow($invoice, $tgtPanel);
        $out['target_product_code'] = $this->resolveTargetProductCode($invoice, $tgtPanel, $productRow);

        $tgtForPair = $tgtPanel;
        if ($productRow !== null && panelMigrateInboundsNonEmpty($productRow['inbounds'] ?? null)) {
            $tgtForPair['inbounds'] = $productRow['inbounds'];
        }
        $out['target_inbounds_ok'] = $this->targetInboundsOk($srcPanel, $tgtForPair);

        [$pairOk, $pairReason] = panelMigratePairAllowed($srcPanel, $tgtForPair);
        if (!$pairOk) {
            $out['reason'] = $pairReason;
            return $out;
        }

        [$eligible, $eligibilityReason] = panelMigrateInvoiceEligible($invoice);
        if (!$eligible) {
            $out['reason'] = $eligibilityReason;
            return $out;
        }

        $username = (string) ($invoice['username'] ?? '');
        if (strlen($username) < 3) {
            $out['reason'] = 'status_blocked';
            return $out;
        }

        $source = $this->panel->DataUser($srcPanel['name_panel'], $username);
        if (!is_array($source) || ($source['status'] ?? '') === 'Unsuccessful') {
            $out['reason'] = 'source_unreadable';
            return $out;
        }

        $sourceStatus = isset($source['status']) ? (string) $source['status'] : null;
        $out['source_status'] = $sourceStatus;
        $out['username'] = isset($source['username']) && (string) $source['username'] !== '' ? (string) $source['username'] : $username;
        $out['expire'] = is_numeric($source['expire'] ?? null) ? (int) $source['expire'] : 0;
        $out['remaining_bytes'] = $this->remainingBytes($source['data_limit'] ?? null, $source['used_traffic'] ?? null);

        if ($sourceStatus === 'on_hold') {
            $out['reason'] = 'on_hold_blocked';
            return $out;
        }

        $out['ok'] = true;
        $out['reason'] = '';
        return $out;
    }
}
