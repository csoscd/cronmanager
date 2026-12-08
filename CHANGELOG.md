# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

---

## [7.5.1] – 2026-12-08

### Security

- **PHPMailer 6.12.0 → 7.5.0** – on 2026-12-04 eight security advisories were published
  for all PHPMailer versions below 7.4.0; no fixed 6.x release exists. Affected areas:
  data remaining in the input buffer after STARTTLS being read as if it were encrypted,
  header injection via `Priority`, MIME-type and DKIM properties, address injection in
  SMTPUTF8 mode with non-SMTP mailers, unescaped backslashes in attachment filenames,
  malformed punycode addresses with a mismatched `CharSet`, and a ReDoS in `html2text()`.
  Composer refuses to resolve the old `^6.8` constraint since then, so any `composer update`
  failed; `composer install` from the existing lock file still installed the vulnerable
  version.
  - `composer.json`: constraint raised from `^6.8` to `^7.4` (minimum version containing
    all fixes).
  - `composer.lock`: only `phpmailer/phpmailer` was updated; all other packages are unchanged.
  - No code changes required: 7.0.0 is functionally identical to 6.11.1, the only breaking
    change (static `lang()`/`setLanguage()`) affects subclasses only, and the project neither
    subclasses PHPMailer nor calls these methods.

### Added

- **`DependencySecurityTest`** (4 tests, `tests/Integration/Infrastructure/`): asserts that the
  PHPMailer constraint and the locked version are ≥ 7.4.0, that `composer.lock` matches the
  constraint's major version, and that no code subclasses PHPMailer or calls
  `setLanguage()`/`lang()` on an instance (incompatible with 7.x).

### Documentation

- `SECURITY.md`: library table updated (`phpmailer/phpmailer` `^7.4`; added the previously
  missing `dragonmantank/cron-expression` and `lorisleiva/cron-translator`); note that the
  `composer audit` CI job only detects new advisories on the next push.
- `HOST-AGENT.md`: update section explains that `deploy.sh` never overwrites an existing
  `/opt/phplib/composer.json`, with the command to raise PHPMailer on the host.
- `TEST.md`: new test class documented.

### Upgrade notes

- **Docker mode**: no action required – the images install PHPMailer 7.5.0 from `composer.lock`.
- **Host mode** (shared `/opt/phplib`): run
  `cd /opt/phplib && sudo composer require --update-no-dev phpmailer/phpmailer:^7.4`
  on the host, then restart the host agent.

Branch: `fix/v7.5.1-phpmailer-security`

---

## [7.5.0] – 2026-11-28

### Added

- **Performance-Log-Bereinigung** (`POST /maintenance/perflog/prune`): neuer Agent-Endpunkt,
  der Einträge aus der `performance_log`-Tabelle löscht, die älter als die konfigurierbare
  Aufbewahrungsfrist sind. Der Endpunkt läuft auch dann, wenn die Performance-Monitor-Funktion
  deaktiviert ist, damit nach einer Deaktivierung angesammelte Daten automatisch bereinigt werden.
  Nach dem Löschen wird die InnoDB-Fragmentierung geprüft; liegt `data_free / (data_free +
  data_length + index_length)` bei ≥ 20 %, wird `OPTIMIZE TABLE performance_log` ausgeführt.

- **Performance-Log-Aufbewahrungszeit** (Agent-Einstellungen): das Performance-Monitor-Formular
  in den Agenten-Einstellungen erhält ein neues Feld **Performance-Log-Aufbewahrung (Tage)**
  (`log_retention_days`, Standard: 30). Der Wert wird in `agent_settings.performance_monitor`
  gespeichert und vom Prune-Endpunkt ausgelesen.

- **Fragmentierungsprüfung nach Prune** (`MaintenanceLogsPruneEndpoint`): nach dem Löschen alter
  `execution_log`-Einträge wird ebenfalls die InnoDB-Fragmentierung geprüft; bei ≥ 20 %
  Fragmentierung wird `OPTIMIZE TABLE execution_log` ausgeführt. Die Antwort enthält das neue
  Feld `optimized_execution_log`.

- **REST-API-Endpunkt** `POST /api/v1/maintenance/perflog/prune` (Scope `maintenance:write`):
  löst die Performance-Log-Bereinigung für den ausgewählten Agenten aus. Gibt `deleted`,
  `optimized` und `retention_days` zurück.

- **UI-Schaltfläche**: neuer Abschnitt „Performance-Log: Bereinigung" auf der Wartungsseite
  mit Bestätigungsdialog, Flash-Meldungen (Erfolg / kein Eintrag gelöscht / Fehler) sowie
  Internationalisierung (DE/EN).

- **CLI-Prune** (`prune-logs.php`): das nächtliche CLI-Skript ruft nun zusätzlich
  `MaintenancePerfLogPruneEndpoint::prune()` auf und protokolliert die Ergebnisse.

### Changed

- `POST /maintenance/logs/prune` Antwort: neues Feld `optimized_execution_log` (bool) ergänzt.

### Fixed

- **Automatischer Prune-Cronjob fehlte (Docker + Host-Modus)**: `entrypoint.sh` und `deploy.sh`
  installierten keinen Cron-Eintrag für `prune-logs.php`, weshalb die nächtliche Log-Bereinigung
  nie automatisch lief. Ebenso fehlte in `deploy.sh` der Eintrag für `check-limits.php`
  (Ausführungslimit-Prüfung, Silence-Detection). Beide Einträge werden nun in
  `/etc/cron.d/cronmanager-limits` (jede Minute) und `/etc/cron.d/cronmanager-prune` (02:00 Uhr)
  geschrieben — `entrypoint.sh` beim Container-Start, `deploy.sh` beim Host-Agent-Deployment.

- **Prune-Timeout**: Prune-Anfragen (`/maintenance/logs/prune`, `/maintenance/perflog/prune`)
  schlugen mit HTTP 499 fehl, weil der Standard-Guzzle-Timeout von 10 Sekunden für ein
  `DELETE` über mehrere Millionen Zeilen + optionales `OPTIMIZE TABLE` zu kurz ist.
  `MaintenanceController` und `MaintenanceApiController` verwenden jetzt einen 300-Sekunden-
  Timeout für beide Prune-Endpunkte. Der nginx `proxy_read_timeout` im Agent-Container wurde
  für die Pfade `/maintenance/logs/prune` und `/maintenance/perflog/prune` von 60 auf
  300 Sekunden erhöht.

---

## [7.4.1] – 2026-11-17

### Fixed

- **`agent-healthcheck.sh`: TLS default mismatch** – the health-check script defaulted
  `AGENT_TLS_ENABLED` to `false`, while `entrypoint.sh` defaults it to `true`. On deployments
  that rely on the default (i.e. `AGENT_TLS_ENABLED` is not set explicitly), the health check
  hit `http://` while nginx served only `https://`, causing the container to report `Unhealthy`
  immediately after the first check cycle. Fixed by aligning the default in
  `agent-healthcheck.sh` to `true`.

---

## [7.4.0] – 2026-11-17

### Added

- **Web-pool TLS support** (`web_pool_url` per agent): completing the dual-pool architecture
  introduced in v7.3.0. When an agent runs with `AGENT_WEB_PORT`, the agent container's nginx
  now also terminates TLS on that port (second `server {}` block, internal PHP on `127.0.0.1:18866`),
  making the web pool accessible over encrypted cross-network connections. Each agent in the web UI
  gains an optional **Web-Pool-URL** field (`web_url` column in the `agents` table). When set,
  `HostAgentClient` routes all web UI requests to this URL instead of the main exec-pool URL —
  no method-level routing required because `cron-wrapper.sh` calls the agent directly and never
  uses `HostAgentClient`. The `GET /api/v1/agents` endpoint exposes the new field as `web_pool_url`.
  Existing installations without `AGENT_WEB_PORT` are fully unaffected (`web_url = NULL`,
  `HostAgentClient` falls back to the existing `url`).

- **Agent Docker health check** (`agent-healthcheck.sh`): a TLS-aware shell script is now baked
  into the agent Docker image (`/usr/local/bin/agent-healthcheck.sh`) and registered as the
  container `HEALTHCHECK`. It verifies both the exec pool and (when `AGENT_WEB_PORT` is set) the
  web pool via their nginx-exposed ports — in TLS mode using `--insecure` for self-signed
  certificates — so a crashed nginx layer or a failed PHP pool is detected and the container
  transitions to `Unhealthy`. Both `docker-compose-full.yml` and `docker-compose-agent.yml`
  include the `healthcheck` block. `curl` is added to the agent image's installed packages.

- **Web-pool fallback with warning banner**: `HostAgentClient` now automatically falls back to the
  exec-pool URL when the web pool raises a `ConnectException`, sets `$fallbackActive = true`, and
  logs a warning. All subsequent requests in the same page load use the exec pool. The layout
  (`layout.php`) shows an amber banner in the topbar when the fallback is active, indicating that
  the web pool is unreachable. The fallback covers all HTTP methods (GET, POST, PUT, DELETE) and
  the parallel `getMultiple()` path.

- **Dual-Pool badge and Degraded status in the agents list**: the agents settings page now shows
  an indigo `Dual-Pool` badge next to the agent name when a `web_pool_url` is configured. The
  async health-check ping (`POST /settings/agents/{id}/test`) now independently tests both pools;
  when the exec pool is reachable but the web pool is not, the status badge shows amber `Degraded`
  with a tooltip explaining the situation. Only when both pools are healthy does the badge show
  green `Online`.

---

## [7.3.0] – branch: `feature/v7.3.0`

### Added

- **Dual-pool agent mode** (`AGENT_WEB_PORT`): a second PHP built-in server instance can
  be started inside the agent container by setting the `AGENT_WEB_PORT` environment
  variable (e.g. `AGENT_WEB_PORT=8866`). Both instances run the same `agent.php` codebase
  with no code changes — separation is purely at the deployment level.
  - The main pool (always-on, `AGENT_PORT`) is reserved for `cron-wrapper.sh` calls
    (`/execution/start`, `/execution/finish`, `GET /crons/{id}`, etc.) — the
    operationally critical path that must never be starved.
  - The optional web pool (`AGENT_WEB_PORT`) handles all browser/API reads (job list,
    history, timeline, export, settings). Point the web container at this pool by setting
    `AGENT_URL=http://cronmanager-agent:<AGENT_WEB_PORT>`.
  - Worker count is controlled independently: `PHP_CLI_SERVER_WORKERS` for the main pool
    (default 8), `PHP_CLI_WEB_SERVER_WORKERS` for the web pool (default 6).
  - Fully backwards-compatible: without `AGENT_WEB_PORT` the behaviour is identical to
    all prior versions (single pool on `AGENT_PORT`).
  - `docker/agent/entrypoint.sh`: starts the web pool in the background (before the main
    `exec` that becomes the foreground process). `tini` (PID 1) reaps both pools on
    container stop.
  - `agent/bin/start-agent.sh`: dual-pool mode uses a `trap EXIT/TERM/INT` to terminate
    both PHP processes when systemd stops the service; single-pool mode is unchanged
    (`exec` → systemd tracks the PHP PID directly).
  - `config.json`: `agent.web_port` and `agent.web_workers` are written only when
    `AGENT_WEB_PORT` is set.

### Tests

- 13 new integration tests (`DualPoolConfigTest`): structural checks on `entrypoint.sh` (AGENT_WEB_PORT handling, background startup, config.json keys, env-var documentation); structural checks on `start-agent.sh` (web_port config read, dual-pool branch, trap pattern, single-pool exec path retained); functional verification of the PHP config-generation snippet (web_port/web_workers present/absent based on AGENT_WEB_PORT); README.md env-var documentation checks.

---

## [7.2.0] – branch: `feature/v7.2.0`

### Added

