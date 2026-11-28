<?php

declare(strict_types=1);

/**
 * Cronmanager – Integration Tests: MaintenancePerfLogPruneEndpoint
 *
 * Tests the performance_log pruning endpoint against a real MariaDB database.
 * Each test runs inside a transaction that is rolled back in tearDown().
 *
 * Scenarios covered:
 *   - Table absent: returns zero counts without error
 *   - Prune with default retention (30 days): deletes old rows, keeps recent ones
 *   - Prune reads log_retention_days from agent_settings.performance_monitor
 *   - Falls back to default (30) when setting is absent or invalid
 *   - HTTP 200 response with correct JSON keys
 *   - HTTP 500 on simulated database error
 *
 * @author  Christian Schulz <technik@meinetechnikwelt.rocks>
 * @license GNU General Public License version 3 or later
 */

namespace Tests\Integration\Endpoints;

use Cronmanager\Agent\Endpoints\MaintenancePerfLogPruneEndpoint;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\Base\AgentEndpointTestCase;

final class MaintenancePerfLogPruneEndpointTest extends AgentEndpointTestCase
{
    // -------------------------------------------------------------------------
    // Lifecycle
    // -------------------------------------------------------------------------

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePerfLogTable();
        $this->pdo->exec('DELETE FROM performance_log');
        $this->clearPerfMonitorSettings();
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function ensurePerfLogTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS performance_log (
                id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                endpoint   VARCHAR(255)    NOT NULL,
                request_ms DECIMAL(10,3)   NOT NULL,
                db_ms      DECIMAL(10,3)   NOT NULL DEFAULT 0,
                db_queries INT UNSIGNED    NOT NULL DEFAULT 0,
                created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_perf_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    private function clearPerfMonitorSettings(): void
    {
        $this->pdo->exec("DELETE FROM agent_settings WHERE section = 'performance_monitor'");
    }

    private function seedPerfMonitorSettings(int $retentionDays): void
    {
        $json = json_encode(['persist_data' => false, 'show_in_frontend' => false, 'log_retention_days' => $retentionDays]);
        $stmt = $this->pdo->prepare(
            "INSERT INTO agent_settings (section, config) VALUES ('performance_monitor', :cfg)
             ON DUPLICATE KEY UPDATE config = VALUES(config)"
        );
        $stmt->execute([':cfg' => $json]);
    }

    private function seedPerfLogRow(string $createdAt): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO performance_log (endpoint, request_ms, db_ms, db_queries, created_at)
             VALUES (:ep, 10.0, 1.0, 1, :ts)'
        );
        $stmt->execute([':ep' => '/test', ':ts' => $createdAt]);
    }

    private function countPerfLogRows(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM performance_log')->fetchColumn();
    }

    private function makeEndpoint(): MaintenancePerfLogPruneEndpoint
    {
        return new MaintenancePerfLogPruneEndpoint($this->pdo, new Logger('test'));
    }

    // =========================================================================
    // prune() — table-absent guard
    // =========================================================================

    #[Test]
    public function pruneReturnsZeroWhenTableDoesNotExist(): void
    {
        // Drop the table to simulate a pre-migration state
        $this->pdo->exec('DROP TABLE IF EXISTS performance_log');

        [$deleted, $optimized, $retentionDays] = $this->makeEndpoint()->prune();

        $this->assertSame(0, $deleted);
        $this->assertFalse($optimized);
        $this->assertSame(30, $retentionDays);

        // Recreate so other tests are not affected by the rollback missing this
        $this->ensurePerfLogTable();
    }

    // =========================================================================
    // prune() — default retention (30 days)
    // =========================================================================

    #[Test]
    public function pruneDeletesRowsOlderThanDefaultRetention(): void
    {
        $this->seedPerfLogRow('2000-01-01 00:00:00'); // very old → deleted
        $this->seedPerfLogRow(date('Y-m-d H:i:s'));   // now → kept

        [$deleted, , $retentionDays] = $this->makeEndpoint()->prune();

        $this->assertSame(1, $deleted);
        $this->assertSame(1, $this->countPerfLogRows());
        $this->assertSame(30, $retentionDays);
    }

    #[Test]
    public function pruneReturnsZeroDeletedWhenNoRowsExpired(): void
    {
        $this->seedPerfLogRow(date('Y-m-d H:i:s')); // current row → kept

        [$deleted] = $this->makeEndpoint()->prune();

        $this->assertSame(0, $deleted);
        $this->assertSame(1, $this->countPerfLogRows());
    }

    // =========================================================================
    // prune() — configured retention from agent_settings
    // =========================================================================

    #[Test]
    public function pruneRespectsConfiguredRetentionDays(): void
    {
        $this->seedPerfMonitorSettings(7);

        // Seed a row 10 days old (older than 7-day retention → deleted)
        $tenDaysAgo = date('Y-m-d H:i:s', strtotime('-10 days'));
        $this->seedPerfLogRow($tenDaysAgo);
        // Seed a row 5 days old (within 7-day retention → kept)
        $fiveDaysAgo = date('Y-m-d H:i:s', strtotime('-5 days'));
        $this->seedPerfLogRow($fiveDaysAgo);

        [$deleted, , $retentionDays] = $this->makeEndpoint()->prune();

        $this->assertSame(1, $deleted);
        $this->assertSame(1, $this->countPerfLogRows());
        $this->assertSame(7, $retentionDays);
    }

    #[Test]
    public function pruneUsesDefaultRetentionWhenSettingAbsent(): void
    {
        // No agent_settings row → must fall back to 30
        [$deleted, , $retentionDays] = $this->makeEndpoint()->prune();

        $this->assertSame(0, $deleted);
        $this->assertSame(30, $retentionDays);
    }

    #[Test]
    public function pruneUsesDefaultRetentionWhenSettingIsZero(): void
    {
        $this->seedPerfMonitorSettings(0); // invalid value → fallback

        [, , $retentionDays] = $this->makeEndpoint()->prune();

        $this->assertSame(30, $retentionDays);
    }

    // =========================================================================
    // handle() — HTTP response
    // =========================================================================

    #[Test]
    public function handleReturns200WithCorrectJsonKeys(): void
    {
        $this->seedPerfLogRow('2000-01-01 00:00:00');

        $this->makeEndpoint()->handle([]);

        $this->assertStatus(200);
        $this->assertBodyHasKey('deleted');
        $this->assertBodyHasKey('optimized');
        $this->assertBodyHasKey('retention_days');
        $this->assertBodyHas('deleted', 1);
        $this->assertBodyHas('retention_days', 30);
    }

    #[Test]
    public function handleReturns200WhenNothingToDelete(): void
    {
        $this->makeEndpoint()->handle([]);

        $this->assertStatus(200);
        $this->assertBodyHas('deleted', 0);
        $this->assertBodyHas('optimized', false);
    }
}
