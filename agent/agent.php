<?php

declare(strict_types=1);

/**
 * Cronmanager Host Agent – Entry Point
 *
 * This file is the PHP built-in server router script. It is invoked for every
 * incoming HTTP request when the agent is started via:
 *
 *   php -S 0.0.0.0:8865 /opt/phpscripts/cronmanager/agent/agent.php
 *
 * Responsibilities:
 *   - Bootstrap configuration and logging (Bootstrap singleton)
 *   - Validate HMAC-SHA256 request signatures (HmacValidator)
 *   - Register all API routes (Router)
 *   - Dispatch the request to the matching handler
 *   - Return a top-level 500 JSON response on any unhandled exception
 *
 * @author  Christian Schulz <technik@meinetechnikwelt.rocks>
 * @license GNU General Public License version 3 or later
 */

require_once '/opt/phplib/vendor/autoload.php';

// PSR-4 autoloader for Cronmanager\Agent\* classes (not in shared vendor)
spl_autoload_register(function (string $class): void {
    $prefix  = 'Cronmanager\\Agent\\';
    $baseDir = __DIR__ . '/src/';
    if (str_starts_with($class, $prefix)) {
        $file = $baseDir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (file_exists($file)) {
            require_once $file;
        }
    }
});

use Cronmanager\Agent\Bootstrap;
use Cronmanager\Agent\Router;
use Cronmanager\Agent\Security\AuditIdentityExtractor;
use Cronmanager\Agent\Security\HmacValidator;

// =============================================================================
// Helper: JSON response
// =============================================================================

/**
 * Emit a JSON HTTP response and terminate the script.
 *
 * When the PerformanceCollector has been configured for the current request
 * it is given the chance to flush its timing data (DB write + optional _perf
 * injection) before the response body is encoded.
 *
 * @param int   $statusCode HTTP status code.
 * @param array $data       Associative array to encode as JSON.
 *
 * @return void  (exits)
 */
function jsonResponse(int $statusCode, array $data): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json');

    $perf = \Cronmanager\Agent\Performance\PerformanceCollector::getInstance()->collectForResponse();
    if ($perf !== null) {
        $data['_perf'] = $perf;
    }

    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// =============================================================================
// Top-level exception boundary
// =============================================================================

// Capture the request start timestamp as early as possible so that the
// PerformanceCollector can measure the total wall-clock duration accurately.
$requestStart = microtime(true);

