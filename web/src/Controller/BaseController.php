<?php

declare(strict_types=1);

/**
 * Cronmanager Web UI – Abstract Base Controller
 *
 * Provides shared rendering helpers and lazy-loaded collaborator instances
 * (HostAgentClient, Translator) to all feature controllers that extend it.
 *
 * The render() method captures the sub-template output first via output
 * buffering, then passes the captured HTML as $content to layout.php.
 *
 * @author  Christian Schulz <technik@meinetechnikwelt.rocks>
 * @license GNU General Public License version 3 or later
 */

namespace Cronmanager\Web\Controller;

use Cronmanager\Web\Agent\HostAgentClient;
use Cronmanager\Web\Audit\WebAuditLogger;
use Cronmanager\Web\Database\Connection;
use Cronmanager\Web\I18n\Translator;
use Cronmanager\Web\Repository\AgentRepository;
use Cronmanager\Web\Session\SessionManager;
use Monolog\Logger;
use Noodlehaus\Config;

/**
 * Class BaseController
 *
 * Abstract base for all feature controllers.  Concrete controllers only need
 * to implement their action methods – all template rendering and shared
 * dependency access is handled here.
 */
abstract class BaseController
{
    // -------------------------------------------------------------------------
    // Lazy-loaded collaborator cache
    // -------------------------------------------------------------------------

    /** @var HostAgentClient|null Cached agent client instance (reset on agent switch) */
    private ?HostAgentClient $agentClientInstance = null;

    /** @var array<string,mixed>|null Cached selected agent row */
    private ?array $selectedAgentCache = null;

    /** @var Translator|null Cached translator instance */
    private ?Translator $translatorInstance = null;

    // -------------------------------------------------------------------------
    // Constructor
    // -------------------------------------------------------------------------

    /**
     * @param Config $config Noodlehaus configuration instance.
     * @param Logger $logger Monolog logger.
     */
    public function __construct(
        protected readonly Config $config,
        protected readonly Logger $logger,
    ) {}

    // -------------------------------------------------------------------------
    // Protected helpers
    // -------------------------------------------------------------------------

