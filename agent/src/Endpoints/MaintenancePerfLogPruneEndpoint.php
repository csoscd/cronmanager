<?php

declare(strict_types=1);

/**
 * Cronmanager Host Agent – MaintenancePerfLogPruneEndpoint
 *
 * Handles POST /maintenance/perflog/prune requests.
 *
 * Deletes rows from the performance_log table that exceed the configured
 * retention period (agent_settings.performance_monitor.log_retention_days,
 * default 30 days).  Runs regardless of whether persist_data is currently
 * enabled, so that accumulated data is cleaned up even after the feature
 * is switched off.
 *
 * After deleting rows the method checks InnoDB fragmentation via
 * information_schema.tables.  If unused space exceeds OPTIMIZE_THRESHOLD
 * (20 % of total table size) an OPTIMIZE TABLE is issued to reclaim disk
 * space and improve subsequent query performance.
 *
 * The table-existence check is performed first: if performance_log does not
 * exist the endpoint returns successfully with zero counts and skips all
 * further operations.
 *
 * Response on success (HTTP 200):
 * ```json
 * {
 *   "deleted":        1234,
 *   "optimized":      true,
 *   "retention_days": 30
 * }
 * ```
 *
 * This class relies on the global `jsonResponse()` function being available
 * in the calling scope (defined in agent.php).
 *
 * @author  Christian Schulz <technik@meinetechnikwelt.rocks>
 * @license GNU General Public License version 3 or later
 */

namespace Cronmanager\Agent\Endpoints;

use Monolog\Logger;
use PDO;
use PDOException;

/**
 * Class MaintenancePerfLogPruneEndpoint
 *
 * Prunes expired performance_log rows and optionally runs OPTIMIZE TABLE.
 */
final class MaintenancePerfLogPruneEndpoint
{
    /**
     * Fragmentation ratio above which OPTIMIZE TABLE is triggered.
     * 0.20 = 20 % of total allocated table space is unused InnoDB pages.
     */
    private const OPTIMIZE_THRESHOLD = 0.20;

    /**
     * Default retention in days when no value is configured in agent_settings.
     */
    private const DEFAULT_RETENTION_DAYS = 30;

    // -------------------------------------------------------------------------
    // Constructor
    // -------------------------------------------------------------------------

    /**
     * MaintenancePerfLogPruneEndpoint constructor.
     *
     * @param PDO    $pdo    Active PDO database connection.
     * @param Logger $logger Monolog logger instance.
     */
    public function __construct(
        private readonly PDO    $pdo,
        private readonly Logger $logger,
    ) {}

    // -------------------------------------------------------------------------
    // Handler
    // -------------------------------------------------------------------------

    /**
     * Handle a POST /maintenance/perflog/prune request.
     *
     * @param array<string, string> $params Path parameters (unused).
     *
     * @return void
     */
    public function handle(array $params): void
    {
        $this->logger->info('MaintenancePerfLogPruneEndpoint: manual performance-log prune triggered');

        try {
            [$deleted, $optimized, $retentionDays] = $this->prune();
        } catch (PDOException $e) {
            $this->logger->error('MaintenancePerfLogPruneEndpoint: database error during prune', [
                'message' => $e->getMessage(),
            ]);
            jsonResponse(500, [
                'error'   => 'Internal Server Error',
                'message' => 'Performance-log pruning failed. Check agent log for details.',
                'code'    => 500,
            ]);
            return;
        }

        $this->logger->info('MaintenancePerfLogPruneEndpoint: prune completed', [
            'deleted'        => $deleted,
            'optimized'      => $optimized,
            'retention_days' => $retentionDays,
        ]);

        jsonResponse(200, [
            'deleted'        => $deleted,
            'optimized'      => $optimized,
            'retention_days' => $retentionDays,
        ]);
    }

    // -------------------------------------------------------------------------
    // Pruning logic (shared with prune-logs.php CLI script)
    // -------------------------------------------------------------------------

    /**
     * Execute the performance_log pruning and return the result counts.
     *
     * Returns immediately with zero counts if the performance_log table does
     * not exist (checked via information_schema.tables before any DML).
     *
     * @return array{int, bool, int} [deleted, optimized, retention_days]
     *
     * @throws PDOException On database errors.
     */
    public function prune(): array
    {
        if (!$this->tableExists()) {
            $this->logger->debug('MaintenancePerfLogPruneEndpoint: performance_log table not found, skipping');
            return [0, false, self::DEFAULT_RETENTION_DAYS];
        }

        $retentionDays = $this->readRetentionDays();

        $stmt = $this->pdo->prepare(
            'DELETE FROM performance_log WHERE created_at < DATE_SUB(NOW(), INTERVAL :days DAY)'
        );
        $stmt->execute([':days' => $retentionDays]);
        $deleted = (int) $stmt->rowCount();

        $optimized = false;
        if ($this->isFragmented()) {
            $this->logger->info('MaintenancePerfLogPruneEndpoint: running OPTIMIZE TABLE performance_log');
            $this->pdo->exec('OPTIMIZE TABLE performance_log');
            $optimized = true;
        }

        return [$deleted, $optimized, $retentionDays];
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Return true when the performance_log table exists in the current schema.
     */
    private function tableExists(): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1
               FROM information_schema.tables
              WHERE table_schema = DATABASE()
                AND table_name   = \'performance_log\'
              LIMIT 1'
        );
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Read log_retention_days from agent_settings.performance_monitor.
     * Falls back to DEFAULT_RETENTION_DAYS when the setting is absent or invalid.
     */
    private function readRetentionDays(): int
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT config FROM agent_settings WHERE section = \'performance_monitor\' LIMIT 1'
            );
            $stmt->execute();
            $row = $stmt->fetchColumn();

            if ($row !== false) {
                $cfg  = json_decode((string) $row, true);
                $days = (int) ($cfg['log_retention_days'] ?? 0);
                if ($days >= 1) {
                    return $days;
                }
            }
        } catch (PDOException) {
            // agent_settings unreadable – use default
        }

        return self::DEFAULT_RETENTION_DAYS;
    }

    /**
     * Return true when InnoDB data_free exceeds OPTIMIZE_THRESHOLD of total
     * allocated size for the performance_log table.
     *
     * Returns false when the table size is zero or the value cannot be read.
     */
    private function isFragmented(): bool
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT data_free,
                        data_length + index_length AS used_bytes
                   FROM information_schema.tables
                  WHERE table_schema = DATABASE()
                    AND table_name   = \'performance_log\'
                  LIMIT 1'
            );
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row === false) {
                return false;
            }

            $free  = (int) $row['data_free'];
            $total = (int) $row['used_bytes'] + $free;

            if ($total === 0) {
                return false;
            }

            return ($free / $total) >= self::OPTIMIZE_THRESHOLD;
        } catch (PDOException) {
            return false;
        }
    }
}
