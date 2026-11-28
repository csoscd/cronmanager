<?php

declare(strict_types=1);

/**
 * Cronmanager Host Agent – MaintenanceLogsPruneEndpoint
 *
 * Handles POST /maintenance/logs/prune requests.
 *
 * Manually triggers the same log-pruning logic that runs nightly via
 * prune-logs.php.  Deletes finished execution_log rows that exceed their
 * job's configured retention_days and removes stale job_retry_state rows
 * whose scheduled_at timestamp is older than (retry_delay_minutes + 60) minutes.
 *
 * After deleting rows the method checks InnoDB fragmentation via
 * information_schema.tables.  If unused space exceeds OPTIMIZE_THRESHOLD
 * (20 % of total table size) an OPTIMIZE TABLE execution_log is issued.
 *
 * Response on success (HTTP 200):
 * ```json
 * {
 *   "deleted_logs":           42,
 *   "deleted_retry_state":    0,
 *   "optimized_execution_log": false,
 *   "message": "Pruned 42 log records and 0 stale retry-state entries."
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
 * Class MaintenanceLogsPruneEndpoint
 *
 * Prunes expired execution logs and stale retry-state rows on demand.
 */
final class MaintenanceLogsPruneEndpoint
{
    /**
     * Fragmentation ratio above which OPTIMIZE TABLE is triggered.
     * 0.20 = 20 % of total allocated table space is unused InnoDB pages.
     */
    private const OPTIMIZE_THRESHOLD = 0.20;

    // -------------------------------------------------------------------------
    // Constructor
    // -------------------------------------------------------------------------

    /**
     * MaintenanceLogsPruneEndpoint constructor.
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
     * Handle a POST /maintenance/logs/prune request.
     *
     * @param array<string, string> $params Path parameters (unused).
     *
     * @return void
     */
    public function handle(array $params): void
    {
        $this->logger->info('MaintenanceLogsPruneEndpoint: manual log prune triggered');

        try {
            [$deletedLogs, $deletedRetryState, $optimizedExecutionLog] = $this->prune();
        } catch (PDOException $e) {
            $this->logger->error('MaintenanceLogsPruneEndpoint: database error during prune', [
                'message' => $e->getMessage(),
            ]);
            jsonResponse(500, [
                'error'   => 'Internal Server Error',
                'message' => 'Log pruning failed. Check agent log for details.',
                'code'    => 500,
            ]);
            return;
        }

        $this->logger->info('MaintenanceLogsPruneEndpoint: prune completed', [
            'deleted_logs'             => $deletedLogs,
            'deleted_retry_state'      => $deletedRetryState,
            'optimized_execution_log'  => $optimizedExecutionLog,
        ]);

        jsonResponse(200, [
            'deleted_logs'             => $deletedLogs,
            'deleted_retry_state'      => $deletedRetryState,
            'optimized_execution_log'  => $optimizedExecutionLog,
            'message'                  => sprintf(
                'Pruned %d log record%s and %d stale retry-state entr%s.',
                $deletedLogs,
                $deletedLogs === 1 ? '' : 's',
                $deletedRetryState,
                $deletedRetryState === 1 ? 'y' : 'ies',
            ),
        ]);
    }

    // -------------------------------------------------------------------------
    // Pruning logic (shared with prune-logs.php CLI script)
    // -------------------------------------------------------------------------

    /**
     * Execute the pruning queries and return the row counts.
     *
     * @return array{int, int, bool} [deleted_logs, deleted_retry_state, optimized_execution_log]
     *
     * @throws PDOException On database errors.
     */
    public function prune(): array
    {
        // Delete finished execution_log rows that exceed their job's retention_days.
        // Only rows with a finished_at value are eligible; running executions are
        // never pruned regardless of the policy.
        $logStmt = $this->pdo->query(
            'DELETE el
               FROM execution_log el
               JOIN cronjobs j ON j.id = el.cronjob_id
              WHERE j.retention_days IS NOT NULL
                AND el.finished_at IS NOT NULL
                AND el.finished_at < DATE_SUB(NOW(), INTERVAL j.retention_days DAY)'
        );
        $deletedLogs = (int) $logStmt->rowCount();

        if ($deletedLogs > 0) {
            // Re-derive the denormalised last-execution references (migration
            // 018): an idle job's newest rows may have exceeded retention,
            // leaving its references dangling. Runs only after actual pruning,
            // never in the page-load path.
            $this->pdo->exec(
                'UPDATE cronjobs c
                 LEFT JOIN (
                     SELECT cronjob_id,
                            MAX(id) AS max_id,
                            MAX(CASE WHEN finished_at IS NOT NULL THEN id ELSE NULL END) AS max_finished_id
                       FROM execution_log
                      GROUP BY cronjob_id
                 ) el ON el.cronjob_id = c.id
                    SET c.last_execution_id          = el.max_id,
                        c.last_finished_execution_id = el.max_finished_id'
            );
        }

        // Delete stale job_retry_state rows whose scheduled once-entry never fired.
        // Threshold: retry_delay_minutes + 60 minutes after scheduling.
        $retryStmt = $this->pdo->query(
            'DELETE FROM job_retry_state
              WHERE scheduled_at < DATE_SUB(NOW(), INTERVAL (retry_delay_minutes + 60) MINUTE)'
        );
        $deletedRetryState = (int) $retryStmt->rowCount();

        // Reclaim fragmented InnoDB space when unused pages exceed the threshold.
        $optimizedExecutionLog = false;
        if ($this->isExecutionLogFragmented()) {
            $this->logger->info('MaintenanceLogsPruneEndpoint: running OPTIMIZE TABLE execution_log');
            $this->pdo->exec('OPTIMIZE TABLE execution_log');
            $optimizedExecutionLog = true;
        }

        return [$deletedLogs, $deletedRetryState, $optimizedExecutionLog];
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Return true when InnoDB data_free exceeds OPTIMIZE_THRESHOLD of total
     * allocated size for the execution_log table.
     *
     * Returns false when the table size is zero or the value cannot be read.
     */
    private function isExecutionLogFragmented(): bool
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT data_free,
                        data_length + index_length AS used_bytes
                   FROM information_schema.tables
                  WHERE table_schema = DATABASE()
                    AND table_name   = \'execution_log\'
                  LIMIT 1'
            );
            $stmt->execute();
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);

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