    /**
     * Render a page template inside the shared layout.
     *
     * Execution order:
     *   1. ob_start() – capture the sub-template
     *   2. extract($data) – make variables available to the template
     *   3. require templates/$template – execute the template
     *   4. $content = ob_get_clean() – collect captured HTML
     *   5. require templates/layout.php – wrap in the chrome
     *
     * @param string               $template    Relative path under templates/ (e.g. 'dashboard.php').
     * @param string               $title       Page title shown in <title> and layout header.
     * @param array<string,mixed>  $data        Variables extracted into the template scope.
     * @param string               $currentPath Current request path for nav highlighting.
     *
     * @return void
     */
    protected function render(
        string $template,
        string $title,
        array  $data = [],
        string $currentPath = '/',
    ): void {
        $this->saveLastPage();

        $templateFile = $this->templatePath($template);

        if (!file_exists($templateFile)) {
            $this->logger->error('Template not found', ['path' => $templateFile]);
            http_response_code(500);
            echo '<h1>500 – Template not found</h1>';
            return;
        }

        $translator = $this->translator();

        // Always inject the CSRF token so every template has access to it
        // without needing to call SessionManager directly.
        $data['csrf_token'] = SessionManager::getCsrfToken();

        // Inject the selected agent and all enabled agents so layout.php can
        // render the sidebar agent switcher without extra DB calls in the template.
        try {
            $data['selectedAgent'] = $this->selectedAgent();
        } catch (\Throwable) {
            $data['selectedAgent'] = null;
        }
        // Convenience shortcut: $agentId is used by templates to append
        // ?agent_id=X to links so that shared URLs and notification links
        // always open in the correct agent context (job IDs are per-agent).
        $data['agentId'] = (int) ($data['selectedAgent']['id'] ?? 0);
        try {
            $pdo = Connection::getInstance()->getPdo();
            $data['enabledAgents'] = (new AgentRepository($pdo))->findEnabled();
        } catch (\Throwable) {
            $data['enabledAgents'] = [];
        }

        // Inject version strings for the footer.
        // App version is read from the VERSION file deployed alongside the web
        // source (works for both direct deployments and Docker).
        // Container version is read from the APP_VERSION environment variable
        // baked into the Docker image at build time (unknown outside Docker).
        // Agent version is fetched from the agent's /health endpoint and cached
        // in the session for 5 minutes to avoid an extra HTTP call on every page.
        $versionFile        = dirname(__DIR__, 2) . '/VERSION';
        $data['webVersion'] = is_readable($versionFile)
            ? trim((string) file_get_contents($versionFile))
            : 'unknown';
        $data['webContainerVersion']   = getenv('APP_VERSION') ?: 'unknown';
        [$data['agentVersion'], $data['agentContainerVersion']] = $this->resolveAgentVersion();

        // Forward _perf data from the most recent agent call so the layout
        // footer can display it when the Performance Monitor is enabled.
        try {
            $data['perfData'] = $this->agentClientInstance?->getLastPerf();
        } catch (\Throwable) {
            $data['perfData'] = null;
        }

        // Signal to the layout when the web pool was unreachable and requests
        // fell back to the exec pool so a warning banner can be shown.
        $data['webPoolFallback'] = $this->agentClientInstance?->isFallbackActive() ?? false;

        // ------------------------------------------------------------------
        // Step 1-4: capture the sub-template output
        // ------------------------------------------------------------------
        ob_start();

        // Extract data variables into local scope (EXTR_SKIP avoids overwriting
        // any variables already set, such as $template, $title, $translator)
        extract($data, EXTR_SKIP);

        require $templateFile;

        $content = ob_get_clean();

        // ------------------------------------------------------------------
        // Step 5: render layout with $content
        // ------------------------------------------------------------------
        $layoutFile = $this->templatePath('layout.php');

        if (!file_exists($layoutFile)) {
            $this->logger->error('Layout template not found', ['path' => $layoutFile]);
            echo $content;
            return;
        }

        require $layoutFile;
    }

    /**
     * Return a HostAgentClient for the currently selected agent.
     *
     * The client is cached for the lifetime of the request.  Calling
     * selectedAgent() before this method is not necessary – it is called
     * internally.
     *
     * @throws \RuntimeException When no agent is configured in the database.
     *
     * @return HostAgentClient
     */
    /**
     * Return a WebAuditLogger for the current session user.
     *
     * Used by controllers that perform write operations entirely in the web
     * layer (e.g. user management) and therefore cannot rely on the agent's
     * AuditLogger.  Writes directly to the shared audit_log table.
     *
     * @return WebAuditLogger
     */
    /**
     * Defense-in-depth admin gate.
     *
     * Terminates with HTTP 403 when the current session does not hold the
     * 'admin' role.  The router already enforces role checks for every
     * /users/* route; this secondary check prevents privilege escalation if a
     * route is ever mis-registered without the required role.
     *
     * Callers must return immediately after this call on the non-exit paths
     * (it does not return on a 403 — it calls exit()).
     *
     * @return void
     */
    protected function requireAdmin(): void
    {
        if (!SessionManager::hasRole('admin')) {
            http_response_code(403);
            exit();
        }
    }

    protected function auditLogger(): WebAuditLogger
    {
        return new WebAuditLogger(
            pdo:       Connection::getInstance()->getPdo(),
            logger:    $this->logger,
            userId:    SessionManager::getUserId()   ?? 0,
            username:  SessionManager::getUsername() ?? 'system',
            ipAddress: $_SERVER['REMOTE_ADDR'] ?? 'unknown',
        );
    }

