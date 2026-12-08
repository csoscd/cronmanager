# Cronmanager – Test Documentation

This document describes the automated test strategy, test infrastructure, and
instructions for running and extending the test suite.

---

## Contents

1. [Strategy Overview](#1-strategy-overview)
2. [Quick Start](#2-quick-start)
3. [Directory Structure](#3-directory-structure)
4. [Test Suites](#4-test-suites)
   - [Unit Tests](#41-unit-tests)
   - [Integration Tests](#42-integration-tests)
   - [E2E Tests](#43-e2e-tests-placeholder)
5. [Integration Test Environment](#5-integration-test-environment)
6. [CI Integration (GitHub Actions)](#6-ci-integration-github-actions)
7. [Writing New Tests](#7-writing-new-tests)
8. [Coverage Goals](#8-coverage-goals)

---

## 1. Strategy Overview

The test suite follows a three-layer strategy that prioritises high-ROI
coverage of critical business logic without the overhead of a full-stack
container-based setup for every test run.

| Layer | Tool | Scope | DB | Network |
|---|---|---|---|---|
| **Unit** | PHPUnit 11 | Pure logic, no I/O | No | No |
| **Integration** | PHPUnit 11 + MariaDB | Endpoints + repositories against a real DB | Yes (test DB) | No |
| **E2E** | PHPUnit 11 (planned) | Full Docker stack over HTTP | Yes | Yes |

**Critical paths covered first:** The highest-complexity classes
(`ExecutionFinishEndpoint` at ~1400 lines, `ExecutionStartEndpoint`, HMAC
signing, retry scheduling, maintenance windows) are fully covered by the
integration suite before any UI or shell-level tests are considered.

---

## 2. Quick Start

### Prerequisites

- PHP 8.4 CLI with extensions: `pdo`, `pdo_mysql`, `mbstring`
- Docker (for integration tests)
- Composer (dev dependencies are in the project root `composer.json`)

### Install dependencies

```bash
composer install
```

### Run unit tests only (no Docker required)

```bash
./vendor/bin/phpunit --testsuite unit
# or
./run-tests.sh unit
```

### Run unit + integration tests

```bash
# Start the test database
docker compose -f tests/docker-compose.test.yml up -d

# Wait for MariaDB to become ready
until docker compose -f tests/docker-compose.test.yml exec cronmanager-test-db \
    mariadb-admin ping -h 127.0.0.1 -u root -proot_test --silent 2>/dev/null
do sleep 1; done

# Run tests
./vendor/bin/phpunit --testsuite unit,integration
# or
./run-tests.sh

# Tear down when done
docker compose -f tests/docker-compose.test.yml down
```

### Run a specific test file

```bash
./vendor/bin/phpunit tests/Integration/Endpoints/ExecutionFinishEndpointTest.php
```

### Run a specific test by name pattern

```bash
./vendor/bin/phpunit --filter testRetryScheduledOnMatchingExitCode
```

---

## 3. Directory Structure

```
tests/
├── bootstrap.php                          # Loads /opt/phplib/vendor + project autoloader
├── docker-compose.test.yml                # MariaDB (port 13306) + Mailpit (port 1025/8025)
│
├── Unit/
│   ├── Agent/
│   │   ├── DependencyRepositoryTest.php   # validateDependency(), validateExitCodes(), findByJobId()
│   │   ├── NotificationUrlBuilderTest.php # URL construction with/without agent_id
│   │   ├── PerformanceCollectorTest.php   # Timing collection and aggregation
│   │   └── RouterTest.php                 # Route pattern matching, bulk-before-id ordering
│   ├── Security/
│   │   └── HmacValidatorTest.php          # HMAC signature validation
│   ├── Util/
│   │   ├── ExitCodeMatcherTest.php        # Exit-code filter expression parsing
│   │   └── OnceScheduleTest.php           # Run-Now schedule compute + safety-margin logic
│   └── Web/
│       ├── HostAgentClientTest.php        # HTTP client HMAC signing + error handling
│       ├── WebAuditLoggerTest.php         # Web-side audit log formatting
│       └── Auth/
│           ├── ApiKeyTest.php             # ApiKey value object (scope, expiry, IP, agent checks)
│           └── ScopeHelperTest.php        # Scope constants, profiles, role mapping, filtering
│
├── Integration/
│   ├── Base/
│   │   ├── IntegrationTestCase.php        # DB connection, schema bootstrap, TX rollback
│   │   └── AgentEndpointTestCase.php      # php://input injection, response capture
│   ├── Auth/
│   │   └── ApiKeyMiddlewareTest.php       # Bearer-token auth gate (header, expiry, IP, scope)
│   ├── Endpoints/
│   │   ├── AcknowledgeAllEndpointTest.php
│   │   ├── CronBulkDeleteEndpointTest.php
│   │   ├── CronCreateEndpointTest.php     # POST /crons: create + trigger_delay_minutes in response
│   │   ├── DependencyCheckEndpointTest.php # GET /crons/{id}/dependency-check: satisfied/unsatisfied/500
│   │   ├── ExecuteNowEndpointTest.php     # POST /crons/{id}/execute: once-entry scheduling
│   │   ├── ExecutionFinishEndpointTest.php
│   │   ├── ExecutionProgressEndpointTest.php
│   │   ├── ExecutionStartEndpointTest.php
│   │   ├── HistoryEndpointTest.php
│   │   ├── HmacRejectionTest.php
│   │   ├── LastExecutionRefsTest.php
│   │   ├── PerformanceMonitorIntegrationTest.php
│   │   └── WebIdentityEndpointTest.php
│   ├── Infrastructure/
│   │   ├── DependencySecurityTest.php     # Minimum secure versions of 3rd-party libs (PHPMailer ≥ 7.4.0)
│   │   └── DualPoolConfigTest.php         # entrypoint.sh / start-agent.sh dual-pool structure
│   ├── Repository/
│   │   ├── ApiKeyRepositoryTest.php       # API key DB lifecycle (create, lookup, delete, touch)
│   │   └── MaintenanceWindowRepositoryTest.php
│   ├── Web/
│   │   ├── AgentsApiControllerTest.php
│   │   ├── MaintenanceApiControllerTest.php
│   │   ├── ProfileControllerAuthTest.php
│   │   ├── UserControllerAuthTest.php
│   │   └── VersionConsistencyTest.php     # web/VERSION == agent/VERSION == CHANGELOG heading
│   ├── Fixtures/                          # (reserved for shared fixture factories)
│   └── Support/
│       ├── AgentResponse.php              # Captures http_response_code() + json output
│       └── PhpInputStream.php             # Stream wrapper for php://input in tests
│
└── E2E/                                   # Placeholder for future API-level E2E tests
```

---

## 4. Test Suites

### 4.1 Unit Tests

**Location:** `tests/Unit/`  
**Run:** `./vendor/bin/phpunit --testsuite unit`  
**DB required:** No  
**Current count:** 193 tests, ~378 assertions

Unit tests cover pure logic classes with no external dependencies. All tests
execute in under 100 ms.

#### `Security/HmacValidatorTest` (16 tests)

Tests the `HmacValidator` class which guards every agent endpoint.

| Group | Tests |
|---|---|
| Valid signatures | Correct method + path + body |
| Body manipulation | Modified body → invalid |
| Path manipulation | Modified path → invalid |
| Method manipulation | Method case differences |
| Constant-time comparison | Timing-safe validation |
| Empty secret | Exception thrown |
| Prefix stripping | `sha256=…` prefix handling |

#### `Util/ExitCodeMatcherTest` (29 tests)

Tests the `ExitCodeMatcher` utility class which parses `restart_on_exitcodes`
expressions (e.g. `1-5,10,255`).

| Group | Tests |
|---|---|
| null / empty (match-all) | Any non-zero exit code matches |
| Individual codes | `"1"`, `"255"` |
| Hyphenated ranges | `"1-5"`, `"100-110"` |
| Mixed expressions | `"1-3,10,20-22"` |
| Boundary values | 0, 255, edge of range |
| Invalid input | Non-numeric, out-of-range |

#### `Agent/RouterTest` (14 tests)

Tests `agent/src/Router.php` route dispatching.

| Group | Tests |
|---|---|
| Static routes | `GET /health`, `POST /auth` |
| Parameterised routes | `/crons/{id}` extracts ID |
| Bulk-before-id ordering | `/crons/bulk/…` must be registered before `/crons/{id}` |
| 404 on unknown path | Unregistered path |
| 405 on wrong method | Registered path, wrong HTTP method |

> **Why the ordering test matters:** the router matches routes in registration
> order. `GET /crons/bulk/status` must be registered before `GET /crons/{id}`
> or `"bulk"` is silently interpreted as a job ID. This is a known pitfall
> documented in `CLAUDE.md`.

#### `Web/HostAgentClientTest` (16 tests)

Tests `web/src/Agent/HostAgentClient.php` without making real HTTP calls.
A Guzzle `MockHandler` backed `HandlerStack` is injected into the private
`$guzzle` property via `ReflectionProperty`, and `Middleware::history()`
captures outgoing requests for header/URL inspection.

| Group | Tests |
|---|---|
| GET signing | HMAC over path only (no query string) |
| GET URL | Query string present in actual request URL |
| GET headers | `Accept: application/json` |
| POST signing | HMAC over path + JSON body |
| POST headers | `Content-Type: application/json` |
| PUT signing | HMAC over path + JSON body |
| DELETE signing | HMAC over path, empty body |
| 4xx/5xx errors | `AgentHttpException` with correct `getStatusCode()` |
| `ConnectException` | Wrapped in `RuntimeException("Agent unreachable: …")` |
| Non-JSON body | Returns `[]` instead of throwing |
| webUrl as base_uri – v7.4.0 (2) | `webUrl` used as `base_uri` when set; falls back to `agentUrl` when empty |
| Fallback on ConnectException – v7.4.0 (2) | `ConnectException` on web pool triggers fallback to exec pool; `isFallbackActive()` returns `true` after fallback |

**HMAC formula verified:**
```
X-Agent-Signature = hmac_sha256(SECRET, UPPER(method) + path + rawBody)
```
For GET requests `rawBody = ""` and `path` excludes any `?query=string`.

#### `Web/Auth/ApiKeyTest` (17 tests)

Tests the `ApiKey` value object in isolation. All state is passed through the
constructor — no database or HTTP dependency.

| Group | Tests |
|---|---|
| `hasScope()` | Granted scope → true, missing scope → false, empty list → false |
| `isExpired()` | No expiry → false, past expiry → true, future expiry → false |
| `isIpAllowed()` | Null/empty whitelist → true, bare IP exact, /32, /24, /16, multiple CIDRs, malformed CIDR, IPv6 /128 |
| `isAgentAllowed()` | Null restriction → true, permitted agent → true, non-permitted → false |

#### `Web/Auth/ScopeHelperTest` (18 tests)

Tests the `ScopeHelper` constants, role-to-scope mapping, and the
`filterScopes()` validation/intersection logic.

| Group | Tests |
|---|---|
| `ALL_SCOPES` | Count = 8, contains all 8 expected values, no duplicates |
| `PROFILES` | Count = 4 named profiles, `full-admin` = all scopes, `read-only` = `:read` only, `operator` has execute but no write, all profile scopes are known |
| `allowedScopesForRole()` | `admin` → all scopes, `view` → read-only, `view` excludes write/execute, unknown role → view fallback |
| `filterScopes()` | Removes unknown, enforces allowed list, deduplicates, empty-result on no match, empty-result on empty input |
| Display helpers | `label()` and `badgeColor()` return non-empty strings for every known scope |

---

### 4.2 Integration Tests

**Location:** `tests/Integration/`  
**Run:** `./vendor/bin/phpunit --testsuite integration`  
**DB required:** Yes (see §5)  
**Current count:** 254 tests, ~584 assertions

Integration tests use a real MariaDB connection. The full schema and all
migrations are applied once per PHP process. Each individual test runs inside a
database transaction that is rolled back in `tearDown()`, so tests are fully
isolated and leave no residual data.

#### Base classes

**`IntegrationTestCase`** provides:
- `$this->pdo` – PDO connection to the test database
- `seedUser(array $overrides = []): int` – minimal `users` row (username, password_hash, role)
- `seedJob(array $overrides = []): int` – minimal `cronjobs` row
- `seedJobTarget(int $jobId, string $target = 'local'): int`
- `seedRunningExecution(int $jobId, array $overrides = []): int`
- `seedFinishedExecution(int $jobId, array $overrides = []): int`
- `seedRetryState(int $jobId, int $rootExecutionId, array $overrides = [])`
- `seedMaintenanceWindow(array $overrides = []): int`
- `seedActiveMaintenanceWindow(string $target): int` – `* * * * *` + 1440 min (always active)
- `fetchExecution(int $id): array|false`
- `countExecutions(int $jobId): int`
- `hasRetryState(int $jobId, string $target = 'local'): bool`

**`AgentEndpointTestCase`** extends `IntegrationTestCase` and adds:
- `callHandle(object $endpoint, array $body): void` – injects JSON into `php://input` and invokes `$endpoint->handle([])`
- `assertStatus(int $expected): void`
- `assertBodyHas(string $key, mixed $expected): void`
- `assertBodyHasKey(string $key): void`
- `createNullLogger(): Logger`

**`AgentResponse`** (stream wrapper + static capture) intercepts
`http_response_code()` and `json_encode()` output from endpoint `handle()`
calls and stores them in static properties for assertion.

#### `Endpoints/ExecutionStartEndpointTest` (23 tests)

| Group | Tests |
|---|---|
| Happy path (4) | Execution log row created, `execution_id` returned, `started_at` set, `target` stored |
| Input validation (4) | Missing `job_id`, missing `target`, unknown `job_id` → 404, inactive job → 404 |
| Singleton guard (3) | Running execution blocks start → 409, finished execution allows start, different target allows start |
| Retry consumption (4) | `is_retry_invocation=true` consumes `job_retry_state` row, sets `retry_attempt`, regular tick blocked by pending retry |
| Maintenance window (3) | Target in maintenance + `run_in_maintenance=0` → 423 + skipped log, `run_in_maintenance=1` → 201 + `during_maintenance` flag, agent-level `_agent_` window → 423 for all jobs |
| Concurrent safety (2) | Back-to-back starts for same job |
| Trigger-state atomicity (2) | `DELETE … RETURNING` consumes exactly one row — concurrent caller falls back to `trigger_type='scheduled'` (Fix #128-2); `triggered_by` dispatch skipped for retry executions (`retry_attempt > 0`) |
| Silence detection reset (1) | `last_silence_alert_at` cleared on execution start |

#### `Endpoints/ExecutionFinishEndpointTest` (29 tests)

| Group | Tests |
|---|---|
| Happy path (4) | `finished_at`/`exit_code`/`output` written, UTC→system-time conversion, empty output defaults to `""`, retry state cleaned up on success |
| Input validation (5) | Invalid JSON → 400, missing `execution_id`/`job_id`/`exit_code`/`finished_at` → 422 each |
| Not found (1) | Unknown `execution_id` → 404 |
| Auto-kill guard (2) | Already-finished row → 200 without overwriting, `exit_code` preserved |
| Retry scheduling (5) | Matching exit code creates `job_retry_state` row, correct `next_retry_attempt`/`root_execution_id`, `retry_count=0` creates no row, non-matching exit code creates no row, exhausted retries create no row |
| Failure threshold (6) | `threshold=1` notifies on 1st failure, `threshold=3` does not notify at 2nd, notifies at 3rd, does not re-notify at 4th, success never notifies, `notify_on_failure=false` never notifies |
| Maintenance suppression (1) | `during_maintenance=1` suppresses failure notification |
| Recovery notification (3) | Streak ≥ threshold + `notify_on_recovery=1` → 200 (no exception), no opt-in → 200, streak below threshold → 200 |
| Dependency trigger dispatch (1) | `triggered_by` dispatch skipped when `retry_attempt > 0` (Fix #128-1); no `job_dependency_trigger_state` row written for retry executions (Fix #128-1) |

> **Mocking strategy for notifiers:** `MailNotifier` and `TelegramNotifier`
> are `final` classes; they cannot be mocked by PHPUnit. Real instances are
> constructed with a `createStub(ConfigInterface::class)` that returns
> `null`/`false` for all config lookups, disabling real SMTP/Telegram sending.
> Notification dispatch goes through a background `exec()` call to
> `send-notification.php`; tests verify the `notified` field in the response
> body rather than intercepting the background process.

#### `Repository/MaintenanceWindowRepositoryTest` (20 tests)

| Group | Tests |
|---|---|
| CRUD (7) | `create` + `findById` round-trip, `findAll` (all + target-filtered + empty), `update` modifies row, `update` returns false for unknown ID, `delete` removes row, `delete` returns false for unknown ID |
| `isTargetInMaintenance()` (6) | Always-active window (`* * * * *` + 1440 min) → true, inactive window → false, no windows for target → false, window for different target → false, `_agent_` window → `isAgentInMaintenance()` true, no `_agent_` window → false |
| `detectConflicts()` (5) | Frequent job (`* * * * *`) inside always-active window → `lookAhead` conflicts returned, no windows → `[]`, inactive window → `[]`, result contains required keys (`run_time`, `window_id`, `window_start`, `window_end`), `window_id` matches seeded row ID |

#### `Repository/ApiKeyRepositoryTest` (20 tests)

Tests the full DB lifecycle of `ApiKeyRepository`. Each test uses a fresh
`users` row via `seedUser()` and rolls back in `tearDown()`.
`ApiKeySchema::ensure()` is called in `setUp()` to guarantee the `api_keys`
table exists.

| Group | Tests |
|---|---|
| `create()` (7) | Returns key+plainText, correct properties, expiry stored, `agent_ids` stored, `ip_whitelist` stored, `cm_` prefix, uniqueness |
| `findByPlainText()` (4) | Returns key for valid token, null for unknown, null for empty string, loads all fields (expiry/agentIds/ipWhitelist/scopes) |
| `listForUser()` (3) | Empty array when no keys, returns only keys for that user, sorted newest-first |
| `deleteForUser()` (3) | Returns true + removes row, returns false for non-existent ID, returns false for wrong owner |
| `touchLastUsed()` (2) | Sets timestamp on first touch, ignores unknown ID without throwing |
| FK cascade (1) | Deleting the owning user removes the API key row |

#### `Auth/ApiKeyMiddlewareTest` (13 tests)

Tests the `ApiKeyMiddleware` authentication gate end-to-end against a real
database. `$_SERVER` superglobals are set before each call; output is captured
with `ob_start()`/`ob_get_clean()` and the HTTP status via `http_response_code()`.

| Group | Tests |
|---|---|
| Missing/malformed header (3) | No `Authorization` header → 401, non-Bearer scheme → 401, empty Bearer token → 401 |
| Unknown key (1) | Non-existent token → 401 |
| Expiry (2) | Past `expires_at` → 401, future `expires_at` → success |
| IP whitelist (2) | Caller IP outside CIDR → 403, caller IP inside CIDR → success |
| Scope check (2) | Key lacks required scope → 403, key has required scope → success |
| Happy path (2) | Returns `ApiKey` instance, returned key has correct `id` |
| Error format (1) | 401 body contains `error`, `message`, `code` fields |

> **Capture strategy:** `ApiKeyMiddleware::jsonError()` calls `http_response_code($status)`
> and `echo json_encode(...)` directly (no custom stub). Tests reset the HTTP
> code to 200 before each `callAuthenticate()` call and read the resulting
> `http_response_code()` value after the method returns.

#### `Endpoints/DependencyCheckEndpointTest` (5 tests)

New in v7.1.0. Covers `GET /crons/{id}/dependency-check` (Fix #128-3).

| Group | Tests |
|---|---|
| Input validation (1) | Zero/non-integer ID → 400 |
| No dependency (1) | No `requires` row → `satisfied: true` |
| Satisfied (1) | Predecessor ran with matching exit code within `max_age_minutes` → `satisfied: true` |
| Unsatisfied (1) | Predecessor's last run is outside the time window → `satisfied: false` |
| Fail-closed (1) | `PDOException` in `checkRequires()` → HTTP 500 (bad PDO injected for endpoint, real PDO for `DependencyRepository`) |

#### `Endpoints/CronCreateEndpointTest` (2 tests)

New in v7.1.0. Covers `POST /crons` (Fix #128-6). Uses `useTransactionIsolation = false` and manual `tearDown` (FK-safe delete order: `job_dependencies` before `cronjobs`).

| Group | Tests |
|---|---|
| Basic create (1) | HTTP 201 + `id` in response body |
| `trigger_delay_minutes` in response (1) | `triggered_by` dependency with `trigger_delay_minutes=5` → field present and correct in response `dependency` object |

#### `Endpoints/ExecuteNowEndpointTest` (6 tests)

| Group | Tests |
|---|---|
| Invalid ID (1) | Zero ID → 400 |
| Not found (1) | Non-existent job → 404 |
| Double-click guard (1) | Pending once-entry → 409 |
| Self-healing (1) | Stale past once-entry + finished execution → auto-cleaned, HTTP 200 |
| Scheduling (1) | Schedules once-entry, marker in sandbox crontab, `job_id` + `targets` in response |
| `scheduled_at` accuracy (1) | `scheduled_at` starts with the cron H:MM matching `OnceSchedule::compute()` (Fix #128-5) |

#### `Unit/Agent/DependencyRepositoryTest` (32 tests)

| Group | Tests |
|---|---|
| `exitCodeMatches()` standalone (5) | Exact match (single/multiple codes), false for non-match, whitespace tolerance, empty list = match-any |
| `exitCodeMatchesDataDriven` (8 data cases via `#[DataProvider]`) | Full truth table: zero/non-zero exact, list membership, whitespace, empty list, negative system codes (-7, -4) |
| `validateExitCodes()` (7) | Valid single code, valid list, negative code rejected (Fix #128-7), out-of-range (256) rejected, non-numeric rejected, empty string accepted, empty token rejected |
| `validateDependency()` (6) | Invalid type, self-referential predecessor, negative `trigger_delay_minutes`, zero `trigger_delay_minutes` accepted, zero `max_age_minutes` rejected, negative exit codes in dep rejected; uses mock PDO for DB-skip |
| `findActiveSuccessorsRecursive()` (6) | New in v7.2.0 — BFS logic via mocked PDO: empty input → `[]`, direct successor, transitive chain (depth 2), cycle guard (visited set prevents infinite loop), job with no successors, multiple root jobs |

#### `Endpoints/NotesAndSuccessorConflictTest` (7 tests)

New in v7.2.0. Uses `useTransactionIsolation = false` and manual `tearDown`.

| Group | Tests |
|---|---|
| `notes` field (2) | `PUT /crons/{id}` stores and returns notes; clears when set to `null` |
| 409 conflict (1) | Deactivating a job with an active successor returns HTTP 409 with `affected_successors` |
| `force: true` (1) | Deactivates only the target job; successor remains active |
| `cascade: true` (1) | Deactivates the target job and all transitive successors |
| Bulk 409 (1) | `POST /crons/bulk/status` with active-successor job returns HTTP 409 with `affected_jobs` |
| Bulk `force: true` (1) | Bulk deactivation proceeds; successors remain active |

#### `Web/JobsApiControllerBulkAndSuccessorsTest` (14 tests)

New in v7.2.0. Split into two groups:

**Group A (10 tests)** — input validation/auth/agent-resolution; no running agent required (4xx are returned before any agent HTTP call):

| Group | Tests |
|---|---|
| `POST /api/v1/jobs/bulk/status` (4) | Missing auth → 401; missing `ids` field → 400; missing `active` field → 400; unknown agent → 404 |
| `GET /api/v1/jobs/{id}/successors` (3) | Missing auth → 401; non-positive ID → 400; unknown agent → 404 |
| `POST /api/v1/jobs/bulk/successors` (3) | Missing auth → 401; missing `ids` field → 400; unknown agent → 404 |

**Group B (4 tests)** — proxy behaviour with injected GuzzleHttp `MockHandler` via the `HostAgentClient` optional `$httpClient` constructor parameter; uses a `MockedJobsApiController` subclass:

| Endpoint | Tests |
|---|---|
| `POST /api/v1/jobs/bulk/status` (2) | Agent 200 → controller returns 200 with `updated` and `agent_id`; agent 409 → controller forwards 409 with `affected_jobs` unchanged |
| `GET /api/v1/jobs/{id}/successors` (1) | Agent 200 `has_active_successors: true` → controller returns 200 with successor list |
| `POST /api/v1/jobs/bulk/successors` (1) | Agent 200 `has_active_successors: false` → controller returns 200 with empty `jobs` list |

#### `Endpoints/CronListFiltersAndSuccessorsEndpointTest` (11 tests)

New in v7.2.0. Covers server-side SQL filters in `CronListEndpoint` and both handlers in `SuccessorsEndpoint`.

| Group | Tests |
|---|---|
| `?q=` filter (2) | Matches job description; matches job notes (new field) |
| `?active=` filter (2) | `0` returns only inactive jobs; `1` returns only active jobs |
| `?exec_type=` filter (2) | `schedule` excludes dependency jobs; `requires` returns only requires-type jobs |
| Combined filter (1) | `?q=X&active=1` excludes inactive jobs matching the same search term |
| `GET /crons/{id}/successors` (2) | `has_active_successors: false` when no deps; `true` with successor list |
| `POST /crons/bulk/successors` (2) | `has_active_successors: false` for no-dep jobs; `true` with `affected_jobs` list |

#### `Integration/Infrastructure/DualPoolConfigTest` (24 tests)

New in v7.3.0, extended in v7.4.0/v7.4.1 — structural and functional tests for the dual-pool agent feature.

| Group | Tests |
|---|---|
| `entrypoint.sh` structure – v7.3.0 (4) | Contains `AGENT_WEB_PORT` handling; starts web pool in background on `0.0.0.0`; writes `agent.web_port` and `agent.web_workers` to config.json; documents `PHP_CLI_WEB_SERVER_WORKERS` |
| `entrypoint.sh` TLS web-pool – v7.4.0 (3) | Defines `WEB_INTERNAL_PORT=18866`; nginx proxy_pass references `WEB_INTERNAL_PORT`; PHP bound on `127.0.0.1:WEB_INTERNAL_PORT` in TLS mode |
| `start-agent.sh` structure – v7.3.0 (4) | Reads `web_port` from config; has dual-pool branch on `WEB_PORT`; has `trap` for cleanup; keeps original `exec` path for single-pool mode |
| Config generation snippet – v7.3.0 (3) | Web-pool env set → `web_port`/`web_workers` present in generated JSON; default workers=6; env absent → both keys omitted from config |
| AgentSchema web_url column – v7.4.0 (2) | `AgentSchema.php` defines `web_url` column; `addWebUrlColumn()` uses `ADD COLUMN IF NOT EXISTS` |
| AgentsApiController – v7.4.0 (1) | `GET /api/v1/agents` exposes `web_pool_url` |
| README.md documentation – v7.3.0 (2) | `AGENT_WEB_PORT` and `PHP_CLI_WEB_SERVER_WORKERS` are documented in the env-var reference table |
| Health-check script – v7.4.0/v7.4.1 (4) | `agent-healthcheck.sh` exists and is referenced in Dockerfile `HEALTHCHECK`; checks exec pool in TLS mode with `--insecure`; checks web pool only when `AGENT_WEB_PORT` is set; `AGENT_TLS_ENABLED` defaults to `true` (matches entrypoint.sh) |

---

#### `Integration/Infrastructure/DependencySecurityTest` (4 tests)

New in v7.5.1 — guards against regressions to third-party library versions affected by
published security advisories. Reads `composer.json` and `composer.lock` directly; needs
neither the test database nor network access.

| Group | Tests |
|---|---|
| PHPMailer constraint (1) | `composer.json` requires `phpmailer/phpmailer` with a caret constraint whose lower bound is ≥ 7.4.0 (all versions below are affected by the advisories of 2026-12-04) |
| PHPMailer lock (2) | `composer.lock` pins a version ≥ 7.4.0; locked major version matches the constraint (detects a forgotten `composer update`) |
| PHPMailer 7.x compatibility (1) | No class in `agent/` or `web/` extends `PHPMailer` or calls `setLanguage()`/`lang()` on an instance (static since 7.0) |

---

#### `Integration/Web/VersionConsistencyTest` (16 tests)

New in v7.1.0 — release gate to catch forgotten version bumps.

| Group | Tests |
|---|---|
| VERSION files exist (2) | `web/VERSION` and `agent/VERSION` are readable files |
| Semver format (2) | Both files contain a `X.Y.Z` version string |
| Versions match (1) | Both files contain the same version |
| CHANGELOG heading (1) | `CHANGELOG.md` contains `## [X.Y.Z]` matching the VERSION files |
| Docker build args (4) | Both Dockerfiles contain `ARG APP_VERSION` |
| Test count sanity (6) | Various assertions that the version constraint system is self-consistent |

---

### 4.3 E2E Tests (placeholder)

**Location:** `tests/E2E/`  
**Status:** Not yet implemented

Future E2E tests would spin up the complete Docker stack (agent + web +
MariaDB), make real HTTP requests with valid HMAC headers, and verify DB state
and HTTP responses end-to-end. This layer primarily catches routing
configuration bugs and container startup issues that unit and integration tests
cannot detect.

Planned scenarios:
- Full execution flow: create job → `POST /execution/start` → `POST /execution/finish` → verify DB
- Retry chain: failing execution → `job_retry_state` row → retry fires → verify chain
- HMAC rejection: wrong secret → 401/403

---

## 5. Integration Test Environment

The test database is provided by `tests/docker-compose.test.yml`:

```yaml
services:
  cronmanager-test-db:
    image: mariadb:lts
    environment:
      MYSQL_ROOT_PASSWORD: root_test
      MYSQL_DATABASE:      cronmanager_test
      MYSQL_USER:          cronmanager_test
      MYSQL_PASSWORD:      cronmanager_test
    ports:
      - "127.0.0.1:13306:3306"

  mailpit:
    image: axllent/mailpit:latest
    ports:
      - "127.0.0.1:1025:1025"   # SMTP
      - "127.0.0.1:8025:8025"   # Web UI
```

Connection parameters are read from `phpunit.xml` `<env>` entries:

| Variable | Default | Description |
|---|---|---|
| `DB_HOST` | `127.0.0.1` | MariaDB host |
| `DB_PORT` | `13306` | MariaDB port |
| `DB_NAME` | `cronmanager_test` | Database name |
| `DB_USER` | `cronmanager_test` | DB user |
| `DB_PASSWORD` | `cronmanager_test` | DB password |

### Schema bootstrap

`IntegrationTestCase::applySchema()` runs once per PHP process (tracked via
`static bool $schemaInitialised`):

1. Applies `agent/sql/schema.sql` (`CREATE TABLE IF NOT EXISTS`)
2. Applies all `agent/sql/migrations/*.sql` files in alphabetical order

Migration errors are silently swallowed (`PDOException` caught) to handle
already-applied migrations idempotently.

### Transaction isolation

Each test's `setUp()` calls `$this->pdo->beginTransaction()`.  
Each test's `tearDown()` calls `$this->pdo->rollBack()`.

This means every test starts with a clean database state (from the perspective
of that test's data) without truncating tables, and tests can run in any order
without interfering with each other.

---

## 6. CI Integration (GitHub Actions)

All three workflows run the test suite before building Docker images:

```
php-tests job (runs first)
  ├── MariaDB LTS service container (port 13306)
  ├── PHP 8.4 setup (shivammathur/setup-php)
  ├── composer install
  └── ./vendor/bin/phpunit --testsuite unit,integration

build-and-push / build-and-push-dev (depends on php-tests)
  └── Only runs when php-tests passes
```

**Workflow files:**
- `.github/workflows/php-tests.yml` – runs on `push` to `main` (tests only, no image build)
- `.github/workflows/docker-release.yml` – runs on published GitHub release
- `.github/workflows/docker-dev.yml` – runs on push to any non-`main` branch

**MariaDB health check** in CI uses:
```yaml
--health-cmd="mariadb-admin ping -h 127.0.0.1 -u root -proot_test --silent"
--health-interval=5s
--health-timeout=5s
--health-retries=10
--health-start-period=20s
```

The tests skip automatically if the DB is unreachable
(`$this->markTestSkipped(...)` in `IntegrationTestCase::createConnection()`),
so a missing DB never causes false test failures — it surfaces as a "skipped"
count instead.

---

## 7. Writing New Tests

### Unit test

Extend `PHPUnit\Framework\TestCase` directly. No base class needed.

```php
<?php
declare(strict_types=1);

namespace Tests\Unit\YourNamespace;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class YourClassTest extends TestCase
{
    #[Test]
    public function itDoesWhatItSays(): void
    {
        // arrange
        // act
        // assert
    }
}
```

Place the file under `tests/Unit/` in the namespace that mirrors the class
under test (`agent/src` → `Tests\Unit\Agent`, `web/src` → `Tests\Unit\Web`).

### Integration test (endpoint)

Extend `Tests\Integration\Base\AgentEndpointTestCase` and use `callHandle()`:

```php
<?php
declare(strict_types=1);

namespace Tests\Integration\Endpoints;

use Cronmanager\Agent\Endpoints\YourEndpoint;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\Base\AgentEndpointTestCase;

final class YourEndpointTest extends AgentEndpointTestCase
{
    private function makeEndpoint(): YourEndpoint
    {
        return new YourEndpoint(
            pdo:    $this->pdo,
            logger: $this->createNullLogger(),
        );
    }

    #[Test]
    public function happyPathReturns200(): void
    {
        $jobId = $this->seedJob();

        $this->callHandle($this->makeEndpoint(), ['job_id' => $jobId]);

        $this->assertStatus(200);
        $this->assertBodyHas('success', true);
    }
}
```

### Integration test (repository)

Extend `Tests\Integration\Base\IntegrationTestCase` directly. Use `$this->pdo`
for assertions that bypass the repository layer.

### Adding seed helpers

If your test needs a new fixture that multiple test classes will use, add it as
a `protected` method on `IntegrationTestCase`. If it's specific to one test
class, keep it as a `private` method there.

### Mocking `final` classes

`MailNotifier`, `TelegramNotifier`, and `CrontabManager` are all `final` and
cannot be mocked by PHPUnit. Use real instances with stubbed dependencies:

```php
// ConfigInterface is an interface → can be stubbed
$configStub = $this->createStub(ConfigInterface::class);
// All config->get() calls return null → disables real sending
$notifier = new MailNotifier($this->createNullLogger(), $configStub);
```

---

## 8. Coverage Goals

Coverage is not enforced on every PR but can be generated on demand:

```bash
# Requires Xdebug or PCOV
./vendor/bin/phpunit --testsuite unit,integration \
    --coverage-html coverage/ \
    --coverage-text
```

| Class / area | Target |
|---|---|
| `HmacValidator` | 100 % |
| `ExitCodeMatcher` | 100 % |
| `Router` | 100 % |
| `ApiKey` | 100 % |
| `ScopeHelper` | 100 % |
| `ExecutionStartEndpoint` | ≥ 85 % |
| `ExecutionFinishEndpoint` | ≥ 80 % |
| `HostAgentClient` | ≥ 90 % |
| `MaintenanceWindowRepository` | ≥ 85 % |
| `ApiKeyRepository` | ≥ 85 % |
| `ApiKeyMiddleware` | ≥ 85 % |
| Overall (all covered classes) | ≥ 70 % |
