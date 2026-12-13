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
 * Stale-claim semantics (post-review fix R1), shared with
 * cronbot/autoextend.php and cronbot/cleanup_unused.php:
 *  - a claim is ACTIVE only while migrate_state is non-null AND
 *    migrate_claimed_at (a missing timestamp counts as long-expired) is
 *    within CLAIM_TTL (600s); the portable predicate everywhere is
 *    "migrate_state IS NULL OR migrate_claimed_at IS NULL
 *     OR migrate_claimed_at < (now - CLAIM_TTL)";
 *  - the claim UPDATE reclaims unclaimed rows and STALE claims (including
 *    legacy rows without a timestamp), so a worker killed by
 *    SIGKILL/PHP fatal unblocks the crons after CLAIM_TTL seconds instead of
 *    forever;
 *  - a live migration never lets its own claim expire: migrate() refreshes
 *    migrate_claimed_at (touchClaim) before every panel driver call, and
 *    each panel HTTP request is individually capped ($request_exec_timeout
 *    — CurlRequest defaults to 10s when unset, the wgmate driver to 30s;
 *    migratable drivers are unsupported_type for WGDashboard/mikrotik,
 *    whose transports use CURLOPT_TIMEOUT => 0). migrate() additionally
 *    caps $request_exec_timeout at 30s for its own driver calls where the
 *    driver's transport honors it, and re-checks the claim right after,
 *    so a hung call cannot outrun CLAIM_TTL silently; a second migrate()
 *    therefore cannot reclaim a claim it does not own mid-flight;
 *  - the crons skip an invoice only while the claim is fresh, and take the
 *    same claim atomically (same predicate) so two processors can never own
 *    the same invoice.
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

/**
 * Thrown when the migration claim is no longer owned by this worker (it was
 * reclaimed after CLAIM_TTL, e.g. by cleanup/autoextend during a hung driver
 * call). Aborts without further panel writes; it is caught separately from
 * generic errors so nothing is cleaned up under the new owner's claim.
 */
class PanelMigrateClaimLostException extends RuntimeException
{
}

class PanelMigrator
{
    /**
     * Claim TTL in seconds, shared with cronbot/autoextend.php and
     * cronbot/cleanup_unused.php (they reference PanelMigrator::CLAIM_TTL).
     * A claim older than this is reclaimable by anyone using the shared
     * stale-claim predicate.
     */
    public const CLAIM_TTL = 600;

    /**
     * Per-driver-call HTTP budget (ms) applied by migrate() via the
     * $request_exec_timeout global that every migratable driver's
     * transport reads (CurlRequest timeout, Marzban/marzneshin/hiddify/
     * wgmate CURLOPT_TIMEOUT_MS). 30s is wgmate's own default — the
     * slowest migratable transport — and is 1/20th of CLAIM_TTL, so a
     * hung driver call alone can never let the claim go stale; the
     * post-call claim re-check in migrate() is the backstop.
     */
    public const DRIVER_TIMEOUT_MS = 30000;