    protected function agentClient(): HostAgentClient
    {
        if ($this->agentClientInstance === null) {
            $agent = $this->selectedAgent();

            $this->agentClientInstance = new HostAgentClient(
                logger:      $this->logger,
                agentUrl:    (string)  $agent['url'],
                hmacSecret:  (string)  $agent['hmac_secret'],
                userId:      SessionManager::getUserId()    ?? 0,
                username:    SessionManager::getUsername()  ?? 'system',
                timeout:     (int)     ($agent['timeout']     ?? 10),
                sslVerify:   (bool)    ($agent['ssl_verify']  ?? true),
                sslCaBundle: (string)  ($agent['ssl_ca_bundle'] ?? ''),
                webUrl:      (string)  ($agent['web_url'] ?? ''),
            );
        }

        return $this->agentClientInstance;
    }

    /**
     * Return the agent row for the currently selected agent.
     *
     * Resolution order:
     *   1. In-request cache ($this->selectedAgentCache)
     *   2. Session value 'selected_agent_id' → load from DB
     *   3. First enabled agent in the database (auto-select)
     *
     * Saves the resolved agent ID back to the session so subsequent pages
     * continue using the same agent without requiring an explicit selection.
     *
     * @throws \RuntimeException When the agents table is empty (no agents configured).
     *
     * @return array<string, mixed>
     */
    protected function selectedAgent(): array
    {
        if ($this->selectedAgentCache !== null) {
            return $this->selectedAgentCache;
        }

        $pdo  = Connection::getInstance()->getPdo();
        $repo = new AgentRepository($pdo);

        // Check URL parameter first: notification links carry ?agent_id=X so
        // clicking them switches to the correct agent even after session expiry.
        $urlAgentId = isset($_GET['agent_id']) ? (int) $_GET['agent_id'] : 0;
        if ($urlAgentId > 0) {
            $agent = $repo->findById($urlAgentId);
            if ($agent !== null && (bool) $agent['enabled']) {
                SessionManager::set('selected_agent_id', $urlAgentId);
                $this->selectedAgentCache = $agent;
                return $agent;
            }
        }

        // Try the session-persisted agent ID first
        $agentId = (int) SessionManager::get('selected_agent_id', 0);

        if ($agentId > 0) {
            $agent = $repo->findById($agentId);
            if ($agent !== null && (bool) $agent['enabled']) {
                $this->selectedAgentCache = $agent;
                return $agent;
            }
        }

        // Fall back to the first enabled agent
        $agents = $repo->findEnabled();

        if (empty($agents)) {
            throw new \RuntimeException(
                'No agent configured. Please add at least one agent on the Settings page.'
            );
        }

        $agent = $agents[0];
        SessionManager::set('selected_agent_id', $agent['id']);

        $this->selectedAgentCache = $agent;
        return $agent;
    }

    /**
     * Return a Translator instance (created on first call).
     *
     * @return Translator
     */
    protected function translator(): Translator
    {
        if ($this->translatorInstance === null) {
            $this->translatorInstance = new Translator($this->config);
        }

        return $this->translatorInstance;
    }

    /**
     * Return true when the request expects a JSON response (?_json=1).
     *
     * Used by action methods to short-circuit rendering and emit data for
     * AJAX polling without adding new routes.
     *
     * @return bool
     */
    protected function isJsonRequest(): bool
    {
        return isset($_GET['_json']) && $_GET['_json'] === '1';
    }

