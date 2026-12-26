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
$hasHubProjects = false;
foreach ($projects as $p) {
    if (($p['mode'] ?? 'standalone') === 'hub') {
        $hasHubProjects = true;
        continue;
    }
    if (empty($p['auto_start'])) {
        continue;
    }
    $dataDir = aspire_project_data_dir($p, $cfg);
    if (($p['project_type'] ?? '') === 'docker-compose') {
        aspire_run_script('project.sh', [
            'compose-start',
            $p['id'],
            $p['path'] ?? '',
            $p['compose_file'] ?? '',
            $dataDir,
            'false',
        ]);
        continue;
    }
    $token = !empty($p['fixed_token']) ? $p['fixed_token'] : $cfg['DEFAULT_DASHBOARD_TOKEN'];
    $port = (string)($p['dashboard_port'] ?? ((int)$cfg['DEFAULT_DASHBOARD_PORT_BASE'] + 1));
    aspire_run_script('project.sh', [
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
}

if ($hasHubProjects) {
    $sync = aspire_sync_hub($projects, $cfg);
    if (!empty($sync['ok'])) {
        aspire_run_script('hub.sh', [
            'start',
            (string)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?: '18888'),
            $cfg['DEFAULT_DASHBOARD_TOKEN'] ?? '',
            $cfg['DASHBOARD_BIND_HOST'] ?? '0.0.0.0',
            $cfg['ALLOW_UNSECURED_TRANSPORT'] ?? 'true',
        ]);
    }
}