    /**
     * True while the row's migration claim is ACTIVE: migrate_state is set
     * AND the claim timestamp is younger than CLAIM_TTL. A missing timestamp
     * (legacy claim from pre-TTL code) counts as long-expired.
     *
     * The crons use this to decide when a claim no longer protects the
     * invoice. The SQL predicate that mirrors it (used by the engine claim
     * and by both crons; bare column comparisons so text-bound parameters
     * stay numeric on SQLite and MySQL alike) is:
     * "migrate_state IS NULL OR migrate_claimed_at IS NULL
     *  OR migrate_claimed_at < ?" with ? = now - self::CLAIM_TTL.
     */
    public static function claimIsActive(?array $invoice, int $now): bool
    {
        if (!is_array($invoice)) {
            return false;
        }
        if (empty($invoice['migrate_state'] ?? null)) {
            return false;
        }
        $claimedAt = $invoice['migrate_claimed_at'] ?? null;
        if (!is_numeric($claimedAt)) {
            return false;
        }
        return ($now - (int) $claimedAt) < self::CLAIM_TTL;
    }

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
        // A finite exhausted plan clamps to 1 byte, never 0: on every driver
        // data_limit 0 means unlimited, which would grant free traffic.
        return max(1, (int) $dataLimit - $used);
    }

    private function panelUrlKey($url): string
    {
        return rtrim(strtolower(trim((string) $url)), '/');
    }

    private function panelTypeKey($type): string
    {
        return strtolower(trim((string) $type));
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
            $srcUrl = $this->panelUrlKey($srcPanel['url_panel'] ?? '');
            $tgtUrl = $this->panelUrlKey($tgtPanel['url_panel'] ?? '');
            if ($srcUrl !== '' && $srcUrl === $tgtUrl) {
                if ($this->panelTypeKey($srcPanel['type'] ?? '') === $this->panelTypeKey($tgtPanel['type'] ?? '')) {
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

    private function buildAuditPayload(string $phase, array $ctx): array
    {
        $payload = [
            'phase' => $phase,
            'token' => $ctx['token'] ?? null,
            'actor' => $ctx['actor'] ?? null,
            'id_invoice' => $ctx['id_invoice'] ?? null,
            'id_user' => $ctx['id_user'] ?? null,
            'username' => $ctx['username'] ?? null,
            'from_panel' => $ctx['from_panel'] ?? null,
            'to_panel' => $ctx['to_panel'] ?? null,
            'source_status' => $ctx['source_status'] ?? null,
            'volume_limit_bytes' => $ctx['volume_limit_bytes'] ?? null,
            'used_traffic_bytes' => $ctx['used_traffic_bytes'] ?? null,
            'expire' => $ctx['expire'] ?? null,
            'target_product_code' => $ctx['target_product_code'] ?? null,
            'rebuilt_from_invoice' => (bool) ($ctx['rebuilt_from_invoice'] ?? false),
            'source_removed' => (bool) ($ctx['source_removed'] ?? false),
        ];
        if (!empty($ctx['batch_id'])) {
            $payload['batch'] = $ctx['batch_id'];
            $payload['batch_mode'] = true;
        }
        return $payload;
    }

    private function auditInsert(array $payload, array $invoice): int
    {
        try {
            // F1 (backend paranoid review): the audit row carries the terminal
            // status 'done' — a member of the CLEANUP_UNUSED_TERMINAL_OTHER_STATUSES
            // set in cronbot/cleanup_unused.php. The revalidation there counts
            // service_other rows whose status is NOT in that set as pending
            // payment bookkeeping, and a single such row exempts the invoice
            // from cleanup permanently. A non-terminal '' (the pre-fix value)
            // therefore made any service with even one migration attempt
            // un-cleanable forever; 'done' keeps the row invisible to that
            // check and purge-safe with the invoice. While an attempt is in
            // flight the shared claim guard (migrate_state / migrate_claimed_at)
            // protects the invoice, so the status column only expresses "the
            // bookkeeping of this row is settled"; the actual phase lives in
            // the `value` JSON (auditUpdate keeps the status as written here).
            $stmt = $this->pdo->prepare(
                "INSERT INTO service_other (id_user, username, value, type, time, price, status, id_payment) VALUES (?, ?, ?, 'panel_migrate', ?, '0', 'done', ?)"
            );
            $stmt->execute([
                (string) ($invoice['id_user'] ?? ''),
                (string) ($invoice['username'] ?? ''),
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                date('Y/m/d H:i:s'),
                (string) ($invoice['id_payment'] ?? ''),
            ]);
            return (int) $this->pdo->lastInsertId();
        } catch (Throwable $e) {
            $this->log('audit insert failed: ' . $e->getMessage());
            return 0;
        }
    }

    private function auditUpdate(int $auditId, array $payload): void
    {
        if ($auditId <= 0) {
            return;
        }
        try {
            $stmt = $this->pdo->prepare("UPDATE service_other SET value = ? WHERE id = ?");
            $stmt->execute([json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $auditId]);
        } catch (Throwable $e) {
            $this->log('audit update failed: ' . $e->getMessage());
        }
    }

    private function findTokenAuditExists(string $token, string $idInvoice, string $username = ''): bool
    {
        try {
            if ($username !== '') {
                $stmt = $this->pdo->prepare("SELECT value FROM service_other WHERE type = 'panel_migrate' AND username = ? ORDER BY id DESC LIMIT 50");
                $stmt->execute([$username]);
            } else {
                $stmt = $this->pdo->prepare("SELECT value FROM service_other WHERE type = 'panel_migrate' ORDER BY id DESC LIMIT 50");
                $stmt->execute();
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $data = json_decode((string) ($row['value'] ?? ''), true);
                if (is_array($data) && (string) ($data['token'] ?? '') === $token && (string) ($data['id_invoice'] ?? '') === $idInvoice) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            $this->log('token audit lookup failed: ' . $e->getMessage());
        }
        return false;
    }

    private function createSucceeded($result): bool
    {
        if (!is_array($result)) {
            return false;
        }
        $status = $result['status'] ?? null;
        if ($status === 'Unsuccessful' || $status === false) {
            return false;
        }
        if ($status === 'successful' || $status === true || $status === 'success') {
            return true;
        }
        return !empty($result['username']);
    }

    private function removeSucceeded($result): bool
    {
        if (!is_array($result)) {
            return false;
        }
        $status = $result['status'] ?? false;
        if (is_bool($status)) {
            return $status;
        }
        $normalized = strtolower(trim((string) $status));
        return $normalized !== '' && !in_array($normalized, ['unsuccessful', 'false', '0', 'error', 'failed'], true);
    }

    private function verifyTargetUser($verify, string $username, int $expectedExpire, int $expectedRemaining): bool
    {
        if (!is_array($verify) || ($verify['status'] ?? '') === 'Unsuccessful' || ($verify['status'] ?? '') === '') {
            return false;
        }
        if (isset($verify['username']) && (string) $verify['username'] !== '' && (string) $verify['username'] !== $username) {
            return false;
        }
        $verifyExpire = $verify['expire'] ?? null;
        if ($expectedExpire === 0) {
            if (!(($verifyExpire === null || $verifyExpire === '' || (is_numeric($verifyExpire) && (int) $verifyExpire === 0)))) {
                return false;
            }
        } elseif (!is_numeric($verifyExpire) || abs((int) $verifyExpire - $expectedExpire) > 2) {
            return false;
        }
        $verifyLimit = $verify['data_limit'] ?? null;
        if ($expectedRemaining === 0) {
            if (!(($verifyLimit === null || $verifyLimit === '' || (is_numeric($verifyLimit) && (int) $verifyLimit === 0)))) {
                return false;
            }
        } elseif (!is_numeric($verifyLimit)) {
            return false;
        } else {
            // R2 — documented quantization band: panels round the requested
            // byte limit to their own granularity (commonly MiB or whole-GB
            // steps), so the created user's limit may differ slightly from
            // what was requested. Accept a symmetric band of
            // ±max(10% of expected, 1 MiB floor) around $expectedRemaining;
            // outside it the target copy is not the user we asked for and is
            // cleaned up by the caller. Pinned by regression R2-* tests.
            $verifyLimitInt = (int) $verifyLimit;
            $band = max((int) round($expectedRemaining * 0.10), 1048576);
            // F2 (backend paranoid review) — band-floor guard: on every driver
            // a data_limit of 0 means UNLIMITED. While the expected remaining
            // is at or below the 1 MiB floor the band reaches down to 0, so a
            // target that quantized the tiny requested limit to 0 would pass
            // verification and grant the migrated user free traffic on a
            // nearly-exhausted plan. In that region a non-positive target
            // limit is rejected; a POSITIVE quantized limit (e.g. rounded up
            // to 1 MiB) still passes the band below. Pinned by BP-F2 tests.
            if ($verifyLimitInt <= 0 && $expectedRemaining <= 1048576) {
                return false;
            }
            if ($verifyLimitInt < $expectedRemaining - $band || $verifyLimitInt > $expectedRemaining + $band) {
                return false;
            }
        }
        return true;
    }

    private function releaseClaim(string $idInvoice, string $token): void
    {
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE invoice SET migrate_state = NULL, migrate_token = NULL, migrate_claimed_at = NULL WHERE id_invoice = ? AND migrate_token = ?"
            );
            $stmt->execute([$idInvoice, $token]);
        } catch (Throwable $e) {
            $this->log('claim release failed for invoice ' . $idInvoice . ': ' . $e->getMessage());
        }
    }

    /**
     * Refresh our own claim before a long step (R1 keep-alive). The claim of a
     * live migration must stay fresh across every panel driver call, so a
     * competing migrate() can never reclaim it mid-flight; a dead worker
     * simply stops touching and its claim expires after CLAIM_TTL.
     *
     * Worst-case overrun is bounded by the post-call re-check in migrate():
     * if a single driver call itself ran past CLAIM_TTL (e.g. a transport
     * that ignores $request_exec_timeout), ensureClaimHeld() fails and the
     * migration aborts instead of writing under a reclaimed claim.
     *
     * @return bool false when this token no longer owns the row (the row
     *              was reclaimed) or the read failed
     */
    public function ensureClaimHeld(string $idInvoice, string $token): bool
    {
        try {
            // A plain SELECT (not a no-op UPDATE): rowCount() on an UPDATE
            // that writes an unchanged value is 0 on MySQL, which would look
            // like a lost claim inside the same second.
            $stmt = $this->pdo->prepare(
                "SELECT migrate_token FROM invoice WHERE id_invoice = ?"
            );
            $stmt->execute([$idInvoice]);
            $owner = $stmt->fetchColumn();
            return is_string($owner) && hash_equals($owner, $token) && $owner !== '';
        } catch (Throwable $e) {
            $this->log('post-call claim re-check failed for invoice ' . $idInvoice . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Post-call guard: abort the migration when another worker reclaimed the
     * claim while a panel driver call was in flight. Nothing is cleaned up
     * here on purpose — the new owner may already be operating on the same
     * username/target, so deleting anything would race it.
     */
    private function assertClaimHeld(string $idInvoice, string $token): void
    {
        if (!$this->ensureClaimHeld($idInvoice, $token)) {
            throw new PanelMigrateClaimLostException('migration claim lost for invoice ' . $idInvoice);
        }
    }
    private function touchClaim(string $idInvoice, string $token): void
    {
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE invoice SET migrate_claimed_at = ? WHERE id_invoice = ? AND migrate_token = ?"
            );
            $stmt->execute([time(), $idInvoice, $token]);
        } catch (Throwable $e) {
            $this->log('claim touch failed for invoice ' . $idInvoice . ': ' . $e->getMessage());
        }
    }

    private function bustCaches(string $srcName, string $tgtName, string $username): void
    {
        if (function_exists('clearSelectCache')) {
            clearSelectCache('invoice');
        }
        if (function_exists('bustPanelDataCache')) {
            bustPanelDataCache($srcName, $username);
            bustPanelDataCache($tgtName, $username);
        }
    }

    /**
     * DB switch by id_invoice + our token only.
     *
     * R3 — why uuid / user_info are nulled on switch (reader analysis, 2026-12-09):
     * both columns snapshot the SOURCE panel's user, and no supported flow reads
     * them for a migrated invoice:
     *  - invoice.uuid (Marzban/Hiddify proxy settings + the "inbounds already
     *    deactivated" marker read in panels/Drivers/Marzban.php
     *    extendService/extraVolume/extraTime and cronbot/NoticationsService.php
     *    active_inbound_expire): the target user is created WITHOUT proxy
     *    settings, so keeping the source's uuid would re-inject source-panel
     *    proxy config into the target user on the next extend/extra, and would
     *    mark the new service as already-inbound-deactivated. Nulling is
     *    required, not optional.
     *  - invoice.user_info (WGDashboard public_key snapshot read only in
     *    panels/Api/WGDashboard.php): wgdashboard pairs are never migratable
     *    (unsupported_type), so a migrated invoice can never point at a
     *    WGDashboard panel and that reader is unreachable for it.
     */
    private function switchInvoiceToPanel(string $targetName, string $idInvoice, string $token): int
    {
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE invoice SET Service_location = ?, uuid = NULL, user_info = NULL, migrate_state = NULL, migrate_claimed_at = NULL WHERE id_invoice = ? AND migrate_token = ?"
            );
            $stmt->execute([$targetName, $idInvoice, $token]);
            return (int) $stmt->rowCount();
        } catch (Throwable $e) {
            $this->log('invoice switch failed for invoice ' . $idInvoice . ': ' . $e->getMessage());
            return 0;
        }
    }

    private function cleanupTargetUser(string $targetName, string $username, string $idInvoice): void
    {
        try {
            $this->panel->RemoveUser($targetName, $username);
        } catch (Throwable $e) {
            $this->log('target cleanup failed for invoice ' . $idInvoice . ': ' . $e->getMessage());
        }
    }

    private function notify(array $payload): void
    {
        if ($this->notifier === null) {
            return;
        }
        try {
            ($this->notifier)($payload);
        } catch (Throwable $e) {
            $this->log('customer notification failed (migration unaffected): ' . $e->getMessage());
        }
    }

    private function rebuiltLimitBytes(array $invoice): int
    {
        $volume = trim((string) ($invoice['Volume'] ?? ''));
        if (!is_numeric($volume) || (float) $volume <= 0) {
            return 0;
        }
        return (int) round((float) $volume * pow(1024, 3));
    }

    private function rebuiltExpire(array $invoice, int $now): int
    {
        $sell = $invoice['time_sell'] ?? null;
        $days = $invoice['Service_time'] ?? null;
        if (is_numeric($days) && (float) $days <= 0) {
            return 0;
        }
        if (!is_numeric($sell) || !is_numeric($days)) {
            return $now;
        }
        return max($now, (int) $sell + (int) round((float) $days * 86400));
    }

    /**
     * Read-only bulk preview over every service on a source panel. Zero writes:
     * eligibility, pair compatibility, a fresh source read, and a target
     * duplicate pre-check (only when the source is readable) per invoice.
     *
     * @return array{eligible:int,blocked_incompatible:int,blocked_status:int,source_unreachable:int,duplicate_on_target:int,items:array<int,array{id_invoice:string,username:string,reason:string}>}
     */
    public function bulkDryRun(string $fromCodePanel, string $toCodePanel, bool $rebuildFromInvoice = false): array
    {
        $out = [
            'eligible' => 0, 'blocked_incompatible' => 0, 'blocked_status' => 0,
            'source_unreachable' => 0, 'duplicate_on_target' => 0, 'items' => [],
        ];

        $srcPanel = $this->fetchPanelByCode($fromCodePanel);
        $tgtPanel = $this->fetchPanelByCode($toCodePanel);
        if ($srcPanel === null || $tgtPanel === null) {
            return $out;
        }

        try {
            $stmt = $this->pdo->prepare("SELECT * FROM invoice WHERE Service_location = ? ORDER BY time_sell ASC, id_invoice ASC");
            $stmt->execute([(string) ($srcPanel['name_panel'] ?? '')]);
            $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $this->log('bulkDryRun invoice load failed: ' . $e->getMessage());
            return $out;
        }
        if (!is_array($invoices)) {
            return $out;
        }

        $srcUrl = $this->panelUrlKey($srcPanel['url_panel'] ?? '');
        $tgtUrl = $this->panelUrlKey($tgtPanel['url_panel'] ?? '');
        $isRebind = $srcUrl !== '' && $srcUrl === $tgtUrl
            && $this->panelTypeKey($srcPanel['type'] ?? '') === $this->panelTypeKey($tgtPanel['type'] ?? '');

        foreach ($invoices as $invoice) {
            $idInvoice = (string) ($invoice['id_invoice'] ?? '');
            $username = (string) ($invoice['username'] ?? '');
            $item = ['id_invoice' => $idInvoice, 'username' => $username, 'reason' => ''];

            [$eligible, $eligibilityReason] = panelMigrateInvoiceEligible($invoice);
            if (!$eligible || strlen($username) < 3) {
                $out['blocked_status']++;
                $item['reason'] = $eligibilityReason !== '' ? $eligibilityReason : 'status_blocked';
                $out['items'][] = $item;
                continue;
            }

            $productRow = $this->resolveTargetProductRow($invoice, $tgtPanel);
            $tgtForPair = $tgtPanel;
            if ($productRow !== null && panelMigrateInboundsNonEmpty($productRow['inbounds'] ?? null)) {
                $tgtForPair['inbounds'] = $productRow['inbounds'];
            }
            [$pairOk, $pairReason] = panelMigratePairAllowed($srcPanel, $tgtForPair);
            if (!$pairOk) {
                $out['blocked_incompatible']++;
                $item['reason'] = $pairReason;
                $out['items'][] = $item;
                continue;
            }

            $readPanelName = $isRebind ? (string) ($tgtPanel['name_panel'] ?? '') : (string) ($srcPanel['name_panel'] ?? '');
            $source = $this->panel->DataUser($readPanelName, $username);
            if (!is_array($source) || ($source['status'] ?? '') === 'Unsuccessful') {
                if ($rebuildFromInvoice && !$isRebind) {
                    $out['eligible']++;
                    $item['reason'] = 'rebuild_from_invoice';
                } else {
                    $out['source_unreachable']++;
                    $item['reason'] = 'source_unreadable';
                }
                $out['items'][] = $item;
                continue;
            }

            if (($source['status'] ?? '') === 'on_hold') {
                $out['blocked_status']++;
                $item['reason'] = 'on_hold_blocked';
                $out['items'][] = $item;
                continue;
            }

            if (!$isRebind) {
                $existing = $this->panel->DataUser($tgtPanel['name_panel'], $username);
                if (is_array($existing) && ($existing['status'] ?? '') !== 'Unsuccessful' && ($existing['status'] ?? '') !== '') {
                    $out['duplicate_on_target']++;
                    $item['reason'] = 'duplicate_on_target';
                    $out['items'][] = $item;
                    continue;
                }
            }

            $out['eligible']++;
            $out['items'][] = $item;
        }

        return $out;
    }

    /**
     * @return array{ok:bool,phase:string,reason:string,msg:string,subscription_url:?string,configs:array,remaining_bytes:?int,expire:?int}
     */
    public function migrate($id_invoice, $targetCode, $actor, $token, array $options = []): array
    {
        $idInvoice = (string) $id_invoice;
        $token = trim((string) $token);
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
        }
        $result = [
            'ok' => false, 'phase' => '', 'reason' => '', 'msg' => '',
            'subscription_url' => null, 'configs' => [], 'remaining_bytes' => null, 'expire' => null,
            'source_removed' => false,
        ];

        $invoice = $this->fetchInvoice($idInvoice);
        if ($invoice === null) {
            $result['phase'] = 'blocked_ineligible';
            $result['reason'] = 'invoice_not_found';
            return $result;
        }
        $username = (string) ($invoice['username'] ?? '');

        [$eligible, $eligibilityReason] = panelMigrateInvoiceEligible($invoice);
        if (!$eligible) {
            $result['phase'] = 'blocked_ineligible';
            $result['reason'] = $eligibilityReason;
            return $result;
        }
        if (strlen($username) < 3) {
            $result['phase'] = 'blocked_ineligible';
            $result['reason'] = 'status_blocked';
            $result['msg'] = 'Username must be at least 3 characters long.';
            return $result;
        }

        $srcPanel = $this->fetchPanelByName($invoice['Service_location'] ?? '');
        $tgtPanel = $this->fetchPanelByCode($targetCode);
        if ($srcPanel === null || $tgtPanel === null) {
            $result['phase'] = 'blocked_incompatible';
            $result['reason'] = 'incompatible_pair';
            return $result;
        }
        if ((string) ($srcPanel['code_panel'] ?? '') === (string) ($tgtPanel['code_panel'] ?? '') && (string) ($srcPanel['name_panel'] ?? '') === (string) ($tgtPanel['name_panel'] ?? '')) {
            $result['phase'] = 'blocked_incompatible';
            $result['reason'] = 'incompatible_pair';
            return $result;
        }

        $productRow = $this->resolveTargetProductRow($invoice, $tgtPanel);
        $targetProductCode = $this->resolveTargetProductCode($invoice, $tgtPanel, $productRow);
        $tgtForPair = $tgtPanel;
        if ($productRow !== null && panelMigrateInboundsNonEmpty($productRow['inbounds'] ?? null)) {
            $tgtForPair['inbounds'] = $productRow['inbounds'];
        }
        [$pairOk, $pairReason] = panelMigratePairAllowed($srcPanel, $tgtForPair);
        if (!$pairOk) {
            $result['phase'] = 'blocked_incompatible';
            $result['reason'] = $pairReason;
            return $result;
        }

        // Step 0: atomic claim (mutex). 0 rows = someone else holds a FRESH
        // claim. COALESCE makes a legacy claim without a timestamp stale, so
        // it is reclaimable instead of permanently in_progress.
        $now = time();
        try {
            $claimStmt = $this->pdo->prepare(
                "UPDATE invoice SET migrate_state = 'migrating', migrate_token = ?, migrate_target = ?, migrate_claimed_at = ?, time_cron = ? WHERE id_invoice = ? AND (migrate_state IS NULL OR migrate_claimed_at IS NULL OR migrate_claimed_at < ?)"
            );
            $claimStmt->execute([$token, (string) ($tgtPanel['name_panel'] ?? ''), $now, $now, $idInvoice, $now - self::CLAIM_TTL]);
        } catch (Throwable $e) {
            $this->log('claim failed for invoice ' . $idInvoice . ': ' . $e->getMessage());
            $result['phase'] = 'blocked_ineligible';
            $result['reason'] = 'store_error';
            $result['msg'] = $e->getMessage();
            return $result;
        }
        try {
            $claimedRows = $claimStmt->rowCount();
        } catch (Throwable $e) {
            $claimedRows = 0;
        }
        if ($claimedRows !== 1) {
            $result['phase'] = 'blocked_ineligible';
            $result['reason'] = 'in_progress';
            $result['msg'] = 'Migration already in progress.';
            return $result;
        }

        // Bound every driver HTTP call below CLAIM_TTL: the migratable
        // drivers read the $request_exec_timeout global for their
        // per-request cap. Cap it at DRIVER_TIMEOUT_MS (preserving a
        // shorter operator setting) and restore it when migrate()
        // returns — including on the early returns inside the try block,
        // which flow through the finally below.
        $prevRequestTimeout = $GLOBALS['request_exec_timeout'] ?? null;
        $cappedTimeout = is_numeric($prevRequestTimeout) && (int) $prevRequestTimeout > 0
            ? min((int) $prevRequestTimeout, self::DRIVER_TIMEOUT_MS)
            : self::DRIVER_TIMEOUT_MS;
        $GLOBALS['request_exec_timeout'] = $cappedTimeout;

        $auditId = 0;
        $createdByUs = false;
        $switched = false;
        $ctx = [
            'token' => $token,
            'actor' => is_scalar($actor) ? (string) $actor : '',
            'id_invoice' => $idInvoice,
            'id_user' => $invoice['id_user'] ?? null,
            'username' => $username,
            'from_panel' => (string) ($srcPanel['name_panel'] ?? ''),
            'to_panel' => (string) ($tgtPanel['name_panel'] ?? ''),
            'source_status' => null,
            'volume_limit_bytes' => null,
            'used_traffic_bytes' => null,
            'expire' => null,
            'target_product_code' => $targetProductCode,
            'rebuilt_from_invoice' => !empty($options['rebuild_from_invoice']),
            'source_removed' => false,
            'batch_id' => isset($options['batch_id']) && is_string($options['batch_id']) ? $options['batch_id'] : null,
        ];

        try {
            try {
                $freshInvoice = $this->fetchInvoice($idInvoice);
                if ($freshInvoice !== null) {
                    $invoice = $freshInvoice;
                    $ctx['id_user'] = $invoice['id_user'] ?? $ctx['id_user'];
                    // Post-claim re-validation: the row, panel pointer, and
                    // username must still match what was checked pre-claim.
                    [$reEligible, $reReason] = panelMigrateInvoiceEligible($invoice);
                    if (!$reEligible || (string) ($invoice['username'] ?? '') !== $username) {
                        $result['phase'] = 'blocked_ineligible';
                        $result['reason'] = $reEligible ? 'status_blocked' : $reReason;
                        return $result;
                    }
                    $freshSrcPanel = $this->fetchPanelByName($invoice['Service_location'] ?? '');
                    if ($freshSrcPanel === null || (string) ($freshSrcPanel['name_panel'] ?? '') !== (string) ($srcPanel['name_panel'] ?? '')) {
                        $result['phase'] = 'blocked_incompatible';
                        $result['reason'] = 'incompatible_pair';
                        return $result;
                    }
                    $srcPanel = $freshSrcPanel;
                }

                // Resume linkage must be captured before our own audit row exists.
                $resumeAuditExists = $this->findTokenAuditExists($token, $idInvoice, $username);

                // Step 2: audit row first, before any panel write.
                $auditId = $this->auditInsert($this->buildAuditPayload('started', $ctx), $invoice);

                // Same-URL special cases (spec §6.3): identical URL+type shares
                // one username namespace, so it is rebind-only; same URL with a
                // different type needs the explicit same-server confirmation.
                $srcUrl = $this->panelUrlKey($srcPanel['url_panel'] ?? '');
                $tgtUrl = $this->panelUrlKey($tgtPanel['url_panel'] ?? '');
                $sameUrlRebind = $srcUrl !== '' && $srcUrl === $tgtUrl
                    && $this->panelTypeKey($srcPanel['type'] ?? '') === $this->panelTypeKey($tgtPanel['type'] ?? '');
                $sameUrlDiffType = $srcUrl !== '' && $srcUrl === $tgtUrl && !$sameUrlRebind;
                $sameServerConfirmed = !empty($options['same_server_confirmed']);

                if ($sameUrlDiffType && !$sameServerConfirmed) {
                    $result['phase'] = 'blocked_incompatible';
                    $result['reason'] = 'same_server_requires_confirm';
                    $this->auditUpdate($auditId, $this->buildAuditPayload('blocked_incompatible', $ctx));
                    return $result;
                }

                if ($sameUrlRebind) {
                    $this->touchClaim($idInvoice, $token);
                    $rebindUser = $this->panel->DataUser($tgtPanel['name_panel'], $username);
                    $this->assertClaimHeld($idInvoice, $token);
                    if (!is_array($rebindUser) || ($rebindUser['status'] ?? '') === 'Unsuccessful') {
                        $result['phase'] = 'source_unreadable';
                        $result['reason'] = 'source_unreadable';
                        $this->auditUpdate($auditId, $this->buildAuditPayload('source_unreadable', $ctx));
                        $this->log('invoice ' . $idInvoice . ' rebind aborted: user unreadable on target');
                        return $result;
                    }
                    $rebindStatus = isset($rebindUser['status']) ? (string) $rebindUser['status'] : null;
                    $ctx['source_status'] = $rebindStatus;
                    $ctx['volume_limit_bytes'] = is_numeric($rebindUser['data_limit'] ?? null) ? (int) $rebindUser['data_limit'] : null;
                    $ctx['used_traffic_bytes'] = is_numeric($rebindUser['used_traffic'] ?? null) ? (int) $rebindUser['used_traffic'] : null;
                    $rebindExpire = is_numeric($rebindUser['expire'] ?? null) ? (int) $rebindUser['expire'] : 0;
                    $ctx['expire'] = $rebindExpire;
                    $rebindRemaining = $this->remainingBytes($rebindUser['data_limit'] ?? null, $rebindUser['used_traffic'] ?? null);
                    $result['remaining_bytes'] = $rebindRemaining;
                    $result['expire'] = $rebindExpire;
                    if ($rebindStatus === 'on_hold') {
                        $result['phase'] = 'blocked_ineligible';
                        $result['reason'] = 'on_hold_blocked';
                        $this->auditUpdate($auditId, $this->buildAuditPayload('blocked_ineligible', $ctx));
                        return $result;
                    }
                    if ($this->switchInvoiceToPanel((string) ($tgtPanel['name_panel'] ?? ''), $idInvoice, $token) !== 1) {
                        $result['phase'] = 'verify_failed_cleaned';
                        $result['reason'] = 'switch_failed';
                        $this->auditUpdate($auditId, $this->buildAuditPayload('verify_failed_cleaned', $ctx));
                        return $result;
                    }
                    $switched = true;
                    $this->bustCaches((string) ($srcPanel['name_panel'] ?? ''), (string) ($tgtPanel['name_panel'] ?? ''), $username);
                    $rebindSub = (string) ($rebindUser['subscription_url'] ?? '');
                    $rebindConfigs = is_array($rebindUser['configs'] ?? null) ? $rebindUser['configs'] : [];
                    $result['subscription_url'] = $rebindSub !== '' ? $rebindSub : null;
                    $result['configs'] = $rebindConfigs;
                    $this->auditUpdate($auditId, $this->buildAuditPayload('done', $ctx));
                    $this->notify([
                        'id_invoice' => $idInvoice,
                        'id_user' => $invoice['id_user'] ?? null,
                        'username' => $username,
                        'subscription_url' => $result['subscription_url'],
                        'configs' => $rebindConfigs,
                        'remaining_bytes' => $rebindRemaining,
                        'expire' => $rebindExpire,
                        'from_panel' => (string) ($srcPanel['name_panel'] ?? ''),
                        'to_panel' => (string) ($tgtPanel['name_panel'] ?? ''),
                        'phase' => 'done',
                        'source_status' => $rebindStatus,
                    ]);
                    $result['ok'] = true;
                    $result['phase'] = 'done';
                    $result['reason'] = '';
                    return $result;
                }

                // Step 3: fresh source read (never the cached variant).
                $this->touchClaim($idInvoice, $token);
                $source = $this->panel->DataUser($srcPanel['name_panel'], $username);
                $this->assertClaimHeld($idInvoice, $token);
                $sourceUnreadable = !is_array($source) || ($source['status'] ?? '') === 'Unsuccessful';
                if ($sourceUnreadable && !empty($options['rebuild_from_invoice'])) {
                    // Bulk-only dead-source rebuild (spec §6.6): synthesize the
                    // target spec from the invoice row; used traffic is unknown.
                    $sourceStatus = null;
                    $expire = $this->rebuiltExpire($invoice, $now);
                    $remaining = $this->rebuiltLimitBytes($invoice);
                    $ctx['source_status'] = null;
                    $ctx['volume_limit_bytes'] = $remaining;
                    $ctx['used_traffic_bytes'] = null;
                    $ctx['expire'] = $expire;
                    $result['remaining_bytes'] = $remaining;
                    $result['expire'] = $expire;
                } else {
                    if ($sourceUnreadable) {
                        $result['phase'] = 'source_unreadable';
                        $result['reason'] = 'source_unreadable';
                        $result['msg'] = is_array($source) ? (string) ($source['msg'] ?? '') : 'source unreadable';
                        $this->auditUpdate($auditId, $this->buildAuditPayload('source_unreadable', $ctx));
                        $this->log('invoice ' . $idInvoice . ' aborted: source unreadable');
                        return $result;
                    }
                    $sourceStatus = isset($source['status']) ? (string) $source['status'] : null;
                    $ctx['source_status'] = $sourceStatus;
                    $ctx['volume_limit_bytes'] = is_numeric($source['data_limit'] ?? null) ? (int) $source['data_limit'] : null;
                    $ctx['used_traffic_bytes'] = is_numeric($source['used_traffic'] ?? null) ? (int) $source['used_traffic'] : null;
                    $expire = is_numeric($source['expire'] ?? null) ? (int) $source['expire'] : 0;
                    $ctx['expire'] = $expire;
                    $remaining = $this->remainingBytes($source['data_limit'] ?? null, $source['used_traffic'] ?? null);
                    $result['remaining_bytes'] = $remaining;
                    $result['expire'] = $expire;
                }

                if ($sourceStatus === 'on_hold') {
                    $result['phase'] = 'blocked_ineligible';
                    $result['reason'] = 'on_hold_blocked';
                    $this->auditUpdate($auditId, $this->buildAuditPayload('blocked_ineligible', $ctx));
                    return $result;
                }

                // Same-URL different-type (confirmed): the username namespace is
                // shared, so the source must be removed before creating on the
                // target. The audit snapshot above is the rebuild recipe.
                $sourceAlreadyRemoved = false;
                if ($sameUrlDiffType && $sameServerConfirmed) {
                    $this->touchClaim($idInvoice, $token);
                    $removeFirst = $this->panel->RemoveUser($srcPanel['name_panel'], $username);
                    $this->assertClaimHeld($idInvoice, $token);
                    if (!$this->removeSucceeded($removeFirst)) {
                        // R4 — idempotent removal: a retry of a batch that already
                        // removed the source user (then failed at create/verify)
                        // meets "user not found" here. Confirm the source is
                        // actually GONE with a re-read and proceed instead of
                        // failing the retry forever; a still-present source
                        // (genuine removal failure) keeps the original error.
                        // If the panel is down the re-read is also Unsuccessful,
                        // in which case the create below fails too — no harm.
                        $this->touchClaim($idInvoice, $token);
                        $recheck = $this->panel->DataUser($srcPanel['name_panel'], $username);
                        if (is_array($recheck) && ($recheck['status'] ?? '') !== 'Unsuccessful') {
                            $result['phase'] = 'create_failed';
                            $result['reason'] = 'source_remove_failed';
                            $result['msg'] = is_array($removeFirst) ? (string) ($removeFirst['msg'] ?? 'source removal failed') : 'source removal failed';
                            $this->auditUpdate($auditId, $this->buildAuditPayload('create_failed', $ctx));
                            return $result;
                        }
                    }
                    $sourceAlreadyRemoved = true;
                    $ctx['source_removed'] = true;
                    $result['source_removed'] = true;
                }

                // Step 4: duplicate check on target (skipped after remove-first).
                $existingFound = false;
                if (!$sourceAlreadyRemoved) {
                    $this->touchClaim($idInvoice, $token);
                    $existing = $this->panel->DataUser($tgtPanel['name_panel'], $username);
                    $this->assertClaimHeld($idInvoice, $token);
                    $existingFound = is_array($existing) && ($existing['status'] ?? '') !== 'Unsuccessful' && ($existing['status'] ?? '') !== '';
                    if ($existingFound) {
                        $isResume = $resumeAuditExists
                            && $this->verifyTargetUser($existing, $username, $expire, $remaining);
                        if (!$isResume) {
                            $result['phase'] = 'duplicate_on_target';
                            $result['reason'] = 'duplicate_on_target';
                            $this->auditUpdate($auditId, $this->buildAuditPayload('duplicate_on_target', $ctx));
                            return $result;
                        }
                        $createdByUs = true;
                    }
                }
                if (!$existingFound) {
                    // Step 5: create on target with the remaining traffic.
                    $this->touchClaim($idInvoice, $token);
                    $create = $this->panel->createUser($tgtPanel['name_panel'], $targetProductCode, $username, [
                        'expire' => $expire,
                        'data_limit' => $remaining,
                        'from_id' => (string) ($invoice['id_user'] ?? ''),
                        'username' => $username,
                        'type' => 'panel_migrate',
                    ]);
                    $this->assertClaimHeld($idInvoice, $token);
                    if (!$this->createSucceeded($create)) {
                        $result['phase'] = 'create_failed';
                        $result['reason'] = 'create_failed';
                        $result['msg'] = is_array($create) ? (string) ($create['msg'] ?? 'create failed') : 'create failed';
                        $this->auditUpdate($auditId, $this->buildAuditPayload('create_failed', $ctx));
                        return $result;
                    }
                    $createdByUs = true;
                }

                // Step 6: verify the target copy before any DB change.
                $this->touchClaim($idInvoice, $token);
                $verify = $this->panel->DataUser($tgtPanel['name_panel'], $username);
                $this->assertClaimHeld($idInvoice, $token);
                if (!$this->verifyTargetUser($verify, $username, $expire, $remaining)) {
                    if ($createdByUs) {
                        $this->touchClaim($idInvoice, $token);
                        try {
                            $this->panel->RemoveUser($tgtPanel['name_panel'], $username);
                        } catch (Throwable $e) {
                            $this->log('target cleanup failed for invoice ' . $idInvoice . ': ' . $e->getMessage());
                        }
                    }
                    $result['phase'] = 'verify_failed_cleaned';
                    $result['reason'] = 'verify_failed';
                    $this->auditUpdate($auditId, $this->buildAuditPayload('verify_failed_cleaned', $ctx));
                    return $result;
                }
                $subscriptionUrl = (string) ($verify['subscription_url'] ?? '');
                $configs = is_array($verify['configs'] ?? null) ? $verify['configs'] : [];
                if ($subscriptionUrl === '' && isset($create) && is_array($create)) {
                    $subscriptionUrl = (string) ($create['subscription_url'] ?? '');
                    if (empty($configs) && is_array($create['configs'] ?? null)) {
                        $configs = $create['configs'];
                    }
                }
                $result['subscription_url'] = $subscriptionUrl !== '' ? $subscriptionUrl : null;
                $result['configs'] = $configs;

                // Step 7: a disabled source must land disabled. Change_status
                // toggles, so read first, flip at most once, and re-read verify.
                // limited/expired sources are never force-enabled.
                if ($sourceStatus === 'disabled') {
                    $targetStatusNow = (string) ($verify['status'] ?? '');
                    if ($targetStatusNow === 'active') {
                        $this->touchClaim($idInvoice, $token);
                        $this->panel->Change_status($username, $tgtPanel['name_panel']);
                        $this->assertClaimHeld($idInvoice, $token);
                        $this->touchClaim($idInvoice, $token);
                        $afterToggle = $this->panel->DataUser($tgtPanel['name_panel'], $username);
                        $targetStatusNow = is_array($afterToggle) ? (string) ($afterToggle['status'] ?? '') : '';
                    }
                    if ($targetStatusNow !== 'disabled') {
                        if ($createdByUs) {
                            $this->touchClaim($idInvoice, $token);
                            $this->cleanupTargetUser((string) ($tgtPanel['name_panel'] ?? ''), $username, $idInvoice);
                        }
                        $result['phase'] = 'verify_failed_cleaned';
                        $result['reason'] = 'status_failed';
                        $this->auditUpdate($auditId, $this->buildAuditPayload('verify_failed_cleaned', $ctx));
                        return $result;
                    }
                }

                // Post-call claim re-check (backstop for a driver call that
                // overran CLAIM_TTL despite the 30s cap): never write the
                // switch under a claim we no longer own.
                $this->assertClaimHeld($idInvoice, $token);

                // Step 8: DB switch by id_invoice + our token only.
                if ($this->switchInvoiceToPanel((string) ($tgtPanel['name_panel'] ?? ''), $idInvoice, $token) !== 1) {
                    if ($createdByUs) {
                        $this->touchClaim($idInvoice, $token);
                        try {
                            $this->panel->RemoveUser($tgtPanel['name_panel'], $username);
                        } catch (Throwable $e) {
                            $this->log('target cleanup after switch failure failed for invoice ' . $idInvoice . ': ' . $e->getMessage());
                        }
                    }
                    $result['phase'] = 'verify_failed_cleaned';
                    $result['reason'] = 'switch_failed';
                    $this->auditUpdate($auditId, $this->buildAuditPayload('verify_failed_cleaned', $ctx));
                    return $result;
                }
                $switched = true;
                $this->bustCaches((string) ($srcPanel['name_panel'] ?? ''), (string) ($tgtPanel['name_panel'] ?? ''), $username);

                // Step 9: remove the source only after the switch succeeded
                // (the confirmed same-server path already removed it first).
                if ($sourceAlreadyRemoved) {
                    $phase = 'done';
                } else {
                    $this->touchClaim($idInvoice, $token);
                    $removedSource = $this->panel->RemoveUser($srcPanel['name_panel'], $username);
                    // After the DB switch the claim is already semantically
                    // released (switchInvoiceToPanel nulls migrate_state), so a
                    // concurrent worker may legitimately take it over here.
                    // Record the outcome but do not abort a completed migration.
                    if (!$this->ensureClaimHeld($idInvoice, $token)) {
                        $this->log('invoice ' . $idInvoice . ': claim lost after the DB switch; recording source-removal outcome without further panel writes');
                    }
                    if ($this->removeSucceeded($removedSource)) {
                        $phase = 'done';
                    } else {
                        // Never roll back a successful switch: target stays live.
                        $phase = 'done_source_orphan';
                        $this->log('invoice ' . $idInvoice . ' migrated but source removal failed; no rollback');
                    }
                }
                $this->auditUpdate($auditId, $this->buildAuditPayload($phase, $ctx));
                $this->notify([
                    'id_invoice' => $idInvoice,
                    'id_user' => $invoice['id_user'] ?? null,
                    'username' => $username,
                    'subscription_url' => $result['subscription_url'],
                    'configs' => $configs,
                    'remaining_bytes' => $remaining,
                    'expire' => $expire,
                    'from_panel' => (string) ($srcPanel['name_panel'] ?? ''),
                    'to_panel' => (string) ($tgtPanel['name_panel'] ?? ''),
                    'phase' => $phase,
                    'source_status' => $sourceStatus,
                ]);
                $result['ok'] = true;
                $result['phase'] = $phase;
                $result['reason'] = '';
                if ($phase === 'done_source_orphan') {
                    $result['msg'] = 'Source user removal failed; invoice stays on target panel.';
                }
                return $result;
            } catch (PanelMigrateClaimLostException $e) {
                // Claim reclaimed mid-flight (hung driver call > CLAIM_TTL):
                // stop writing immediately. No target cleanup here: the new
                // owner may already be working on the same username.
                $this->log('invoice ' . $idInvoice . ' aborted: ' . $e->getMessage());
                if ($switched) {
                    $this->auditUpdate($auditId, $this->buildAuditPayload('done_source_orphan', $ctx));
                    $result['ok'] = true;
                    $result['phase'] = 'done_source_orphan';
                    $result['reason'] = 'claim_lost';
                    $result['msg'] = 'Migration switched the invoice but lost its claim before source removal; invoice stays on target panel.';
                    return $result;
                }
                $result['phase'] = 'blocked_ineligible';
                $result['reason'] = 'claim_lost';
                $result['msg'] = 'Migration claim was lost mid-flight; aborted without further panel writes.';
                $this->auditUpdate($auditId, $this->buildAuditPayload('blocked_ineligible', $ctx));
                return $result;
            } catch (Throwable $e) {
                $this->log('invoice ' . $idInvoice . ' migration exception: ' . $e->getMessage());
                $result['msg'] = $e->getMessage();
                if ($switched) {
                    $this->auditUpdate($auditId, $this->buildAuditPayload('done_source_orphan', $ctx));
                    $result['ok'] = true;
                    $result['phase'] = 'done_source_orphan';
                    $result['reason'] = 'exception_after_switch';
                    return $result;
                }
                if ($createdByUs) {
                    $this->touchClaim($idInvoice, $token);
                    try {
                        $this->panel->RemoveUser($tgtPanel['name_panel'], $username);
                    } catch (Throwable $e2) {
                        $this->log('target cleanup after exception failed for invoice ' . $idInvoice . ': ' . $e2->getMessage());
                    }
                    $this->auditUpdate($auditId, $this->buildAuditPayload('verify_failed_cleaned', $ctx));
                    $result['phase'] = 'verify_failed_cleaned';
                    $result['reason'] = 'exception';
                    return $result;
                }
                $this->auditUpdate($auditId, $this->buildAuditPayload('create_failed', $ctx));
                $result['phase'] = 'create_failed';
                $result['reason'] = 'exception';
                return $result;
            }
        } finally {
            $GLOBALS['request_exec_timeout'] = $prevRequestTimeout;
            $this->releaseClaim($idInvoice, $token);
        }
    }
}
