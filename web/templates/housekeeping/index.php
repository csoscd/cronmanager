<?php

declare(strict_types=1);

/**
 * Cronmanager – Maintenance page template
 *
 * Variables injected by MaintenanceController::index():
 *   array              $agents              All configured agent rows
 *   int                $hours               Stuck-execution threshold
 *   array              $stuckExecutions     List of stuck execution rows
 *   string|null        $stuckError          Error message if agent unreachable
 *   int|null           $flashSyncOk         Jobs synced (post-resync flash)
 *   bool               $flashSyncErr        Resync error (post-resync flash)
 *   bool               $flashResolved       Execution was marked finished
 *   bool               $flashExecDel        Execution record was deleted
 *   int|null           $flashCleaned        History records deleted (flash)
 *   int|null           $flashOnceRemoved    Stale once-entries removed (flash)
 *   array|null         $flashLogsPruned     ['logs'=>N,'retry_state'=>M] or null (post-prune flash)
 *   bool               $flashLogsPruneErr   Log prune error flag
 *   int|null           $flashPerfLogPruned  Rows deleted from performance_log (post-prune flash)
 *   bool               $flashPerfLogErr     Performance-log prune error flag
 *   string             $csrf_token          CSRF token
 *
 * @author  Christian Schulz <technik@meinetechnikwelt.rocks>
 * @license GNU General Public License version 3 or later
 */

/** @var \Cronmanager\Web\I18n\Translator $translator */
$t = fn(string $k, array $r = []): string => $translator->t($k, $r);

$agentId  = isset($agentId) ? (int) $agentId : 0;
$agSuffix = $agentId > 0 ? '?agent_id=' . $agentId : '';
?>