    /**
     * Emit a JSON response, set the appropriate Content-Type header, and return.
     *
     * Callers must return immediately after this call; it does not exit().
     *
     * @param array<string,mixed> $data   Data to encode as JSON.
     * @param int                 $status HTTP status code (default 200).
     *
     * @return void
     */
    protected function jsonResponse(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Render an error page inside the standard layout.
     *
     * @param int    $code        HTTP status code to set (e.g. 500).
     * @param string $messageKey  Translation key for the user-facing error message.
     * @param string $currentPath Current request path for nav highlighting.
     *
     * @return void
     */
    protected function renderError(int $code, string $messageKey, string $currentPath = '/'): void
    {
        http_response_code($code);

        $translator = $this->translator();
        $message    = $translator->t($messageKey);
        $title      = (string) $code;

        $this->render('error.php', $title, [
            'errorCode'    => $code,
            'errorMessage' => $message,
        ], $currentPath);
    }

    /**
     * Return a HostAgentClient for the currently selected agent with a custom timeout.
     *
     * Unlike agentClient(), this always creates a fresh instance and is not cached.
     * Use for long-running operations (e.g. prune + OPTIMIZE TABLE) that exceed the
     * agent's default request timeout.
     *
     * @param int $timeout Request timeout in seconds.
     *
     * @return HostAgentClient
     */
    protected function agentClientWithTimeout(int $timeout): HostAgentClient
    {
        $agent = $this->selectedAgent();

        return new HostAgentClient(
            logger:      $this->logger,
            agentUrl:    (string) $agent['url'],
            hmacSecret:  (string) $agent['hmac_secret'],
            userId:      SessionManager::getUserId()   ?? 0,
            username:    SessionManager::getUsername() ?? 'system',
            timeout:     $timeout,
            sslVerify:   (bool)   ($agent['ssl_verify']   ?? true),
            sslCaBundle: (string) ($agent['ssl_ca_bundle'] ?? ''),
            webUrl:      (string) ($agent['web_url'] ?? ''),
        );
    }

    /**
     * Build a HostAgentClient for an arbitrary agent DB row.
     *
     * Used by controllers that need to communicate with an agent other than the
     * currently selected one (e.g. TransferController, MaintenanceController).
     *
     * @param array<string, mixed> $agent Agent DB row.
     *
     * @return HostAgentClient
     */
    protected function buildClientFor(array $agent): HostAgentClient
    {
        return new HostAgentClient(
            logger:      $this->logger,
            agentUrl:    (string) $agent['url'],
            hmacSecret:  (string) $agent['hmac_secret'],
            userId:      SessionManager::getUserId()   ?? 0,
            username:    SessionManager::getUsername() ?? 'system',
            timeout:     (int)    ($agent['timeout']      ?? 10),
            sslVerify:   (bool)   ($agent['ssl_verify']   ?? true),
            sslCaBundle: (string) ($agent['ssl_ca_bundle'] ?? ''),
            webUrl:      (string) ($agent['web_url'] ?? ''),
        );
    }

    /**
     * Build an agent-aware path for redirects.
     *
     * Appends ?agent_id=X (or &agent_id=X) to $path so that after a redirect
     * the browser URL carries the agent context explicitly — necessary when
     * job IDs are only unique per agent (not globally).
     *
     * @param string $path Relative URL path (may already contain query string).
     *
     * @return string Path with agent_id appended, or original path when no agent selected.
     */
    protected function agentPath(string $path): string
    {
        try {
            $agentId = (int) ($this->selectedAgent()['id'] ?? 0);
        } catch (\Throwable) {
            $agentId = 0;
        }

        if ($agentId <= 0) {
            return $path;
        }

        $sep = str_contains($path, '?') ? '&' : '?';
        return $path . $sep . 'agent_id=' . $agentId;
    }

    /**
     * Resolve a filter parameter from GET, falling back to a persistent cookie.
     *
     * Resolution order:
     *   1. If ?_reset is present in the request, expire the cookie and return $default.
     *   2. If the named GET key is present, use its value (even empty).
     *   3. If $persist is true, fall back to the stored cookie value.
     *   4. Otherwise return $default.
     *
     * When $persist is false (direct/deep-link mode) the resolved value is never
     * written back to the cookie, so the user's manually configured filter state
     * is not overwritten by programmatically generated link parameters.
     *
     * @param string $get     Name of the GET query parameter.
     * @param string $cookie  Cookie name to read from / write to.
     * @param string $default Value returned when absent from both GET and cookie.
     * @param bool   $persist When false, cookie is neither read nor written (direct-link mode).
     *
     * @return string Resolved, trimmed filter value.
     */
    protected function filterParam(string $get, string $cookie, string $default = '', bool $persist = true): string
    {
        // Qualify the cookie name with the active agent ID so each agent has its
        // own persistent filter state.  The ID is already in the session — no DB
        // call required here.
        $agentId = (string) ($_SESSION['selected_agent_id'] ?? '0');
        $cookie  = $cookie . '_a' . $agentId;

        // User clicked "reset filters" – clear the cookie and return the default.
        if (isset($_GET['_reset'])) {
            setcookie($cookie, '', [
                'expires'  => time() - 1,
                'path'     => '/',
                'samesite' => 'Lax',
                'httponly' => true,
            ]);
            return $default;
        }

        // Explicit GET value (including empty string) takes precedence over cookie.
        if (array_key_exists($get, $_GET)) {
            $value = trim((string) $_GET[$get]);
        } elseif ($persist) {
            // Cookie fallback only in normal (non-direct) mode.
            $value = isset($_COOKIE[$cookie]) ? (string) $_COOKIE[$cookie] : $default;
        } else {
            // Direct-link mode: absent GET param → default (ignore saved cookie).
            $value = $default;
        }

        // Persist the resolved value only when not in direct-link mode.
        if ($persist) {
            setcookie($cookie, $value, [
                'expires'  => time() + 30 * 24 * 3600,
                'path'     => '/',
                'samesite' => 'Lax',
                'httponly' => true,
            ]);
        }

        return $value;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Resolve the agent version strings (app version + container version).
     *
     * The values are fetched once from the selected agent's /health endpoint
     * and cached per agent ID in the session for 5 minutes to avoid a
     * redundant HTTP call on every page load.
     *
     * Returns ['unknown', 'unknown'] when the agent is unreachable or when
     * no agent is configured yet.
     *
     * @return array{0: string, 1: string} [appVersion, containerVersion]
     */
    private function resolveAgentVersion(): array
    {
        // Scope cache keys to the selected agent so that switching agents
        // immediately shows the correct version in the footer.
        try {
            $agentId = (int) ($this->selectedAgent()['id'] ?? 0);
        } catch (\Throwable) {
            return ['unknown', 'unknown'];
        }

        $cacheKey = '_cm_agent_version_' . $agentId;
        $ttlKey   = '_cm_agent_version_ts_' . $agentId;
        $ttl      = 300; // 5 minutes

        // Return cached value if it is still fresh
        if (
            isset($_SESSION[$cacheKey], $_SESSION[$ttlKey])
            && (time() - (int) $_SESSION[$ttlKey]) < $ttl
        ) {
            return (array) $_SESSION[$cacheKey];
        }

        // Fetch from the agent /health endpoint
        try {
            $health           = $this->agentClient()->get('/health');
            $appVersion       = isset($health['version'])           ? (string) $health['version']           : 'unknown';
            $containerVersion = isset($health['container_version']) ? (string) $health['container_version'] : 'unknown';
        } catch (\Throwable) {
            $appVersion       = 'unknown';
            $containerVersion = 'unknown';
        }

        $result = [$appVersion, $containerVersion];

        $_SESSION[$cacheKey] = $result;
        $_SESSION[$ttlKey]   = time();

        return $result;
    }

    /**
     * Persist the current request URI as the last visited page for the active agent.
     *
     * Called at the start of every render() so the session always reflects the
     * most recently rendered page per agent.  Login and logout paths are excluded
     * because restoring them after an agent switch would be confusing.
     */
    private function saveLastPage(): void
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');

        if ($uri === '' || str_starts_with($uri, '/login') || str_starts_with($uri, '/logout')) {
            return;
        }

        $agentId = (int) ($_SESSION['selected_agent_id'] ?? 0);
        if ($agentId > 0) {
            $_SESSION['_cm_last_page_' . $agentId] = $uri;
        }
    }

    /**
     * Build an absolute path to a template file.
     *
     * @param string $relative Relative path under templates/ (e.g. 'cron/list.php').
     *
     * @return string Absolute file-system path.
     */
    private function templatePath(string $relative): string
    {
        // __DIR__ is web/src/Controller – go up two levels to reach web root
        return dirname(__DIR__, 2) . '/templates/' . $relative;
    }
}
