<?php
/**
 * Auto-start Aspire projects marked with auto_start=true when Unraid array starts.
 */
require_once __DIR__ . '/config.php';

$cfg = aspire_load_config();
if ($cfg['AUTO_START_PROJECTS'] !== 'true') {
    exit(0);
}

$projects = aspire_load_projects();
foreach ($projects as $p) {
    if (empty($p['auto_start'])) {
        continue;
    }
    $token = !empty($p['fixed_token']) ? $p['fixed_token'] : $cfg['DEFAULT_DASHBOARD_TOKEN'];
    $port = (string)($p['dashboard_port'] ?? $cfg['DEFAULT_DASHBOARD_PORT_BASE']);
    aspire_run_script('project.sh', [
        'start',
        $p['id'],
        $p['path'],
        $p['apphost'] ?? '',
        $port,
        $token,
        $cfg['DASHBOARD_BIND_HOST'],
        $cfg['ALLOW_UNSECURED_TRANSPORT'],
    ]);
}