try {

    // -------------------------------------------------------------------------
    // Static file pass-through (PHP built-in server convention)
    // -------------------------------------------------------------------------

    // If the requested path maps to a real file on disk, let the built-in
    // server serve it directly (e.g. favicon.ico).
    $rawPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $rawPath = '/' . ltrim((string) $rawPath, '/');

    if ($rawPath !== '/' && file_exists(__DIR__ . $rawPath)) { // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
        return false;
    }

    // -------------------------------------------------------------------------
    // Bootstrap: config + logger
    // -------------------------------------------------------------------------

    $bootstrap = Bootstrap::getInstance();
    $config    = $bootstrap->getConfig();
    $logger    = $bootstrap->getLogger();

    // -------------------------------------------------------------------------
    // Request parsing
    // -------------------------------------------------------------------------

    $method    = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $path      = $rawPath;
    $rawBody   = (string) file_get_contents('php://input');
    $clientIp  = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    // Retrieve the HMAC signature header (PHP converts hyphens to underscores
    // and prepends HTTP_ for non-standard headers)
    $signatureHeader = $_SERVER['HTTP_X_AGENT_SIGNATURE'] ?? '';

    // User-context headers (included in the HMAC, so they can be trusted after validation).
    // Extraction is delegated to AuditIdentityExtractor so the same logic is testable:
    // the regression guard in HmacRejectionTest calls the identical code path and would
    // immediately break if the default for a missing X-User-Name header were changed from
    // '' to anything else (root cause of the v4.4.4 silent-reject incident).
    ['userId' => $auditUserId, 'username' => $auditUsername] =
        AuditIdentityExtractor::fromServer($_SERVER);

    // -------------------------------------------------------------------------
    // Skip HMAC validation for the /health endpoint
    // Health checks are used by monitoring tools and do not carry a signature.
    // -------------------------------------------------------------------------

    if ($path !== '/health') {
        $hmacSecret = (string) $config->get('agent.hmac_secret', '');

        // Warn loudly if the secret is still set to the shipped example value
        if ($hmacSecret === 'change-me-to-a-secure-random-string') {
            $logger->critical('SECURITY: agent.hmac_secret is set to the default example value. ' .
                'Any party that knows the default can forge valid requests. ' .
                'Generate a new secret immediately: openssl rand -hex 32');
        } elseif (strlen($hmacSecret) < 32) {
            $logger->warning('SECURITY: agent.hmac_secret is shorter than 32 characters. ' .
                'Use at least 32 random bytes for adequate security.');
        }

        try {
            $validator = new HmacValidator($hmacSecret);
        } catch (\InvalidArgumentException $e) {
            $logger->critical('HMAC secret is not configured', ['error' => $e->getMessage()]);
            jsonResponse(500, ['error' => 'Internal Server Error', 'message' => 'Agent misconfigured: HMAC secret missing.', 'code' => 500]);
        }

        if (!$validator->validate($method, $path, $rawBody, $signatureHeader, $auditUserId, $auditUsername)) {
            $logger->warning('HMAC validation failed – request rejected', [
                'method'    => $method,
                'path'      => $path,
                'client_ip' => $clientIp,
            ]);
            jsonResponse(401, ['error' => 'Unauthorized', 'message' => 'Invalid or missing request signature.', 'code' => 401]);
        }
    }

    // -------------------------------------------------------------------------
    // Log every incoming request at DEBUG level
    // -------------------------------------------------------------------------

    $logger->debug('Incoming request', [
        'method'    => $method,
        'path'      => $path,
        'client_ip' => $clientIp,
    ]);

    // -------------------------------------------------------------------------
    // Router setup
    // -------------------------------------------------------------------------

    $router = new Router();

    // -- Crons ----------------------------------------------------------------

    // -- Health (HMAC-exempt, registered after PDO init to include DB metrics) -

    $router->addRoute('GET', '/health', function (array $params) use ($logger): void {
        $logger->info('Health check requested');
        $versionFile = __DIR__ . '/VERSION';

        $silentJobs      = null;
        $lastExecutionAt = null;

        try {
            $healthPdo = \Cronmanager\Agent\Database\Connection::getInstance()->getPdo();

            $graceMinutes = 10;  // same default used by check-limits.php silence detection

            $silentStmt = $healthPdo->query(
                "SELECT COUNT(*) FROM cronjobs c
                  WHERE c.active = 1
                    AND c.notify_on_silence = 1
                    AND (
                        SELECT MAX(CASE WHEN e.exit_code != -4 THEN e.started_at END)
                        FROM execution_log e
                        WHERE e.cronjob_id = c.id
                    ) < DATE_SUB(NOW(), INTERVAL COALESCE(c.silence_grace_minutes, {$graceMinutes}) MINUTE)"
            );
            $silentJobs = (int) $silentStmt->fetchColumn();

            $lastExecStmt = $healthPdo->query(
                'SELECT MAX(started_at) FROM execution_log'
            );
            $raw = $lastExecStmt->fetchColumn();
            $lastExecutionAt = ($raw !== false && $raw !== null) ? (string) $raw : null;
        } catch (\Throwable $e) {
            $logger->warning('Health: DB query failed', ['message' => $e->getMessage()]);
        }

        jsonResponse(200, [
            'status'            => 'ok',
            'version'           => is_readable($versionFile) ? trim((string) file_get_contents($versionFile)) : 'unknown',
            'container_version' => getenv('APP_VERSION') ?: 'unknown',
            'timestamp'         => date('c'),
            'silent_jobs'       => $silentJobs,
            'last_execution_at' => $lastExecutionAt,
        ]);
    });

    // -- Crons ----------------------------------------------------------------

    // Initialise shared dependencies for all cron endpoints
    $pdo           = \Cronmanager\Agent\Database\Connection::getInstance()->getPdo();
    $wrapperScript = (string) $config->get('cron.wrapper_script', '/opt/phpscripts/cronmanager/agent/bin/cron-wrapper.sh');

    $auditLogger = new \Cronmanager\Agent\Audit\AuditLogger($pdo, $logger, $auditUserId, $auditUsername, $clientIp);

    // DB-backed config overlay: notification/integration settings stored in
    // agent_settings survive container restarts (entrypoint.sh regenerates
    // config.json on every start). Falls back to config.json when no DB row.
    $dbConfig = new \Cronmanager\Agent\Config\DbConfig($config, $pdo);

    // Configure the PerformanceCollector for this request.  Settings are read
    // from the performance_monitor section in agent_settings (DB-backed).
    $perfSettings = $dbConfig->getSection('performance_monitor');
    \Cronmanager\Agent\Performance\PerformanceCollector::getInstance()->configure(
        persist:        (bool) ($perfSettings['persist_data']     ?? false),
        showInFrontend: (bool) ($perfSettings['show_in_frontend'] ?? false),
        requestStart:   $requestStart,
        endpoint:       $path,
    );

    $crontabManager = new \Cronmanager\Agent\Cron\CrontabManager($logger, $wrapperScript);

    $dependencyRepo = new \Cronmanager\Agent\Repository\DependencyRepository($pdo);

    $cronList    = new \Cronmanager\Agent\Endpoints\CronListEndpoint($pdo, $logger, $crontabManager, $dependencyRepo);
    $cronGet     = new \Cronmanager\Agent\Endpoints\CronGetEndpoint($pdo, $logger, $dependencyRepo);
    $cronCreate  = new \Cronmanager\Agent\Endpoints\CronCreateEndpoint($pdo, $logger, $crontabManager, $wrapperScript, $auditLogger, $dependencyRepo);
    $cronUpdate  = new \Cronmanager\Agent\Endpoints\CronUpdateEndpoint($pdo, $logger, $crontabManager, $wrapperScript, $auditLogger, $dependencyRepo);
    $cronDelete  = new \Cronmanager\Agent\Endpoints\CronDeleteEndpoint($pdo, $logger, $crontabManager, $auditLogger, $dependencyRepo);
    $cronMonitor = new \Cronmanager\Agent\Endpoints\MonitorEndpoint($pdo, $logger);

    $cronUnmanaged   = new \Cronmanager\Agent\Endpoints\CronUnmanagedEndpoint($logger, $crontabManager);
    $cronUsers       = new \Cronmanager\Agent\Endpoints\CronUsersEndpoint($logger, $crontabManager);
    $cronBulkStatus     = new \Cronmanager\Agent\Endpoints\CronBulkStatusEndpoint($pdo, $logger, $crontabManager, $wrapperScript, $auditLogger, $dependencyRepo);
    $cronBulkDelete     = new \Cronmanager\Agent\Endpoints\CronBulkDeleteEndpoint($pdo, $logger, $crontabManager, $auditLogger);
    $cronBulkTag        = new \Cronmanager\Agent\Endpoints\CronBulkTagEndpoint($pdo, $logger, $auditLogger);
    $cronSuccessors     = new \Cronmanager\Agent\Endpoints\SuccessorsEndpoint($pdo, $logger, $dependencyRepo);

    $router->addRoute('GET',    '/crons',                [$cronList,      'handle']);
    $router->addRoute('GET',    '/crons/users',          [$cronUsers,     'handle']);
    $router->addRoute('GET',    '/crons/unmanaged',      [$cronUnmanaged, 'handle']);
    // Bulk endpoints must be registered before /crons/{id} so the static path
    // segments are matched first and not consumed as an ID parameter.
    $router->addRoute('POST',   '/crons/bulk/status',       [$cronBulkStatus,  'handle']);
    $router->addRoute('POST',   '/crons/bulk/delete',       [$cronBulkDelete,  'handle']);
    $router->addRoute('POST',   '/crons/bulk/tag',          [$cronBulkTag,     'handle']);
    $router->addRoute('POST',   '/crons/bulk/successors',   [$cronSuccessors,  'handleBulk']);
    // /crons/{id}/monitor must be registered before /crons/{id} so the router
    // tries the more specific pattern first and does not mis-route the request.
    $executeNow     = new \Cronmanager\Agent\Endpoints\ExecuteNowEndpoint($pdo, $logger, $crontabManager, $wrapperScript, $auditLogger);
    $executeCleanup = new \Cronmanager\Agent\Endpoints\ExecuteCleanupEndpoint($pdo, $logger, $crontabManager);

    $router->addRoute('GET',    '/crons/{id}/monitor',          [$cronMonitor,   'handle']);
    // /crons/{id}/execute/cleanup and /crons/{id}/execute must be registered
    // before /crons/{id} so the more-specific patterns are tried first.
    $router->addRoute('POST',   '/crons/{id}/execute/cleanup',  [$executeCleanup, 'handle']);
    $router->addRoute('POST',   '/crons/{id}/execute',          [$executeNow,     'handle']);
    // /crons/{id}/dependency-check and /crons/{id}/acknowledge-all must be registered before /crons/{id}
    $depCheck      = new \Cronmanager\Agent\Endpoints\DependencyCheckEndpoint($pdo, $logger, $dependencyRepo);
    $ackAll        = new \Cronmanager\Agent\Endpoints\AcknowledgeAllEndpoint($pdo, $logger, $auditLogger, $auditUserId);
    $router->addRoute('GET',    '/crons/{id}/dependency-check', [$depCheck,       'handle']);
    $router->addRoute('POST',   '/crons/{id}/acknowledge-all',  [$ackAll,         'handle']);
    // /crons/{id}/successors must be registered before /crons/{id}
    $router->addRoute('GET',    '/crons/{id}/successors',       [$cronSuccessors, 'handleSingle']);
    $router->addRoute('GET',    '/crons/{id}',                  [$cronGet,       'handle']);
    $router->addRoute('POST',   '/crons',                       [$cronCreate,    'handle']);
    $router->addRoute('PUT',    '/crons/{id}',                  [$cronUpdate,    'handle']);
    $router->addRoute('DELETE', '/crons/{id}',                  [$cronDelete,    'handle']);

    // -- Execution lifecycle --------------------------------------------------

    $mailNotifier     = new \Cronmanager\Agent\Notification\MailNotifier($logger, $dbConfig);
    $telegramNotifier = new \Cronmanager\Agent\Notification\TelegramNotifier($logger, $dbConfig);

    $maintenanceWindowRepo = new \Cronmanager\Agent\Repository\MaintenanceWindowRepository($pdo, $logger);

    $execStart    = new \Cronmanager\Agent\Endpoints\ExecutionStartEndpoint($pdo, $logger, $maintenanceWindowRepo);
    $execFinish   = new \Cronmanager\Agent\Endpoints\ExecutionFinishEndpoint($pdo, $logger, $mailNotifier, $telegramNotifier, $crontabManager, $wrapperScript, $dependencyRepo);
    $execProgress = new \Cronmanager\Agent\Endpoints\ExecutionProgressEndpoint($pdo, $logger);
    $execUpdatePid = new \Cronmanager\Agent\Endpoints\ExecutionUpdatePidEndpoint($pdo, $logger);
    $execKill      = new \Cronmanager\Agent\Endpoints\ExecutionKillEndpoint($pdo, $logger, $auditLogger);
    $execAcknowledge = new \Cronmanager\Agent\Endpoints\AcknowledgeEndpoint($pdo, $logger, $auditLogger, $auditUserId);

    $router->addRoute('POST', '/execution/start',              [$execStart,       'handle']);
    $router->addRoute('POST', '/execution/finish',             [$execFinish,      'handle']);
    // /execution/{id}/* routes – more specific than /execution/start|finish
    $router->addRoute('POST',   '/execution/{id}/progress',   [$execProgress,    'handle']);
    $router->addRoute('POST',   '/execution/{id}/pid',        [$execUpdatePid,   'handle']);
    $router->addRoute('POST',   '/execution/{id}/kill',       [$execKill,        'handle']);
    // Acknowledge routes must be registered before the generic /execution/{id}
    $router->addRoute('POST',   '/execution/{id}/acknowledge', [$execAcknowledge, 'handle']);
    $router->addRoute('DELETE', '/execution/{id}/acknowledge', [$execAcknowledge, 'handle']);

    // -- Tags -----------------------------------------------------------------

    $tagList   = new \Cronmanager\Agent\Endpoints\TagListEndpoint($pdo, $logger);
    $tagCreate = new \Cronmanager\Agent\Endpoints\TagCreateEndpoint($pdo, $logger, $auditLogger);
    $tagDelete = new \Cronmanager\Agent\Endpoints\TagDeleteEndpoint($pdo, $logger, $auditLogger);

    $router->addRoute('GET',    '/tags',        [$tagList,   'handle']);
    $router->addRoute('POST',   '/tags',        [$tagCreate, 'handle']);
    $router->addRoute('DELETE', '/tags/{id}',   [$tagDelete, 'handle']);

    // -- Targets --------------------------------------------------------------

    $targetsEndpoint = new \Cronmanager\Agent\Endpoints\TargetsEndpoint($pdo, $logger);
    $router->addRoute('GET', '/targets', [$targetsEndpoint, 'handle']);

    // -- SSH Hosts ------------------------------------------------------------

    $sshHosts         = new \Cronmanager\Agent\Endpoints\SshHostsEndpoint($logger);
    $importSshTargets = new \Cronmanager\Agent\Endpoints\ImportSshTargetsEndpoint($logger);
    $sshTest          = new \Cronmanager\Agent\Endpoints\SshTestEndpoint($logger);
    $linuxUsers       = new \Cronmanager\Agent\Endpoints\LinuxUsersEndpoint($logger);
    $router->addRoute('GET',  '/ssh-hosts',            [$sshHosts,         'handle']);
    $router->addRoute('GET',  '/import/ssh-targets',   [$importSshTargets, 'handle']);
    $router->addRoute('POST', '/ssh/test',             [$sshTest,          'handle']);
    $router->addRoute('GET',  '/linux-users',          [$linuxUsers,       'handle']);

    // -- History --------------------------------------------------------------

    $history = new \Cronmanager\Agent\Endpoints\HistoryEndpoint($pdo, $logger);
    $router->addRoute('GET', '/history', [$history, 'handle']);

    // -- Stats (dashboard widget) ---------------------------------------------

    $stats = new \Cronmanager\Agent\Endpoints\StatsEndpoint($pdo, $logger);
    $router->addRoute('GET', '/stats', [$stats, 'handle']);

    // -- Audit log ------------------------------------------------------------

    $auditLog = new \Cronmanager\Agent\Endpoints\AuditLogEndpoint($pdo, $logger);
    $router->addRoute('GET', '/audit/logs', [$auditLog, 'handle']);

    $maintenanceCleanup = new \Cronmanager\Agent\Endpoints\MaintenanceHistoryCleanupEndpoint($pdo, $logger);
    $router->addRoute('POST', '/maintenance/history/cleanup', [$maintenanceCleanup, 'handle']);

    $logsPrune = new \Cronmanager\Agent\Endpoints\MaintenanceLogsPruneEndpoint($pdo, $logger);
    $router->addRoute('POST', '/maintenance/logs/prune', [$logsPrune, 'handle']);

    $perfLogPrune = new \Cronmanager\Agent\Endpoints\MaintenancePerfLogPruneEndpoint($pdo, $logger);
    $router->addRoute('POST', '/maintenance/perflog/prune', [$perfLogPrune, 'handle']);

    // -- Export ---------------------------------------------------------------

    $export = new \Cronmanager\Agent\Endpoints\ExportEndpoint($pdo, $logger);
    $router->addRoute('GET', '/export', [$export, 'handle']);

    // -- Notification test ----------------------------------------------------

    $notificationTest = new \Cronmanager\Agent\Endpoints\NotificationTestEndpoint($mailNotifier, $telegramNotifier, $logger, $dbConfig);
    $router->addRoute('POST', '/maintenance/notification/test', [$notificationTest, 'handle']);

    // -- Persistent agent settings (notification / integration config in DB) --

    // PUT /settings/web-identity must be registered before the generic /settings
    // routes so the router does not mis-match the static path segment.
    $webIdentity = new \Cronmanager\Agent\Endpoints\Settings\WebIdentityEndpoint($dbConfig, $logger);
    $router->addRoute('PUT', '/settings/web-identity', [$webIdentity, 'handle']);

    $settingsEndpoint = new \Cronmanager\Agent\Endpoints\SettingsEndpoint($dbConfig, $logger, $auditLogger);
    $router->addRoute('GET', '/settings', [$settingsEndpoint, 'handle']);
    $router->addRoute('PUT', '/settings', [$settingsEndpoint, 'handle']);

    // -- Maintenance ----------------------------------------------------------
    // More-specific paths (/maintenance/crontab/resync, /maintenance/executions/…)
    // must be registered before /maintenance/executions/{id} so the router
    // tries the longer patterns first.

    $maintenanceResync      = new \Cronmanager\Agent\Endpoints\MaintenanceCrontabResyncEndpoint($pdo, $logger, $crontabManager, $wrapperScript);
    $maintenanceStuck       = new \Cronmanager\Agent\Endpoints\MaintenanceStuckEndpoint($pdo, $logger);
    $maintenanceResolve     = new \Cronmanager\Agent\Endpoints\MaintenanceResolveEndpoint($pdo, $logger);
    $maintenanceExecDel     = new \Cronmanager\Agent\Endpoints\MaintenanceDeleteExecutionEndpoint($pdo, $logger);
    $maintenanceOnceCleanup = new \Cronmanager\Agent\Endpoints\MaintenanceOnceCleanupEndpoint($logger, $crontabManager);

    $router->addRoute('POST',   '/maintenance/crontab/resync',          [$maintenanceResync,      'handle']);
    $router->addRoute('POST',   '/maintenance/once/cleanup',            [$maintenanceOnceCleanup, 'handle']);
    $router->addRoute('GET',    '/maintenance/executions/stuck',        [$maintenanceStuck,       'handle']);
    $router->addRoute('POST',   '/maintenance/executions/{id}/finish',  [$maintenanceResolve,     'handle']);
    $router->addRoute('DELETE', '/maintenance/executions/{id}',         [$maintenanceExecDel,     'handle']);

    // -- Maintenance windows --------------------------------------------------
    // /maintenance/windows/conflict must be registered before /maintenance/windows/{id}
    // so the more-specific static segment is tried first.

    $mwList     = new \Cronmanager\Agent\Endpoints\MaintenanceWindowListEndpoint($maintenanceWindowRepo, $logger);
    $mwGet      = new \Cronmanager\Agent\Endpoints\MaintenanceWindowGetEndpoint($maintenanceWindowRepo, $logger);
    $mwCreate   = new \Cronmanager\Agent\Endpoints\MaintenanceWindowCreateEndpoint($maintenanceWindowRepo, $logger, $auditLogger);
    $mwUpdate   = new \Cronmanager\Agent\Endpoints\MaintenanceWindowUpdateEndpoint($maintenanceWindowRepo, $logger, $auditLogger);
    $mwDelete   = new \Cronmanager\Agent\Endpoints\MaintenanceWindowDeleteEndpoint($maintenanceWindowRepo, $logger, $auditLogger);
    $mwConflict = new \Cronmanager\Agent\Endpoints\MaintenanceWindowConflictEndpoint($maintenanceWindowRepo, $logger);

    $router->addRoute('GET',    '/maintenance/windows/conflict', [$mwConflict, 'handle']);
    $router->addRoute('GET',    '/maintenance/windows',          [$mwList,     'handle']);
    $router->addRoute('POST',   '/maintenance/windows',          [$mwCreate,   'handle']);
    $router->addRoute('GET',    '/maintenance/windows/{id}',     [$mwGet,      'handle']);
    $router->addRoute('PUT',    '/maintenance/windows/{id}',     [$mwUpdate,   'handle']);
    $router->addRoute('DELETE', '/maintenance/windows/{id}',     [$mwDelete,   'handle']);

    // -------------------------------------------------------------------------
    // Dispatch
    // -------------------------------------------------------------------------

    $router->dispatch($method, $path);

} catch (\Throwable $e) {
    // Top-level exception guard: log and return a generic 500 so the server
    // never exposes an unhandled PHP error to the network.

    // Attempt to log via the already-initialised logger if available;
    // otherwise fall back to PHP's error_log().
    if (isset($logger)) {
        $logger->error('Unhandled exception in agent', [
            'exception' => get_class($e),
            'message'   => $e->getMessage(),
            'file'      => $e->getFile(),
            'line'      => $e->getLine(),
        ]);
    } else {
        error_log(sprintf(
            '[cronmanager-agent] Unhandled %s: %s in %s:%d',
            get_class($e),
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ));
    }

    jsonResponse(500, [
        'error'   => 'Internal Server Error',
        'message' => 'An unexpected error occurred. Check the agent log for details.',
        'code'    => 500,
    ]);
}