<div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-8">

    <!-- Page title -->
    <h1 class="text-2xl font-bold" style="color:var(--cm-text)">
        <?= htmlspecialchars($t('maintenance_title'), ENT_QUOTES, 'UTF-8') ?>
    </h1>

    <!-- ── Flash banners ──────────────────────────────────────────────────── -->

    <?php if (\Cronmanager\Web\Session\SessionManager::get('_flash_agent_saved')): ?>
        <?php \Cronmanager\Web\Session\SessionManager::remove('_flash_agent_saved'); ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(34,197,94,.12);color:#16a34a;border:1px solid rgba(34,197,94,.25)">
            <?= htmlspecialchars($t('agent_saved'), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php
    $agentErrorKey = \Cronmanager\Web\Session\SessionManager::get('_flash_agent_error');
    if ($agentErrorKey !== null):
        \Cronmanager\Web\Session\SessionManager::remove('_flash_agent_error');
    ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(239,68,68,.1);color:#dc2626;border:1px solid rgba(239,68,68,.2)">
            <?= htmlspecialchars($t((string) $agentErrorKey), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($flashSyncOk !== null): ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(34,197,94,.12);color:#16a34a;border:1px solid rgba(34,197,94,.25)">
            <?= htmlspecialchars($t('maintenance_resync_success', ['synced' => $flashSyncOk]), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($flashSyncErr): ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(239,68,68,.1);color:#dc2626;border:1px solid rgba(239,68,68,.2)">
            <?= htmlspecialchars($t('maintenance_resync_error'), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($flashResolved): ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(34,197,94,.12);color:#16a34a;border:1px solid rgba(34,197,94,.25)">
            <?= htmlspecialchars($t('maintenance_stuck_resolved'), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($flashExecDel): ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(34,197,94,.12);color:#16a34a;border:1px solid rgba(34,197,94,.25)">
            <?= htmlspecialchars($t('maintenance_stuck_deleted'), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($flashBulkResolved !== null): ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(34,197,94,.12);color:#16a34a;border:1px solid rgba(34,197,94,.25)">
            <?= htmlspecialchars($t('maintenance_stuck_bulk_resolved', ['count' => $flashBulkResolved]), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($flashBulkDeleted !== null): ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(34,197,94,.12);color:#16a34a;border:1px solid rgba(34,197,94,.25)">
            <?= htmlspecialchars($t('maintenance_stuck_bulk_deleted', ['count' => $flashBulkDeleted]), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($flashCleaned !== null): ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(34,197,94,.12);color:#16a34a;border:1px solid rgba(34,197,94,.25)">
            <?= htmlspecialchars($t('maintenance_cleanup_success', ['count' => $flashCleaned]), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($flashOnceRemoved !== null): ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(34,197,94,.12);color:#16a34a;border:1px solid rgba(34,197,94,.25)">
            <?= htmlspecialchars(
                $flashOnceRemoved > 0
                    ? $t('maintenance_once_success', ['count' => $flashOnceRemoved])
                    : $t('maintenance_once_none'),
                ENT_QUOTES, 'UTF-8'
            ) ?>
        </div>
    <?php endif; ?>

    <?php if (isset($flashLogsPruned) && $flashLogsPruned !== null): ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(34,197,94,.12);color:#16a34a;border:1px solid rgba(34,197,94,.25)">
            <?= htmlspecialchars($t('maintenance_prune_success', [
                'logs'        => $flashLogsPruned['logs']        ?? 0,
                'retry_state' => $flashLogsPruned['retry_state'] ?? 0,
            ]), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if (isset($flashLogsPruneErr) && $flashLogsPruneErr): ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(239,68,68,.1);color:#dc2626;border:1px solid rgba(239,68,68,.2)">
            <?= htmlspecialchars($t('maintenance_prune_error'), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if (isset($flashPerfLogPruned) && $flashPerfLogPruned !== null): ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(34,197,94,.12);color:#16a34a;border:1px solid rgba(34,197,94,.25)">
            <?= htmlspecialchars(
                $flashPerfLogPruned > 0
                    ? $t('maintenance_perflog_prune_success', ['deleted' => $flashPerfLogPruned])
                    : $t('maintenance_perflog_prune_none'),
                ENT_QUOTES, 'UTF-8'
            ) ?>
        </div>
    <?php endif; ?>

    <?php if (isset($flashPerfLogErr) && $flashPerfLogErr): ?>
        <div class="rounded-lg px-4 py-3 text-sm font-medium"
             style="background:rgba(239,68,68,.1);color:#dc2626;border:1px solid rgba(239,68,68,.2)">
            <?= htmlspecialchars($t('maintenance_perflog_prune_error'), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>


    <!-- ══════════════════════════════════════════════════════════════════════
         1. AGENTS
         ══════════════════════════════════════════════════════════════════════ -->
    <section class="cm-card rounded-xl p-6 space-y-4">

        <div class="flex items-start justify-between gap-4">
            <div>
                <h2 class="text-lg font-semibold" style="color:var(--cm-text)">
                    <?= htmlspecialchars($t('agents_title'), ENT_QUOTES, 'UTF-8') ?>
                </h2>
                <p class="mt-1 text-sm" style="color:var(--cm-text-muted)">
                    <?= htmlspecialchars($t('agents_desc'), ENT_QUOTES, 'UTF-8') ?>
                </p>
            </div>
            <a href="/settings/agents/create"
               class="flex-shrink-0 inline-flex items-center gap-1.5 px-4 py-2 rounded-lg text-sm font-semibold transition"
               style="background:rgba(59,130,246,.1);color:var(--cm-primary);border:1px solid rgba(59,130,246,.2)">
                + <?= htmlspecialchars($t('agent_add'), ENT_QUOTES, 'UTF-8') ?>
            </a>
        </div>

        <?php if (empty($agents)): ?>
            <p class="text-sm" style="color:var(--cm-text-muted)">
                <?= htmlspecialchars($t('agents_none'), ENT_QUOTES, 'UTF-8') ?>
            </p>
        <?php else: ?>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="cm-table-head">
                            <th class="px-3 py-2 text-left font-semibold">
                                <?= htmlspecialchars($t('agent_name'), ENT_QUOTES, 'UTF-8') ?>
                            </th>
                            <th class="px-3 py-2 text-left font-semibold">
                                <?= htmlspecialchars($t('agent_url'), ENT_QUOTES, 'UTF-8') ?>
                            </th>
                            <th class="px-3 py-2 text-left font-semibold">
                                <?= htmlspecialchars($t('agent_status'), ENT_QUOTES, 'UTF-8') ?>
                            </th>
                            <th class="px-3 py-2 text-right font-semibold">
                                <?= htmlspecialchars($t('actions'), ENT_QUOTES, 'UTF-8') ?>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($agents as $a): ?>
                        <?php
                            $aId        = (int) $a['id'];
                            $aName      = htmlspecialchars((string) $a['name'], ENT_QUOTES, 'UTF-8');
                            $aUrl       = htmlspecialchars((string) $a['url'],  ENT_QUOTES, 'UTF-8');
                            $aEnabled   = (bool) $a['enabled'];
                            $aDualPool  = !empty($a['web_url']);
                        ?>
                        <tr class="cm-table-row">
                            <td class="px-3 py-2 font-medium" style="color:var(--cm-text)">
                                <?= $aName ?>
                                <?php if (!$aEnabled): ?>
                                    <span class="ml-1 text-xs px-1.5 py-0.5 rounded"
                                          style="background:rgba(107,114,128,.12);color:var(--cm-text-muted)">
                                        <?= htmlspecialchars($t('agent_disabled'), ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                <?php endif; ?>
                                <?php if ($aDualPool): ?>
                                    <span class="ml-1 text-xs px-1.5 py-0.5 rounded"
                                          title="<?= htmlspecialchars($t('agent_dual_pool_hint'), ENT_QUOTES, 'UTF-8') ?>"
                                          style="background:rgba(99,102,241,.12);color:#6366f1;border:1px solid rgba(99,102,241,.2)">
                                        <?= htmlspecialchars($t('agent_dual_pool'), ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="px-3 py-2 font-mono text-xs" style="color:var(--cm-text-muted)">
                                <?= $aUrl ?>
                            </td>
                            <td class="px-3 py-2">
                                <span class="agent-status-badge text-xs px-2 py-0.5 rounded-full font-medium"
                                      data-agent-id="<?= $aId ?>"
                                      style="background:rgba(107,114,128,.12);color:var(--cm-text-muted)">
                                    …
                                </span>
                            </td>
                            <td class="px-3 py-2 text-right">
                                <div class="inline-flex gap-2">
                                    <a href="/settings/agents/<?= $aId ?>/edit"
                                       class="text-xs px-3 py-1 rounded font-medium transition cm-btn-secondary">
                                        <?= htmlspecialchars($t('cron_edit'), ENT_QUOTES, 'UTF-8') ?>
                                    </a>
                                    <form method="POST" action="/settings/agents/<?= $aId ?>/delete"
                                          onsubmit="return confirm(<?= htmlspecialchars(json_encode($t('agent_delete_confirm')), ENT_QUOTES, 'UTF-8') ?>)">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                                        <button type="submit"
                                                class="text-xs px-3 py-1 rounded font-medium transition"
                                                style="background:rgba(239,68,68,.08);color:#dc2626;border:1px solid rgba(239,68,68,.2)">
                                            <?= htmlspecialchars($t('cron_delete'), ENT_QUOTES, 'UTF-8') ?>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

    </section>

    <!-- ══════════════════════════════════════════════════════════════════════
         AGENT NOTIFICATION SETTINGS
         ══════════════════════════════════════════════════════════════════════ -->
    <section class="cm-card rounded-xl p-6">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h2 class="text-lg font-semibold" style="color:var(--cm-text)">
                    <?= htmlspecialchars($t('agent_settings_title'), ENT_QUOTES, 'UTF-8') ?>
                </h2>
                <p class="mt-1 text-sm" style="color:var(--cm-text-muted)">
                    <?= htmlspecialchars($t('agent_settings_desc'), ENT_QUOTES, 'UTF-8') ?>
                </p>
            </div>
            <a href="/settings/agent-config"
               class="flex-shrink-0 inline-flex items-center gap-1.5 px-4 py-2 rounded-lg text-sm font-semibold transition"
               style="background:rgba(59,130,246,.1);color:var(--cm-primary);border:1px solid rgba(59,130,246,.2)">
                <?= htmlspecialchars($t('agent_settings_link'), ENT_QUOTES, 'UTF-8') ?>
            </a>
        </div>
    </section>

    <!-- ══════════════════════════════════════════════════════════════════════
         2. CRONTAB SYNC
         ══════════════════════════════════════════════════════════════════════ -->
    <section class="cm-card rounded-xl p-6 space-y-4">

        <div class="flex items-start justify-between gap-4">
            <div>
                <h2 class="text-lg font-semibold" style="color:var(--cm-text)">
                    <?= htmlspecialchars($t('maintenance_resync_title'), ENT_QUOTES, 'UTF-8') ?>
                </h2>
                <p class="mt-1 text-sm" style="color:var(--cm-text-muted)">
                    <?= htmlspecialchars($t('maintenance_resync_desc'), ENT_QUOTES, 'UTF-8') ?>
                </p>
            </div>
            <form method="POST" action="/settings/resync"
                  onsubmit="return confirm(<?= htmlspecialchars(json_encode($t('maintenance_resync_confirm')), ENT_QUOTES, 'UTF-8') ?>)">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit"
                        class="flex-shrink-0 inline-flex items-center gap-1.5 px-4 py-2 rounded-lg text-sm font-semibold transition"
                        style="background:rgba(59,130,246,.1);color:var(--cm-primary);border:1px solid rgba(59,130,246,.2)">
                    <?= htmlspecialchars($t('maintenance_resync_btn'), ENT_QUOTES, 'UTF-8') ?>
                </button>
            </form>
        </div>

    </section>

    <!-- ══════════════════════════════════════════════════════════════════════
         2. STUCK EXECUTIONS
         ══════════════════════════════════════════════════════════════════════ -->
    <section class="cm-card rounded-xl p-6 space-y-4">

        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h2 class="text-lg font-semibold" style="color:var(--cm-text)">
                    <?= htmlspecialchars($t('maintenance_stuck_title'), ENT_QUOTES, 'UTF-8') ?>
                </h2>
                <p class="mt-1 text-sm" style="color:var(--cm-text-muted)">
                    <?= htmlspecialchars($t('maintenance_stuck_desc'), ENT_QUOTES, 'UTF-8') ?>
                </p>
            </div>

            <!-- Hours filter -->
            <form method="GET" action="/settings" class="flex items-center gap-2">
                <label class="text-sm whitespace-nowrap" style="color:var(--cm-text-muted)">
                    <?= htmlspecialchars($t('maintenance_stuck_hours'), ENT_QUOTES, 'UTF-8') ?>
                </label>
                <input type="number" name="hours" min="1" max="720"
                       value="<?= htmlspecialchars((string) $hours, ENT_QUOTES, 'UTF-8') ?>"
                       class="w-20 border border-gray-300 dark:border-gray-600 rounded-lg px-2 py-1.5 text-sm bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500">
                <label class="text-sm" style="color:var(--cm-text-muted)">
                    <?= htmlspecialchars($t('maintenance_stuck_hours_unit'), ENT_QUOTES, 'UTF-8') ?>
                </label>
                <button type="submit"
                        class="px-3 py-1.5 rounded-lg text-sm font-medium transition cm-btn-secondary">
                    <?= htmlspecialchars($t('maintenance_stuck_refresh'), ENT_QUOTES, 'UTF-8') ?>
                </button>
            </form>
        </div>

        <?php if ($stuckError !== null): ?>
            <p class="text-sm px-3 py-2 rounded-lg"
               style="background:rgba(239,68,68,.1);color:#dc2626;border:1px solid rgba(239,68,68,.2)">
                <?= htmlspecialchars($t('error_agent_unavailable'), ENT_QUOTES, 'UTF-8') ?>
                <span class="opacity-70">(<?= htmlspecialchars($stuckError, ENT_QUOTES, 'UTF-8') ?>)</span>
            </p>
        <?php elseif ($stuckExecutions === []): ?>
            <p class="text-sm" style="color:var(--cm-text-muted)">
                <?= htmlspecialchars($t('maintenance_stuck_none'), ENT_QUOTES, 'UTF-8') ?>
            </p>
        <?php else: ?>

            <!-- Bulk action form wraps the entire table -->
            <form id="stuck-bulk-form" method="POST" action="/settings/executions/bulk">
                <input type="hidden" name="_csrf"  value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="hours"  value="<?= htmlspecialchars((string) $hours, ENT_QUOTES, 'UTF-8') ?>">

                <!-- Bulk toolbar – hidden until at least one row is selected -->
                <div id="stuck-bulk-toolbar"
                     class="hidden items-center gap-3 mb-3 px-3 py-2 rounded-lg"
                     style="background:rgba(59,130,246,.07);border:1px solid rgba(59,130,246,.18)">
                    <span id="stuck-bulk-count" class="text-sm font-medium"
                          style="color:var(--cm-primary)"></span>
                    <div class="flex items-center gap-2 ml-auto">
                        <button type="submit" name="_action" value="finish"
                                id="stuck-bulk-finish-btn"
                                class="px-3 py-1 rounded text-xs font-semibold transition"
                                style="background:rgba(245,158,11,.1);color:#d97706;border:1px solid rgba(245,158,11,.25)">
                            <?= htmlspecialchars($t('maintenance_stuck_bulk_resolve'), ENT_QUOTES, 'UTF-8') ?>
                        </button>
                        <button type="submit" name="_action" value="delete"
                                id="stuck-bulk-delete-btn"
                                class="px-3 py-1 rounded text-xs font-semibold transition"
                                style="background:rgba(239,68,68,.08);color:#dc2626;border:1px solid rgba(239,68,68,.2)">
                            <?= htmlspecialchars($t('maintenance_stuck_bulk_delete'), ENT_QUOTES, 'UTF-8') ?>
                        </button>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="cm-table-head">
                                <!-- Select-all checkbox -->
                                <th class="px-3 py-2 w-8">
                                    <input type="checkbox" id="stuck-select-all"
                                           class="rounded cursor-pointer"
                                           title="<?= htmlspecialchars($t('select_all'), ENT_QUOTES, 'UTF-8') ?>">
                                </th>
                                <th class="px-3 py-2 text-left font-semibold">ID</th>
                                <th class="px-3 py-2 text-left font-semibold">
                                    <?= htmlspecialchars($t('cron_description'), ENT_QUOTES, 'UTF-8') ?>
                                </th>
                                <th class="px-3 py-2 text-left font-semibold">
                                    <?= htmlspecialchars($t('cron_linux_user'), ENT_QUOTES, 'UTF-8') ?>
                                </th>
                                <th class="px-3 py-2 text-left font-semibold">
                                    <?= htmlspecialchars($t('cron_host'), ENT_QUOTES, 'UTF-8') ?>
                                </th>
                                <th class="px-3 py-2 text-left font-semibold">
                                    <?= htmlspecialchars($t('started_at'), ENT_QUOTES, 'UTF-8') ?>
                                </th>
                                <th class="px-3 py-2 text-right font-semibold">
                                    <?= htmlspecialchars($t('duration'), ENT_QUOTES, 'UTF-8') ?>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($stuckExecutions as $exec): ?>
                            <?php
                                $execId        = (int) ($exec['id']               ?? 0);
                                $jobId         = (int) ($exec['job_id']           ?? 0);
                                $mins          = (int) ($exec['duration_minutes'] ?? 0);
                                $durationLabel = $mins >= 60
                                    ? sprintf('%dh %dm', intdiv($mins, 60), $mins % 60)
                                    : sprintf('%dm', $mins);
                            ?>
                            <tr class="cm-table-row stuck-row">
                                <td class="px-3 py-2">
                                    <input type="checkbox" name="ids[]"
                                           value="<?= $execId ?>"
                                           class="stuck-cb rounded cursor-pointer">
                                </td>
                                <td class="px-3 py-2 font-mono text-xs" style="color:var(--cm-text-muted)">
                                    #<?= $execId ?>
                                </td>
                                <td class="px-3 py-2">
                                    <a href="/crons/<?= $jobId ?><?= $agSuffix ?>"
                                       class="font-medium hover:underline" style="color:var(--cm-primary)">
                                        <?= htmlspecialchars((string) ($exec['description'] ?? '—'), ENT_QUOTES, 'UTF-8') ?>
                                    </a>
                                    <div class="text-xs mt-0.5 font-mono truncate max-w-xs"
                                         style="color:var(--cm-text-muted)">
                                        <?= htmlspecialchars((string) ($exec['command'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                </td>
                                <td class="px-3 py-2 text-xs font-mono">
                                    <?= htmlspecialchars((string) ($exec['linux_user'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td class="px-3 py-2 text-xs">
                                    <?= htmlspecialchars((string) ($exec['target'] ?? 'local'), ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td class="px-3 py-2 text-xs" style="color:var(--cm-text-muted)">
                                    <?= htmlspecialchars((string) ($exec['started_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td class="px-3 py-2 text-right text-xs font-semibold"
                                    style="color:#f59e0b">
                                    <?= htmlspecialchars($durationLabel, ENT_QUOTES, 'UTF-8') ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </form><!-- /#stuck-bulk-form -->

        <?php endif; ?>

    </section>

    <!-- ══════════════════════════════════════════════════════════════════════
         3. HISTORY CLEANUP
         ══════════════════════════════════════════════════════════════════════ -->
    <section class="cm-card rounded-xl p-6 space-y-4">

        <div>
            <h2 class="text-lg font-semibold" style="color:var(--cm-text)">
                <?= htmlspecialchars($t('maintenance_cleanup_title'), ENT_QUOTES, 'UTF-8') ?>
            </h2>
            <p class="mt-1 text-sm" style="color:var(--cm-text-muted)">
                <?= htmlspecialchars($t('maintenance_cleanup_desc'), ENT_QUOTES, 'UTF-8') ?>
            </p>
        </div>

        <form method="POST" action="/settings/history/cleanup"
              id="cleanup-form"
              onsubmit="return confirmCleanup(this)">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">

            <div class="flex flex-wrap items-end gap-3">
                <div class="flex items-center gap-2">
                    <label for="older_than_days" class="text-sm whitespace-nowrap"
                           style="color:var(--cm-text-muted)">
                        <?= htmlspecialchars($t('maintenance_cleanup_older_than'), ENT_QUOTES, 'UTF-8') ?>
                    </label>
                    <input type="number" id="older_than_days" name="older_than_days"
                           min="1" max="3650" value="90"
                           class="w-24 border border-gray-300 dark:border-gray-600 rounded-lg px-2 py-1.5 text-sm bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500">
                    <span class="text-sm" style="color:var(--cm-text-muted)">
                        <?= htmlspecialchars($t('maintenance_cleanup_days'), ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>
                <button type="submit"
                        class="px-4 py-2 rounded-lg text-sm font-semibold transition"
                        style="background:rgba(239,68,68,.08);color:#dc2626;border:1px solid rgba(239,68,68,.2)">
                    <?= htmlspecialchars($t('maintenance_cleanup_btn'), ENT_QUOTES, 'UTF-8') ?>
                </button>
            </div>
        </form>

    </section>

    <!-- ══════════════════════════════════════════════════════════════════════
         4. NOTIFICATION TEST
         ══════════════════════════════════════════════════════════════════════ -->
    <section class="cm-card rounded-xl p-6 space-y-4">

        <div>
            <h2 class="text-lg font-semibold" style="color:var(--cm-text)">
                <?= htmlspecialchars($t('maintenance_notify_title'), ENT_QUOTES, 'UTF-8') ?>
            </h2>
            <p class="mt-1 text-sm" style="color:var(--cm-text-muted)">
                <?= htmlspecialchars($t('maintenance_notify_desc'), ENT_QUOTES, 'UTF-8') ?>
            </p>
        </div>

        <div class="flex flex-wrap gap-4">

            <!-- Test E-Mail -->
            <div class="flex flex-col gap-1.5">
                <button type="button"
                        id="notify-test-mail"
                        data-channel="mail"
                        data-csrf="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>"
                        class="notify-test-btn inline-flex items-center gap-1.5 px-4 py-2 rounded-lg text-sm font-semibold transition"
                        style="background:rgba(59,130,246,.1);color:var(--cm-primary);border:1px solid rgba(59,130,246,.2)">
                    <?= htmlspecialchars($t('maintenance_notify_mail_btn'), ENT_QUOTES, 'UTF-8') ?>
                </button>
                <div id="notify-result-mail" class="hidden text-xs rounded px-2 py-1 max-w-xs"></div>
            </div>

            <!-- Test Telegram -->
            <div class="flex flex-col gap-1.5">
                <button type="button"
                        id="notify-test-telegram"
                        data-channel="telegram"
                        data-csrf="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>"
                        class="notify-test-btn inline-flex items-center gap-1.5 px-4 py-2 rounded-lg text-sm font-semibold transition"
                        style="background:rgba(59,130,246,.1);color:var(--cm-primary);border:1px solid rgba(59,130,246,.2)">
                    <?= htmlspecialchars($t('maintenance_notify_telegram_btn'), ENT_QUOTES, 'UTF-8') ?>
                </button>
                <div id="notify-result-telegram" class="hidden text-xs rounded px-2 py-1 max-w-xs"></div>
            </div>

        </div>

    </section>

    <!-- ══════════════════════════════════════════════════════════════════════
         5. LOG RETENTION PRUNE
         ══════════════════════════════════════════════════════════════════════ -->
    <section class="cm-card rounded-xl p-6 space-y-4">

        <div>
            <h2 class="text-lg font-semibold" style="color:var(--cm-text)">
                <?= htmlspecialchars($t('maintenance_prune_title'), ENT_QUOTES, 'UTF-8') ?>
            </h2>
            <p class="mt-1 text-sm" style="color:var(--cm-text-muted)">
                <?= htmlspecialchars($t('maintenance_prune_desc'), ENT_QUOTES, 'UTF-8') ?>
            </p>
        </div>

        <form method="POST" action="/settings/logs/prune"
              onsubmit="return confirm(<?= htmlspecialchars(json_encode($t('maintenance_prune_confirm')), ENT_QUOTES, 'UTF-8') ?>)">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit"
                    class="px-4 py-2 rounded-lg text-sm font-semibold transition"
                    style="background:rgba(239,68,68,.08);color:#dc2626;border:1px solid rgba(239,68,68,.2)">
                <?= htmlspecialchars($t('maintenance_prune_btn'), ENT_QUOTES, 'UTF-8') ?>
            </button>
        </form>

    </section>

    <!-- ══════════════════════════════════════════════════════════════════════
         6. PERFORMANCE LOG PRUNE
         ══════════════════════════════════════════════════════════════════════ -->
    <section class="cm-card rounded-xl p-6 space-y-4">

        <div>
            <h2 class="text-lg font-semibold" style="color:var(--cm-text)">
                <?= htmlspecialchars($t('maintenance_perflog_prune_title'), ENT_QUOTES, 'UTF-8') ?>
            </h2>
            <p class="mt-1 text-sm" style="color:var(--cm-text-muted)">
                <?= htmlspecialchars($t('maintenance_perflog_prune_desc'), ENT_QUOTES, 'UTF-8') ?>
            </p>
        </div>

        <form method="POST" action="/settings/perflog/prune<?= $agParam ?>"
              onsubmit="return confirm(<?= htmlspecialchars(json_encode($t('maintenance_perflog_prune_confirm')), ENT_QUOTES, 'UTF-8') ?>)">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit"
                    class="px-4 py-2 rounded-lg text-sm font-semibold transition"
                    style="background:rgba(239,68,68,.08);color:#dc2626;border:1px solid rgba(239,68,68,.2)">
                <?= htmlspecialchars($t('maintenance_perflog_prune_btn'), ENT_QUOTES, 'UTF-8') ?>
            </button>
        </form>

    </section>

    <!-- ══════════════════════════════════════════════════════════════════════
         7. RUN NOW CLEANUP
         ══════════════════════════════════════════════════════════════════════ -->
    <section class="cm-card rounded-xl p-6 space-y-4">

        <div>
            <h2 class="text-lg font-semibold" style="color:var(--cm-text)">
                <?= htmlspecialchars($t('maintenance_once_title'), ENT_QUOTES, 'UTF-8') ?>
            </h2>
            <p class="mt-1 text-sm" style="color:var(--cm-text-muted)">
                <?= htmlspecialchars($t('maintenance_once_desc'), ENT_QUOTES, 'UTF-8') ?>
            </p>
        </div>

        <form method="post" action="/settings/once/cleanup"
              id="once-cleanup-form"
              onsubmit="return confirmOnceCleanup()">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit"
                    class="px-4 py-2 rounded-lg text-sm font-semibold transition"
                    style="background:rgba(239,68,68,.08);color:#dc2626;border:1px solid rgba(239,68,68,.2)">
                <?= htmlspecialchars($t('maintenance_once_btn'), ENT_QUOTES, 'UTF-8') ?>
            </button>
        </form>

    </section>

</div>

<script>
// ── Stuck executions: bulk selection ──────────────────────────────────────────

(function () {
    const selectAll = document.getElementById('stuck-select-all');
    const toolbar   = document.getElementById('stuck-bulk-toolbar');
    const countEl   = document.getElementById('stuck-bulk-count');
    const finishBtn = document.getElementById('stuck-bulk-finish-btn');
    const deleteBtn = document.getElementById('stuck-bulk-delete-btn');

    // i18n strings rendered server-side
    const i18n = {
        selected:       <?= json_encode($t('maintenance_stuck_selected')) ?>,
        confirmFinish:  <?= json_encode($t('maintenance_stuck_bulk_resolve_confirm')) ?>,
        confirmDelete:  <?= json_encode($t('maintenance_stuck_bulk_delete_confirm')) ?>,
    };

    if (!selectAll) return; // table not present (no stuck executions)

    function getChecked() {
        return Array.from(document.querySelectorAll('.stuck-cb:checked'));
    }

    function updateToolbar() {
        const checked = getChecked();
        const n = checked.length;
        if (n > 0) {
            countEl.textContent = i18n.selected.replace('{count}', n);
            toolbar.classList.remove('hidden');
            toolbar.classList.add('flex');
        } else {
            toolbar.classList.add('hidden');
            toolbar.classList.remove('flex');
        }
        // Update indeterminate state of select-all
        const all = document.querySelectorAll('.stuck-cb');
        selectAll.indeterminate = n > 0 && n < all.length;
        selectAll.checked = n > 0 && n === all.length;
    }

    // Select-all toggle
    selectAll.addEventListener('change', function () {
        document.querySelectorAll('.stuck-cb').forEach(cb => {
            cb.checked = selectAll.checked;
        });
        updateToolbar();
    });

    // Individual checkboxes
    document.querySelectorAll('.stuck-cb').forEach(cb => {
        cb.addEventListener('change', updateToolbar);
    });

    // Bulk action confirmations
    finishBtn.addEventListener('click', function (e) {
        const n = getChecked().length;
        if (!confirm(i18n.confirmFinish.replace('{count}', n))) {
            e.preventDefault();
        }
    });

    deleteBtn.addEventListener('click', function (e) {
        const n = getChecked().length;
        if (!confirm(i18n.confirmDelete.replace('{count}', n))) {
            e.preventDefault();
        }
    });
}());

// ── History cleanup confirmation ───────────────────────────────────────────────

function confirmCleanup(form) {
    const days = parseInt(form.older_than_days.value, 10) || 90;
    const msg  = <?= json_encode($t('maintenance_cleanup_confirm')) ?>
        .replace('{days}', days);
    return confirm(msg);
}

// ── Run Now cleanup confirmation ───────────────────────────────────────────────

function confirmOnceCleanup() {
    return confirm(<?= json_encode($t('maintenance_once_confirm')) ?>);
}

// ── Agent status badges (async health pings) ──────────────────────────────────

(function () {
    const csrf = <?= json_encode($csrf_token) ?>;

    document.querySelectorAll('.agent-status-badge').forEach(function (badge) {
        const agentId = badge.dataset.agentId;
        if (!agentId) return;

        fetch('/settings/agents/' + agentId + '/test', {
            method:      'POST',
            credentials: 'same-origin',
            headers:     { 'Content-Type': 'application/x-www-form-urlencoded' },
            body:        '_csrf=' + encodeURIComponent(csrf),
        })
        .then(function (res) { return res.json(); })
        .catch(function () { return null; })
        .then(function (data) {
            if (!data || !data.success) {
                badge.textContent    = <?= json_encode($t('agent_status_offline')) ?>;
                badge.style.cssText  = 'background:rgba(239,68,68,.08);color:#dc2626;border:1px solid rgba(239,68,68,.2)';
            } else if (data.web_pool_ok === false) {
                const ver = data.version ? ' v' + data.version : '';
                badge.textContent    = <?= json_encode($t('agent_status_degraded')) ?> + ver;
                badge.style.cssText  = 'background:rgba(245,158,11,.12);color:#d97706;border:1px solid rgba(245,158,11,.25)';
                badge.title          = <?= json_encode($t('agent_status_degraded_hint')) ?>;
            } else {
                const ver = data.version ? ' v' + data.version : '';
                badge.textContent    = <?= json_encode($t('agent_status_online')) ?> + ver;
                badge.style.cssText  = 'background:rgba(34,197,94,.12);color:#16a34a;border:1px solid rgba(34,197,94,.25)';
            }
        });
    });
}());

// ── Notification test (AJAX) ───────────────────────────────────────────────────

(function () {
    const i18n = {
        ok:        <?= json_encode($t('maintenance_notify_ok')) ?>,
        disabled:  <?= json_encode($t('maintenance_notify_disabled')) ?>,
        error:     <?= json_encode($t('maintenance_notify_error')) ?>,
        agentErr:  <?= json_encode($t('maintenance_notify_agent_err')) ?>,
        sending:   '…',
    };

    function channelLabel(channel) {
        return channel === 'mail' ? 'E-Mail' : 'Telegram';
    }

    function showResult(channel, style, text) {
        const el = document.getElementById('notify-result-' + channel);
        if (!el) return;
        el.textContent = text;
        el.className   = 'text-xs rounded px-2 py-1 max-w-xs';
        el.style.cssText = style;
        el.classList.remove('hidden');
    }

    document.querySelectorAll('.notify-test-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const channel = btn.dataset.channel;
            const csrf    = btn.dataset.csrf;
            const label   = channelLabel(channel);

            // Disable button and show spinner text
            btn.disabled    = true;
            btn.textContent = i18n.sending;

            const resultEl = document.getElementById('notify-result-' + channel);
            if (resultEl) resultEl.classList.add('hidden');

            fetch('/settings/notification/test', {
                method:      'POST',
                credentials: 'same-origin',
                headers:     { 'Content-Type': 'application/x-www-form-urlencoded' },
                body:        '_csrf=' + encodeURIComponent(csrf) + '&channel=' + encodeURIComponent(channel),
            })
            .then(function (res) { return res.json(); })
            .catch(function () { return null; })
            .then(function (data) {
                btn.disabled    = false;
                btn.textContent = btn.dataset.channel === 'mail'
                    ? <?= json_encode($t('maintenance_notify_mail_btn')) ?>
                    : <?= json_encode($t('maintenance_notify_telegram_btn')) ?>;

                if (!data) {
                    showResult(channel,
                        'background:rgba(239,68,68,.1);color:#dc2626;border:1px solid rgba(239,68,68,.2)',
                        i18n.agentErr);
                    return;
                }

                if (data.success) {
                    showResult(channel,
                        'background:rgba(34,197,94,.12);color:#16a34a;border:1px solid rgba(34,197,94,.25)',
                        i18n.ok.replace('{channel}', label));
                    return;
                }

                if (data.reason === 'disabled') {
                    showResult(channel,
                        'background:rgba(245,158,11,.1);color:#d97706;border:1px solid rgba(245,158,11,.25)',
                        i18n.disabled.replace('{channel}', label));
                    return;
                }

                // send_failed – show base message + error detail
                const base   = i18n.error.replace('{channel}', label);
                const detail = data.message ? ' — ' + data.message : '';
                showResult(channel,
                    'background:rgba(239,68,68,.1);color:#dc2626;border:1px solid rgba(239,68,68,.2)',
                    base + detail);
            });
        });
    });
}());
</script>