- **Successor warning on job deactivation** (Issue #124): deactivating a job that has active successor jobs in a dependency chain now triggers a confirmation dialog instead of silently deactivating.
  - Agent returns HTTP 409 Conflict with an `affected_successors` array when a job is deactivated without `force: true` or `cascade: true`.
  - Bulk deactivation (`POST /crons/bulk/status`) returns HTTP 409 with an `affected_jobs` array when any selected job has active successors.
  - Three options: **Cancel** (abort), **Force** (deactivate the selected jobs only, leave successors active), **Cascade** (deactivate the selected jobs and all their transitive successors).
  - Predecessor badge in the job list shows an amber ⚠ icon when the predecessor is currently inactive.
  - New agent endpoints: `GET /crons/{id}/successors` and `POST /crons/bulk/successors` for pre-check AJAX calls from the web UI and external API.
  - External REST API: `PUT /api/v1/jobs/{id}` accepts `force` and `cascade` flags and passes through the 409 Conflict response body unchanged.
  - New external REST API endpoint `POST /api/v1/jobs/bulk/status` (`jobs:write`): activate/deactivate multiple jobs; supports `force`/`cascade`; returns 409 Conflict with `affected_jobs` when active successors block deactivation.
  - New external REST API endpoint `GET /api/v1/jobs/{id}/successors` (`jobs:read`): returns BFS-reachable active successors for a single job.
  - New external REST API endpoint `POST /api/v1/jobs/bulk/successors` (`jobs:read`): returns active successors for a set of jobs (pre-check for bulk deactivation).

- **Free-text notes field** (`notes`) on jobs:
  - Optional plain-text textarea in the job edit form (new "Notizen" tab).
  - Shown in the job detail view only (not in the job list).
  - Included in full-text server-side search (`?q=`).
  - Audit-logged as `notes_changed: true` on change (content is never logged).
  - Included in CSV export (`notes` column after `description`).
  - New database migration: `023_job_notes.sql` (`ALTER TABLE cronjobs ADD COLUMN notes TEXT NULL DEFAULT NULL`).

- **Server-side filtering for job list** (agent `GET /crons`): previously all filtering was done client-side in PHP; it is now delegated to SQL in the agent. Supported query parameters: `q` (full-text search on description, command, notes, and id), `active` (0/1), `exec_type` (schedule/requires/triggered_by), `tag`, `user`, `target`. The `search` parameter remains a backwards-compatible alias for `q` in the external REST API.

### Changed

- `GET /api/v1/jobs`: the `search` query parameter is now mapped to the agent's `q` parameter (previously mismatched and had no effect); `exec_type` added.
- 409 responses from the agent are now forwarded unchanged by `BaseApiController::handleAgentException()` instead of being converted to 502.

### Tests

- 6 new unit tests (`DependencyRepositoryTest`): `findActiveSuccessorsRecursive` BFS logic — empty input, direct successor, transitive chain, cycle guard, job with no successors, multiple roots.
- 7 new integration tests (`NotesAndSuccessorConflictTest`): notes store/clear and 409/force/cascade for `CronUpdateEndpoint` and `CronBulkStatusEndpoint`.
- 11 new integration tests (`CronListFiltersAndSuccessorsEndpointTest`): `CronListEndpoint` q/notes/active/exec_type filters (incl. combination), and `SuccessorsEndpoint` single + bulk for has/has-no successors.
- 14 new integration tests (`JobsApiControllerBulkAndSuccessorsTest`): auth (401), input validation (400), and agent resolution (404) for all three endpoints (Group A, 10 tests); proxy behaviour with mocked Guzzle client — 200/409 forwarding for bulk/status, and 200 forwarding for single/bulk successors (Group B, 4 tests).

---

## [7.1.1] – branch: `feature/v7.1.1`

### Added

- **REST API: `?agent_id=` query parameter for agent selection**: all external API endpoints (`/api/v1/*`) now accept an optional `?agent_id=<id>` query parameter in addition to the existing `X-Agent-Id` request header. The header takes precedence when both are supplied; omitting both selects the first enabled agent (default, unchanged). This makes multi-agent API calls easier to test and invoke without custom headers — e.g. `POST /api/v1/jobs/155/execute?agent_id=1`.

### Fixed

- **`JobsApiController` now uses the constructor-injected `$this->pdo`** instead of `Connection::getInstance()->getPdo()`. All methods in `JobsApiController` previously bypassed the injected PDO and initialised a redundant singleton, which also prevented integration tests from running in environments where the web-config log directory does not exist (e.g. CI runners). Aligns `JobsApiController` with `AgentsApiController` and all other API controllers.

### Tests

- 4 new integration tests (`BaseApiControllerAgentSelectionTest`) cover the `?agent_id=` query parameter behaviour: unknown agent → 404; key agent-scope restriction → 403; `X-Agent-Id` header takes precedence over query param → 404; no agents configured → 502.

---

## [7.1.0] – branch: `feature/v7.1.0`

### Added

- **Dependency visualization in job list and detail page** (Issue #123):
  - Job list (`/crons`): jobs that are part of a dependency chain now show compact dependency badges below their name. A coloured predecessor badge (purple = triggered\_by, indigo = requires) links to the direct predecessor; its hover tooltip shows the full chain context (`#1 → #3 → [this] → #8, #9`). Each successor gets its own grey badge linking to that job, with the job description as tooltip.
  - Job detail page: a new **Abhängigkeiten** section appears when the job is part of a chain. It shows the full upstream predecessor chain (from root to this job) and an indented downstream successor tree built from the entire job set.
  - Implemented without a new agent endpoint: the bidirectional graph (`predOf` / `succOf`) is derived from the full job list already fetched by both controllers. A cycle guard prevents infinite traversal.

- **`acknowledged_state` filter for history and timeline API endpoints** (Issue #133):
  - `GET /api/v1/jobs/{id}/history` and `GET /api/v1/timeline` now accept `?acknowledged_state=open|closed`.
  - `open` returns only unacknowledged executions (`acknowledged_at IS NULL`).
  - `closed` returns only acknowledged executions (`acknowledged_at IS NOT NULL`).
  - Omitting the parameter returns all executions (default, backwards-compatible).
  - The existing `unacknowledged_only=1` parameter is kept as a **deprecated alias** for `acknowledged_state=open`.

### Fixed

- `GET /api/v1/jobs/{id}/history`: the `unacknowledged_only` parameter was accepted by the API but never forwarded to the agent — it had no effect since v6.2.0 when it was introduced. Fixed by the `acknowledged_state` refactor.
- **`MailNotifier`: PHP 8.4 deprecation in `buildSilenceHtmlBody()` and `buildRecoveryHtmlBody()`**: both private methods had an optional parameter (`$webAgentId = 0`) declared before a required parameter (`callable $e`), which is deprecated in PHP 8.4. Fixed by moving `callable $e` before `int $webAgentId = 0` in both signatures and their call sites.
- **Test suite: `ProfileControllerAuthTest` and `UserControllerAuthTest` caused silent `exit(0)`**: both test classes set `$_SESSION` with a flat structure (`user_id`, `role` etc. as top-level keys) instead of the nested structure `$_SESSION['_cronmanager_user']['id']` that `SessionManager::getUserId()` / `::getRole()` / `::hasRole()` actually read. The mismatch caused `ProfileController::update()` to treat every test run as unauthenticated and call `Response::redirect('/login')` → `exit(0)`, terminating PHPUnit before the remaining test classes could run.

### Tests

- Added `VersionConsistencyTest`: 16 integration tests that verify `web/VERSION` and `agent/VERSION` are in sync, follow semantic versioning, and that `CHANGELOG.md`, `README.md`, and `API.md` each reference the current version — acts as a release gate.
- Added integration tests for all Issue #128 fixes:
  - `ExecutionFinishEndpointTest::triggeredByDispatchIsSkippedForRetryExecutions` (Fix #1): verifies trigger-state is not written for `retry_attempt > 0` executions.
  - `ExecutionStartEndpointTest::triggerStateRowIsConsumedAtomicallyAndSecondCallFallsBackToScheduled` (Fix #2): verifies the `DELETE … RETURNING` atomicity — trigger-state is claimed exactly once; a subsequent call falls back to `trigger_type='scheduled'`.
  - `DependencyCheckEndpointTest::dbErrorInCheckRequiresReturns500FailClosed` (Fix #3): verifies HTTP 500 (fail-closed) when `checkRequires()` encounters a `PDOException`. Also adds happy-path and unsatisfied-dependency coverage for `DependencyCheckEndpoint` (5 tests total in new `DependencyCheckEndpointTest`).
  - `ExecuteNowEndpointTest::scheduledAtInResponseMatchesCronScheduleTime` (Fix #5): verifies `scheduled_at` time matches the cron schedule fields.
  - `CronCreateEndpointTest::createJobWithTriggeredByDependencyIncludesTriggerDelayMinutesInResponse` (Fix #6): verifies `dependency.trigger_delay_minutes` is present in `POST /crons` response.
  - `DependencyRepositoryTest`: 6 new unit tests for `validateDependency()` (Fix #8): invalid type, self-reference, negative/zero field values, negative exit codes.

### Fixed (Issue #128 – Code Review v7.0.0: Job Dependencies)

- **#128-1 `triggered_by`-jobs fired on every retry** (`ExecutionFinishEndpoint`): downstream jobs now only trigger when `retry_attempt = 0` (root execution). Retries within a chain no longer cause N+1 duplicate downstream executions.
- **#128-2 Race condition in trigger-state claim** (`ExecutionStartEndpoint`): the non-atomic SELECT + DELETE pair is replaced with a single `DELETE … RETURNING` statement (MariaDB 10.3+). Only one concurrent caller can now claim a trigger-state row; the other falls back to `trigger_type='scheduled'`.
- **#128-3 Fail-open on DB error in dependency check** (`DependencyCheckEndpoint`): a `PDOException` in `checkRequires()` now returns HTTP 500 instead of `satisfied=true`. The cron-wrapper's existing 5xx retry loop (v2.9.3) will re-check once the DB recovers.
- **#128-4 Inverted null-check in `json_get_nested()`** (`cron-wrapper.sh`): `!\$v !== null` (always `true`) corrected to `\$v !== null`, so fields with an explicit `null` value are correctly suppressed.
- **#128-5 `scheduledAt` display time off-by-one** (`ExecuteNowEndpoint`): the UI confirmation timestamp now mirrors `OnceSchedule::compute()`'s safety-margin logic (adds 2 min after second :50) instead of always adding 1 min, so the displayed time matches the actual crontab fire time.
- **#128-6 `trigger_delay_minutes` missing from POST /crons response** (`CronCreateEndpoint::fetchCreatedJob()`): the field is now included in the `dependency` object of create responses, consistent with GET and PUT.
- **#128-7 `validateExitCodes` accepted negative values** (`DependencyRepository`): exit codes below 0 are now rejected with a clear error message. Internal sentinels (−4, −7) are not valid user-configurable dependency criteria.
- **#128-8 `validateDependency()` duplicated in Create and Update endpoints**: the ~50-line method was ported to `DependencyRepository::validateDependency()` and both endpoints now delegate to it. A single maintenance point prevents the divergence that caused the v4.4.4 HMAC incident.

### Changed

- **Dark mode: Tailwind CSS now responds to the `.theme-dark` class** (nav-bar toggle) instead of the OS-level `prefers-color-scheme` media query. `tailwind.config.js` updated from the implicit `media` default to `darkMode: ['class', '.theme-dark']`; Tailwind CSS rebuilt.
- **Dark-mode badge contrast** fixed in job list, timeline and detail history:
  - „Inaktiv" status badge: added missing `dark:bg-gray-700 dark:text-gray-300`.
  - „Aktiv" status badge: added missing `dark:bg-green-900 dark:text-green-300`.
  - Tag badges: added missing `dark:bg-purple-900 dark:text-purple-300`.
  - „Bestätigt" (acknowledged) badges (list, timeline, detail history rows): improved contrast from `dark:text-gray-400` to `dark:text-gray-300`.

---

## [7.0.0] – branch: `feature/job-dependencies`

### Added

- **Job Dependencies:** Neue Abhängigkeitstypen zwischen Jobs:
  - **`requires`**: Job behält seinen Cron-Schedule; `cron-wrapper.sh` prüft vor jeder Ausführung via `GET /crons/{id}/dependency-check`, ob der Vorgänger-Job innerhalb von `max_age_minutes` mit einem der konfigurierten Exit-Codes abgeschlossen hat. Bei nicht erfüllter Abhängigkeit wird der Job mit Exit-Code **-7** (Skipped – dependency not met) übersprungen.
  - **`triggered_by`**: Job hat **keinen** Cron-Schedule (`schedule = NULL`); er wird event-driven durch `ExecutionFinishEndpoint` gestartet, sobald der Vorgänger mit einem der konfigurierten Exit-Codes endet. Nutzt die bestehende Run-Now / Once-Entry-Infrastruktur.
- **Neue DB-Tabellen:**
  - `job_dependencies`: UNIQUE KEY auf `job_id` (ein Dependency-Eintrag pro Job); FK mit `ON DELETE RESTRICT` auf Vorgänger und abhängigen Job.
  - `job_dependency_trigger_state`: Brücken-Tabelle zwischen `ExecutionFinishEndpoint` (schreibt) und `ExecutionStartEndpoint` (liest + löscht); spiegelt das `job_retry_state`-Pattern.
- **Neue `execution_log`-Spalten:**
  - `trigger_type ENUM('scheduled','manual','dependency')`: Wie wurde die Ausführung gestartet?
  - `predecessor_execution_id INT NULL`: Audit-Verknüpfung zur Vorgänger-Ausführung.
- **Neue Agenten-Endpunkte:**
  - `GET /crons/{id}/dependency-check`: Von `cron-wrapper.sh` aufgerufen; gibt `{"satisfied": bool, "reason": "..."}` zurück. Fail-open: Bei DB-Fehler wird `satisfied=true` zurückgegeben.
- **Cycle Detection:** Zyklen im Dependency-Graph werden beim Anlegen/Bearbeiten erkannt (Agent: HTTP 422 autoritativ; Web: Early-Feedback via Client-seitiger Validierung). DependencyRepository::detectCycle() traversiert den Graphen aufwärts, max. 100 Knoten.
- **Web-UI-Erweiterungen:**
  - Formular (Erstellen/Bearbeiten): Neue Sektion „Ausführungstyp" (immer sichtbar, nicht aufklappbar) mit drei Radio-Optionen: **Zeitplan** (Standard), **Prüfen vor Ausführung** (`requires`), **Ausgelöst durch Job** (`triggered_by`). Schedule-Feld sichtbar für „Zeitplan" und „Prüfen vor Ausführung", ausgeblendet für „Ausgelöst durch Job". Vorgänger-Dropdown und Exit-Codes sichtbar für beide Dependency-Typen. Max-Alter-Feld nur für „Prüfen vor Ausführung"; Wert `0` = kein Alterslimit.
  - Jobliste: Dependency-Badge in der Schedule-Spalte: Kettenglied-Symbol (requires) bzw. Blitz-Symbol (triggered_by) mit Link auf den Vorgänger-Job.
  - Detail-Ansicht: Dependency-Info im Properties-Block mit Link auf den Vorgänger-Job.
- **Export:** Dependency-Annotation als Kommentar im Crontab-Export; `triggered_by`-Jobs werden mit `# (event-driven – no crontab entry)` markiert.
- **Silence Detection:** `triggered_by`-Jobs (schedule = NULL) werden in `check-limits.php` übersprungen (keine CronExpression verfügbar).
- **`schema.sql`:** Aktualisiert mit allen neuen Tabellen und Spalten aus Migration 021.
- **Migration:** `021_job_dependencies.sql`.
- **Unit Tests:** `DependencyRepositoryTest` (20 Tests) für `exitCodeMatches()` und `validateExitCodes()`.

- **Filter-Bar-Redesign (Joomla-Muster):** `/crons` und `/timeline` erhalten eine zweizeilige, aufklappbare Filter-Bar:
  - **Zeile 1 (immer sichtbar):** Freitextsuche mit Icon, Suche-Button, „Filter-Optionen ▾"-Toggle, „Zurücksetzen"-Link (nur wenn aktiv), Einträge-pro-Seite rechts ausgerichtet.
  - **Zeile 2 (einklappbar):** alle Dropdown-Filter. Zustand wird per `localStorage` (`cm_filter_opts_crons` / `cm_filter_opts_timeline`) gespeichert; beim Seitenaufruf mit aktivem Sekundärfilter wird Zeile 2 automatisch aufgeklappt.
- **Neuer Filter „Ausführungstyp" auf `/crons`:** Filtert nach Abhängigkeitstyp — Zeitplan (kein Dependency-Eintrag), Prüfen vor Ausführung (`requires`), Ausgelöst durch Job (`triggered_by`). Auswertung client-seitig im `CronController` anhand des `dependency`-Felds der Job-Antwort.
- **Suche nach Job-ID auf `/crons`:** Numerische Eingabe im Suchfeld trifft zusätzlich auf die Job-ID — Jobs können jetzt direkt per ID gesucht werden.
- **Trigger-Verzögerung für `triggered_by`-Jobs:** Neues optionales Feld `trigger_delay_minutes` (Default: 0) in `job_dependencies`. Gibt an, wie viele Minuten nach dem Abschluss des Vorgängers gewartet werden soll, bevor der abhängige Job eingeplant wird. 0 = sofort (nächste verfügbare Cron-Minute). Eingabe im Formular nur sichtbar bei Typ „Ausgelöst durch Job". Migration `022_trigger_delay_minutes.sql`.
- **Bulk-Bestätigen:** Neuer Button „Alle bestätigen" auf der Job-Detailseite (im Header der Ausführungshistorie) und neben jedem Bestätigen-Button im Dashboard. Markiert alle noch offenen Fehler eines Jobs in einem einzigen Schritt als bestätigt (nicht nur die angezeigten Einträge). Neuer Agent-Endpunkt `POST /crons/{id}/acknowledge-all`, neuer REST-API-Endpunkt `POST /api/v1/jobs/{id}/acknowledge-all` (Scope: `executions:acknowledge`).

### Changed

- `cronjobs.schedule` ist jetzt nullable (`VARCHAR(100) NULL DEFAULT NULL`) — Pflichtfeld nur für zeitgesteuerte Jobs.
- `CronListEndpoint`, `CronGetEndpoint`, `CronCreateEndpoint`, `CronUpdateEndpoint`, `CronDeleteEndpoint`, `ExecutionFinishEndpoint`, `ExecutionStartEndpoint`: um Dependency-Unterstützung erweitert.
- `DependencyRepository::save()`, `CronCreateEndpoint`, `CronUpdateEndpoint`: neuer Parameter `triggerDelayMinutes`; `CronGetEndpoint`, `CronListEndpoint`: `trigger_delay_minutes` in der Dependency-Antwort.
- `OnceSchedule::compute(int $delayMinutes)`: neuer optionaler Parameter; `ExecutionFinishEndpoint` übergibt beim Triggern den konfigurierten Delay.
- `ExportEndpoint`: `schedule`-Feld nullable; Dependency-Kommentare und Event-driven-Hinweis.
- `cron-wrapper.sh`: Neuer Schritt 2b (Dependency-Check via `GET /crons/{id}/dependency-check`) zwischen dem Abrufen des Job-Befehls und der Ausführung.
- `DependencyRepository::exitCodeMatches()`: Leere Listen geben jetzt `true` zurück (match-any: leeres Feld = immer ausführen, unabhängig vom Exit-Code).
- `DependencyRepository::validateExitCodes()`: Negative Exit-Codes sind jetzt gültig; leere Eingabe ist gültig (bedeutet: alle Codes); Codes > 255 werden weiterhin abgelehnt.
- `AgentHttpException`: Trägt jetzt den dekodierten JSON-Response-Body (`getResponseBody()`); `CronController` nutzt das für eine lokalisierte Darstellung von 422-Validierungsfehlern aus dem Agenten.

### Fixed

- **Export-Download 401/503**: `ExportController` berechnet die HMAC-Signatur korrekt mit userId/userName, sendete diese aber nicht als `X-User-Id`/`X-User-Name`-Header — der Agent las userId=0 und lehnte mit 401 ab. Header werden jetzt mitgesendet.
- **`resync-crontab`: `triggered_by`-Jobs (schedule=NULL) verursachten "bad minute"-Fehler**: PHP wandelte `NULL` in `''` um; `syncEntries` schrieb einen Crontab-Eintrag ohne Schedule. Fix: Jobs mit `schedule = NULL` werden jetzt übersprungen und bestehende Einträge entfernt.
- `DependencyCheckEndpoint`: `max_age_minutes = 0` überspringt die Zeitfenster-Prüfung vollständig — nur der Exit-Code des letzten Vorgänger-Runs wird geprüft.

---

## [6.2.1] – branch: `fix/v6.2.1`

### Fixed

- **Dark Mode: Tabellen-Hover-Effekt korrigiert:** `hover:bg-gray-50` erzeugte im Dark Mode fast weißen Zeilenhintergrund (#f9fafb), weil der Selektor in `brand.css` nicht überschrieben war. Fix: `.hover\:bg-gray-50/100/200:hover` auf subtiles Indigo-Tint (`rgba(129,140,248,.06/.08/.10)`) gesetzt — konsistent mit dem bestehenden Nav-Link-Hover.

- **Dark Mode: höherer Textkontrast für Sekundärtexte:** `--cm-muted` von `#b4b4e0` auf `#dcdcfa` (~13.5:1 auf `#0e0f26`) und `--cm-faint` von `#9898c8` auf `#c4c4ec` (~11:1) angehoben. Betrifft Sidebar-Links, Labels, Footer, alle `.text-gray-400/500/600/700`-Elemente im Dark Mode. Nutzerfeedback: Sekundärtexte waren im Dark Mode zu dunkel und schwer lesbar.

- **`SESSION_IDLE_TIMEOUT` als Umgebungsvariable im Web-Container:** `docker/web/entrypoint.sh` schrieb bisher nur `session.lifetime` in die generierte `config.json`, nicht aber `session.idle_timeout`. Folge: Der server-seitige Idle-Timeout fiel immer auf `$lifetime` zurück — konfigurierbar war nur die Cookie-Lebensdauer, nicht das server-seitige Inaktivitätsfenster. Fix: `SESSION_IDLE_TIMEOUT` wird nun als optionale Umgebungsvariable ausgewertet; fehlt sie, wird `SESSION_LIFETIME` als Fallback verwendet. Beide Werte landen in `config.json` unter `session.lifetime` und `session.idle_timeout`.

---

## [6.2.0] – branch: `feature/dashboard-acknowledge-ux`

### Added

- **Timeline: neuer Status-Filter „Übersprungen (Wartung)":** Der Filter `status=skipped` im Timeline-Dropdown zeigt ausschließlich Ausführungen mit exit_code -4 (Maintenance-Sentinel). Agent: `VALID_STATUSES` um `skipped` erweitert, neue Bedingung `el.exit_code = -4`.

### Fixed

- **`status=failed`-Filter schließt Maintenance-Sentinels (exit_code -4) aus:** Bisher zählte `status=failed` alle Einträge mit `exit_code != 0`, also auch die exit_code-(-4)-Sentinels, die beim Überspringen eines Jobs während einer Wartungszeit gesetzt werden. Folge: Das Dashboard zeigte „Zeige 3 von 3632 unbestätigten Fehlern", obwohl 3629 davon eigentlich Wartungs-Skips waren. Fix: `el.exit_code != -4` zusätzlich in die `failed`-Bedingung aufgenommen. Der clientseitige `-4`-Filter im `DashboardController` entfällt dadurch.

- **Dashboard-Link „Alle in History →" zeigt auf `/timeline` statt `/history`:** `/history` ist kein Web-Route, sondern ein Agent-Endpunkt — der Link führte zu einem 404. Korrigiert auf `/timeline?agent_id=X&status=failed`.

- **Zeitstempel-Konsistenz bei Docker-Deployment:** `ExecutionStartEndpoint` und `ExecutionFinishEndpoint` konvertierten empfangene ISO-8601-Zeitstempel hart-kodiert nach UTC (`new \DateTimeZone('UTC')`). Auf Hosts, bei denen die PHP-Zeitzone im Container von der System-Zeitzone abwich (z.B. `date.timezone=UTC` in `php.ini` bei `/etc/localtime → Europe/Berlin`), wurden Zeitstempel in der falschen Zeitzone gespeichert. Fix: Konvertierung auf `date_default_timezone_get()` umgestellt; zusätzlich wird in allen Agent-Compose-Dateien (`docker-compose-full.yml`, `docker-compose-agent.yml`) die Umgebungsvariable `TZ=${TZ:-Europe/Berlin}` gesetzt, sodass PHP-Timezone und System-Timezone konsistent sind. Das Fallback `date('Y-m-d H:i:s')` war bereits korrekt (nutzt implizit die PHP-Standardtimezone).

### Changed

- **Dashboard: Fehlerzähler zeigt echte Gesamtzahl unbestätigter Fehler:** Das Badge in der Kachel „Aktuelle Fehler" zeigte bisher `failedLast24h` – eine unvollständige Annäherung, die nur die bis zu 10 angezeigten Einträge der letzten 24 h berücksichtigte. Neu: Das Badge zeigt die tatsächliche Gesamtzahl aller unbestätigten Fehler (alle Zeiträume), mit der Beschriftung „offen" statt „(24h)". Dafür wurde im `HistoryEndpoint` des Agenten der neue optionale Parameter `unacknowledged_only=1` eingeführt (`AND el.acknowledged_at IS NULL` im WHERE). Der `DashboardController` nutzt diesen Parameter und fordert genau `limit=10` an; das server-seitige `total`-Feld liefert die Gesamtzahl. Der bisherige Web-seitige `array_slice`-Cap und der Web-seitige `acknowledged_at`-Filter entfallen.

- **Dashboard: „Zeige N von M" Hinweis wenn weitere Fehler vorhanden:** Wenn die Gesamtzahl unbestätigter Fehler die angezeigte Listenlänge (10) übersteigt, erscheint unter der Fehler-Tabelle ein Hinweis „Zeige N von M unbestätigten Fehlern – Alle in History →". Der Hinweis wird im 60-s-AJAX-Poll aktualisiert und zeigt dem Nutzer sofort, dass noch weitere Einträge warten – die bisherige Verwirrung (leeres Dashboard nach Bestätigen von 10 Einträgen, dann nach Reload wieder 10 neue) entfällt.

- **Dashboard: AJAX-Reload der Fehler-Sektion nach Bestätigen:** Nach jedem erfolgreichen AJAX-Acknowledge wird die Fehler-Sektion sofort vom Server neu geladen (`GET /dashboard?_json=1`). Der nächste unbestätigte Fehler füllt automatisch die Liste auf, Badge und Hinweis werden aktualisiert. Technisch: Der Acknowledge-Script feuert das Custom-Event `cm:ack-success`; der Haupt-Script hört darauf und führt `refresh()` aus – keine Code-Duplizierung, keine DOM-Manipulation außer dem sofortigen Entfernen der bestätigten Zeile.

---

## [6.1.0] – branch: `fix/singleton-multi-target`

### Fixed

- **Singleton-Guard bei Multi-Target-Jobs zielspezifisch (closes #147):** `ExecutionStartEndpoint` prüfte beim Singleton-Guard mit `hasRunningExecution()` job-weit (`WHERE cronjob_id = :id AND finished_at IS NULL`), ohne den `target`-Wert zu berücksichtigen. Bei Jobs mit mehreren Targets (z.B. di, dm, dv, dvme) blockierte der erste gestartete Target alle weiteren, obwohl jeder Target eine unabhängige Ausführung auf einem anderen System darstellt. Folge: Pro Scheduler-Tick (und pro „Jetzt ausführen"-Aufruf) erschien in der Ausführungshistorie nur ein einziger Eintrag, obwohl alle Targets laufen sollten. Fix: Neue Methode `hasRunningExecutionForTarget()` (`WHERE cronjob_id = :id AND target = :target AND finished_at IS NULL`). Der Singleton-Guard und der Retry-Pending-Check verwenden nun `hasPendingRetryForTarget()` statt `hasPendingRetry()`, sodass der Guard ausschließlich dann greift, wenn **dasselbe Target** bereits läuft oder auf einen Retry wartet.

---

## [6.0.0] – branch: `feature/v6.0.0`

### Added

- **Acknowledge failed executions (closes #121):** Operator-Users (und höher) können fehlgeschlagene Ausführungen in der Job-Detail-Ansicht und im Dashboard (Kachel „Aktuelle Fehler") als „Bestätigt" markieren oder die Bestätigung wieder aufheben. Bestätigte Fehler werden im Dashboard (Fehlerzähler, Fehler-Liste) unterdrückt und erscheinen in der Job-Liste sowie in der Timeline mit einem gedämpften „Bestätigt"-Badge. Die Aktion ist vollständig im Audit-Log protokolliert (`execution.acknowledged` / `execution.unacknowledged`). REST-API: `POST /api/v1/executions/{id}/acknowledge` und `DELETE /api/v1/executions/{id}/acknowledge` mit neuem Scope `executions:acknowledge`. DB-Migration `020_acknowledge.sql` fügt `acknowledged_at` und `acknowledged_by_user_id` zur `execution_log`-Tabelle hinzu. Auf der Job-Detail-Seite und im Dashboard erfolgen Bestätigen/Zurücknehmen per AJAX (kein Seitenneuladen): im Detail wird die History-Tabelle sofort aktualisiert, im Dashboard verschwindet die Zeile direkt und der Fehlerzähler wird dekrementiert.

### Fixed

- **Dashboard-Statistik: Bestätigte Fehler fälschlicherweise nicht mehr gezählt:** `StatsEndpoint` filterte `acknowledged_at IS NULL` aus den `failed_today`- und `failed_24h`-Zählern heraus. Bestätigte Ausführungen bleiben Fehler und werden weiterhin gezählt; nur die Anzeige-Liste (Kachel „Aktuelle Fehler") blendet sie aus.

- **Kebab-Dropdown – Löschen-Button ohne Funktion:** Der `onclick`-Handler verwendete `json_encode($jobId)` für eine PHP-String-Variable, was `"3"` (mit echten Anführungszeichen) erzeugte und das HTML-Attribut zerbrach. Fix: `(int) $jobId` im Template.
- **Kebab-Dropdown – Kopieren öffnet leeres Formular:** `$agParam` enthielt `&` als Trennzeichen vor `copy_from=`. Browser parsten `&copy` als HTML-Entity `&copy;` (©), wodurch `copy_from` nie in `$_GET` ankam und `$sourceJob = null` blieb. Fix: `&amp;` statt `&` in allen vier Templates, die `$agParam` definieren (`list.php`, `detail.php`, `dashboard.php`, `timeline.php`).
- **Dark-Mode-Kontrast (closes #114):** Mehrere CSS-Custom-Properties in `brand.css` hatten im Dark Mode unzureichendes Kontrastverhältnis (WCAG-Verstoß):
  - `--cm-faint: #44446a` → `#9898c8` (war 2,2:1 auf `--cm-bg-deep`; neu 7,1:1)
  - `--cm-muted: #8888bb` → `#b4b4e0` (neu 9,5:1 auf Surface)
- **Dark-Mode-Hintergründe – helle Tailwind-Klassen:** Fehlende `brand.css`-Overrides für `bg-gray-200`, `bg-green-50`, `bg-amber-50`, `bg-orange-100` und `bg-purple-50` verursachten im Dark Mode helle Inseln mit kontrastarmem Text. Alle fünf Klassen werden nun mit semitransparenten dunklen Varianten überschrieben (analog zu den vorhandenen `bg-green-100`, `bg-red-100` etc.).
- **Undefinierte CSS-Variablen:** `--cm-text-muted` (50+ Template-Stellen) und `--cm-input-bg` (Formulare, Agent-Select) waren in `brand.css` nicht definiert und führten zu unkontrolliertem Farb-Fallback. Beide Variablen sind nun in allen drei Modus-Blöcken (Dark, Light-Media-Query, Light-Class) hinterlegt.

- **Benutzeranlage – Agent-Auswahl ohne URL-Anzeige:** Die Checkbox-Liste im Formular „Benutzer anlegen/bearbeiten" zeigte nur den Agent-Namen ohne URL. Optik und Markup wurden an das API-Key-Formular angeglichen (URL in kleinerem gedämpftem Text, einheitliche Checkbox-Größe `w-4 h-4`, Gap `gap-3`).

### Added

- **Kebab-Dropdown in der Job-Liste (closes #115):** Der „Öffnen"-Button in der Aktionsspalte wird durch ein ⋮-Dropdown-Menü ersetzt. Einträge: _Öffnen_ (alle Nutzer), _Bearbeiten_ (Admin, verlinkt auf `/crons/{id}/edit`), _Kopieren_ (Admin, verlinkt auf `/crons/new?copy_from=…`), _Löschen_ (Admin, rot, öffnet Bestätigungsdialog). Das Dropdown positioniert sich via `position:fixed`, damit es nicht durch `overflow:hidden` des Tabellen-Containers abgeschnitten wird. Das Einzellöschen nutzt das vorhandene Bulk-Formular mit einer temporär injizierten ID; die Bulk-Selektion bleibt dabei unberührt.

### Changed

- **Dark-Mode-Hintergrundfarben:** Leichte Anpassung der Basis-Tokens für konsistentere Blau-Tendenz:
  - `--cm-bg-deep`: `#080812` → `#08091a`
  - `--cm-bg-dark`: `#0d0d1f` → `#0e0f26`
  - `--cm-bg-card`: `#12122a` → `#131428`
  - `--cm-bg-elevated`: `#17173a` → `#161832`
  - `--cm-border`: `#1e1e40` → `#1f2148`

---

## [5.3.0] – branch: `feature/detail-reload-controls`

### Added

- **Job-Detail – AJAX-Reload der Ausführungshistorie:** Statt eines vollständigen `location.reload()` ruft die Seite `GET /crons/{id}?_json=1` ab und ersetzt ausschließlich den `<tbody>` der Ausführungshistorie-Tabelle. Kein Seitenflackern, Scroll-Position und aufgeklappte Output-Bereiche bleiben erhalten. `CronController::show()` rendert im JSON-Modus die Tabellenzeilen serverseitig über ein ausgelagertes Partial (`_detail_history_rows.php`) und gibt `{"has_running": bool, "rows_html": "..."}` zurück. Die Session wird vor dem Agent-I/O geschlossen (`writeClose()`).
- **Job-Detail – Reload-Steuerung im Ausführungshistorie-Header:** Zwei Icon-Buttons in der Kopfzeile des Ausführungshistorie-Abschnitts:
  - **Auto-Reload-Toggle** (Pause-/Play-Icon): schaltet das automatische 10-Sekunden-Polling ein und aus. Zustand wird per `sessionStorage` (Schlüssel `cm_autoreload_<jobId>`) über Seitenbesuche hinweg gespeichert. Standard: ON wenn beim Laden der Seite ein Job läuft, OFF sonst. Wenn ein laufender Job abschließt, stoppt Auto-Reload automatisch.
  - **Manueller Reload** (Refresh-Icon): löst sofort einen AJAX-Fetch aus.
- **`_detail_history_rows.php`:** Neues Partial-Template; enthält die gesamte `<tr>`-Rendering-Logik der Ausführungshistorie. Wird sowohl vom vollen Seitenrender als auch vom JSON-Endpoint eingebunden — keine Duplikation der Badge-/Output-Logik.

### Changed

- Gelber Countdown-Banner (`Job läuft – Seite aktualisiert sich in Xs`) entfernt; die Reload-Steuerung übernimmt diese Funktion.

---

## [5.2.1] – branch: `fix/ansi-escape-in-ssh-output`

### Fixed

- **SSH-Verbindungstest – ANSI/OSC-Escape-Sequenzen:** Remote-Shells senden aus ihren Startup-Dateien (`.bashrc`/`.zshrc`) OSC-Sequenzen (z. B. `\e]11;#RRGGBB\a` zur Hintergrundfarbe) auch bei nicht-interaktiven SSH-Befehlen. Diese landeten bisher ungefiltert im `output`-Feld des SSH-Tests, ließen den Success-Check (`trim($output) === 'ok'`) fehlschlagen und zeigten dem Nutzer fälschlicherweise „Fehlgeschlagen" an — obwohl die Verbindung funktionierte. Neue Hilfsklasse `AnsiStripper` (CSI-, OSC- und Fe-Sequenzen) wird in `SshTestEndpoint` auf die SSH-Ausgabe angewendet.
- **Job-Output – ANSI/OSC-Escape-Sequenzen:** Dieselben Sequenzen wurden via `cron-wrapper.sh` in `execution_log.output` gespeichert und in der UI als Zeichenmüll angezeigt. `ExecutionFinishEndpoint` wendet `AnsiStripper::strip()` beim Einlesen des Outputs an, bevor er in der DB gespeichert wird.
- **Output-Anzeige – Zeilenumbrüche:** Span-Elemente in `dashboard.php`, `detail.php` und `timeline.php` verwendeten `break-all` ohne `whitespace-pre-wrap`; HTML kollabiert `\n` in Inline-Elementen zu Leerzeichen. Ersetzt durch `whitespace-pre-wrap break-words`. Die fehlenden CSS-Regeln wurden in `assets/css/tailwind.css` ergänzt (vorgebauites, gepurgtes Stylesheet enthielt `whitespace-pre-wrap` und `break-words` nicht).

---

## [5.2.0] – branch: `feature/minor-improvements`

### Fixed

- **cron-wrapper.sh – Retry-Logik für alle Agent-Calls:** `GET /crons/{id}` und `POST /crons/{id}/execute/cleanup` werden bei Transport-Fehler oder HTTP 5xx jetzt bis zu 3-mal mit 5 Sekunden Pause wiederholt (`QUICK_MAX_ATTEMPTS=3`, `QUICK_RETRY_INTERVAL=5`). `POST /execution/start` wird ausschließlich bei Transport-Fehler (curl exit ≠ 0) wiederholt — ein gesendeter Request darf nicht dupliziert werden, weil jeder Versuch einen neuen `execution_log`-Row anlegen würde.
- **ExecuteNowEndpoint – Auto-Bereinigung veralteter once-Einträge:** Wenn `hasOnceEntry()` einen bestehenden Eintrag findet, der Zeitplan in der Vergangenheit liegt und kein `execution_log`-Row mit `finished_at IS NULL` (kein laufender Job) existiert, wird der veraltete Marker automatisch via `removeOnceEntries()` entfernt. Der neue Trigger-Request wird dann wie gewohnt verarbeitet. Hintergrund: schlägt der Cleanup-Aufruf des cron-wrappers fehl (Agent kurzzeitig nicht erreichbar), blieb der once-Marker bisher dauerhaft im Crontab — die erneute manuelle Ausführung wurde mit 409 abgewiesen.
- **CrontabManager – `getOnceEntrySchedule()`:** Neue Methode liest den Zeitplan-String (`{min} {hour} {dom} {month} *`) aus dem Crontab-Eintrag, der auf den once-Marker des angegebenen Jobs folgt. Wird von `ExecuteNowEndpoint::isScheduleInPast()` genutzt um veraltete Einträge zu erkennen.
- **Tests – `tearDown()`-Guard:** `CronBulkDeleteEndpointTest` und `ExecuteNowEndpointTest` initialisierten `$crontabDir` nicht mit einem Default-Wert; wenn `parent::setUp()` wegen fehlender Test-DB via `markTestSkipped()` abbrach, führte `tearDown()` zu einem Typed-Property-Initialisierungsfehler. Beide Properties werden jetzt mit `= ''` initialisiert und `rmdirRecursive()` nur aufgerufen wenn der Wert nicht leer ist.
- **ExecuteNowEndpointTest – Szenario 4:** Neuer Integrationstest deckt den Auto-Clean-Pfad ab: staler once-Eintrag mit Zeitplan 1 Stunde in der Vergangenheit + abgeschlossener `execution_log`-Row (exit code 126) → Endpoint gibt 200 zurück, schreibt einen neuen once-Eintrag, entfernt den alten.
- **ExportController – HMAC-Signatur für `/export/download`:** Der Download-Pfad baut die Guzzle-Anfrage manuell (Streaming). Die Signatur verwendete das alte Format ohne `"\0" + userId + "\0" + username`-Felder, die seit v4.3.0 Pflicht sind. Alle Anfragen wurden deshalb mit HTTP 401 abgewiesen und führten zu einem 503 im Browser. Signatur entspricht jetzt dem in `HostAgentClient::sign()` dokumentierten Format.

### Changed

- **Job-Liste (`/crons`) – „Läuft"-Badge:** Wenn ein Job aktuell ausgeführt wird (`finished_at IS NULL` auf dem letzten `execution_log`-Eintrag), zeigt die Spalte „Exit-Code" jetzt einen blauen „Läuft"-Badge anstelle des letzten Exit-Codes. `CronListEndpoint` liefert dafür das neue Feld `is_running` (abgeleitet aus `el_last.finished_at`). Der bisher angezeigte Wert war der Exit-Code der letzten *abgeschlossenen* Ausführung — irreführend wenn der Job gerade läuft.
- **Einzel-Benutzer-Modus (Docker):** Alle User-spezifischen UI-Elemente werden ausgeblendet, wenn der Agent nur einen Linux-User kennt (`count(unique linux_users) <= 1`). Betrifft: User-Filter-Dropdown auf `/crons`, `/timeline` und `/export`, `linux_user`-Spalte in den Tabellen auf `/crons` und `/timeline`, `linux_user`-Spalte in der Fehlertabelle auf dem Dashboard, gesamter „Jobs nach Benutzer"-Block auf dem Dashboard. Die Entscheidung trifft der jeweilige Controller anhand der bereits vorhandenen User-Liste; kein neues API-Feld oder Konfigurationsschalter erforderlich. Fallback `true` in den Templates stellt sicher, dass die Elemente bei fehlendem Wert sichtbar bleiben.
- **Dashboard – Layout-Überarbeitung:** Die zweite Zeile nutzt jetzt `lg:grid-cols-4`; die Fehler-Tabelle belegt 3/4 der Breite (`lg:col-span-3`), das neue Statistik-Widget 1/4 (`lg:col-span-1`). „Jobs nach Benutzer" (Multi-User-Modus) rutscht in eine separate dritte Zeile.
- **Dashboard – Ausgabe-Vorschau in der Fehler-Tabelle:** Die letzte Spalte zeigt die letzten 120 Zeichen des Job-Outputs als `font-mono`-Vorschau mit `title`-Tooltip (vollständiger Text). Lässt sich per `$showOutputPreview = false` am Anfang von `dashboard.php` sofort ausblenden.
- **Dashboard – Ausführungsstatistik-Widget:** Neues `GET /stats`-Endpoint auf dem Agent liefert via zwei INDEX-Range-Scans (`idx_el_started_at`) vier Zähler: ausgeführte und fehlerhafte Ausführungen jeweils für „heute" (seit Mitternacht) und „letzte 24 Stunden". Der Widget-Call wird in denselben `getMultiple()`-Batch wie die übrigen Dashboard-Requests eingebettet (kein Extra-Round-Trip). Lässt sich per `SHOW_EXECUTION_STATS = false` in `DashboardController` ausschalten — deaktiviert sowohl den API-Call als auch die Anzeige.

### Fixed (nachträglich)

- **Dashboard – fehlende Tailwind-Klassen:** `lg:col-span-3` und `lg:col-span-1` fehlten in der vorgenerierten `tailwind.css`; die Fehler-Tabelle belegte deshalb nur eine statt drei Kachel-Breiten. Die fehlenden Media-Query-Regeln wurden in `assets/css/tailwind.css` ergänzt.
- **Dashboard – Ausgabe-Vorschau zeigte Anfang statt Ende:** CSS-Klasse `truncate` (`white-space: nowrap; text-overflow: ellipsis`) kollabierte Zeilenumbrüche und schnitt den Text von rechts ab. Die letzten 120 Zeichen wurden von PHP korrekt ermittelt, aber die CSS-Kürzung versteckte den Schluss des Ausschnitts — genau die Stelle, an der Fehlermeldungen stehen. Ersetzt durch `whitespace-pre-wrap break-words`; der vollständige Tooltip bleibt erhalten.
- **„Läuft"-Badge – inkonsistente Farbe:** Status-Badge war auf der Job-Übersichtsseite blau, auf der Job-Detailseite und in der Monitor-Ansicht hingegen gelb. Alle drei Stellen verwenden jetzt einheitlich die blauen Klassen (`bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200`).

### Documentation

- **HOST-AGENT.md** – neues separates Dokument für die Host-Agent-Installation (systemd-Service direkt auf dem Docker-Host): Architektur-Diagramm, Voraussetzungen, `deploy.sh`-Deployment, Schritte 1–7 (manuell), Konfigurationsreferenz, Crontab lesen, Aktualisieren, Migration zu Docker-Modus.
- **README.md** – auf Docker-Hub-Installation fokussiert; Quick-Start, Prerequisites, Guided Setup und Detailed-Installation-Kapitel entfernt; Host-Agent-Themen zu HOST-AGENT.md verlagert.
- **deploy.sh** – `--docker`-Modus und alle docker-spezifischen Branches entfernt; das Skript dient ausschließlich der Host-Agent-Installation.
- **simple_debian_setup.sh** entfernt (nicht mehr gewartet).

---

## [5.1.0] – branch: `feature/user-management-v2`

### Added (Security Tests – Maßnahmen A+B)

- **AuthTokenRepositoryTest (10 Szenarien):** Vollständige Absicherung der One-Time-Token-Primitive (invite/reset): Rückgabe als 64-hex-Klartext, ausschließliche Speicherung des sha256-Hash in der DB, Invalidierung vorheriger Tokens gleichen Typs, Typ-Isolation (reset-create berührt keine invite-Tokens), find()-Ablehnung bei abgelaufenem/genutztem/falschem Token oder Phantomtoken, Unwiderruflichkeit nach consume(), purgeExpired()-Selektivität.
- **AuthControllerSecurityTest (5 Szenarien):** Sicherheitsinvarianten des AuthControllers: keine User-Enumeration bei unbekannter E-Mail in handleForgotPassword (kein Token-Eintrag im DB), handleReset lehnt abgelaufene und falsch typisierte Tokens ab ohne Passwortänderung, handleInvite-Passwortvalidierung erhält ungültige Token erhalten, Einmal-Nutzung des Reset-Tokens nach consume() (Regressionsschutz für zweiten Anfrageversuch).
- **HmacRejectionTest (6 Szenarien):** Absicherung der HMAC-SHA256-Signaturvalidierung: fehlender Header, korrekte Signatur, Body-Tamper-Erkennung, Pfad-Tamper-Erkennung, falsches Secret. **Regressionsschutz v4.4.4**: fehlender `X-User-Name`-Header → agent.php-Extraktion ergibt `''` (Leerstring) → cron-wrapper-Request (userId=0, username='') wird akzeptiert; ein Rückfall auf `'system'` als Default würde diesen Test zum Scheitern bringen.
- **ApiKeyMiddlewareTest – 3 neue Szenarien:** Scope-Enforcement gegen die reale Profil-Scope-Map: operator-Profil (jobs:read, jobs:execute, maintenance:read) → jobs:execute → 200; operator-Profil → jobs:write → 403; read-only-Profil → jobs:execute → 403 (Viewer-Negativfall).
- **AuditIdentityExtractor:** Neue Klasse `agent/src/Security/AuditIdentityExtractor.php` kapselt die Extraktion der X-User-Id/X-User-Name-Header aus `$_SERVER`. `agent.php` verwendet sie statt der bisherigen Inline-Extraktion; HmacRejectionTest/Szenario 5 ruft dieselbe Klasse auf – ein Rückfall auf `'system'` als Default würde den Test sofort brechen (echter Regressionsschutz für den v4.4.4-Vorfall).

### Added (CI – Maßnahme D)

- **gitleaks Secret-Scanning:** Neuer Job `secret-scanning` in `.github/workflows/security.yml`; läuft parallel zu `dependency-audit` und `semgrep`. Scannt die volle Git-Historie (`fetch-depth: 0`) mit SHA-256-Checksummen-Verifikation des Binaries (Supply-Chain-Härtung) und `--redact` (kein Secret-Text in CI-Logs). Konfiguration über `.gitleaks.toml` (Pfad-basierte Allowlist für bekannte Fake-Werte in Example-Dateien und Test-Fixtures).
- **`.gitleaks.toml`:** Minimale Allowlist: `db.credentials.example`, `docker/.env.example`, `tests/Integration/Endpoints/HmacRejectionTest.php` (64-Hex-Teststring `TEST_SECRET`). Bewusst keine Directory-Exclusion, um Real-Secrets in Fixtures nicht zu übersehen.
- **`API.md`:** Realistisch aussehender Beispiel-API-Key (`cm_aB3x…`) durch offensichtlichen Platzhalter `cm_YOUR_API_KEY_HERE` ersetzt (beide Vorkommen, Zeilen 54 + 241) — didaktisch besser, kein Allowlist-Eintrag nötig.
- **Lokaler Vorab-Scan:** volle Git-Historie (216 Commits) vor CI-Einführung gescannt — kein echtes Secret gefunden.

### Added (Security Tests – Maßnahme H)

- **UserRoutesRegistrar:** Neue Klasse `web/src/Http/UserRoutesRegistrar.php` kapselt die Registrierung aller `/users/*`-Routen in einer statischen `register()`-Methode. `index.php` ruft diese statt der bisherigen 10 inline-`addProtectedRoute`-Aufrufe auf. Beide Aufruforte (index.php und Tests) verwenden exakt dieselbe Code-Strecke; eine fehlende oder falsch konfigurierte Route bricht den Integritätstest sofort.
- **Router::isAuthorized():** Neue public-Methode auf `Router` delegiert an `SessionManager::hasRole()`; ermöglicht Tests der Autorisierungslogik ohne dispatch() (das auch Redirects, CSRF und Output abwickelt).
- **Router::getProtectedRoutes():** Neue public-Methode gibt die interne `$protectedRoutes`-Liste zurück; wird vom Registrierungs-Integritätstest genutzt um sicherzustellen, dass alle erwarteten Routen mit korrekter Rolle vorhanden sind.
- **BaseController::requireAdmin():** Neue protected-Methode als Defense-in-Depth-Gate: setzt HTTP 403 und ruft `exit()` auf, wenn die aktuelle Session nicht die Rolle `admin` trägt. Schützt controller-seitig auch dann, wenn eine Route versehentlich ohne `requiredRole='admin'` registriert würde.
- **UserControllerAuthTest (6 Szenarien):** Registrierungs-Integrität (alle 10 `/users/*`-Schreibrouten mit korrekter Rolle via echter `UserRoutesRegistrar::register()`), `viewer`/`operator` → `isAuthorized('admin')` → false, `admin` → true, Own-Role-Guard-Bedingung (admin ändert eigene Rolle → Guard-Kondition evaluiert zu `true` → DB-Assertion auf Condition-Level, da `Response::redirect()` → `exit()` den direkten Controller-Pfad sperrt), Existenz und Sichtbarkeit von `BaseController::requireAdmin()` via Reflection.
- **ProfileControllerAuthTest (1 Szenario):** `POST /profile` mit `role=admin` und `active=0` im Body → `ProfileController::update()` schreibt weder `role` noch `active` in die DB (validiert über den Validierungsfehler-Pfad, der kein `exit()` auslöst; Success-Pfad verhält sich identisch, da `UPDATE`-Statements nur `email` und `password_hash` referenzieren).

### Added (CI – Maßnahme E)

- **`coverage.yml` – Coverage-Report-Workflow:** Neuer separater GitHub-Actions-Workflow (nicht in `php-tests.yml` integriert, um den Gate-Job nicht zu verlangsamen). Trigger: `pull_request` (non-draft) + `push` auf `main` — läuft nicht bei jedem Feature-Branch-Push, da die volle Integration-Suite mit MariaDB sonst doppelt ausgeführt würde. PCOV als Coverage-Driver (schneller als Xdebug, kein Debugger-Overhead). Kein Hard-Gate auf Abdeckungsprozentsatz (informativ, nicht merge-blockierend).
- **Coverage-Sichtbarkeit via `$GITHUB_STEP_SUMMARY`:** `--coverage-text`-Output wird in die Workflow-Run-Zusammenfassung geschrieben — prominent auf der GitHub-UI-Seite sichtbar ohne externe Marketplace-Action und ohne `pull-requests: write`-Berechtigung. Konsequent mit der Supply-Chain-Haltung des Projekts (kein Marketplace-Bot für kosmetische PR-Kommentare).
- **Clover-Artefakt:** `coverage.xml` wird 14 Tage als Build-Artifact aufbewahrt (für mögliche nachgelagerte Tooling-Integration). `--colors=never` verhindert ANSI-Codes in CI-Log und Step-Summary.

### Added (Security Tests – Maßnahme C)

- **CrontabManager – Datei-Backed-Seam:** Neuer optionaler Konstruktor-Parameter `?string $crontabDir = null`. Bei gesetztem Wert lesen/schreiben `readCrontab()`/`writeCrontab()` eine Datei `{crontabDir}/{user}.crontab` statt `crontab -u {user}` aufzurufen. Default `null` = unverändertes Produktionsverhalten. Motiviert durch Testbarkeit: Tests, die `removeAllEntries()`, `addOnceEntry()` o. Ä. aufrufen, dürfen niemals die echte System-Crontab (insbes. Root auf dem Build-Host) lesen oder schreiben. Cache-Invalidierung (`@unlink(managedCacheFile)`) bleibt im Sandbox-Pfad erhalten, um Parität mit dem Produktionsverhalten zu wahren und Cache-bedingte Flakiness zu vermeiden.
- **IntegrationTestCase – `$useTransactionIsolation`-Flag:** Neues `protected bool $useTransactionIsolation = true`-Property. Wenn `false`, startet `setUp()` keine Outer-Transaktion und `tearDown()` ruft kein `rollBack()` auf. Notwendig für Tests, deren Subject Under Test (hier: `CronBulkDeleteEndpoint`) intern `PDO::beginTransaction()` aufruft — PDO wirft sonst „There is already an active transaction". Subklassen mit `false` übernehmen manuelles Cleanup.
- **CronBulkDeleteEndpointTest (6 Szenarien):** Vollständige Absicherung von `POST /crons/bulk/delete`: Ablehnung leeres IDs-Array (400), Ablehnung bei unbekannter Job-ID (404), atomisches 409-Guard (Batch `[laufend, nicht-laufend]` → beide Jobs erhalten, kein Partial-Delete), erfolgreiche Mehrzahl-Löschung mit korrektem `deleted`-Count (200), Cascade-Nachweis (execution_log-Zeilen des gelöschten Jobs via `fk_el_cronjob ON DELETE CASCADE` entfernt — Grundlage für die Freistellung von last_execution_id-Re-Derivation), Survivor-Ref-Integrität (nicht gelöschter Job behält `last_execution_id` / `last_finished_execution_id` unverändert nach Bulk-Delete-Vorgang).
- **ExecuteNowEndpointTest (4 Szenarien):** Absicherung von `POST /crons/{id}/execute`: Ablehnung ungültiger ID 0 (400), Ablehnung nicht-existenter Job-ID (404), Duplikat-Klick-Guard via Sandbox-Crontab (manuelle Vorbelegung mit `addOnceEntry` → Endpoint → 409), Erfolgreiche Planung mit direkter Datei-Inspektion der Sandbox-Crontab (Once-Marker `# cronmanager-once:{id}:local` muss vorhanden sein — ungecachte Prüfung, da `getManagedEntriesCached` global nach User-ID keyed ist und parallele Tests mit gleichem User stören würden).

### Known Gaps

- **AuthController Success-Pfad nicht durch Controller testbar:** `Response::redirect()` ruft `exit()` auf. Der Pfad „gültiges Token → Passwort gesetzt → `consume()` → Redirect" lässt sich ohne Prozess-Isolation nicht vollständig durch die Controller-Action testen. Die Einmal-Nutzungs-Invariante ist durch `AuthControllerSecurityTest::resetTokenCannotBeReusedAfterConsumption` auf Repository-Ebene abgesichert. Follow-up: `Response::redirect()` injizierbar machen oder `@runInSeparateProcess` mit pre-committed Fixtures einsetzen.
- **Own-Role-Guard nicht durch Controller-Action testbar:** `UserController::update()` ruft `Response::redirect()` → `exit()` auch im Guard-Pfad auf. Der Guard-Bedingungsnachweis erfolgt auf SessionManager-Ebene (`UserControllerAuthTest::ownRoleGuardPreventsAdminFromChangingTheirOwnRole`); die DB bleibt in beiden Testpfaden unberührt. Gleiche Lösung wie AuthController-Gap.

### Fixed

- **Sidebar – Agent-Label bei Einzelagent:** Der Agent-Name ("Default") wurde in der Sidebar auch bei Einzelagent-Installationen angezeigt. Der `elseif`-Block in `layout.php` ist jetzt entfernt; das Label erscheint nur noch wenn das Dropdown aktiv ist (≥ 2 Agents).

### Added

- **Echtzeit-Fortschrittsanzeige (Issue #76):** Laufende Cron-Jobs übertragen ihren Output alle 10 Sekunden live an den Agent (`POST /execution/{id}/progress`). Die Detail-Seite erkennt laufende Ausführungen automatisch und aktualisiert sich alle 15 Sekunden; eine Countdown-Leiste zeigt den nächsten Reload-Zeitpunkt an. Läuft der Job noch, ist der partielle Output in der History-Tabelle direkt sichtbar (gelber Pulsing-Indikator "live" in der Output-Spalte).
- **`jq` im Agent-Container:** `docker/agent/Dockerfile` installiert jetzt `jq` (nützliches JSON-Tool im Container-Kontext).
- **`jq` in `simple_debian_setup.sh`:** Voraussetzung für Host-Agent-Modus ergänzt.

### Technical Details (Issue #76)

- Neuer Agent-Endpoint `ExecutionProgressEndpoint` (`POST /execution/{id}/progress`): schreibt partiellen Output in `execution_log.output` nur wenn `finished_at IS NULL`, verhindert so Überschreiben nach Job-Ende durch verspätete Pakete.
- `cron-wrapper.sh`: Neue Konstanten `PROGRESS_INTERVAL_SECONDS=10` und `MAX_PROGRESS_BYTES=524288`. Neue Funktionen `start_progress_loop()` (startet Background-Loop als Subshell) und `stop_progress_loop()` (bricht Loop sauber ab). Loop startet nach PID-Meldung in beiden Branches (lokal + SSH), stoppt nach `wait`. `trap 'stop_progress_loop' EXIT` sichert Cleanup bei vorzeitigem Exit.
- Progress-Loop verwendet PHP (bereits Pflichtabhängigkeit) zum JSON-Encoding, konsistent mit den bestehenden Wrapper-Patterns.

---

## [5.0.1] – branch: `feature/user-management-v2`

### Fixed

- **Bulk Aktivieren/Deaktivieren (Issue #109):** `CronBulkStatusEndpoint` warf `SQLSTATE[23000]: Column 'id' in SELECT is ambiguous`, weil der `SELECT`-Teil des LEFT-JOIN-Queries den Tabellen-Qualifier `j.` fehlte. Alle vier Spalten (`id`, `linux_user`, `active`, `schedule`) sind jetzt korrekt als `j.id` etc. qualifiziert.
- **Benutzerverwaltung – Agent-Einschränkung:** Die Sektion „Agent-Einschränkung" im Benutzer-Formular wurde auch bei Einzelagent-Installationen angezeigt. Sie ist jetzt wie bei den API-Keys nur sichtbar, wenn mehr als ein Agent konfiguriert ist.
- **Benutzerverwaltung – Passwortfeld-UX:** Das Passwortfeld zeigte `*` (Pflichtfeld) beim Anlegen neuer Benutzer, auch wenn der Einladungslink als Standard-Option vorausgewählt war. Die Einladungs-Option wird jetzt zuerst hervorgehoben angezeigt; das Passwortfeld ist als `(optional)` beschriftet und wird visuell gedimmt, solange die Einladungs-Checkbox aktiv ist.

---

## [5.0.0] – branch: `feature/user-management-v2`

### Added

- **Rollenmodell erweitert**: Vier feste Rollen (`viewer`, `operator`, `admin`, `api-only`) ersetzen das bisherige Zwei-Rollen-System (`view`/`admin`). Neue `operator`-Rolle erlaubt Jobausführung und Wartungsverwaltung ohne Admin-Rechte.
- **Benutzerverwaltung v2**: Vollständige CRUD-Oberfläche für lokale Benutzer inkl. Aktivieren/Deaktivieren (Soft-Deactivation), Benutzeranlage mit optionalem Einladungsversand per E-Mail, Rollen- und Agent-Einschränkung pro Benutzer.
- **Einladungs-Flow**: Admin legt Benutzer an, sendet per SMTP einen Einladungslink (72 Stunden gültig). Benutzer setzt Passwort über `/auth/invite/{token}`. Formular wird ausgeblendet, wenn SMTP nicht konfiguriert.
- **Self-Service Passwort-Reset**: Nutzer können über `/auth/forgot-password` einen Reset-Link anfordern (2 Stunden gültig). Ausgeblendet, wenn SMTP nicht konfiguriert.
- **Selbstverwaltung Profil** (`/profile`): Authentifizierte Benutzer können E-Mail-Adresse und Passwort ändern. SSO-Benutzer können nur die E-Mail-Adresse anpassen.
- **Per-Benutzer Agent-Einschränkung**: Admins können jeden Benutzer auf bestimmte Agents beschränken (analog zu API-Keys). `NULL` = Zugriff auf alle Agents.
- **SSO Auto-Provisioning-Modi**: Neues Umgebungsvariable `OIDC_AUTO_PROVISION` (`auto`/`disabled`/`group`). Im Modus `group` werden OIDC-Rollen aus Gruppen-Claims ermittelt (`OIDC_GROUP_ADMIN`, `OIDC_GROUP_OPERATOR`, `OIDC_GROUP_VIEWER`, `OIDC_DEFAULT_ROLE`).
- **SMTP-Konfiguration im Web-Container**: Neue Umgebungsvariablen `WEB_MAIL_HOST`, `WEB_MAIL_PORT`, `WEB_MAIL_USERNAME`, `WEB_MAIL_PASSWORD`, `WEB_MAIL_FROM`, `WEB_MAIL_FROM_NAME`, `WEB_MAIL_ENCRYPTION` für transaktionale E-Mails (Einladung, Reset).
- **`auth_tokens`-Tabelle**: Migration `019_user_management_v2.sql` fügt `auth_tokens`-Tabelle (Einweg-Tokens für Invite/Reset), neue Spalten `active`, `email`, `agent_ids` in `users`, erweitert ENUM um `operator` und `api-only`, migriert `view` → `viewer`.
- **Profil-Link in der Sidebar** für alle authentifizierten Benutzer.
- **„Passwort vergessen"-Link** auf der Login-Seite (nur wenn SMTP konfiguriert).
- **Audit-Log** für alle Benutzerverwaltungsoperationen (`user.create`, `user.update`, `user.delete`, `user.activate`, `user.deactivate`, `user.update_role`, `user.profile_update`).

### Changed

- `users.role` ENUM: `'view'` → `'viewer'` (Migration übernimmt vorhandene Zeilen automatisch). Legacy-Alias `'view'` in `SessionManager::hasRole()` bleibt erhalten.
- `OidcAuthProvider`: prüft `active`-Flag beim Login; respektiert `oidc_auto_provision`-Modus; leitet Rolle aus OIDC-Gruppen-Claims ab.
- `LocalAuthProvider`: prüft `active`-Flag; blockiert `api-only`-Benutzer am Web-Login; Standard-Rolle bei `createUser()` ist nun `viewer` statt `view`.
- Benutzerliste zeigt jetzt E-Mail, Status (aktiv/inaktiv) und Agent-Einschränkungen an.

### Migration

- **Neu:** `agent/sql/migrations/019_user_management_v2.sql`
- **Aktualisiert:** `agent/sql/schema.sql`

---

## [4.8.1] – branch: `fix/linux-users-uid-filter`

### Fixed

- **`GET /linux-users` – UID-Filter entfernt**: Der Endpunkt zeigte bisher nur
  `root` (UID 0) und Benutzer mit UID ≥ 1000 an. Service-Accounts mit UIDs
  zwischen 1 und 999 (z. B. `www-data`, `postgres`, `fwupd-refresh`) wurden
  ausgeblendet, obwohl für sie gültige Crontab-Einträge angelegt werden können.
  Jetzt werden alle Benutzer aus `/etc/passwd` mit einem gültigen Username
  zurückgegeben.

---

## [4.8.0] – branch: `feature/api-targets-endpoint`

### Added

- **REST API – `GET /api/v1/linux-users`**: Neuer Endpunkt, der die auf dem
  jeweiligen Agent-Host verfügbaren Linux-Benutzer für die Crontab-Verwaltung
  auflistet. Gibt zusätzlich `docker_mode: true/false` zurück, damit Clients
  erkennen können, ob der Agent in einem Docker-Container läuft (in dem Fall
  ist nur `root` ein gültiger Benutzer). Docker-Erkennung erfolgt über das
  Vorhandensein von `/.dockerenv`. Erfordert den API-Key-Scope `jobs:read`.
  Response: `{"agent_id": N, "docker_mode": bool, "data": ["root", ...], "count": N}`.
  - Agent: `GET /linux-users` → `LinuxUsersEndpoint`
  - Web: `GET /api/v1/linux-users` → `JobsApiController::linuxUsers()`

- **UI – Linux-Benutzer-Feld im Job-Formular**: Das Freitext-Feld `linux_user`
  wurde in ein `<select>`-Dropdown umgewandelt, das mit der Liste aus
  `GET /linux-users` befüllt wird. Im Docker-Modus (`docker_mode: true`) wird
  das Feld ausgeblendet und `root` als versteckter Wert übermittelt. Falls ein
  bereits gespeicherter Job einen Benutzer referenziert, der nicht mehr auf dem
  Agent-Host existiert, wird dieser als erste Option vorbelegt und eine Warnung
  eingeblendet.

- **UI – SSH-Hosts im Job-Formular entkoppelt von `linux_user`**: Die
  SSH-Host-Checkboxen werden jetzt immer serverseitig aus `GET /import/ssh-targets`
  gerendert (agent-weite Liste) statt abhängig vom eingegebenen Linux-Benutzer
  per JavaScript nachgeladen. SSH-Konnektivität ist eine Eigenschaft des Agents,
  nicht eines Benutzers. Behebt einen Bug, bei dem neue Installationen ohne
  bestehende Jobs keine SSH-Hosts im Formular anzeigten.

- **REST API – `GET /api/v1/targets`**: Neuer Endpunkt, der alle eindeutigen
  Ausführungsziele (Targets) zurückgibt, die über alle konfigurierten Jobs verteilt sind.
  Liest aus der `job_targets`-Tabelle, gruppiert nach Target-Name und liefert je Target
  einen `job_count`. Optionaler Query-Parameter `?active=1` (bzw. `?active=0`) schränkt
  das Ergebnis auf Targets aktiver bzw. inaktiver Jobs ein. Erfordert den API-Key-Scope
  `jobs:read`. Response: `{"agent_id": N, "data": [{"target": "local", "job_count": 5},
  ...], "count": N}`.
  - Agent: `GET /targets` → `TargetsEndpoint`
  - Web: `GET /api/v1/targets` → `JobsApiController::targets()`

- **REST API – Maintenance-Operationen** (drei neue Endpunkte, Scope `maintenance:write`):
  - `POST /api/v1/maintenance/logs/purge`: Löscht abgeschlossene `execution_log`-Einträge
    gemäß der konfigurierten Retention-Richtlinie. Entspricht "Logs jetzt bereinigen" in der
    Web-UI. Response: `deleted_logs`, `deleted_retry_state`, `message`.
  - `POST /api/v1/maintenance/history/cleanup`: Löscht abgeschlossene History-Einträge
    älter als `older_than_days` Tage (Body-Parameter, optional, Default 90, muss ≥ 1 sein).
    Laufende Ausführungen werden nie gelöscht. Response: `deleted`, `older_than_days`,
    `message`.
  - `POST /api/v1/maintenance/once/cleanup`: Entfernt veraltete "cronmanager-once"-Crontab-
    Einträge, die von Run-Now-Jobs hinterlassen wurden. Response: `removed`,
    `users_affected`, `message`.
  - Web: drei neue Methoden in `MaintenanceApiController`; drei neue Routen in `index.php`
  - Integrationstests: `tests/Integration/Web/MaintenanceApiControllerTest.php`

---

## [4.7.0] – branch: `feature/performance-optimisation`

### Fixed

- **Kritisch – Web-Identity-Push lief bei jedem Request**: Der `static`-Guard in
  `web/index.php` überlebt PHP-FPM-Requests nicht; dadurch führte jeder Seitenaufruf
  (inkl. Login-Seite und AJAX-Polls) `pushToAllAgents()` aus – ein synchroner HTTPS-PUT
  pro Agent, vor Auth-Check und Routing (bis zu 10 s pro nicht erreichbarem Agent).
  Jetzt APCu-Guard mit 1-h-TTL; ohne APCu entfällt der periodische Push (Push bei
  Agent-Anlegen/Bearbeiten/Auswählen bleibt erhalten). Regression aus v4.6.0.
- **AJAX-Auto-Refresh war funktionslos**: `cm-fetch.js` wurde am Body-Ende geladen,
  die Inline-Skripte der Seiten riefen `cmPoll`/`cmFetch` aber schon während des
  Parsens auf → `ReferenceError`. Das Skript lädt jetzt im `<head>`.
- **schema.sql war unvollständig**: Die Objekte aus Migrationen 011
  (`restart_on_exitcodes`), 012 (`agent_settings`) und 016 (Silence-Spalten) fehlten.
  Neuinstallationen wenden `schema.sql` an und markieren Migrationen nur als
  „applied" – Installationen ab v4.5.0 hatten diese Objekte daher nicht.
  Migration 017 repariert bestehende Installationen defensiv (`IF NOT EXISTS`),
  `schema.sql` ist wieder vollständig.

### Changed – Performance

- **Agent-Concurrency**: `PHP_CLI_SERVER_WORKERS` (Default 8, per Env konfigurierbar)
  in `docker/agent/entrypoint.sh` und `agent/bin/start-agent.sh`. Vorher verarbeitete
  der PHP-built-in-Server alle Requests strikt seriell – ein cron-wrapper-Call
  blockierte jeden Seitenaufruf, `getMultiple()`-Parallelisierung verpuffte.
  Zusätzlich OPcache aktiviert (`opcache.enable_cli=1`): der Agent kompilierte
  zuvor bei jedem Request ~40 Endpoint-Klassen neu.
- **Tailwind als gebautes CSS**: Gepurgtes Stylesheet `web/assets/css/tailwind.css`
  (~37 KB, via `web/tailwind.config.js` gebaut, im Repo committed) ersetzt den
  ~400 KB Play-CDN-Runtime-Compiler, der bei jedem Seitenwechsel das DOM scannte
  und alle Styles zur Laufzeit generierte. CDN-Downloads aus Dockerfile, deploy.sh
  und simple_debian_setup.sh entfernt; Asset-Links mit Cache-Busting (`?v=<Version>`).
- **Toter Google-Fonts-Import entfernt**: `brand.css` lud Fonts von
  fonts.googleapis.com – render-blockierend, von der eigenen CSP ohnehin blockiert,
  in abgeschotteten Netzen bis zum Timeout hängend. Ersatzlos gestrichen
  (Font-Stacks unverändert).
- **`/crons` ohne Voll-Aggregat**: Neue denormalisierte Spalten
  `cronjobs.last_execution_id` / `last_finished_execution_id` (Migration 018 mit
  Backfill) ersetzen die derived-table Aggregation über die komplette
  `execution_log`, deren Kosten mit der History-Größe wuchsen. Pflege in
  ExecutionStart-/ExecutionFinish-Endpoint (monotoner Guard gegen Out-of-Order-
  Finishes), check-limits-Auto-Kill und startup-cleanup; Lösch-/Prune-Endpoints
  leiten die Referenzen neu ab.
- **`/history` Zwei-Phasen-Query**: Die innere Subquery paginiert nur noch IDs;
  vorher erzwang `GROUP BY el.id` mit der TEXT-Spalte `output` eine On-Disk-
  Temp-Table über die gesamte gefilterte Menge (die dokumentierten 2–6-s-Peaks).
  Count-Query ohne funktionslose Tag-Joins, `IGNORE INDEX`-Hints aus v4.4.2 obsolet.
- **Neue Indexe** (Migration 017): `cronjobs(linux_user)`,
  `cronjobs(active, notify_on_silence)`, `job_targets(target)`,
  `execution_log(cronjob_id, started_at)` – User-/Target-Filter, Monitor-Queries
  und Silence-Detection liefen zuvor als Full Scans.
- **Weniger Agent-Roundtrips**: `getMultiple()` (parallele Guzzle-Promises) statt
  sequenzieller Einzel-Calls in Cron-Liste (4→1 Batch; `/crons` wurde bei aktivem
  Filter doppelt geholt – Filter laufen jetzt lokal), Timeline (3→1), Swimlane,
  Export, Job-Detail und Edit-Formular.
- **Kleinmaßnahmen**: Schema-DDL (`CREATE TABLE IF NOT EXISTS` + Seed) nur noch
  einmal pro Stunde statt pro Request (APCu-Guard); `session_write_close()` vor
  Agent-I/O in den JSON-Polling-Pfaden (Dashboard, Monitor) – ein laufender Poll
  blockiert keinen parallelen Seitenwechsel mehr; `SELECT 1`-Ping der Agent-DB nur
  noch nach >5 s Idle statt vor jeder Nutzung; `connect_timeout: 3 s` im
  HostAgentClient (tote Agents schlagen schnell fehl statt nach 10 s);
  `crontab -l`-Konsistenz-Check mit 60-s-Datei-Cache, invalidiert bei jedem
  Crontab-Write.

### Added

- Neue Tests: `LastExecutionRefsTest` (Referenzspalten-Pflege inkl. Monotonie-Guard
  und Lösch-Neuableitung), `HistoryEndpointTest` (Sortierung, Pagination, Filter,
  Tag-Deduplizierung, TEXT-Erhalt der Zwei-Phasen-Query).
- `PHP_CLI_SERVER_WORKERS` in `docker-compose-full.yml` und `.env.example`.

---

## [4.6.1] – branch: `feature/agent-web-identity`

### Added

- **`agent_id` in allen API-Antworten**: Jeder agent-spezifische Endpunkt enthält `"agent_id"` als
  erstes Feld in seiner Antwort (Jobs, Maintenance Windows, Export/JSON, Audit, Settings, Timeline,
  Tags). Im Multi-Agent-Betrieb sind Job-IDs nur pro Agent eindeutig; das neue Feld verhindert
  Ambiguitäten beim programmatischen Auswerten von Responses.

### Fixed

- **UI-Links tragen `?agent_id=X`**: Alle internen Links (Sidebar-Navigation, Breadcrumbs,
  Paginierung, Filter-Reset, Job-Detail, Monitor, Edit, Kopieren, Import, Export, Audit, Timeline,
  Maintenance-Windows, Dashboard-Filter) enthalten jetzt `?agent_id=X`, wenn ein Agent aktiv ist.
  Zuvor fehlte der Parameter, sodass geteilte Links oder E-Mail-/Telegram-Benachrichtigungen
  nach dem Login beim falschen Agent landeten.
- **Weiterleitungen nach POST-Aktionen**: Alle Controller-Redirects nach Formulareingaben
  (`store`, `update`, `destroy`, `bulkAction`, `executeNow`, `importStore`) nutzen
  `agentPath()` und erhalten `?agent_id=X`.

---

## [4.6.0] – branch: `feature/agent-web-identity`

### Added

- **Agent-aware Notification Links**: E-Mail- und Telegram-Benachrichtigungen enthalten jetzt
  `?agent_id=X` im Link, wenn die Web-Identity konfiguriert ist. Klicks landen direkt beim richtigen
  Agent – auch nach Session-Ablauf (Login-Redirect bewahrt den Parameter).
- **Web-Identity-Push**: Der Web-Container teilt jedem Agent beim Start sowie beim Anlegen,
  Bearbeiten und Auswählen eines Agents seine öffentliche URL und die Agent-ID mit
  (`PUT /settings/web-identity`, HMAC-gesichert). Agents speichern beides in `agent_settings`
  (Section `web`).
- **`AgentIdentityPusher`** (Web): neuer Service `web/src/Service/AgentIdentityPusher.php`
  – kapselt Push-Logik, schluckt Verbindungsfehler und loggt nur eine Warnung.
- **`WEB_URL` im Web-Container**: die Env-Variable wandert vom Agent- in den Web-Container
  (`WEB_URL` → `app.web_url` in `config.json`). Agents beziehen die URL künftig ausschließlich
  per Push, nicht mehr aus ihrem eigenen `config.json`.
- **`BaseController::selectedAgent()`** prüft jetzt zuerst `$_GET['agent_id']`: Notification-Links
  aktivieren direkt den richtigen Agent und schreiben ihn in die Session.
- **REST API – `GET /api/v1/agents`**: neues Feld `web_url` (string|null) in jedem Agent-Objekt.
- **REST API – `GET /api/v1/settings/web`**: gibt die gespeicherte Web-Identity zurück
  (`{"web_agent_id": N, "web_url": "..."}`, Scope `settings:read`).
  `PUT /api/v1/settings/web` gibt 405 zurück – die Section wird ausschließlich per Push verwaltet.
- **Neue Tests**: `WebIdentityEndpointTest` (Integration), `NotificationUrlBuilderTest` (Unit,
  prüft `buildNotificationUrl()` in MailNotifier und TelegramNotifier via Reflection),
  drei neue Fälle in `AgentsApiControllerTest` für das `web_url`-Feld.

### Changed

- `MailNotifier` und `TelegramNotifier` lesen `web_url` und `web_agent_id` jetzt aus der
  DB-gesicherten Section `web` (statt `notifications.web_url`).
- `send-notification.php` nutzt `DbConfig` (statt rohem Noodlehaus-Config) damit die
  DB-gesicherten Werte in Hintergrundprozessen verfügbar sind.

---

## [4.5.0] – branch: `feature/silence-detection`

### Added

- **Silence Detection**: Aktive Jobs mit `notify_on_silence = 1` werden von `check-limits.php`
  minütlich überwacht. Wenn ein Job seinen letzten geplanten Startzeitpunkt (berechnet via
  `CronExpression::getPreviousRunDate()`) plus Toleranzzeit überschritten hat, ohne einen echten
  Start (exit_code ≠ -4) zu verzeichnen, wird eine Benachrichtigung per Mail und/oder Telegram
  ausgelöst. Erkennt stumme Komplettausfälle, die keine `execution_log`-Einträge erzeugen.
- **Drei Maintenance-Guards** gegen False Positives:
  - Guard 1: Agent-weite Maintenance → Silence-Detection übersprungen.
  - Guard 2: Alle Targets des Jobs in Maintenance → kein Alert.
  - Guard 3: Letzter `execution_log`-Eintrag war ein Maintenance-Sentinel (exit_code = -4) →
    kein Alert (Maintenance gerade erst beendet).
- **Dedup**: Alert wird höchstens einmal pro Stunde pro Job gesendet (`last_silence_alert_at`).
  Das Feld wird in `ExecutionStartEndpoint` automatisch auf `NULL` zurückgesetzt, wenn der Job
  wieder startet.
- **Neue Job-Felder**: `notify_on_silence` (bool, opt-in, Default 0), `silence_grace_minutes`
  (int|null, überschreibt globalen `silence.grace_minutes`-Wert aus `config.json`),
  `last_silence_alert_at` (datetime|null, system-only, read-only über API).
- **MailNotifier::sendSilenceAlert()** und **TelegramNotifier::sendSilenceAlert()**: neue Methoden
  mit amber/gelber Farbgebung (Mail-Template) und 🔇-Emoji (Telegram).
- **`send-notification.php`**: neuer Zweig `type = "silence"` für asynchronen Dispatch.
- **`GET /health`** erweitert um `silent_jobs` (Anzahl aktiver Jobs mit überschrittenem
  Silence-Schwellwert, `null` bei DB-Fehler) und `last_execution_at` (letzter `started_at`-Wert
  aus `execution_log`, ermöglicht externe Uptime-Monitore ohne Per-Job-Konfiguration).
- **REST API**: `notify_on_silence` und `silence_grace_minutes` in GET/POST/PUT für Jobs;
  `last_silence_alert_at` ist read-only.
- **Web-Formular**: Checkbox „Silence-Alarm aktivieren" und optional Toleranzzeit-Feld im
  Benachrichtigungs-Tab; Grace-Feld wird per JS ein-/ausgeblendet.

---

## [4.4.4] – branch: `fix/hmac-agent-username-default`

### Fixed

- **`agent/agent.php`**: Standard-Username-Fallback für fehlenden `X-User-Name`-Header von
  `'system'` auf `''` (leerer String) korrigiert.
  Mit v4.4.3 wurde das HMAC-Signaturformat um `NUL + userId + NUL + username` erweitert.
  `agent.php` verwendete `'system'` als Fallback, wenn der Header fehlte — der `cron-wrapper`
  hingegen signiert mit leerem Username, weil er keinen Benutzerkontext hat. Diese Diskrepanz
  ließ alle cron-wrapper-Anfragen mit HTTP 401 fehlschlagen, sodass seit dem v4.4.3-Deploy
  keine Jobs mehr ausgeführt wurden. Der Fallback in `agent.php` ist jetzt `''`, passend
  zur Signatur des `cron-wrapper` und zur Dokumentation von `HmacValidator::validate()`
  (`"empty when absent"`).

---

## [4.4.3] – branch: `fix/cron-wrapper-hmac-signature`

### Fixed

- **`cron-wrapper.sh`**: HMAC-Signaturberechnung an die erweiterte PHP-Signatur-Formel angepasst.
  Mit v4.3.0 (Audit-Log) wurde `HmacValidator::validate()` um die Felder `userId` und `username`
  erweitert (`METHOD + PATH + BODY + NUL + userId + NUL + username`). Das Shell-Script verwendete
  weiterhin das alte Format (`METHOD + PATH + BODY`), weshalb seit dem Deploy von v4.3.0 alle
  HMAC-Validierungen mit HTTP 401 fehlschlugen und keine Jobs mehr ausgeführt wurden.
  Das `printf`-Statement im `hmac_sign()`-Fragment ergänzt nun die NUL-getrennten
  Standardwerte `0` (userId) und `""` (username), die der Agent für Requests ohne
  `X-User-Id`/`X-User-Name`-Header verwendet.

---

## [4.4.2] – branch: `fix/history-ignore-index`

### Fixed

- **`HistoryEndpoint`**: Die in v4.4.1 eingeführten Covering-Indizes `idx_el_cronjob_cover` und
  `idx_el_cj_finished_cover` wurden vom MariaDB-Optimizer fälschlicherweise auch für die
  History-Queries gewählt. Das führte zu einem Nested-Loop-Join (65 Jobs × ~8.300 Zeilen =
  ~540.000 zufällige I/O-Zugriffe) statt eines sequenziellen Table-Scans — bei großen Tabellen
  deutlich langsamer. Beide Queries erhalten jetzt `IGNORE INDEX (idx_el_cronjob_cover,
  idx_el_cj_finished_cover)`, sodass der Optimizer für `GROUP BY el.id + ORDER BY started_at DESC`
  wieder einen Full-Table-Scan wählt. `CronListEndpoint` nutzt die Indizes weiterhin uneingeschränkt.

---

## [4.4.1] – branch: `performance_optimisation`

### Changed

- **`CronListEndpoint`**: Zwei separate Derived-Table-Subqueries über `execution_log` (je ein Full
  Table Scan) wurden zu einer einzigen kombinieren Subquery zusammengeführt
  (`MAX(id)` + `MAX(CASE WHEN finished_at IS NOT NULL …)`). Halbiert die DB-Last für `GET /crons`.

### Added

- **Migration `015_execution_log_indexes.sql`**: Fünf neue Indizes auf `execution_log`:
  - `idx_el_cronjob_cover (cronjob_id, id)` – Covering Index für Subquery 1 in `CronListEndpoint`
    (Index-Only-Scan für `MAX(id) GROUP BY cronjob_id`)
  - `idx_el_cj_finished_cover (cronjob_id, finished_at, id)` – Covering Index für die kombinierte
    Subquery (`WHERE finished_at IS NOT NULL`, Index-Only-Scan)
  - `idx_el_started_at (started_at)` – `ORDER BY el.started_at DESC` und Datumsbereichs-Filter in
    `HistoryEndpoint`
  - `idx_el_finished_exit (finished_at, exit_code)` – Status-Filter in `HistoryEndpoint`
    (`finished_at IS NULL/NOT NULL`, `exit_code = 0 / != 0`)
  - `idx_el_target (target)` – Target-Filter in `HistoryEndpoint`

---

## [4.4.0] – branch: `feature/performance-monitor`

### Added

- **Performance Monitor** (Settings → Agent-Einstellungen): Zwei unabhängig aktivierbare Funktionen:
  - *Performance-Daten persistieren*: Schreibt Request-Gesamtdauer und akkumulierte DB-Query-Zeit
    nach jedem Agent-Request in die neue Tabelle `performance_log`.
  - *Performance-Info im Frontend anzeigen*: Reichert jede Agent-JSON-Response um ein `_perf`-Feld
    an (`request_ms`, `db_ms`, `db_queries`); der Seitenfuß zeigt die Werte an. Funktioniert
    unabhängig von der Persistierungs-Option.
- **`PerformanceCollector`** (`agent/src/Performance/PerformanceCollector.php`): Neues Singleton,
  das Request-Startzeit und akkumulierte DB-Zeiten sammelt und auf Anfrage in `performance_log`
  schreibt oder als `_perf`-Feld in die Response injiziert.
- **`Connection::timedExecute()`**: Neue statische Methode — Drop-in-Ersatz für
  `$stmt->execute()`, der die Ausführungszeit misst und an den `PerformanceCollector` meldet.
  Genutzt in `CronListEndpoint` und `HistoryEndpoint`.
- **`HostAgentClient::getMultiple()`**: Neue Methode, die mehrere GET-Requests parallel
  über Guzzle Async Promises abfeuert und assoziativ gebündelte Responses zurückgibt.
- **`HostAgentClient::getLastPerf()`**: Gibt das `_perf`-Feld der zuletzt abgeschlossenen
  Agent-Response zurück (oder `null`).
- **Migration `014_performance_log.sql`**: Legt die `performance_log`-Tabelle an.
- **3 neue Testdateien**: `PerformanceCollectorTest` (Unit), Erweiterungen in
  `HostAgentClientTest` (Unit), `PerformanceMonitorIntegrationTest` (Integration).

### Changed

- **`DashboardController`**: Die drei sequenziellen Agent-Calls (`/crons`, `/history`, `/tags`)
  werden jetzt parallel über `getMultiple()` abgefeuert — reduziert die Dashboard-Ladezeit
  von ~Summe(Latenzen) auf ~Max(Latenz).
- **`CronListEndpoint`**: Korrelierte Subqueries für `last_run` und `last_exit_code` wurden
  durch Derived-Table LEFT JOINs ersetzt (`GROUP BY cronjob_id / MAX(id)`). Vermeidet
  N×2 Subqueries bei N Jobs; skaliert mit wachsender `execution_log`-Tabelle besser.
- **`HistoryEndpoint`**: `fetchTotal()` (separate `COUNT(DISTINCT …)`-Query) wurde entfernt;
  stattdessen nutzt `fetchData()` jetzt `SQL_CALC_FOUND_ROWS` + `SELECT FOUND_ROWS()`.
  Spart eine vollständige JOIN-Abfrage pro History-Request.
- **`DbConfig`**: `performance_monitor` zu `DB_SECTIONS` hinzugefügt.
- **`SettingsEndpoint`**: `performance_monitor` zu `ALLOWED_SECTIONS` hinzugefügt.
- **`BaseController::render()`**: Leitet `$perfData` aus dem letzten Agent-Call ans Layout weiter.
- **`layout.php`** Footer: Zeigt Performance-Daten an, wenn `$perfData !== null`.
- **`agent-settings.php`**: Neue Sektion "Performance Monitor" mit zwei Checkboxen.
- **`MaintenanceController::buildSettingsPayload()`**: Liest `perf_persist_data` und
  `perf_show_in_frontend` aus dem POST-Body und übergibt sie als `performance_monitor`-Section.

---

## [4.3.4] – branch: `audit_log`

### Added

- **REST-API: `GET /api/v1/audit`** (neuer Scope `audit:read`, nur von Admins vergebbar):
  Gibt eine paginierte Liste aller Audit-Log-Einträge zurück; unterstützt dieselben
  Filter wie die Web-UI (username, action_prefix, date_from, date_to, limit, offset).
  Das Agent-Antwortformat (`data`, `total`, `limit`, `offset`) wird 1:1 weitergeleitet.
- **Neuer Scope `audit:read`** in `ScopeHelper` (9. Scope, wird automatisch in
  `full-admin`-Profil und Admin-Rolle eingeschlossen; View-Nutzer erhalten ihn nicht).
- **Übersetzungen**: `scope_audit_read` in `de.php` und `en.php`.
- **API.md**: Neuer Abschnitt §15 "Endpoints – Audit Log" mit allen Action-Namen,
  Query-Parametern und Beispiel-Response; Abschnitte 15–18 → 16–19 umnummeriert.
- **README.md**: Feature-Eintrag "Audit log" in der Feature-Tabelle.
- **TECHNICAL.md**: `GET /audit/logs`-Endpoint in Agent-HTTP-API-Referenz; `audit_log`-
  Tabellenschema in DB-Sektion; "Audit Log"-Unterabschnitt im Web-Application-Kapitel.
- **3 neue Unit-Tests** in `ScopeHelperTest` (`auditReadScopeIsInAllScopes`,
  `viewRoleDoesNotGrantAuditRead`, `adminRoleGrantsAuditRead`).

---

## [4.3.3] – branch: `audit_log`

### Added

- **Audit-Log Details – Diffs und Snapshots**: Alle schreibenden Endpoints füllen
  nun das `details`-Feld im Audit-Log:
  - `cron.update` / `maintenance_window.update`: Before/After-Diff — nur geänderte
    Felder werden als `'feldname' => 'alt → neu'` eingetragen.
  - `cron.create` / `maintenance_window.create`: Snapshot der Initialwerte
    (schedule, command, linux_user, active, targets, tags).
  - `cron.delete` / `maintenance_window.delete`: Snapshot der gelöschten
    Konfiguration (fetchJob-Query in CronDeleteEndpoint erweitert auf schedule,
    command, description, targets, tags).
  - `settings.update`: Loggt die geänderten Sektionsnamen (`['sections' => ['mail']]`);
    keine sensitiven Werte (Passwörter, Tokens) werden mitgeschrieben.
  - `user.update_role`: Neuer Audit-Eintrag im Web-Layer via `WebAuditLogger`
    (`'from' => 'view', 'to' => 'admin'`). Liest die alte Rolle vor dem UPDATE.
  - `user.delete`: Neuer Audit-Eintrag mit Username des gelöschten Benutzers.
- **`WebAuditLogger`** (`web/src/Audit/WebAuditLogger.php`): Neue Klasse für
  Audit-Einträge aus dem Web-Layer, die direkt in die gemeinsame `audit_log`-Tabelle
  schreiben. Gespiegelt aus `agent/src/Audit/AuditLogger.php`.
- **`BaseController::auditLogger()`**: Lazy-Hilfsmethode, die einen `WebAuditLogger`
  mit Session-Benutzer und Client-IP erstellt.
- **3 neue Unit-Tests** für `WebAuditLogger` (Parameter, JSON-Encoding, Fehlertoleranz).

### Changed

- `SettingsEndpoint` erhält `AuditLogger` als Konstruktor-Argument; `agent.php`
  übergibt `$auditLogger`.
- `MaintenanceWindowUpdateEndpoint` lädt den bestehenden Datensatz vor dem Update
  (für den Diff); 404-Behandlung erfolgt jetzt bereits vor dem UPDATE statt nach.

---

## [4.3.2] – branch: `audit_log`

### Fixed

- **`/audit` 503 fix**: `AuditController` was appending the query string directly
  to the path and passing the full URL (e.g. `/audit/logs?limit=25`) to
  `HostAgentClient::get()`. The client signs only the bare path, while the agent
  strips the query string via `parse_url(PHP_URL_PATH)` before validating — causing
  an HMAC mismatch and a 401 → 503. Fixed by passing query parameters as the `$query`
  array argument so `HostAgentClient` handles the separation internally.

---

## [4.3.1] – branch: `audit_log`

### Fixed

- **Scope label i18n**: `ScopeHelper::label()` now accepts an optional translator callable
  and looks up scope names via translation keys (`scope_jobs_read`, `scope_jobs_write`, etc.)
  instead of returning hardcoded German strings. Both `api_keys/index.php` and
  `api_keys/create.php` pass `$t` to the method. New keys added to `de.php` and `en.php`
  (prefix `scope_`).

---

## [4.3.0] – branch: `audit_log`

### Added

- **Audit-Log** (`GET /audit/logs`): All write operations (cron create/update/delete, bulk
  actions, tag/maintenance-window/target CRUD, execute-now, kill) are now recorded in a new
  `audit_log` table in the agent database.  Every entry carries the username and user-id of
  the actor, the action in dot-notation (e.g. `cron.create`), affected resource type, id,
  and a human-readable label, plus the client IP address.
- **HMAC user-context headers**: `HostAgentClient` now sends `X-User-Id` and `X-User-Name`
  with every request.  Both values are incorporated into the HMAC-SHA256 signature so they
  cannot be tampered with in transit; for API-key sessions the header reads `api:<key-name>`.
- **Audit-Log UI** (`/audit`, admin-only): new page in the Administration sidebar section
  with filter controls (username, category, date range) and server-side pagination.
- **`prune-audit.php`**: retention-based cleanup script (default 90 days,
  configurable via `audit_log.retention_days`).
- **API-Keys i18n**: all three API-keys templates (`index.php`, `create.php`, `created.php`)
  are now fully internationalised; ~35 new translation keys added (prefix `api_key_`).

---

## [4.2.0] – branch: `api-agents-endpoint`

### Added

- **External REST API: `GET /api/v1/agents`** (scope: `settings:read`) – lists all agents
  visible to the calling API key with fields `id`, `name`, `description`, `enabled`.
  Sensitive connection fields (`url`, `hmac_secret`, `ssl_ca_bundle`) are intentionally
  omitted from the response.  If the API key has an `agent_ids` restriction, only the
  permitted agents are returned.
  Required as a prerequisite for per-tool agent selection in the Cronmanager MCP server
  (csoscd/cronmanager-mcp, Issue #92).
- **`agents` table added to `agent/sql/schema.sql`** so the shared database schema is
  complete in one place and integration tests can set up the full schema without
  relying on the PHP-side bootstrap.
- **Integration test** `tests/Integration/Web/AgentsApiControllerTest.php` with 10
  test cases covering auth gate, agent_ids filtering, response structure, sensitive-field
  exclusion, and boolean type correctness of the `enabled` field.
- **`seedAgent()` fixture helper** added to `IntegrationTestCase` for use in current and
  future agent-related tests.

---

## [4.1.3] – branch: `api_export_doc_fix`

### Fixed

- **Export `csv`/`cron` formats**: `GET /api/v1/export?format=csv` and `?format=cron` returned 502 because `ExportApiController` forwarded the format directly to the agent, which only supports `json` (and the legacy `crontab` name). The controller now always fetches JSON from the agent and generates CSV/crontab output in the web layer, eliminating the agent round-trip for text formats.
- **Timeline `status` validation**: invalid `status` values (e.g. `status=failure`) were forwarded to the agent, which returned 400 — the web layer then surfaced this as 502. `JobsApiController::timeline()` now validates the parameter against `success`, `failed`, `running` before the agent call and returns 400 directly.

### Documentation

- **API.md**: corrected `GET /api/v1/jobs/{id}/history` response fields (`id` → `execution_id`, `cronjob_id` → `job_id`, removed `pid`, added `duration_seconds` and `retry_root_execution_id`)
- **API.md**: corrected `GET /api/v1/export` JSON response structure (`{export:{generated_at,…}, data:[], count}`) and added `user`/`tag` query parameters; expanded csv/cron response descriptions
- **API.md**: corrected `status` filter values for both `history` and `timeline` endpoints (`failure` → `failed`)

---

## [4.1.2] – branch: `api_key_create_fix`

### Fixed

- **API Key creation/deletion**: CSRF token variable mismatch in `templates/api_keys/create.php` and `templates/api_keys/index.php` — both templates used `$csrfToken` (camelCase) instead of `$csrf_token` (snake_case) as provided by `TemplateEngine`. The hidden `_csrf` field was always empty, causing every form submission to fail with 403 Access Denied.

---

## [4.1.1] – branch: `api-docu-fix`

### Documentation

- **README.md**: added "External REST API" entry to the features table; added dedicated `External REST API` section with brief description and link to `API.md`
- **API.md**: expanded with §7 Quick Start (end-to-end curl examples), §14 Rate Limiting, §15 What the API does NOT cover, §16 Troubleshooting; renumbered former §7–§13 to §8–§17
- **TECHNICAL.md**: updated directory layout to include all new API-related files (`web/src/Api/`, `web/src/Auth/ApiKey*.php`, `web/src/Bootstrap/ApiKeySchema.php`, `web/src/Controller/ApiKeyController.php`, `web/templates/api_keys/`); added `ApiKeyController` to the controllers table; added "API key authentication" subsection under Authentication (middleware flow, `ApiKey` value object, `ScopeHelper`); added `api_keys` table to the Database Schema section
- **SECURITY.md**: added API key as a protected asset in the threat model; added "Compromised API key holder" to threat actors; added Finding 7.5 – External REST API key authentication; expanded Additional Controls table with five API-key-specific controls; added API key rotation and review tasks to the Security Checklist

---

## [4.1.0] – branch: `extern-api`

### Added

- **External REST API** (`/api/v1/*`): scope-based JSON REST API for external applications.
  - Bearer-token authentication via API keys generated in the web UI
  - 8 scopes: `jobs:read`, `jobs:write`, `jobs:execute`, `export:read`, `maintenance:read`, `maintenance:write`, `settings:read`, `settings:write`
  - Pre-defined profiles for quick key setup: `read-only`, `operator`, `developer`, `full-admin`
  - Endpoints: jobs CRUD, execution history, tags, timeline, crontab export, maintenance windows CRUD, agent settings, crontab resync
  - Optional per-key restrictions: expiry date, agent scope, IP whitelist (CIDR)
  - Key format: `cm_<40-char URL-safe base64>` — only SHA-256 hash stored in DB
  - `last_used_at` updated via shutdown function (non-blocking)
  - `X-Agent-Id` header for targeting a specific agent in multi-agent setups
- **API Key management UI** (`/api-keys`): every user can manage their own keys
  - Create form with profile quick-select, per-scope checkboxes, expiry date, IP whitelist, agent restriction
  - One-time plain-text display after creation with clipboard copy button
  - Scope badges show granted permissions; expired keys are visually marked
  - Scope inheritance: a `view` user can only grant read scopes; an `admin` user can grant all 8 scopes
- **`api_keys` database table** (auto-created by `ApiKeySchema::ensure()` on first request)
- **`API.md`**: complete API reference document covering authentication, all endpoints with request/response examples, error format, scope model, and pagination

---

## [4.0.0] – branch: `remote_agents`

### Testing

- **PHPUnit 11 test infrastructure** added to the project root: `composer.json` with PHPUnit 11, Mockery, and Faker as dev dependencies; `phpunit.xml` with three suites (`unit`, `integration`, `e2e`); `tests/bootstrap.php` loading both `/opt/phplib/vendor/autoload.php` (shared 3rd-party libs) and the project autoloader; `tests/docker-compose.test.yml` providing an isolated MariaDB 13306 container and a Mailpit SMTP stub; `run-tests.sh` convenience script.
- **Unit test suite** (`tests/Unit/`, 85 tests):
  - `Security/HmacValidatorTest` (16 tests) – valid and invalid HMAC signatures, method/path/body manipulation, constant-time comparison, empty-secret guard.
  - `Util/ExitCodeMatcherTest` (29 tests) – `null`/empty expression (match-all), individual codes, hyphenated ranges, mixed comma-separated expressions, out-of-range codes, non-numeric input.
  - `Agent/RouterTest` (14 tests) – static and parameterised routes, bulk-before-id ordering (known routing pitfall), 404 on unknown path, 405 on method mismatch.
  - `Web/HostAgentClientTest` (12 tests) – HMAC signed over path without query string (GET), HMAC over path+body (POST/PUT), empty-body DELETE signing, `Accept` and `Content-Type` headers, decoded JSON response, 4xx/5xx → `AgentHttpException` with correct status code, `ConnectException` → `RuntimeException("Agent unreachable: …")`, non-JSON body → empty array. Uses Guzzle `MockHandler` + `Middleware::history()` injected via `ReflectionProperty`.
- **Integration test suite** (`tests/Integration/`, 68 tests) – every test runs inside a DB transaction rolled back in `tearDown()` for isolation; schema + all migrations applied once per process:
  - `Endpoints/ExecutionStartEndpointTest` (20 tests) – happy path, singleton guard, retry consumption, maintenance-window 423 block (target and agent-level), `during_maintenance` flag.
  - `Endpoints/ExecutionFinishEndpointTest` (28 tests) – `finished_at`/`exit_code`/`output` persistence, timestamp UTC→local conversion, auto-kill guard (idempotency), retry-state INSERT on matching exit code, exhausted/non-matching exit codes, failure-threshold alerting (threshold 1/3, threshold not met, suppression at 4th, maintenance suppression, `notify_on_failure=false`), recovery notification (opt-in, no opt-in, streak below threshold).
  - `Repository/MaintenanceWindowRepositoryTest` (20 tests) – CRUD (`create`/`findById`/`findAll` all+filtered/`update`/`delete`), `isTargetInMaintenance()` (always-active window, inactive window, no windows, different target, `_agent_` target via `isAgentInMaintenance()`), `detectConflicts()` (conflicts found, no windows, inactive window, result key shape, `window_id` matches seeded row).
- **GitHub Actions**: all three workflows (`php-tests.yml`, `docker-release.yml`, `docker-dev.yml`) extended with a MariaDB LTS service container (port 13306) and updated to run `--testsuite unit,integration`. The `build-and-push` / `build-and-push-dev` jobs depend on `php-tests` so a failing test blocks every image build.

### Security

- **Automated security checks in CI** (`.github/workflows/security.yml`): new dedicated workflow running on every push and pull request with two parallel jobs:
  - `dependency-audit` – `composer audit --no-dev` checks all production Composer dependencies against the PHP Security Advisories database. Fails on any known-vulnerable package version. Covers OWASP A06 (Vulnerable and Outdated Components).
  - `semgrep` – Semgrep SAST with `p/php` and `p/owasp-top-ten` rule sets. Covers injection (SQL, command, XSS, path traversal), cryptographic failures, authentication issues, and SSRF (OWASP A01–A03, A07, A10). Fails on any finding (`--error`). Per-line suppression via `# nosemgrep: rule-id`; path exclusions via `.semgrepignore` (`vendor/`, `tests/`, compiled assets, SQL files). Optional `SEMGREP_APP_TOKEN` repository secret enables full Semgrep Registry access and result upload to semgrep.dev.
- **`SECURITY.md`** added: documents the security policy (supported versions, vulnerability reporting), the application's security architecture (HMAC-SHA256, agent isolation, AES-256-CBC at-rest encryption), and the automated CI security checks.
- **Semgrep triage**: after the first CI run, 14 false positives were suppressed with `// nosemgrep` / `# nosemgrep` comments placed on the line immediately preceding (or inline with) each finding:
  - `tainted-callable` (5 findings) in `CronBulkDeleteEndpoint`, `CronBulkStatusEndpoint`, `CronBulkTagEndpoint` — `$placeholders` is `implode(',', array_fill(0, N, '?'))`, containing only literal `?` characters; user-supplied values are bound exclusively via PDO `execute()`.
  - `tainted-filename` (1 finding) in `agent.php` — the path is constructed internally from the request URI and never interpolated into a shell command; `file_exists()` is the only use.
  - `missing-user-entrypoint` (1 finding) in `docker/agent/Dockerfile` — the agent container intentionally runs as root to manage the system crontab via `crontab(1)`; the port is not publicly exposed.
  - `last-user-is-root` (1 finding) in `docker/web/Dockerfile` — `USER root` is used only for build-time `COPY` steps; PHP-FPM runs as `nobody` at runtime via the pool config.
  - `echoed-request` (6 findings) in `CronController`, `ExportController`, `MaintenanceController`, `TargetController` — pure JSON API endpoints that set `Content-Type: application/json`; `htmlentities()` would produce invalid JSON.

### Fixed
- **CI: Shell-Injection in `docker-release.yml`**: `${{ github.ref_name }}` was interpolated directly into a `run:` step, which would allow shell injection via a crafted Git tag name. The value is now passed through an `env:` variable (`RELEASE_TAG`) and only referenced inside the shell via `"$RELEASE_TAG"`.
- **Agent-Switch kehrt zur zuletzt besuchten Seite zurück**: Beim Wechsel zwischen Agenten wird nun die jeweils letzte Seite pro Agent in der Session gespeichert. Ein Switch zu Agent B öffnet die letzte B-Seite; ein Rückwechsel zu Agent A öffnet die letzte A-Seite. Fallback auf `/dashboard`, wenn der Agent noch nie besucht wurde. Ressourcen-spezifische URLs (z. B. `/crons/42`) sind dabei sicher, da sie immer nur für den Agenten gespeichert werden, auf dem sie entstanden sind.
- **Filter-Cookies sind Agent-spezifisch**: Die Filterzustände (Tag, User, Target, Search, Active, Result) wurden bisher in Agent-übergreifenden Cookies gespeichert. Nach einem Agent-Wechsel blieben die Filter des vorherigen Agenten erhalten. Cookie-Namen werden jetzt mit der Agent-ID qualifiziert (z. B. `cronmgr_crons_tag_a1`), sodass jeder Agent eigene persistente Filter hat und beim Zurückwechseln die letzten Einstellungen wiederhergestellt werden.

### Added
- **Optional at-rest encryption for sensitive agent settings**: when the environment variable `AGENT_SETTINGS_KEY` is set on the agent container, the fields `mail.password`, `telegram.bot_token`, and `influxdb.token` are encrypted with AES-256-CBC before being stored in the `agent_settings` table. An `enc:` prefix distinguishes encrypted from plaintext values, making the transition fully transparent: existing plaintext rows are read correctly and re-encrypted on the next save via the web UI. When the key is absent, plaintext storage is used as before (no breaking change). Removing the key after encryption causes affected fields to fall back to empty string (safe default: notifiers fail cleanly) — re-saving via the web UI restores full functionality.
- **Persistent agent settings in DB**: notification (mail, Telegram) and integration (InfluxDB) settings can now be stored per agent in a new `agent_settings` MariaDB table (migration `012_agent_settings.sql`). Settings survive Docker container restarts, which previously reset them via `entrypoint.sh`. A new `/settings/agent-config` page in the web UI shows all four sections (General, Email, Telegram, InfluxDB) with a form-based editor; settings are written to the agent via `PUT /settings` and read back via `GET /settings`. A "copy" flow allows transferring settings from one agent to another (direct copy or form-prefill for review). When no DB row exists for a section the agent falls back to `config.json` values transparently. New `DbConfig` class wraps `Noodlehaus\Config` and overrides `get()` to check DB first; `MailNotifier`, `TelegramNotifier`, `InfluxWriter`, and `NotificationTestEndpoint` now accept `ConfigInterface` so `DbConfig` can be injected. `send-influx.php` also uses `DbConfig` so background InfluxDB writes reflect DB settings.
- **`buildClientFor()` moved to `BaseController`**: previously private in `TransferController`, now a protected method on `BaseController` so all controllers can build a `HostAgentClient` for an arbitrary agent DB row without duplication.
- **Job transfer between agents** (issue #52): a new "Transfer" button appears in the bulk toolbar when two or more agents are configured. Selecting one or more jobs and clicking Transfer opens a preview page showing target-compatibility warnings per job (validated against the destination agent's available SSH targets via `GET /import/ssh-targets`). The user chooses the destination agent and a post-transfer action for the source jobs (keep / deactivate / delete). Changing the destination agent updates compatibility warnings live via AJAX (`POST /crons/transfer/validate`). Jobs are created on the destination agent via `POST /crons`; execution history and maintenance windows are not transferred. Partial failures are tolerated and reported in a summary flash message.
- **Multi-agent support** (issue #50): the web UI can now manage cron jobs across multiple remote agents running on different hosts. Agents are stored in a new `agents` DB table inside the shared `cronmanager` schema. On first start the table is auto-created and seeded from the existing `agent.*` config.json values so existing installations upgrade transparently without any manual step.
- **Agent management on Settings page**: a new first section on `/settings` lists all configured agents with name, URL, live status badge (AJAX `/health` ping), edit, and delete actions. A dedicated create/edit form (`/settings/agents/create`, `/settings/agents/{id}/edit`) with a connectivity test button allows adding and managing agents at runtime. The last agent cannot be deleted.
- **Agent switcher in the sidebar**: when two or more enabled agents are configured a `<select>` dropdown appears at the top of the sidebar. Selecting an agent POSTs to `/agent/select` (available to all authenticated users) and stores the choice in the session; all subsequent page views — including the dashboard, job list, timeline, export, and monitor — read data from the newly selected agent. A single-agent installation shows only the agent name as a static label.
- **`AgentRepository`**: PDO-based CRUD for the `agents` table (`findAll`, `findEnabled`, `findById`, `create`, `update`, `delete`, `count`).
- **`AgentSchema`**: bootstrapped once per web container start via `AgentSchema::ensure()`; creates the `agents` table with `CREATE TABLE IF NOT EXISTS` and seeds it from legacy `agent.*` config.json when the table is empty.
- **`AgentController`**: handles `create`, `store`, `edit`, `update`, `destroy`, `test` (JSON health check) and `select` (session switch) actions.

### Changed
- **`/housekeeping` renamed to `/settings`**: all routes, templates, and internal links updated. A permanent 301 redirect from `GET /housekeeping` → `/settings` is in place for bookmarks.
- **`HostAgentClient` constructor**: changed from `(Config $config, Logger $logger)` to explicit agent parameters `(Logger $logger, string $agentUrl, string $hmacSecret, int $timeout, bool $sslVerify, string $sslCaBundle)`. All callers (controllers, `AgentController::test()`) now pass agent data directly from the `agents` DB row.
- **`BaseController::agentClient()`** and **`selectedAgent()`**: build the HTTP client from the session-resolved agent DB row instead of the global config. Agent version cache keys are scoped per agent ID (`_cm_agent_version_{id}`) so switching agents immediately shows the correct footer version.
- **`BaseController::render()`**: injects `$selectedAgent` (current agent row) and `$enabledAgents` (list of all enabled agents) into every page's variable scope so `layout.php` can render the sidebar switcher without additional DB calls.
- **`ExportController::download()`**: reads agent URL, secret and SSL settings from `$this->selectedAgent()` instead of directly from `config.json`.
- **Web-Container-Basis: Debian statt Alpine** – `docker/web/Dockerfile` verwendet nun `cs1711/cs_cronmanagerweb:latest` (Debian-basiert, abgeleitet von `cs_php-nginx-fpm:latest-debian`) als Basis-Image statt `cs1711/cs_php-nginx-fpm:latest-alpine`. Der Entrypoint nutzt `#!/bin/bash` (Debian hat kein `/bin/sh` mit `[[`-Unterstützung) und `nobody:nogroup` (Debian kennt keine Gruppe `nobody`). Alle `wget`-Aufrufe im Dockerfile wurden durch `curl -fsSL` ersetzt.
- **Neues dediziertes Web-Basis-Image `cs1711/cs_cronmanagerweb`** – Eigenes Build-Projekt unter `/opt/dockercronmanagerweb` (analog zu `cs_cronmanageragent`). Das Image überschreibt `nginx.conf` (expliziter `user nobody nogroup;`-Eintrag), `fpm-pool.conf` (Pool-User/-Group und Socket-Rechte explizit gesetzt) und fügt eine `cronmanagerweb.ini` hinzu (`display_errors = Off`, `expose_php = Off`). Gebaut via `/opt/dockerhelp/build.sh /opt/dockercronmanagerweb` auf dem Build-Server `db`.

### Fixed
- **PHP-Deprecation-Notices korrumpierten HTTP-Output** – PHP 8.4 emittiert `E_DEPRECATED`-Meldungen aus `Noodlehaus\Config` (Return-Type-Inkompatibilitäten) vor dem Senden der HTTP-Header, sobald `display_errors = On` aktiv ist. Dies führte zu ungültigen HTTP-Antworten (fehlerhafter Content-Type, Redirect-Loops). Behoben durch `display_errors = Off` und `log_errors = On` in der `php.ini` des `cs_cronmanagerweb`-Basis-Images, sodass Notices nur im Container-Log erscheinen.
- **Silent migration failure in `entrypoint.sh`**: PDO was constructed without `PDO::ERRMODE_EXCEPTION` in the migration apply block. A failed `ALTER TABLE` or other DDL statement returned `false` silently; the `INSERT INTO schema_migrations` that follows still succeeded, permanently marking the migration as applied even though the schema change never happened. Fixed by adding `[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]` to the PDO constructor. With this fix an SQL error throws an exception, the `schema_migrations` insert is never reached, and the migration will be retried on the next container start. The error message is now logged via `log_warn` instead of being discarded.

---

## [3.0.1] – branch: `3.0.0-fixes`

### Fixed
- **Zombie process accumulation causes all cron jobs to stop after ~15 hours**: the agent container uses `exec php -S …` as PID 1, which means PHP inherits responsibility for reaping orphaned grandchild processes. Every background notification or InfluxDB dispatch spawned via `exec()` with `&` detached a grandchild that was re-parented to PHP after the shell intermediary exited. PHP never calls `waitpid()` for these orphans, so they accumulated as `[php] <defunct>` zombie processes. The container's cgroup PID limit (4655) was reached after roughly 15 hours of uptime, at which point `fork()` returned `EAGAIN` and the internal cron daemon could no longer launch `cron-wrapper.sh`. All cron jobs silently stopped. Fixed by installing `tini` in the agent Dockerfile and using it as PID 1 (`ENTRYPOINT ["/usr/bin/tini", "--", "/entrypoint.sh"]`). `tini` is a minimal init that forwards signals correctly and reaps all orphaned children, preventing zombie accumulation.

---

## [3.0.0] – branch: `feature/v2.11`

### Added
- **Sidebar navigation redesign** (issue #81): replaced the top navigation bar with a persistent left sidebar. Pages are grouped into Overview, Jobs, Views, Export, and Admin sections, each with an SVG icon. A mobile overlay with a hamburger trigger is included for narrow viewports. All layout CSS for the sidebar lives in a new section (§18) of `web/assets/css/brand.css`.
- **Active/Inactive filter on cron list** (issue #69): new "Active" dropdown filter with options All / Active / Inactive. Filter value is persisted via the `cronmgr_crons_active` cookie alongside the other existing filters. The reset-filters link clears it together with the other filters.
- **Bulk operations on cron list** (issue #68): a bulk toolbar appears when one or more jobs are selected via per-row checkboxes. Supported actions: **Activate**, **Deactivate**, **Delete** (with confirmation modal), and **Re-tag** (add or remove a named tag from all selected jobs at once). Selection state is tracked with a JavaScript `Set`; a "Select All" header checkbox toggles every visible row. Flash banners confirm success or surface agent errors (including HTTP 409 when a running execution blocks bulk delete). Three new protected admin routes and agent endpoints implement the backend.
- **Progressive AJAX & auto-refresh** (issue #82):
  - `web/assets/js/cm-fetch.js`: shared JavaScript utilities (`cmFetch`, `cmToast`, `cmPoll`) loaded globally via `layout.php`. `cmPoll` uses the Page Visibility API to pause polling when the tab is hidden.
  - `<meta name="csrf-token">` added to `layout.php` for AJAX CSRF availability.
  - **Dashboard**: KPI cards (total, active, inactive, tag count, recent-failure badge) refresh every 60 seconds via AJAX without a full page reload.
  - **Monitor page**: period and target switching uses AJAX instead of full-page reloads; the URL is updated via `history.pushState` for bookmarkability; Chart.js instances are destroyed and recreated on each AJAX update; short periods (1h / 6h / 12h / 24h) auto-refresh via `cmPoll`.
- **Exit-code filter for auto-restart** (issue #83): new per-job field `restart_on_exitcodes` defines which exit codes trigger an automatic retry. Accepts a comma-separated expression of individual values and ranges (0–255), e.g. `1-5,10,255`. Empty/null (default) preserves the original behaviour — any non-zero exit code triggers a restart. Validated at the API level with HTTP 422 on invalid input. Existing jobs with `NULL` are fully backward-compatible. DB migration `011_restart_on_exitcodes.sql`. New utility class `ExitCodeMatcher` handles parsing and evaluation.
- **SSH connectivity test button** (issue #77): each SSH target header on the Maintenance Windows page now shows a "Test" button. Clicking it sends a POST to `/maintenance/ssh/test` which proxies to the new agent endpoint `POST /ssh/test`. The agent verifies the host exists in a known `~/.ssh/config` (whitelist check), then runs `ssh -o BatchMode=yes -o ConnectTimeout=10 <host> echo ok`. The result is shown inline as a green "Connected" or red "Failed: …" label without a page reload.

### Changed
- `BaseController` gains two helpers used by the AJAX layer: `isJsonRequest()` (returns `true` when `?_json=1` is present) and `jsonResponse(array $data, int $status)` (emits `Content-Type: application/json` and the JSON body). No new routes are required — controllers detect the flag and branch to JSON output before the normal `render()` call.

### Technical
- Three new agent bulk endpoints, registered before `{id}` route patterns to prevent mis-routing:
  - `POST /crons/bulk/status` (`CronBulkStatusEndpoint`) — activate or deactivate a set of job IDs; crontab is synced only for jobs whose `active` state actually changes.
  - `POST /crons/bulk/delete` (`CronBulkDeleteEndpoint`) — delete a set of jobs; returns HTTP 409 Conflict if any job has a currently running execution.
  - `POST /crons/bulk/tag` (`CronBulkTagEndpoint`) — add or remove a named tag from a set of jobs.
- Web router registers `POST /crons/bulk` → `CronController::bulkAction()` (admin-only) before `/crons/import` and `/crons/{id}` to prevent path collision.

---

## [2.10.0] – branch: `feature/recovery-notification`

### Added
- **Recovery notification**: jobs with failure notifications enabled now offer an opt-in "Send recovery notification" option in the Notify tab. When active, a notification (email and/or Telegram) is sent the first time the job succeeds after a failure streak that was large enough to have triggered a failure alert. The notification includes the number of preceding consecutive failures. Enabling failure notifications on a new job automatically enables recovery notifications; the two settings can be toggled independently. Pre-v2.10.0 jobs default to disabled — existing users must opt in explicitly. Requires DB migration `010_notify_on_recovery.sql`.

### Fixed
- **Timeline "Agent not reachable" when using the search filter**: `HistoryEndpoint` used the named parameter `:search` twice in a single prepared statement (`j.description LIKE :search OR j.command LIKE :search`), triggering `SQLSTATE[HY093]: Invalid parameter number`. Fixed by splitting into `:search1` and `:search2`.
- **Recovery notification checkbox always deselected on form reopen**: `CronGetEndpoint` omitted `notify_on_recovery` from both its SQL `SELECT` and `normaliseRow()` return, so the field was never sent to the web controller. The form read a missing key as `false` and rendered the checkbox unchecked regardless of the DB value.
- **Recovery notification missing job link**: `sendRecoveryAlert()` in `MailNotifier` and `TelegramNotifier` read the UI base URL from `app.base_url` instead of `notifications.web_url`, which is the key populated by the `WEB_URL` Docker environment variable. The link was therefore always empty.
- **Recovery email not sent**: `sendRecoveryAlert()` in `MailNotifier` read sender and recipient from `mail.from_address` / `mail.to_address` instead of the correct keys `mail.from` / `mail.to`, resulting in a silently dropped email.
- **Literal `\n\n` in failure notifications**: the retry-attempt prefix (`[Attempt N/M failed]`) was built with a single-quoted PHP format string, so `\n` was emitted as two literal characters rather than a newline.

---

## [2.9.5] – branch: `retry-fix-for-2.9.4`

### Fixed
- **Singleton retry deadlock – pending retry blocks itself**: when a singleton job failed and a retry was scheduled, the once-only crontab entry (the retry) called `/execution/start`, which hit the singleton guard. The guard's `hasPendingRetry()` check found the `job_retry_state` row written for *this very retry* and returned HTTP 409. The wrapper exited cleanly without consuming the retry state, so the job was permanently stuck: the retry could never fire and the regular schedule was blocked on every subsequent run. Fixed in `ExecutionStartEndpoint`: the effective target is pre-checked against `job_retry_state` before the singleton guard; when the invocation matches the pending retry, `hasPendingRetry()` is skipped so only `hasRunningExecution()` can block it.
- **Retry once-entry lost on container restart**: `resync-crontab.php` rebuilt the crontab from the `cronjobs` table only. Once-only retry entries (written by `addOnceEntry()`) live exclusively in the running crontab and were silently dropped on every container restart, leaving a stale `job_retry_state` row with no corresponding crontab entry. `resync-crontab.php` now queries `job_retry_state` after the regular sync and re-adds any missing once-only entries. If the original fire time has already passed the retry is rescheduled for the next minute.
- **Stale `job_retry_state` row after target removal**: removing a target from a job via the UI left the corresponding `job_retry_state` row in the database. For non-singleton jobs this was harmless dead data; for singleton jobs it would have blocked the remaining targets. `CronUpdateEndpoint` now deletes `job_retry_state` rows for any targets removed during an update.
- **Ghost crontab entries for deleted jobs**: if a job deletion failed to remove the crontab entry (e.g. due to a mid-operation crash), the entry kept firing silently — `POST /execution/start` returned 404, the wrapper exited 127, and no `execution_log` row was ever created. `resync-crontab.php` now cross-references all `# cronmanager:` markers in the live crontab against the set of known DB job IDs and removes any orphan entries. This runs on every container start and every manual resync.
- **Retry once-entry deleted by its own cleanup call**: `cron-wrapper.sh` called `/execution/finish` before `/execution/cleanup`. For retry executions, `ExecutionFinishEndpoint` writes the next retry's once-entry to the crontab; the immediately following cleanup call then removed it (along with the already-fired entry) because `removeOnceEntries()` strips every occurrence of the marker. The effective retry delay was therefore `execution_time + delay` minutes rather than exactly `delay` minutes, and if no matching regular-schedule tick fell within that window the retry was dropped entirely. Fixed by running cleanup before finish so the fired entry is purged before the next retry entry is written.
- **Regular schedule tick consumed retry slot, leaving orphaned once-entry**: while a retry chain was active, the regular recurring cron tick called `/execution/start` and was treated as the retry execution (because `hasPendingRetryForTarget` returned true). This consumed the retry attempt, and the once-entry added by `ExecutionFinishEndpoint` — now unreachable as a retry — fired at its scheduled time as a brand-new chain. Fixed by passing `is_retry_invocation: true/false` from `cron-wrapper.sh` to `/execution/start` (true when invoked with `--once`, false otherwise). `ExecutionStartEndpoint` now returns 409 for any regular-schedule invocation while a retry is pending, so only the once-entry can consume the retry slot.

---

## [2.9.4] – branch: `fixes-for-v2.9.3`

### Fixed
- **Export download fails with 503 (Connection refused)**: the `ExportController::download()` action created its own Guzzle HTTP client without applying the `agent.ssl_verify` / `agent.ssl_ca_bundle` configuration, causing SSL certificate verification to default to `true`. Deployments using the agent's self-signed certificate (the default) failed with a `ConnectException` on every export request. The ad-hoc Guzzle client now uses the same TLS verification logic as `HostAgentClient`.
- **Exported crontab: SSH commands execute pipe/redirect on local host instead of remote**: when a job with an SSH target contained shell metacharacters (pipes, redirects, `&&`, etc.), the exported crontab line was `ssh host -- command | pipe`, causing the local shell to interpret `| pipe` locally rather than on the remote host. The fix wraps the full command with `escapeshellarg()` and passes it as a single quoted argument to SSH (`ssh host 'command | pipe'`), so the remote shell evaluates all metacharacters. Single quotes inside the original command are correctly escaped via the `'\''` technique.

### Documentation
- **Docker log volume note**: clarified in `README.md` that with the default Docker-managed named volumes (`agent-log`, `web-log`), log files are not directly accessible on the host filesystem. Users who need host-path log access must replace the named volume with a bind mount; the commented-out alternatives in `docker-compose-full.yml` document exactly how to do this.

---

## [2.9.3] – branch: `cronwrapper-retry-loop`

### Fixed
- **Execution stuck as "running" after DB-interrupting backup jobs**: when a cron job (e.g. a MariaDB backup) stops and restarts the database container, `docker start` returns before MariaDB is ready to accept connections (~20 s initialization window). The cron-wrapper's single `/execution/finish` call landed inside this window and the agent returned HTTP 500, leaving the execution permanently stuck as "running". The wrapper now retries `/execution/finish` up to **10 times** with a **30-second interval** (covering up to ~5 minutes of DB unavailability). 5xx responses and curl transport errors trigger a retry; 4xx client errors abort immediately. Each retry attempt is logged to stderr.

---

## [2.9.2] – branch: `cleanup-fix`

### Fixed
- **Startup orphan cleanup skipped in Docker mode**: `startup-cleanup.php` was called by `start-agent.sh` (host-agent mode) but was never invoked by the Docker `entrypoint.sh`. After a container restart, any executions still marked as "running" were left stuck indefinitely in the UI. The entrypoint now calls `startup-cleanup.php` after the crontab resync, marking orphaned executions as exit code **-5** ("Interrupted") with the same 2-minute grace period as the host-agent mode.

---

## [2.9.1] – branch: `fix-retry`

### Fixed
- **Auto-retry never fired**: the `INSERT … ON DUPLICATE KEY UPDATE` query that records pending retry state reused the same PDO named parameters (`:next_attempt`, `:root_id`, etc.) in both the `VALUES` and `UPDATE` clauses. PDO rejects this with `SQLSTATE[HY093]: Invalid parameter number`, causing every retry to be silently dropped. Fixed by using MariaDB's `VALUES(column_name)` syntax in the `ON DUPLICATE KEY UPDATE` clause so each named parameter appears exactly once.

---

## [2.9.0] – branch: `influx-connection`

### Added
- **InfluxDB 2.x integration**: every completed execution now writes a data point to InfluxDB when enabled.
  - Enabled via `INFLUXDB_ENABLED=true` (Docker env) plus `INFLUXDB_URL`, `INFLUXDB_TOKEN`, `INFLUXDB_ORG`, and `INFLUXDB_BUCKET`.
  - Measurement: `cron_execution` with tags `job_id`, `description`, `linux_user`, `target`, `status`, and all job tags as individual tag keys.
  - Fields: `duration_seconds` (float), `exit_code` (int), `output_length` (int), `during_maintenance` (0/1).
  - Status tag values: `success`, `failed`, `killed`, `limit_exceeded`, `maintenance`, `interrupted`.
  - Timestamp precision: nanoseconds (InfluxDB `precision=ns`).
  - Write is dispatched in a **background process** (`send-influx.php`) — slow or unreachable InfluxDB instances never delay the agent's HTTP response.
  - Configurable timeout via `INFLUXDB_TIMEOUT` (default 10 s).
- **Grafana example dashboard** (`grafana/cronmanager-overview.json`): importable JSON dashboard for InfluxDB 2.x / Flux queries.
  - Variables: `DS_INFLUXDB` (datasource picker, automatically bound on import) and `bucket` (textbox, default `cronmanager`).
  - Panels: Total Executions, Success Rate gauge, Failed stat, Avg Duration, Maintenance Skipped, Executions over Time by Status (stacked), Duration over Time by Job, Executions by Job (bar chart), Avg Duration by Job (bar chart), Recent Failures table.
  - Status colours: success=green, failed=red, killed=orange, limit_exceeded=orange, maintenance=gray, interrupted=gray.

---

## [2.8.5] – branch: `db-reconnect`

### Fixed
- **Database reconnect after container restart**: the agent's singleton PDO connection is now verified with a lightweight `SELECT 1` ping before every database operation. If the connection was lost (e.g. because the MariaDB container was stopped and restarted — such as during a database backup job managed by Cronmanager itself), the agent transparently re-establishes the connection. Previously the stale connection caused `POST /execution/finish` to fail with "MySQL server has gone away", leaving the execution permanently stuck as "running".

---

## [2.8.4] – branch: `small-features`

### Added
- **Startup orphan cleanup**: when the agent restarts after an ungraceful shutdown (e.g. VM maintenance stop), any execution records still marked as "running" with no live process are automatically resolved to exit code **-5** ("Interrupted by system restart"). A 2-minute grace period prevents false positives. Local jobs with a stored PID are verified via `posix_kill`; remote SSH jobs are cleaned up by age. The cleanup runs once before the HTTP server starts via `startup-cleanup.php` (called from `start-agent.sh`).
- **Agent-level maintenance window**: the Maintenance page now includes a reserved pseudo-target **"Cronmanager Agent"** (`_agent_`). Maintenance windows defined for this target block **all** job executions unconditionally — the per-job "Run in maintenance" override is ignored. This models host-wide events (VM suspend/resume cycles) where no job should start regardless of individual settings.
- **Navigation renamed**: the former "Targets" page (maintenance windows per target) is now called **"Maintenance"** (at `/maintenance`). The former "Maintenance" admin page (crontab resync, stuck executions, etc.) is now called **"Housekeeping"** (at `/housekeeping`).
- New exit code **-5** displayed as "Interrupted" badge (gray) in timeline and job detail view.

---

## [2.8.3] – branch: `small-features`

### Added
- **Copy / Download log output** (issue #59): each execution log entry in the job detail view now has a _Copy_ button (clipboard) and a _Download_ button (saves as `cronmanager-jobN-YYYY-MM-DD.log`).
- **Links in failure notifications** (issue #60): when `notifications.web_url` is configured (env var `WEB_URL` in Docker), notification messages now include a direct link to the Cronmanager UI.
  - Still-running limit-exceeded alerts link to the job detail page (`/crons/{jobId}`).
  - Finished failures and at-finish limit-exceeded alerts link to the timeline filtered by job, target, and `status=failed` so the specific error remains visible even after many subsequent runs.
  - Applies to both e-mail (plain text + HTML) and Telegram notifications.
  - The link is omitted when `WEB_URL` is empty (default), preserving existing behaviour.

### Fixed
- **Timeline direct-link filter clash** (issue #61): navigating to the timeline via a dashboard error entry or a notification link no longer applies the user's previously saved date-range (and other) cookie filters. Links from the dashboard and notifications now carry `?_direct=1`, which puts the timeline into _direct-link mode_: only the URL parameters are used, cookies are neither read nor written. Pagination within a direct-link session preserves `_direct=1`. The user can exit direct-link mode and save the shown filters by clicking the "Apply" button in the filter bar. A blue info banner is shown during direct-link mode to communicate this behaviour.
- E-mail and Telegram subject/title/body for the at-finish limit-exceeded path now correctly says "at finish" rather than "still running", since the job has already completed when `ExecutionFinishEndpoint` processes it.

---

## [2.8.2] – branch: `notify-improve`

### Added
- New **"Notify" tab** in the job edit / create form, consolidating all notification settings in one place.
  - The `notify_on_failure` master switch and the existing `notify_after_failures` threshold have been moved from the Basic and Advanced tabs to the new Notify tab.
  - The Notify tab is auto-opened when any setting deviates from the default (edit / copy mode).
- New per-job setting **"Notify after N consecutive limit exceedings"** (`notify_after_limit_exceeded`, default 1).
  - A limit-exceeded alert is sent only when the consecutive exceeding count reaches the configured threshold.
  - Subsequent exceedings beyond the threshold are silently suppressed until an execution completes within the limit.
  - Applies to both the real-time checker (`check-limits.php`) and the at-finish path in `ExecutionFinishEndpoint`.
  - Database migration `009_notify_after_limit_exceeded.sql` adds the new column to `cronjobs`.
- `deploy.sh` now runs pending SQL migrations automatically on both `full` and `update` deploys (docker mode). Migrations are tracked in the new `schema_migrations` table — each migration file is applied at most once.

---

## [2.8.1] – branch: `agent_tls_fix`

### Fixed
- **TLS upgrade regression** – Deployments that did not explicitly set TLS environment variables could not reach the agent after upgrading to v2.8.0.
  - `AGENT_TLS_ENABLED` is now a first-class env var on the **web container** too (default `true`). The URL scheme is always derived from this flag — never from the scheme in `AGENT_URL`.
  - `AGENT_URL` now accepts **host:port only** (e.g. `cronmanager-agent:8865`). Any existing `http://` or `https://` scheme is stripped and replaced automatically, so pre-2.8.0 values like `http://cronmanager-agent:8865` are upgraded to `https://` without any manual intervention.
  - `AGENT_SSL_VERIFY` defaults to `false` when TLS is enabled and `true` when disabled — no explicit configuration required for the default self-signed certificate setup.
  - `deploy.sh --docker update` now includes an idempotent migration step that upgrades `http://` to `https://` and adds `ssl_verify: false` in existing web `config.json` files that predate v2.8.0.

---

## [2.8.0] – branches: `notify_after_failures`, `tls_agent`

### Added
- New per-job setting **"Notify after N consecutive failures"** (`notify_after_failures`, default 1).
  - A failure notification is sent only when the consecutive failure count reaches the configured threshold for the first time.
  - Subsequent failures beyond the threshold are silently suppressed until the job recovers (any successful execution resets the counter).
  - Exit code `-4` (maintenance-window skip) does not advance the failure counter.
  - Database migration `008_notify_after_failures.sql` adds the new column to `cronjobs`.
- Notification messages (e-mail and Telegram) include a footer when the threshold is > 1, stating that no further alerts will be sent until the job recovers.
- **TLS for agent communication** – the agent container now runs an nginx reverse proxy that terminates TLS on port 8865, forwarding plain HTTP internally to the PHP built-in server.
  - A 2048-bit RSA self-signed certificate is auto-generated on first start when no certificate files are found.
  - Custom certificates can be provided by mounting `TLS_CERT_FILE` / `TLS_KEY_FILE` paths.
  - TLS can be disabled per-container via `AGENT_TLS_ENABLED=false` for trusted internal deployments.
  - `HostAgentClient` gains `agent.ssl_verify` and `agent.ssl_ca_bundle` config keys for flexible certificate verification.
  - All compose files and the example `.env` updated to use `https://` agent URLs by default.

### Changed
- `ExportEndpoint` now exports all advanced job fields (`execution_limit_seconds`, `auto_kill_on_limit`, `singleton`, `run_in_maintenance`, `retention_days`, `retry_count`, `retry_delay_minutes`, `notify_after_failures`) for a complete job backup.

---

## [2.7.0] – branch: `advanced_settings`

### Changed

- **Cron job form – Advanced settings panel** – Six settings that are rarely needed for basic jobs are now hidden behind an "Advanced settings" toggle: Execution Limit, Log Retention, Auto-retry on failure, Auto-kill on limit exceeded, Singleton, and Run in maintenance window. The toggle is a chevron button that expands/collapses the panel without a page reload. The panel auto-opens when editing or copying a job that already has any of those fields set to a non-default value, so existing configuration is never silently obscured. The open/closed state is persisted in `sessionStorage` so it survives soft navigations within the same tab session.

---

## [2.6.1] – branch: `singleton-retry-fix`

### Fixed

- **Singleton guard bypassed while retry is pending** – For singleton jobs configured with auto-retry, the regular cron schedule could start a new execution in the window between a failed attempt (whose `finished_at` is now set) and the scheduled retry firing. The singleton check in `ExecutionStartEndpoint` now also queries `job_retry_state`: if any retry is pending for the job, the start request is rejected with HTTP 409 — identical to the response when another instance is already running. The retry itself clears the state row at the moment it starts, restoring normal singleton behaviour from that point.

---

## [2.6.0] – branch: `retention-restart`

### Added

- **Per-job log retention** – Each cron job now has an optional `retention_days` field. When set, execution log records older than that many days (with `finished_at` in the past) are automatically deleted during the nightly prune run. Jobs without a value inherit no automatic cleanup (unlimited history).
- **Auto-retry on failure** – Each cron job can now be configured with `retry_count` (number of retry attempts, 0 = disabled) and `retry_delay_minutes` (wait before the next attempt). On a non-zero exit code the agent schedules a follow-up execution via the same one-shot crontab mechanism used by "Run Now". Retries are tracked in the new `job_retry_state` table (keyed on `job_id + target`) and the `retry_attempt` / `retry_root_execution_id` columns on `execution_log`.
- **Failure notifications suppressed during retries** – When a retry is scheduled the failure notification is held back. The notification fires only when all retry attempts are exhausted and the final attempt also fails. The notification body includes `[Attempt N/total failed]` prefix to make the retry history visible.
- **Retry badge in execution history** – The job detail page shows an indigo "Retry N/total" badge next to any execution row that is a retry attempt (`retry_attempt > 0`).
- **Log retention + retry fields on job form** – The cron-job create/edit form has two new sections: "Log Retention" (optional number of days) and "Auto-retry on failure" (count + delay inputs with inline help text).
- **Agent endpoint `POST /maintenance/logs/prune`** – Deletes execution log records that exceed per-job `retention_days` and removes stale `job_retry_state` entries whose `scheduled_at` is older than `retry_delay_minutes + 60` minutes.
- **Nightly prune script `agent/bin/prune-logs.php`** – Runs at 02:00 daily (via root crontab entry added by `setup.sh`). Calls the same pruning logic as the maintenance endpoint.
- **Manual prune trigger on Maintenance page** – A new "Log Retention Prune" section (section 5) on `/maintenance` lets admins trigger the prune immediately and shows the number of deleted log records and stale retry-state entries.
- **DB migration 007** – `agent/sql/migrations/007_retention_and_retry.sql` adds `retention_days`, `retry_count`, `retry_delay_minutes` to `cronjobs`; adds `retry_attempt`, `retry_root_execution_id` to `execution_log`; and creates the new `job_retry_state` table with FK cascade on `cronjob_id`.
- **Configurable session idle timeout** – A new `session.idle_timeout` JSON config key (default: same value as `session.lifetime`) controls the server-side inactivity window. PHP's `session.gc_maxlifetime` is set to this value automatically so cookie and server-side expiry stay in sync. If a user is inactive for longer than the configured window their session is invalidated on the next request regardless of the cookie's remaining lifetime.
- **Redirect-to-original-page after re-login** – When an unauthenticated request hits a protected page the full URL (path + query string) is preserved in the session. After a successful local or OIDC login the user is returned to that page automatically. Only GET requests are saved (POST would unsafely replay a form). The stored path must start with `/` to prevent open-redirect attacks.

### Changed

- **`ExecutionFinishEndpoint`** – Now accepts a `CrontabManager` dependency and handles retry scheduling inline after determining exit code.
- **`ExecutionStartEndpoint`** – Reads and consumes the `job_retry_state` row for the executing job+target and stamps `retry_attempt` / `retry_root_execution_id` into the new `execution_log` record.
- **`CronListEndpoint` / `CronGetEndpoint` / `CronCreateEndpoint` / `CronUpdateEndpoint`** – All return and accept the three new job fields (`retention_days`, `retry_count`, `retry_delay_minutes`).
- **Maintenance page numbering** – The former section 5 (Prune Logs) is now section 6; the new Log Retention Prune section is section 5.

---

## [2.5.3] – branch: `version-info`

### Added

- **Version footer** – A slim footer strip on every page shows two pieces of information for each component (web and agent): the **app version** (from a `VERSION` file deployed alongside the source, e.g. `2.5.3`) and the **container version** (from the `APP_VERSION` env var baked into the Docker image at build time, `unknown` when running outside Docker). Example: `Web: 2.5.3, Container: 2.5.3 | Agent: 2.5.3, Container: 2.5.3`.
- **`VERSION` files** – `web/VERSION` and `agent/VERSION` are added to the repository and contain the current release version. These are deployed by `deploy.sh` and read at runtime so direct (non-Docker) deployments also display the correct app version.
- **`APP_VERSION` build argument** – Both `docker/web/Dockerfile` and `docker/agent/Dockerfile` accept an `APP_VERSION` build argument (defaulting to `unknown`) and expose it as the `APP_VERSION` environment variable for the container version label.
- **CI: build-arg injection** – `.github/workflows/docker-release.yml` passes `APP_VERSION=${{ steps.meta.outputs.version }}` to the Docker buildx step so every released image carries the correct semver container version.
- **Agent `/health` version fields** – The `GET /health` response now includes `"version"` (from `VERSION` file) and `"container_version"` (from `APP_VERSION` env). The web UI fetches these on the first page load and caches them in the session for 5 minutes.

---

## [2.5.2] – branch: `error_navigation`

### Added

- **Job search on Timeline** – A free-text search field (first filter in the bar) lets users filter the execution history by job description or command. The query is forwarded to the agent as `?search=<term>`, where it matches against `j.description LIKE %…%` or `j.command LIKE %…%`.
- **Deep-link from Dashboard failures to Timeline** – Clicking a failed job in the "Recent Failures" table on the Dashboard now navigates directly to the Timeline pre-filtered by `job_id`, `target`, and `status=failed`. This makes the specific failed execution immediately visible regardless of how many successful runs have occurred since.
- **Target column on Dashboard failures table** – The "Recent Failures" table now shows which execution target the failure occurred on, matching the information that is carried in the Timeline deep-link URL.
- **`search` parameter on agent `GET /history`** – The history endpoint now accepts `?search=<term>` and applies a `LIKE` condition on `j.description` and `j.command`.
- **`job_id` filter in TimelineController** – The timeline controller reads `?job_id=` from the query string (integer only, not cookie-persisted) and forwards it to the agent. Pagination preserves the `job_id` via a hidden form field.

### Changed

- **Filter bar order standardised** – Both the Cron Jobs list and the Timeline now use the same left-to-right order: **Search → Tag → User → Target → [page-specific filters] → Per page**. On the Timeline the page-specific filter is Status; on the Cron Jobs list it is Last Result.
- **"Last Result" filter removed from Timeline** – The `result` filter on the Timeline page was redundant with the `status` filter (both produced identical SQL). It has been removed from the template, controller, and agent endpoint to avoid user confusion.

---

## [2.5.1] – branch: `39-testfunction-for-notification-e-mail-and-telegram`

### Added

- **Notification test** – A new "Notification Test" section on the Maintenance page lets admins send a test message through the configured E-Mail or Telegram channel with a single button click. The result (success, disabled, or send-failed with the exact error detail) is shown inline via AJAX — no page reload required.
- **Agent endpoint `POST /maintenance/notification/test`** – Accepts `channel=mail|telegram`, checks whether the channel is enabled in the agent config, and dispatches a synthetic test message through the existing `MailNotifier` / `TelegramNotifier` infrastructure. Returns `{ "success": true }`, `{ "success": false, "reason": "disabled" }`, or `{ "success": false, "reason": "send_failed", "message": "<actual error>" }`.
- **`MailNotifier::sendTest()` / `TelegramNotifier::sendTest()`** – New dedicated test methods on both notifiers that return a structured `['success' => bool, 'message' => string]` result instead of swallowing errors, so failure details surface all the way to the UI.

---

## [2.5.0] – branch: `maintenance_window`

### Added

- **Maintenance windows** – Admins can now define scheduled maintenance windows per target (local host or SSH alias). During an active window the agent evaluates each incoming execution-start request against the window schedule and either skips the job or executes it silently depending on a new per-job flag.
- **New `maintenance_windows` table** – Stores windows with a 5-field cron expression (window start), a duration in minutes, an optional description, and an `active` flag. Multiple windows can be defined for the same target (e.g. daily at 02:00 for 60 min and daily at 14:00 for 30 min).
- **Per-job `run_in_maintenance` flag** – When `run_in_maintenance = 1` the job executes normally during a maintenance window but failure notifications are suppressed. When `run_in_maintenance = 0` (default) the execution is skipped: a record is inserted with `exit_code = -4` and the agent returns HTTP 423 so `cron-wrapper.sh` exits cleanly without running the command.
- **Sentinel exit code −4** – `exit_code = -4` in `execution_log` means the execution was skipped due to a maintenance window. The execution detail and history views show a grey "Skipped (maintenance)" badge for these rows.
- **`during_maintenance` flag on `execution_log`** – When a job with `run_in_maintenance = 1` runs inside a maintenance window this flag is set to `1`. The history view annotates these rows with a blue "Maintenance" badge and `ExecutionFinishEndpoint` skips all failure/limit-exceeded notifications for them.
- **Maintenance-window conflict detection** – The cron-job create/edit form queries the agent for upcoming run-time conflicts with active maintenance windows for the selected targets. A yellow warning banner is shown when conflicts are detected and `run_in_maintenance` is not enabled.
- **Cron-list warning badge** – Jobs that are active, do not have `run_in_maintenance` set, and target a host that has at least one active maintenance window defined, receive a yellow ⚠ badge in the job list. Hovering the badge explains that the job may be skipped during maintenance windows.
- **Targets page** – A new admin-only "Targets" page (`/targets`) lists all known targets grouped by name and shows their maintenance windows with add/edit/delete actions.
- **DB migration 006** – `agent/sql/migrations/006_maintenance_windows.sql` adds the new table and columns to existing installations.
- **Agent REST endpoints** – Six new endpoints for maintenance-window management:
  - `GET  /maintenance/windows` – list all windows (optional `?target=` filter)
  - `GET  /maintenance/windows/{id}` – get a single window
  - `POST /maintenance/windows` – create a window
  - `PUT  /maintenance/windows/{id}` – update a window
  - `DELETE /maintenance/windows/{id}` – delete a window
  - `GET  /maintenance/windows/conflict?schedule=…&target=…` – check upcoming conflicts
- **`cron-wrapper.sh` HTTP 423 handling** – The wrapper now exits cleanly on HTTP 423 (maintenance skip), mirroring the existing HTTP 409 (singleton skip) behaviour.

---

## [2.4.1] – branch: `job_exec_fix`

### Fixed

- **Remote job execution silent failure** – SSH remote jobs (execution mode `remote`) completed in ~1 second with exit code 0 and no output. Root cause: `setsid` in `cron-wrapper.sh` was used before `sh -s` to create a new process group on the remote host. `setsid` (util-linux ≥ 2.41) detects that the calling process is already a process-group leader (SSH always guarantees PGID == PID == SID for the remote command), forks a child, and the parent exits immediately. SSH interprets the parent exit as command completion, closes stdin before the child's `sh -s` can read the job command, and the job runs with empty stdin — executing nothing, exiting 0, with no output. Fix: removed `setsid` from the remote SSH invocation entirely. SSH already provides the PGID == PID guarantee required by `kill -TERM -$PID`, so `setsid` was redundant and actively harmful there.
- **Limit-exceeded alert email showed misleading exit code and timestamp** – When `check-limits.php` sends a notification for a job that is still running, the email displayed `Exit Code: -3` (an internal sentinel value) and labelled the timestamp as "Finished", both implying the job had already exited. Fixed in `MailNotifier`: exit code `-3` now renders as "N/A – job still running" and the timestamp row is labelled "Notified At" instead of "Finished".

---

## [2.4.0] – branch: `36-feature-request-send-information-via-telegram`

### Added

- **Telegram notifications** – The agent can now send failure and limit-exceeded alerts via Telegram in addition to (or instead of) e-mail. A new `TelegramNotifier` class (`agent/src/Notification/TelegramNotifier.php`) sends HTML-formatted messages to a configured bot/chat using the Telegram Bot API via Guzzle HTTP. The notifier respects the same sentinel exit codes as `MailNotifier`: exit code `-3` (limit exceeded, job still running) shows "N/A – job still running" as the exit code and "Notified At" as the timestamp label; exit code `-2` indicates auto-kill. Job output is pre-truncated to 2 000 characters and the entire message is capped at Telegram's 4 096-character hard limit.
- **Telegram configuration keys** – Four new keys are recognised under the `telegram.*` namespace in `config.json`:
  - `telegram.enabled` – master on/off switch (default: `false`)
  - `telegram.bot_token` – Telegram Bot API token obtained from @BotFather
  - `telegram.chat_id` – target chat, channel, or group ID
  - `telegram.timeout` – HTTP request timeout in seconds (default: `15`)
- **Dual-channel dispatch** – `send-notification.php`, `check-limits.php`, and `ExecutionFinishEndpoint` all call both `MailNotifier` and `TelegramNotifier` so each enabled channel fires independently. A notification is considered dispatched if at least one channel succeeds.
- **Development Docker image builds** – A new GitHub Actions workflow (`.github/workflows/docker-dev.yml`) automatically builds and pushes a `:dev` tag to Docker Hub on every push to any non-main branch. The `:dev` tag is always overwritten and is intended for testing unreleased features. The existing `docker-release.yml` continues to produce `:latest` and versioned tags (`2.4.0`, etc.) from published GitHub releases. README updated with an available-image-tags table and a warning against using `:dev` in production.

---

## [2.3.0] – branch: `gen_improve`

### Added

- **Singleton job mode** – Each cron job can be flagged as "singleton". When enabled, the agent checks whether a previous instance of the same job is still running (i.e. has no `finished_at` timestamp) before inserting a new execution log row. If a running instance is found, the agent returns HTTP `409 Conflict` and the wrapper script exits silently without recording a failure. The flag is configurable on the create/edit form and visible on the job detail page. Database migration `005_singleton.sql` adds the `singleton` column to `cronjobs`.

- **Kill running execution** – Admins can now terminate a running cron job mid-flight via the job detail page. A "Kill Job" button appears next to every in-progress execution in the history table. Clicking it sends `POST /execution/{id}/kill` to the web layer, which proxies to the new agent endpoint. The agent kills the process (local: `SIGTERM` to process group via `posix_kill`; remote SSH: reads a PID file written by the wrapper, sends `kill -TERM -$PID` over SSH). The execution is marked finished with exit code **-2** ("killed by operator") and an annotation is appended to the output.
- **Execution limit per job** – Each job now has an optional `execution_limit_seconds` field. When a job runs longer than the configured limit:
  - A **notification** is dispatched (if `notify_on_failure` / "Notify on failure / limit exceeded" is enabled) with exit code **-3** as context.
  - If **Auto-kill on limit exceeded** is also enabled, the process is terminated automatically and the execution is finished with exit code **-2**.
  - A `notified_limit_exceeded` flag prevents duplicate notifications when both the periodic checker and the finish endpoint encounter the same exceeded execution.
- **`check-limits.php` checker script** – A new PHP CLI script (`agent/bin/check-limits.php`) runs every minute via a system cron entry (`/etc/cron.d/cronmanager-limits`) installed by `simple_debian_setup.sh`. It queries all running executions that have exceeded their configured limit and dispatches notifications / auto-kills as appropriate.
- **PID tracking in execution_log** – The wrapper script now records the local process PID (or a remote PID file path for SSH targets) via the new agent endpoint `POST /execution/{id}/pid` immediately after launching the job. This enables the kill endpoint to locate the process reliably.
- **New agent endpoints**:
  - `POST /execution/{id}/pid` – stores the process PID or PID file for a running execution.
  - `POST /execution/{id}/kill` – terminates a running execution and marks it finished.
- **Database migration `004_kill_and_limits.sql`** – Adds five new columns: `execution_log.pid`, `execution_log.pid_file`, `execution_log.notified_limit_exceeded`, `cronjobs.execution_limit_seconds`, `cronjobs.auto_kill_on_limit`.
- **Exit code badges** – The cron list and detail pages now display distinct badges for exit code `-2` (orange "Killed") and exit code `-3` (yellow "Limit exceeded"). The list also shows a small blue time indicator for any job that has an execution limit configured.

### Fixed

- **Dashboard and swimlane: empty job name for jobs without description** – Both views used the `??` null-coalescing operator to fall back to a default label, which does not trigger on empty strings (`""`). Jobs created/edited with a blank description field store `""` in the database rather than `NULL`, causing both views to display a blank name. Fixed with an explicit `!== ''` check using `"Job #N"` as the fallback, consistent with the list and timeline views. The swimlane previously fell back to the raw command string (which can be very long); it now uses `"Job #N"` for consistency.
- **`cron-wrapper.sh` – SSH remote auto-kill never worked (process group not created)** – The same process-group issue that affected local jobs also affected SSH jobs: the remote `sh -c '...; exec sh -s'` started by sshd was not guaranteed to be its own process-group leader on all configurations, so `kill -TERM -$PID` on the remote sent the signal to a non-existent or wrong process group and silently failed. Fixed by prefixing the remote command with `setsid`, mirroring the local fix.
- **`cron-wrapper.sh` – local auto-kill never worked (process group not created)** – `bash script.sh &` inherits the wrapper's process group, so `kill -TERM -$PID` (targeting the process group by PID) always failed silently because `$PID ≠ PGID`. The job ran to natural completion regardless of the configured execution limit. Fixed by launching the job subprocess via `setsid bash script.sh &`, which creates a new session making bash its own process-group leader (`PGID == PID == $!`). `kill -TERM -$PID` now correctly terminates bash and all its children (e.g. a spawned `sleep`).
- **`ExecutionFinishEndpoint` overwrote auto-killed execution records** – When auto-kill succeeded, `check-limits.php` set `finished_at` and `exit_code = -2` on the execution row. Immediately after, the wrapper's `wait` returned (exit 143 from SIGTERM) and called `POST /execution/finish`, which executed an unconditional `UPDATE … WHERE id = :id` — overwriting the stored `-2` and the correct `finished_at` with the wrapper's values and showing exit code `0` (or `143`) in the UI. Fixed by adding `AND finished_at IS NULL` to the `WHERE` clause: the update is a no-op when the row was already closed by the auto-killer, and the finish endpoint returns early without dispatching a duplicate notification.
- **`check-limits.php` – parse error prevented execution-limit checker from ever running** – PHP named arguments do not accept a `$` prefix on the parameter name in the call site. The calls to `killRemote()` and `killLocal()` used invalid syntax (`$sshHost:`, `$pidFile:`, `$logger:`, etc.), causing a fatal parse error on every invocation. Because the system cron entry redirected stderr to `/dev/null`, the error was completely silent — no log output, no kills, no notifications. Fixed by removing the erroneous `$` prefix (`sshHost:`, `pidFile:`, etc.).
- **Alert emails for auto-killed and limit-exceeded jobs lacked context** – All alert emails used the same generic subject ("FAILED (exit -3)") and intro text regardless of whether the job failed normally, exceeded its time limit, or was automatically terminated. Added distinct subject lines, headings, intro text, and accent colours for exit code `-2` (auto-killed, orange) and `-3` (limit exceeded while running, purple) to make the cause immediately clear.
- **`cron-wrapper.sh` – SSH: commands with single quotes or compound operators broken** – The kill feature wrapped the remote command as `sh -c 'echo $$ > ...; exec ${COMMAND}'`, embedding the command string inside a single-quoted shell argument. Any command containing single quotes (e.g. `curl -H 'Authorization: token ...'`) terminated the `sh -c '...'` argument prematurely on the remote side, causing garbled argument parsing and errors such as "curl: (2) no URL specified". Additionally, `exec ${COMMAND}` does not invoke a shell, so `&&`, `||`, and pipe operators in the command were passed as literal arguments instead of being interpreted as shell operators — only the first component of a compound command ever ran. Fixed by passing the command via stdin (here-string) to `sh -s` on the remote host. The command is treated as script data rather than embedded shell syntax, so no quoting or escaping is required regardless of what the command contains.
- **`cron-wrapper.sh` – local: `set -uo pipefail` inherited by job subprocess** – `bash -c "${COMMAND}"` inherits the wrapper's `SHELLOPTS` (exported by bash automatically), including `nounset` and `pipefail`. In edge cases this caused job commands to abort unexpectedly. Fixed by writing the command to a temporary script file and invoking `bash <script_file>`, which starts bash with clean default options.
- **Export page – dark mode: poor contrast on selected format option** – When a radio button was selected in dark mode, the label's `has-[:checked]:bg-blue-50` (light blue) background could take precedence over the `dark:has-[:checked]:bg-blue-900/20` override, resulting in near-white text on a near-white background. Fixed by replacing the semi-transparent overlay with a solid `dark:has-[:checked]:bg-gray-700`, matching the hover colour and ensuring readable contrast at all times.
- **Maintenance page – poor contrast on number inputs** – The "Stuck executions" hours input and "History cleanup" days input used the `cm-input` CSS variable class, which renders with low contrast in dark mode. Applied the same explicit Tailwind utility classes used by the cron list search field (`border`, `bg-white dark:bg-gray-700`, `text-gray-900 dark:text-white`, `focus:ring-blue-500`).

### Changed

- **`cron_notify_on_failure` label** updated to "Notify on failure / limit exceeded" in both English and German to reflect the expanded scope of the notification flag.
- **`cron-wrapper.sh`** updated to background the job command (local and SSH), capture the PID, report it to the agent, and then wait for completion — enabling reliable kill support without changing the wrapper's overall sequential semantics.
- **`simple_debian_setup.sh`** now installs `/etc/cron.d/cronmanager-limits` (Step 16) to activate the execution limit checker after the agent service is started.
- **`docker/agent/entrypoint.sh`** now writes `/etc/cron.d/cronmanager-limits` dynamically before starting the in-container cron daemon, so the checker is active in the Docker image setup without any additional configuration.
- **Automatic crontab resync on container start** – A new `bin/resync-crontab.php` CLI script rebuilds all crontab entries from the database. The Docker agent entrypoint calls it as step 3 on every startup (before the cron daemon launches), so crontab entries are automatically restored after a container recreation, Portainer stack redeploy, or image update. No manual resync is ever needed.
- **Schema migration tracking** – A new `schema_migrations` table records each applied migration file with a timestamp. The Docker entrypoint and `simple_debian_setup.sh` both consult this table before applying any migration file, making re-runs of the installer safe and idempotent. Fresh installs seed the table with all bundled migration filenames so that changes already present in `schema.sql` are never re-executed.

---

## [2.2.0] – branch: `dockerfull`

### Fixed

- **Web container: Alpine shell compatibility** – `docker/web/entrypoint.sh` used `#!/bin/bash` and bash-specific syntax (`[[ ]]`). The runtime base image (`cs_php-nginx-fpm:latest-alpine`) is Alpine Linux which has no bash. Changed shebang to `#!/bin/sh`, replaced all `[[ ]]` test constructs with POSIX `[ ]`, and removed bash-specific constructs throughout.
- **Web container: supervisord permission errors (EACCES)** – The previous entrypoint used `su-exec nobody supervisord`, causing supervisord to start as `nobody`. supervisord requires root to create its dispatcher sockets and manage child processes; it emitted `EACCES` and failed to start nginx and PHP-FPM. Removed `su-exec`; supervisord now starts as root and nginx/PHP-FPM drop privileges internally via their own configuration (see below).
- **Web container: PHP-FPM pool user not defined** – The base image expected the PHP-FPM master to already be running as `nobody`; without an explicit `user=` line in `www.conf` the pool failed with `[pool www] user has not been defined`. The `docker/web/Dockerfile` now appends `user=nobody`, `group=nobody`, `listen.owner=nobody`, `listen.group=nobody`, and `listen.mode=0660` to `www.conf` at build time.
- **Web container: nginx socket permission denied** – When supervisord ran as root the PHP-FPM socket was owned by root; nginx workers ran as `nginx` (a different user) and received `Permission denied` on the socket. The `docker/web/Dockerfile` now patches `nginx.conf` to set `user nobody` so that nginx workers match the PHP-FPM socket owner.
- **Web container: missing Tailwind CSS and Chart.js assets** – The web image had no `assets/js/` directory; Tailwind CSS and Chart.js were neither committed to the repository nor downloaded during the image build, causing broken page layout and missing charts. The `docker/web/Dockerfile` now downloads both assets via `wget` during the build stage so they are always present in the final image.
- **`docker-compose-full.yml`: `mariadb:latest` replaced with `mariadb:lts`** – Using `:latest` on the MariaDB image risks unexpected major-version upgrades on `docker pull`. Changed to `:lts` to track the Long-Term Support release line.

### Added

- **`.github/workflows/auto-patch-release.yml`** – New workflow that automates patch version bumps when the upstream base images are rebuilt. Triggered by `workflow_dispatch` (manual, GitHub Actions UI) or `repository_dispatch` (programmatic, via `curl` or `gh workflow run` from the build machine). Reads the latest git tag, increments the patch digit (e.g. `v2.1.0` → `v2.1.1`), and creates a GitHub release. The existing `docker-release.yml` fires on the new release and rebuilds and pushes both Docker Hub images with the updated base image baked in.
- **GitHub Actions: Node.js 24 compatibility** – Added `FORCE_JAVASCRIPT_ACTIONS_TO_NODE24: true` as a workflow-level environment variable in `docker-release.yml` to silence Node.js 20 deprecation warnings emitted by the GitHub Actions runner. Bumped `docker/build-push-action` to `@v6`.

### Changed

- **`docker/docker-compose-full.yml`: SSH key mount added by default** – The agent service now includes a `/root/.ssh:/root/.ssh:ro` volume mount. Without this mount the agent container has no SSH keys or known-hosts file, so crontab import and remote job execution against SSH targets silently fail. An agent-specific directory alternative (`/opt/cronmanager/.ssh`) is documented in `README.md` for installations that require key isolation.
- **`simple_debian_setup.sh` v2.0.0: docker-only mode removed** – The interactive `docker-only` deployment path (Step 1b, all associated conditionals) has been removed. The script now exclusively supports host-agent mode (PHP CLI + systemd service). This simplifies the guided setup considerably and avoids the overlap with the recommended Docker Hub installation path. Users who want a fully containerised agent should follow the Docker Hub setup described in `README.md`.

---

## [2.1.0] – branch: `dockerfull`

### Added

- **Self-contained Docker Hub images** – Two ready-to-use images published on Docker Hub:
  - `cs1711/cronmanager-agent` – contains the PHP agent source, all Composer dependencies, the database schema, and the container entrypoint.  No host PHP installation or Composer run required.
  - `cs1711/cronmanager-web` – contains the web application source and all Composer dependencies baked in.  Includes `su-exec` for privilege dropping.
- **Environment-variable configuration** – Both containers generate their `config.json` at each startup from environment variables.  The minimum required variables are `AGENT_HMAC_SECRET` and `DB_PASSWORD`; all other settings have sensible defaults.
- **Automatic database schema initialisation** – The agent container waits for MariaDB to become ready (up to 30 retries, 2 s apart) and applies `schema.sql` automatically on the first start if the `cronjobs` table does not yet exist.
- **`docker/agent/Dockerfile`** – Multi-stage Dockerfile: stage 1 installs Composer dependencies; stage 2 builds the final runtime image from `cs1711/cs_cronmanageragent:latest`.  Vendor tree is baked in at `/opt/phplib/vendor`.
- **`docker/web/Dockerfile`** – Multi-stage Dockerfile: stage 1 installs Composer dependencies; stage 2 builds the final runtime image from `cs1711/cs_php-nginx-fpm:latest-alpine`.  Vendor tree is baked in at `/var/www/libs/vendor`.
- **`docker/web/entrypoint.sh`** – Web container entrypoint: generates `config.json`, fixes volume ownership, then drops to `nobody` via `su-exec` before starting supervisord (nginx + PHP-FPM).
- **`docker/docker-compose-full.yml`** – Minimal Docker Compose file for the Docker Hub deployment.  Uses Docker-managed named volumes (`db-data`, `agent-log`, `web-log`) by default — no host path mounts required.  Host path mount alternatives are provided as commented-out lines.  Only mandatory host mount is `/etc/localtime`.
- **`.github/workflows/docker-release.yml`** – GitHub Actions workflow that builds and pushes both Docker images on every published GitHub release.  Uses `docker/metadata-action` to generate `v2.1.0`, `2.1`, `2`, and `latest` tags.  Supports `linux/amd64` and `linux/arm64` (multi-platform).

### Changed

- **`docker/agent/entrypoint.sh`** – Extended to generate `config.json` from environment variables before starting, and to wait for MariaDB and apply the schema on first run.

---

## [2.0.0] – branch: `agentless`

### Added

- **Remote crontab import** – The Import page now has a **Target** selector (local + all SSH host aliases from candidate users' `~/.ssh/config`). Selecting a remote target fetches the crontab user list and unmanaged entries from that host via SSH (BatchMode, 10 s timeout). Imported jobs are created with the selected target in their `targets` array instead of `['local']`. New agent endpoint `GET /import/ssh-targets` returns all available SSH aliases; `GET /crons/users` and `GET /crons/unmanaged` now accept an optional `?target=` query parameter.
- **Run Now Cleanup** (`POST /maintenance/once/cleanup`, admin only) – New maintenance section that removes stale "Run Now" (once-only) crontab entries across all cron users. These `# cronmanager-once:…` marker lines are normally self-cleaned by `cron-wrapper.sh` after execution, but can linger if the agent was unreachable during the cleanup call. The agent iterates all users with a crontab, strips every `# cronmanager-once:` marker and its command line, and returns the count of removed entries. The web UI shows a "Run Now Cleanup" card with a confirmation dialog and a success/none flash banner after the action.
- **Bulk selection for stuck executions** – Each stuck execution row now has a checkbox. A "Select All" header checkbox selects/deselects all visible rows. A bulk toolbar (hidden until at least one row is selected) shows the selection count and two actions: "Mark Finished" and "Delete Selected". Both actions trigger a confirmation dialog before submitting. Flash banners confirm how many records were affected.
- **`POST /maintenance/executions/bulk` endpoint** – New protected admin route that dispatches to `MaintenanceController::bulkAction()`. Accepts `ids[]` and `_action` (finish or delete) form fields; calls the corresponding per-record agent endpoint for each ID.
- **Maintenance page** (`/maintenance`, admin only) – New "Maintenance" nav entry with three operational tools:
  - **Crontab Sync** – Re-writes all crontab entries from the database in one click. Active jobs are synced (entries added/updated); inactive jobs have lingering entries removed. Solves the post-migration crontab re-population that previously required re-saving every job manually.
  - **Stuck Executions** – Lists executions that have been in the "running" state longer than a configurable threshold (default 2 hours). Per-row actions: "Mark Finished" (sets `exit_code=-1`, `finished_at=NOW()`, appends a note to output) and "Delete" (permanently removes the record). The threshold is adjustable via an inline form without leaving the page.
  - **History Cleanup** – Bulk-deletes finished execution records older than a configurable number of days (default 90). Only records with a non-NULL `finished_at` are eligible; running executions are never deleted.
- **5 new agent endpoints** supporting the maintenance page:
  - `POST /maintenance/crontab/resync`
  - `GET  /maintenance/executions/stuck?hours=N`
  - `POST /maintenance/executions/{id}/finish`
  - `DELETE /maintenance/executions/{id}`
  - `POST /maintenance/history/cleanup`
- **Docker-only deployment mode** – New deployment option where the Cronmanager agent runs in a Docker container (`cs1711/cs_cronmanageragent:latest`) alongside the web app and MariaDB, instead of being installed directly on the host as a systemd service. No PHP installation on the host is required in this mode.
- **`docker/agent/entrypoint.sh`** – Container entrypoint script that fixes SSH key permissions, starts the cron daemon in the background, reads bind address and port from `config.json`, and starts the PHP built-in server as the foreground process.
- **`simple_debian_setup.sh`: deployment type selection** – New interactive step (Step 1b) asks whether to install in `host-agent` mode (classic, PHP CLI + systemd) or `docker-only` mode. All subsequent steps adapt accordingly.

### Changed

- **`deploy.sh --docker` patches configs on first deploy** – When deploying example config files for the first time with `--docker`: agent `database.host` is set to `cronmanager-db` and web `agent.url` is set to `http://cronmanager-agent:8865`, both using Docker service names instead of the `host.docker.internal` / `127.0.0.1` defaults.
- **`deploy.sh` requires `--host-agent` or `--docker`** – The deployment target mode is now a mandatory argument. Without it the script exits with a usage message. `--host-agent` installs/restarts the systemd service after deploying; `--docker` skips all systemd steps (use docker-compose to manage the stack).
- **`deploy.sh --host-agent undeploy`** – New mode that stops and disables the systemd service and removes the unit file, then exits. PHP files and config are kept on the target system.
- **Standardised deployment paths** – All deployment target paths are now fixed constants (no longer configurable in `deploy.env`): agent at `/opt/cronmanager/agent`, web at `/opt/cronmanager/www` (sub-dirs: `html/`, `conf/`, `log/`), database at `/opt/cronmanager/db`. `DEPLOY_DB`, `DEPLOY_WEB`, and `DEPLOY_AGENT` variables removed from `deploy.env.example`.
- **`docker/docker-compose.yml`** – Web volume mounts updated to the fixed paths (`/opt/cronmanager/www/conf`, `/opt/cronmanager/www/html`, `/opt/cronmanager/www/log`).
- **`docker/docker-compose-agent.yml`** – Agent volume mounts updated from `/opt/phpscripts/cronmanager/agent` to `/opt/cronmanager/agent`. Web volume mounts updated to match standardised paths.
- **`deploy.sh` migrate mode** – Crontab cleanup now matches any `cron-wrapper.sh` path (not just the old `/opt/phpscripts/…` path), and migration manual-steps note simplified since paths are already standardised.
- **`simple_debian_setup.sh`: conditional prerequisites** – In docker-only mode, PHP 8.4 CLI and PHP extension checks on the host are skipped (PHP runs inside the container). Composer installation on the host is also skipped.
- **`simple_debian_setup.sh`: agent path patching** – In docker-only mode, hardcoded paths in agent files are patched to the fixed container path `/opt/cronmanager/agent` instead of the host `AGENT_DIR`, since the agent always runs from that path inside the container.
- **`simple_debian_setup.sh`: agent `config.json`** – In docker-only mode the database host is set to `cronmanager-db` (Docker service name) and log/wrapper paths use the container path. In host-agent mode the database host remains `127.0.0.1`.
- **`simple_debian_setup.sh`: web `config.json`** – Agent URL is set to `http://cronmanager-agent:${AGENT_PORT}` in docker-only mode (container-to-container) and `http://host.docker.internal:${AGENT_PORT}` in host-agent mode.
- **`simple_debian_setup.sh`: docker-compose.yml** – In docker-only mode a `cronmanager-agent` service is added to the compose file. The agent source directory, config, log, SSH keys, and entrypoint are mounted as volumes. The web container no longer needs `extra_hosts` in docker-only mode. In host-agent mode the compose file is unchanged.
- **`simple_debian_setup.sh`: systemd step** – Skipped in docker-only mode; informational message shown instead.
- **`simple_debian_setup.sh`: start agent step** – In docker-only mode the agent health check uses `docker exec` instead of a host curl call. systemctl commands are not shown in the final summary.

### Fixed

- **Stuck executions 500 error** – SQL query used non-existent column `el.job_id`; corrected to `el.cronjob_id` with matching JOIN on `cronjobs.id`.
- **`$t` undefined in maintenance template** – Added the `$t` lambda at the top of `web/templates/maintenance/index.php`, consistent with all other templates.
- **`templates/maintenance/` directory missing on deploy** – Added `mkdir_on_target` call in `deploy.sh` for the maintenance template directory.

---

## [1.3.0] – branch: `misc_optimisations`

### Changed

- **Cron list: actions replaced by single "Open" button** – The four per-row admin action buttons (Edit, Copy, Delete, Run) on the cron list have been removed. All rows now show a single "Open" button (visible to all users, not admin-only) that navigates to the job detail page. The actions column is always rendered regardless of role.
- **Job detail page: full action toolbar** – Monitor, Edit, Copy, Delete, and Run Now buttons are all available on the detail page. Edit, Copy, Delete, and Run Now are shown to admin users only; Monitor is accessible to all users. The Copy button was previously missing from the detail page.
- **`cron_run_now` label changed from "Run" to "Run Now"** (EN) / "Jetzt ausführen" (DE) for clarity on the detail page.

### Fixed

- **Run Now: schedule computed in UTC instead of host system timezone** – `new \DateTime('+1 minute')` used PHP's `date.timezone` (defaults to UTC when unset), so the computed `{min} {hour}` fields could be off by the UTC offset, causing cron to fire at the wrong time or not at all. Fixed by resolving the host timezone explicitly before constructing the `DateTime`: checks the `TZ` environment variable first, then `/etc/timezone`, then falls back to `date_default_timezone_get()`.

### Added

- **Run Now: target selection modal for multi-target jobs** – When a job has more than one configured target, clicking "Run Now" on the detail page now opens a modal dialog instead of directly confirming. The modal shows a checkbox for each target (all checked by default). The user can deselect individual targets before scheduling. At least one target must remain checked. Single-target jobs continue to use the previous simple confirm dialog. The agent's `ExecuteNowEndpoint` accepts an optional `targets` array in the JSON body and schedules only the specified subset (unknown values are silently ignored; falls back to all targets when the body is empty).
- **"Last Result" filter on cron list** – New dropdown filter with options All / Ok / Failed / Not run. "Ok" shows jobs whose last finished execution exited with code 0; "Failed" shows jobs with a non-zero last exit code; "Not run" shows jobs that have never been started. Filter value is persisted via cookie (`cronmgr_crons_result`).
- **"Last Result" filter on timeline** – Same Ok / Failed / Not run filter added to the timeline page. In the timeline context "Not run" maps to executions that are still running (no `finished_at` yet). Backed by a new `?result=` query parameter on the agent's `/history` endpoint. Filter value is persisted via cookie (`cronmgr_tl_result`).

---

## [1.3.0] – branch: `simple_setup_fix`

### Fixed

- **Package installation fails with "command not found"** – `IFS=$'\n\t'` removed the space character from the field separator. `${MISSING_PKGS[*]}` therefore joined array elements with a newline instead of a space, causing `bash -c "apt-get install -y pkg1\npkg2"` to try to execute each subsequent package name as a standalone command (e.g. `php8.4-mbstring: command not found`). Fixed by removing the non-standard `IFS` assignment and changing the array-to-string join to `printf '%s ' "${MISSING_PKGS[@]}"`.
- **Prerequisites checked on local machine instead of target** – The script now asks for the target host (local or remote SSH) as the very first step. All subsequent checks and operations (package installs, Composer, file deployment, systemd, Docker, DB schema) run on the selected target via `target_exec` / `target_copy` / `target_write` / `target_script` helpers.
- **ANSI color codes shown as raw escape sequences** – Color variables were defined with single quotes (`'\033[1m'`), storing the literal 4-character sequence instead of the actual ESC byte. Changed to ANSI-C quoting (`$'\033[1m'`) so codes render correctly in both `echo -e` and `read -p` prompts.
- **Hard failures on recoverable errors** – All operational steps (package install, Composer, PHP libraries, directory creation, file deployment, path patching, config generation, systemd service, web app copy, credential files, Docker Compose start) previously called `die()` on failure, aborting the setup immediately with no recourse. Replaced with a new `warn_continue()` helper that displays the error and prompts the user whether to continue or abort. Fatal pre-flight checks (SSH connectivity, root access, repository clone integrity, user-chosen cancellation) remain as hard `die()` failures.
- **`Access denied` when applying database schema** – `docker exec mariadb` always resolves to `@'localhost'` in MariaDB privilege checking (even with `-h 127.0.0.1`, as MariaDB reverse-resolves the loopback address back to `localhost`). The Docker image creates the app user as `cronmanager@'%'`, which does not match `@'localhost'`. Fixed by running schema and migration imports as `root` (using `DB_ROOT_PASSWORD`), which always has unconditional `@'localhost'` access inside the container.
- **db.credentials and .env not shown during setup** – The generated credential files were written silently. Added a display block (identical in style to the existing docker-compose.yml display) that prints `db.credentials` and `.env` to the terminal before the `docker-compose.yml` preview, so the user can review all generated files in one place.
- **Agent started before database was available** – The host agent was started (Step 13) before the Docker stack containing MariaDB was launched (Step 14), causing the agent to fail its health check on every fresh install. Fixed by reordering to: Docker stack start → DB schema → agent start, so MariaDB is guaranteed to be running before the agent tries to connect.
- **CTRL-C left the script in an inconsistent state** – A single `trap cleanup EXIT INT TERM` silently removed the temp clone directory on interrupt without any user feedback. Added a dedicated `interrupted()` trap on `INT`/`TERM` that prints a clear "Setup interrupted" warning before cleaning up, so users know the installation did not complete.

### Added

- **README: Guided Setup section with one-command download and run example** – New `## Guided Setup (Recommended)` section added before Quick Start. Includes a single `curl … | sudo bash` command to download and execute the setup script directly from GitHub, a "review before run" alternative, and a step table describing what the script does.

---

## [1.3.0] – branch: `pathfix`

### Fixed

- **Agent config path not found after installation** – Path patching only replaced hardcoded `/opt/phpscripts/cronmanager/agent` in a small explicit list of files (`agent.php`, `bin/*`). Files under `src/` (e.g. `src/Database/Connection.php`, `src/Bootstrap.php`) and SQL migrations were skipped, so the agent still referenced the old default path at runtime. Fixed by replacing the explicit file list with a `find` across all `*.php`, `*.sh`, and `*.sql` files in the agent directory.

---

## [1.3.0] – branch: `portfix`

### Fixed

- **Wrong internal container port in docker-compose.yml** – The `cs1711/cs_php-nginx-fpm:latest-alpine` image runs nginx on port 8080, not 80. The generated port mapping was `${WEB_PORT}:80`; corrected to `${WEB_PORT}:8080`.

---

## [1.3.0] – branch: `permfix`

### Fixed

- **Web log/conf directories and config.json not accessible by container** – The `${WEB_LOG}`, `${WEB_CONF}` directories and `${WEB_CONF}/config.json` were created as root, but the PHP-FPM process inside the `cs_php-nginx-fpm` container runs as `nobody`. Added `chown nobody:nogroup` on all three so the container can write logs and read its configuration.

---

## [1.3.0] – branch: `execute_now`

### Added

- **Run Now button on cron list** – Each job row has a new "Run" button (yellow, next to Delete). Clicking it shows a confirmation dialog and then immediately schedules the job for execution at the next clock minute without leaving the current list page (filter state is preserved via `_return`).
  - The button submits a `POST /crons/{id}/execute` form. The web controller forwards the request to the host agent and redirects back to the filtered list.
  - The host agent `ExecuteNowEndpoint` builds a full-date one-time schedule (`{min} {hour} {dom} {month} *`) for the next minute and injects a `# cronmanager-once:{id}:{target}` + command line into the crontab of every configured target for the job. Using a full-date schedule means that a missed cleanup at most causes one spurious re-run per year (not once per hour).
  - After the job finishes, `cron-wrapper.sh` detects the `--once` flag (third argument) and calls the new `POST /crons/{id}/execute/cleanup` agent endpoint, which removes the marker and command lines from the crontab. The cleanup call is fire-and-forget; a failure only means the entry expires naturally in at most one year.
  - New agent endpoints: `ExecuteNowEndpoint` (`POST /crons/{id}/execute`) and `ExecuteCleanupEndpoint` (`POST /crons/{id}/execute/cleanup`).
  - New `CrontabManager` methods: `addOnceEntry()` and `removeOnceEntries()`.
  - New translation keys: `cron_run_now`, `cron_run_confirm` (EN + DE).

---

## [1.3.0] – branch: `monitor_filter`

### Added

- **Target filter on the monitor page** – When a job has more than one configured target, a target selector row is now shown on the monitor page. Users can switch between "All" (aggregated across all targets) and any individual target (e.g. `local`, `webserver01`). The selected target is preserved when switching time periods. The filter has no effect and is not shown for single-target jobs.
  - `MonitorEndpoint`: accepts optional `?target=` query parameter; validates the value against `job_targets`, adds `AND el.target = :target` to both the stats and executions queries when a target is selected; returns `targets` (list of all configured targets) and `selected_target` (active filter or `null`) in the response.
  - `CronController::monitor()`: reads `?target=` from the request, forwards it to the agent, passes `targets` and `selectedTarget` to the template.
  - `monitor.php`: renders a target filter bar (styled identically to the period selector) when `count($targets) > 1`; period-selector links preserve the active target parameter.
  - New translation keys: `monitor_target`, `monitor_all_targets` (EN + DE).

---

## [1.3.0] – branch: `bugfix_jobcommand`

### Fixed

- **Job stuck in "running" state when command contains `exit` or `kill $$`** – `cron-wrapper.sh` executed the job command via `eval` in the current shell process. Any command that called `exit` (e.g. `echo "Test" && exit 1`) terminated the wrapper itself before the `/execution/finish` notification could be sent, leaving the execution record permanently in the `running` state. Additionally, `$$` inside a bash subshell resolves to the parent shell's PID, so a command containing `kill $$` would also kill the wrapper. Fixed by replacing `eval` with `bash -c "${COMMAND}"`: the command runs in a dedicated child process where `$$` is that child's own PID and `exit` only terminates the child; the wrapper captures the exit code and continues normally to report the finished execution.
- **Agent hanging on SMTP timeout when `notify_on_failure` is enabled** – `MailNotifier` did not set a timeout on the PHPMailer SMTP connection, and mail was sent synchronously inside the HTTP request handler. PHPMailer's default socket timeout is 300 seconds; an unreachable or slow SMTP server would block the single-threaded PHP CLI agent for up to 5 minutes, making it unresponsive to all other requests. Fixed with two layers of protection: (1) `ExecutionFinishEndpoint` now writes the notification payload to a temporary file and spawns `agent/bin/send-notification.php` as a detached background process (`timeout 30 php send-notification.php &`), so the HTTP response is returned immediately and SMTP can never block the agent; (2) `MailNotifier` still applies a configurable `mail.smtp_timeout` (default: 15 s) via `$mail->Timeout` as a secondary safeguard within the background process. Falls back to synchronous sending when `exec()` is unavailable. The `/execution/finish` curl call in `cron-wrapper.sh` was also increased from 10 to 60 seconds for environments where synchronous fallback is active.

---

## [1.3.0] – branch: `monitor`

### Added

- **Per-job monitor page** – New route `GET /crons/{id}/monitor` (web + agent) that shows interactive statistics for a single cron job over a selectable time window. A "Monitor" button with a bar-chart icon is added to the job detail page, accessible to all users (not admin-only).
  - **Period selector**: 1h, 6h, 12h, 24h, 7d, 30d (default), 3m, 6m, 1y — tab-style buttons that reload the page.
  - **KPI cards**: Success Rate (colour-coded ≥ 95 % green / ≥ 80 % yellow / < 80 % red), Average Duration (with min/max), Execution Count, Alert Count.
  - **Execution duration line chart** (Chart.js 4): individual execution times plotted chronologically; points coloured green (success) / red (failure); dashed orange average line.
  - **Activity stacked bar chart** (Chart.js 4): success/failure counts per time bucket; bucket granularity adapts to the selected period (5 min → 1 y).
  - **Recent executions table**: last 20 finished executions with timestamp, duration, target, exit code; failed rows highlighted in red.
  - **Dark mode support**: chart colours adapt to the current Tailwind dark mode state on page load.
- **`MonitorEndpoint`** (agent) – new `GET /crons/{id}/monitor?period=…` endpoint; returns job metadata, aggregated stats (success rate, avg/min/max duration, alert count), duration series, bucketed bar data and recent executions. Alert count is derived from `exit_code != 0 AND notify_on_failure = 1` (no `alert_sent` column in schema).
- **Chart.js self-hosted** – `deploy.sh` downloads Chart.js 4 UMD build to `assets/js/chart.min.js` during deployment (CSP blocks CDN scripts). Skipped if the file already exists.
- **i18n** – New translation keys `monitor_*` added to both `en.php` and `de.php`.

---

## [1.3.0] – branch: `consistency`

### Added

- **Crontab consistency check in job list** – Each active job now carries a `crontab_ok` flag returned by the agent. The list endpoint reads each unique Linux user's crontab once and cross-checks all active jobs against it. Jobs that are active in the database but are missing one or more crontab entries show a red "No crontab entry" warning badge (with a tooltip) in the status column. The check is per-target: a multi-target job is only considered consistent if ALL expected targets have a crontab entry — removing a single target's entry triggers the warning. Inactive jobs are always considered consistent. The legacy single-target crontab format is handled transparently.

---

## [1.3.0] – branch: `delete_consistency`

### Fixed

- **Orphaned crontab entries on job delete** – `CronDeleteEndpoint` called the non-existent method `removeEntry()` on `CrontabManager`; PHP threw a fatal `Error` which was silently caught, and the job was deleted from the database while its crontab entry remained. Fixed by calling the correct method `removeAllEntries()`. Additionally, the catch block now returns HTTP 500 and aborts the operation instead of continuing — the DB row is only deleted after the crontab entry has been successfully removed. The `active` flag guard was also removed so that stale entries left by previous bugs are cleaned up even for inactive jobs.

---

## [1.3.0] – branch: `notify_fix`

### Fixed

- **`mb_strlen` / `mb_substr` namespace error in `MailNotifier`** – When a job failed with `notify_on_failure` enabled and mail was active, the agent logged `Call to undefined function Cronmanager\Agent\Notification\mb_strlen()`. PHP resolves unqualified function calls in the current namespace first; since no such function exists there, the call failed. Fixed by prefixing both calls with `\` (`\mb_strlen`, `\mb_substr`) to force resolution in the global namespace.

---

## [1.3.0] – branch: `copy`

### Added

- **Copy job** – Each job row in the cron list now has a "Copy" link (green, next to Edit). Clicking it opens the Add Job form with all fields (user, schedule, command, description, tags, targets, active, notify) pre-filled from the source job. A blue notice banner explains that the form is pre-filled and saving creates a new independent job. The `_return` URL is preserved so the user lands back on the same filtered list after saving.

---

## [1.3.0] – branch: `filter_improve`

### Added

- **Timeline: target filter** – New "Execution Target" dropdown on the timeline filter bar. Filters execution history by the target the job ran on (e.g. `local` or SSH host). Only shown when more than one unique target exists. Backed by `el.target = :target` in `HistoryEndpoint`.
- **Timeline: configurable page size** – Replaced the hidden `limit` input with a visible page size selector offering 10 / 25 / 50 / 100 / 500 entries per page. Selection is persisted via cookie.
- **Timeline: target column in results table** – Each history row now shows the execution target as a badge.
- **Timeline: reset filters link** – A "×" link appears when any filter is active; it navigates to `?_reset=1` which clears all stored filter cookies.
- **Persistent filter cookies (crons, timeline)** – All filter selections (tag, user, target, search, page size) are stored in 30-day cookies (`cronmgr_crons_*`, `cronmgr_tl_*`). On page load the cookie values are used as defaults when no GET parameters are present, so filter state survives navigation. Browsers that block cookies fall back to the previous stateless behaviour.
- **Persistent filter cookies (swimlane)** – All swimlane filter controls (from/to hour, day of week, tag, target) are persisted in 30-day cookies (`cronmgr_sl_*`) via JavaScript. A "×" reset button clears all swimlane cookies and resets the controls to their defaults.
- **`BaseController::filterParam()`** – New protected helper that resolves a filter value from GET → cookie fallback, writes the result back to the cookie, and handles `?_reset=1` to expire cookies.

### Changed

- **Crons list: reset filters link** – The "×" clear-filters link now navigates to `/crons?_reset=1` instead of bare `/crons`, so stored filter cookies are properly cleared.

---

## [1.3.0] – branch: `small_fix`

### Fixed

- **Dashboard date language** – Date on the dashboard was always rendered in English regardless of the selected language. Replaced the unavailable `IntlDateFormatter` extension with manual translation using `day_*` and `month_N` keys from the language files.
- **Timeline pagination label** – "Showing X–Y of Z executions" was hardcoded English. Replaced with the translatable `timeline_showing` key supporting `{from}`, `{to}`, and `{total}` placeholders.
- **Swimlane UI strings hardcoded in English** – Info bar and tooltip strings (time prefix, day names, job count labels, next-run formatting, etc.) were hardcoded JavaScript strings. Fixed by injecting a translated `I18N` object from PHP into the JavaScript IIFE.
- **Tag filter showing unused tags** – Tag filter dropdowns on the Timeline, Swimlane, and Export pages showed tags that had no jobs assigned. Fixed by filtering to tags with `job_count > 0` in `TimelineController`, `SwimlaneController`, and `ExportController`.
- **Role badge showing "Viewer" for admin users** – `layout.php` resolved `$user` conditionally via `isset($user)`, which was polluted by `foreach ($users as $user)` loops in sub-templates, leaving `$user` as a plain string with no `role` key. Fixed by always calling `SessionManager::getUser()` unconditionally in `layout.php`.
- **Filter lost after editing a cron job** – After saving an edit the user was redirected to the unfiltered cron list. Fixed with a `_return` URL pattern: the current filtered list URL is URL-encoded into the edit link, passed through the form as a hidden field, and used as the redirect target after a successful save.
- **Filter lost after adding a new cron job** – Same issue as above, applied to the Add Job flow.
- **Import success message not displayed** – After a successful import `importStore()` redirected to `/crons` (the list page), but the flash message is only rendered on the import template. Fixed by redirecting back to `/crons/import?user=…` so the message is shown and consumed correctly.
- **Import rejects `@`-style and named-field cron schedules (HTTP 422)** – The agent's `isValidCronSchedule()` used a hand-rolled regex that only accepted five or six purely numeric/special-character fields. This rejected valid expressions such as `0 5 * * sat`, `0 5 * jan *`, `@monthly`, `@daily`, etc. Replaced the regex with `dragonmantank/cron-expression` for full semantic validation. `@reboot` is accepted as a special case (it is a valid vixie-cron directive but is not a time expression and is therefore not supported by the library). Applied to both `CronCreateEndpoint` and `CronUpdateEndpoint`.

---

## [speedup] – branch: `speedup` – merged via PR #2

### Added

- **APCu caching for Swimlane page** – `SwimlaneController` now caches the results of `getMultipleRunDates()` and `translateCron()` per expression using APCu (`cronmgr_sched_<md5>` / `cronmgr_trans_<md5>`, TTL 86400 s). Falls back gracefully when APCu is unavailable.
- **Timing instrumentation** – `hrtime(true)` checkpoints measure agent call, compute loop, and JSON encode phases. Timings are logged at DEBUG level and rendered as an HTML comment when `?debug=1` is passed.
- **Swimlane tag filter** – Tags with no assigned jobs are now excluded from the Swimlane tag filter dropdown.

---

## [jobview] – branch: `jobview` – merged via PR #1

### Added

- **Swimlane view** – New visual timeline page showing all active cron jobs across a 24-hour swimlane grid with per-job schedule visualisation, tag filtering, and tooltips.

---

## [Initial release] – branch: `main` (initial commit)

### Added

- Initial project implementation including host agent, web UI, authentication, cron job CRUD, timeline, export/import, tag management, and i18n (de/en).
