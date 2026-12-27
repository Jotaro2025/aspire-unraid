<?php
/**
 * Auto-start Aspire projects marked with auto_start=true when Unraid array starts.
 */
require_once __DIR__ . '/config.php';

$cfg = aspire_load_config();
$logDir = rtrim((string)($cfg['APPDATA_DIR'] ?? '/mnt/user/appdata/aspire-unraid'), '/') . '/logs';
@mkdir($logDir, 0755, true);
$logFile = $logDir . '/autostart.log';
$log = static function (string $msg) use ($logFile): void {
    @file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND | LOCK_EX);
};

if ($cfg['AUTO_START_PROJECTS'] !== 'true') {
    $log('SKIP: AUTO_START_PROJECTS is disabled.');
    exit(0);
}

$log('=== Unraid Array Started: beginning auto-start sequence ===');
$projects = aspire_load_projects();
$hasHubProjects = false;
$startedStandalone = 0;
foreach ($projects as $p) {
    if (($p['mode'] ?? 'standalone') === 'hub') {
        $hasHubProjects = true;
        continue;
    }
    if (empty($p['auto_start'])) {
        continue;
    }
    $pName = $p['name'] ?? $p['id'];
    $dataDir = aspire_project_data_dir($p, $cfg);
    if (($p['project_type'] ?? '') === 'docker-compose') {
        $r = aspire_run_script('project.sh', [
            'compose-start',
            $p['id'],
            $p['path'] ?? '',
            $p['compose_file'] ?? '',
            $dataDir,
            'false',
        ]);
        if (!empty($r['ok'])) {
            $startedStandalone++;
            $log("OK [compose] {$pName}");
        } else {
            $log("FAIL [compose] {$pName}: " . ($r['error'] ?? 'unknown error'));
        }
        continue;
    }
    $token = !empty($p['fixed_token']) ? $p['fixed_token'] : $cfg['DEFAULT_DASHBOARD_TOKEN'];
    $port = (string)($p['dashboard_port'] ?? ((int)$cfg['DEFAULT_DASHBOARD_PORT_BASE'] + 1));
    $r = aspire_run_script('project.sh', [
        'start',
        $p['id'],
        $p['path'],
        $p['apphost'] ?? '',
        $port,
        $token,
        $cfg['DASHBOARD_BIND_HOST'],
        $cfg['ALLOW_UNSECURED_TRANSPORT'],
        $dataDir,
    ]);
    if (!empty($r['ok'])) {
        $startedStandalone++;
        $log("OK [standalone] {$pName} (port {$port})");
    } else {
        $log("FAIL [standalone] {$pName}: " . ($r['error'] ?? 'unknown error'));
    }
}

$hubStarted = false;
if ($hasHubProjects && ($cfg['AUTO_START_HUB'] ?? 'true') === 'true') {
    $sync = aspire_sync_hub($projects, $cfg);
    if (!empty($sync['ok'])) {
        $hr = aspire_run_script('hub.sh', [
            'start',
            (string)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?: '18888'),
            $cfg['DEFAULT_DASHBOARD_TOKEN'] ?? '',
            $cfg['DASHBOARD_BIND_HOST'] ?? '0.0.0.0',
            $cfg['ALLOW_UNSECURED_TRANSPORT'] ?? 'true',
        ]);
        $hubStarted = !empty($hr['ok']);
        $log($hubStarted ? 'OK [hub] Unified Aspire Hub started.' : ('FAIL [hub] ' . ($hr['error'] ?? 'start failed')));
    } else {
        $log('FAIL [hub] sync apphost.cs failed: ' . ($sync['error'] ?? 'unknown error'));
    }
}

$summary = ($hubStarted ? '统一 Aspire Hub 已启动；' : '') . "独立项目已自启 {$startedStandalone} 个。";
$log("DONE: {$summary}");
if ($hubStarted || $startedStandalone > 0) {
    aspire_send_unraid_notify($cfg, 'Unraid 阵列自启完成', $summary, 'normal');
}
