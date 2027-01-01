<?php
/**
 * Aspire Unraid Plugin - AJAX JSON API Endpoint
 */
@set_time_limit(300);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/api_extra.php';

function json_response(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Parse JSON body or form POST/GET
$rawBody = (string)file_get_contents('php://input');
$input = $_POST;
if (empty($input) && $rawBody !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
}

$action = $input['action'] ?? ($_GET['action'] ?? '');

// Server-side CSRF validation against Unraid's session csrf_token (var.ini / $var).
// NOTE: Unraid's auto_prepend_file (webGui/include/local_prepend.php) validates
// the POST csrf_token first and then unsets $_POST['csrf_token'] and
// $_SERVER['HTTP_X_CSRF_TOKEN'] before this script runs. Recover the token from
// the raw request body / query string so this defense-in-depth check still works.
$csrfProvided = '';
if (isset($input['csrf_token'])) {
    $csrfProvided = (string)$input['csrf_token'];
} elseif (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
    $csrfProvided = (string)$_SERVER['HTTP_X_CSRF_TOKEN'];
} elseif (isset($_GET['csrf_token'])) {
    $csrfProvided = (string)$_GET['csrf_token'];
} elseif ($rawBody !== '') {
    parse_str($rawBody, $rawParsed);
    if (isset($rawParsed['csrf_token'])) {
        $csrfProvided = (string)$rawParsed['csrf_token'];
    }
}
if (!aspire_validate_csrf_token($csrfProvided)) {
    json_response(['ok' => false, 'error' => 'CSRF 校验失败，请刷新页面后重试。'], 403);
}

$cfg = aspire_load_config();
$host = aspire_get_unraid_host();

switch ($action) {
    // -------------------------------------------------------------------------
    // Toolchain Management (dotnetup, Aspire CLI, Git)
    // -------------------------------------------------------------------------
    case 'toolchain_status': {
        $res = aspire_run_script('toolchain.sh', ['status']);
        json_response($res);
    }

    case 'install_dotnetup': {
        $res = aspire_run_script('toolchain.sh', ['install-dotnetup']);
        json_response($res);
    }

    case 'install_sdk': {
        $channel = trim((string)($input['channel'] ?? 'latest'));
        $res = aspire_run_script('toolchain.sh', ['install-sdk', $channel]);
        json_response($res);
    }

    case 'uninstall_sdk': {
        $version = trim((string)($input['version'] ?? ''));
        $res = aspire_run_script('toolchain.sh', ['uninstall-sdk', $version]);
        json_response($res);
    }

    case 'install_aspire': {
        $res = aspire_run_script('toolchain.sh', ['install-aspire']);
        json_response($res);
    }

    case 'install_git': {
        $res = aspire_run_script('toolchain.sh', ['install-git']);
        json_response($res);
    }

    case 'docker_prune': {
        $res = aspire_run_script('toolchain.sh', ['docker-prune']);
        json_response($res, !empty($res['ok']) ? 200 : 500);
    }

    case 'list_local_images': {
        $res = aspire_run_script('project.sh', ['list-images']);
        $images = [];
        foreach (explode("\n", trim((string)($res['images'] ?? ''))) as $line) {
            if ($line === '' || strpos($line, '|') === false) continue;
            [$ref, $size] = explode('|', $line, 2);
            if ($ref !== '') {
                $images[] = ['ref' => $ref, 'size' => $size];
            }
        }
        json_response(['ok' => true, 'images' => $images]);
    }

    // -------------------------------------------------------------------------
    // Isolated Git Configuration & SSH Key Management
    // -------------------------------------------------------------------------
    case 'get_git_config': {
        $res = aspire_run_script('git_config.sh', ['get']);
        json_response($res);
    }

    case 'save_git_config': {
        $boolStr = fn($k, $default = 'false') => isset($input[$k])
            ? (($input[$k] === true || $input[$k] === 'true' || $input[$k] === '1') ? 'true' : 'false')
            : $default;

        $res = aspire_run_script('git_config.sh', [
            'set',
            trim((string)($input['user_name'] ?? '')),
            trim((string)($input['user_email'] ?? '')),
            trim((string)($input['default_branch'] ?? 'main')) ?: 'main',
            trim((string)($input['pull_rebase'] ?? 'false')),
            trim((string)($input['autocrlf'] ?? 'input')),
            trim((string)($input['http_proxy'] ?? '')),
            trim((string)($input['https_proxy'] ?? '')),
            $boolStr('ssl_verify', 'true'),
            $boolStr('safe_directory_all', 'true'),
            $boolStr('store_credentials', 'false'),
        ]);
        json_response($res);
    }

    case 'generate_ssh_key': {
        $comment = trim((string)($input['comment'] ?? 'aspire-unraid')) ?: 'aspire-unraid';
        $overwrite = (!empty($input['overwrite']) && $input['overwrite'] !== 'false') ? 'true' : 'false';
        $res = aspire_run_script('git_config.sh', ['gen-ssh', $comment, $overwrite]);
        json_response($res);
    }

    case 'test_ssh_connection': {
        $sshHost = trim((string)($input['host'] ?? 'github.com')) ?: 'github.com';
        $res = aspire_run_script('git_config.sh', ['test-ssh', $sshHost]);
        json_response($res, !empty($res['ok']) ? 200 : 400);
    }

    case 'clear_git_credentials': {
        $res = aspire_run_script('git_config.sh', ['clear-creds']);
        json_response($res);
    }

    case 'list_git_creds': {
        $res = aspire_run_script('git_config.sh', ['list-creds']);
        json_response($res);
    }

    case 'add_git_cred': {
        $hostVal = trim((string)($input['host'] ?? ''));
        $userVal = trim((string)($input['username'] ?? 'oauth2'));
        $tokenVal = trim((string)($input['token'] ?? ''));
        $schemeVal = trim((string)($input['scheme'] ?? 'https'));
        $res = aspire_run_script('git_config.sh', ['add-cred', $hostVal, $userVal, $tokenVal, $schemeVal]);
        json_response($res, !empty($res['ok']) ? 200 : 400);
    }

    case 'delete_git_cred': {
        $hostVal = trim((string)($input['host'] ?? ''));
        $res = aspire_run_script('git_config.sh', ['del-cred', $hostVal]);
        json_response($res);
    }

    // -------------------------------------------------------------------------
    // GitHub CLI (gh) Isolated OAuth Device Flow & Repo Listing
    // -------------------------------------------------------------------------
    case 'gh_status': {
        $res = aspire_run_script('gh_auth.sh', ['status']);
        json_response($res);
    }

    case 'gh_install': {
        $res = aspire_run_script('gh_auth.sh', ['install']);
        json_response($res, !empty($res['ok']) ? 200 : 500);
    }

    case 'gh_login_start': {
        $res = aspire_run_script('gh_auth.sh', ['login-start']);
        json_response($res, !empty($res['ok']) ? 200 : 500);
    }

    case 'gh_login_poll': {
        $res = aspire_run_script('gh_auth.sh', ['login-poll']);
        json_response($res);
    }

    case 'gh_logout': {
        $res = aspire_run_script('gh_auth.sh', ['logout']);
        json_response($res);
    }

    case 'gh_repos': {
        $res = aspire_run_script('gh_auth.sh', ['repos']);
        json_response($res, !empty($res['ok']) ? 200 : 400);
    }

    // -------------------------------------------------------------------------
    // Configuration & Fixed Aspire Dashboard Key Management
    // -------------------------------------------------------------------------
    case 'get_config': {
        json_response([
            'ok' => true,
            'config' => $cfg,
            'host' => $host,
        ]);
    }

    case 'save_config': {
        $newCfg = $cfg;
        $appdataDir = rtrim(trim((string)($input['APPDATA_DIR'] ?? $cfg['APPDATA_DIR'])), '/');
        $projectsDir = rtrim(trim((string)($input['PROJECTS_DIR'] ?? $cfg['PROJECTS_DIR'])), '/');

        if ($err = aspire_validate_unraid_path($appdataDir)) {
            json_response(['ok' => false, 'error' => "APPDATA_DIR: {$err}"], 400);
        }
        if ($err = aspire_validate_unraid_path($projectsDir)) {
            json_response(['ok' => false, 'error' => "PROJECTS_DIR: {$err}"], 400);
        }

        $newCfg['APPDATA_DIR'] = $appdataDir;
        $newCfg['PROJECTS_DIR'] = $projectsDir;
        $newCfg['DEFAULT_DASHBOARD_TOKEN'] = trim((string)($input['DEFAULT_DASHBOARD_TOKEN'] ?? $cfg['DEFAULT_DASHBOARD_TOKEN']));
        $newCfg['DEFAULT_DASHBOARD_PORT_BASE'] = (string)max(1024, (int)($input['DEFAULT_DASHBOARD_PORT_BASE'] ?? $cfg['DEFAULT_DASHBOARD_PORT_BASE']));
        $newCfg['ALLOW_UNSECURED_TRANSPORT'] = (!empty($input['ALLOW_UNSECURED_TRANSPORT']) && $input['ALLOW_UNSECURED_TRANSPORT'] !== 'false') ? 'true' : 'false';
        $newCfg['DASHBOARD_BIND_HOST'] = trim((string)($input['DASHBOARD_BIND_HOST'] ?? '0.0.0.0')) ?: '0.0.0.0';
        $authMode = trim((string)($input['DASHBOARD_AUTH_MODE'] ?? $cfg['DASHBOARD_AUTH_MODE']));
        $newCfg['DASHBOARD_AUTH_MODE'] = in_array($authMode, ['BrowserToken', 'Unsecured'], true) ? $authMode : 'BrowserToken';
        $newCfg['DASHBOARD_APP_NAME'] = trim((string)($input['DASHBOARD_APP_NAME'] ?? $cfg['DASHBOARD_APP_NAME'])) ?: 'Unraid Aspire Hub';
        $runtime = trim((string)($input['ASPIRE_CONTAINER_RUNTIME'] ?? $cfg['ASPIRE_CONTAINER_RUNTIME']));
        $newCfg['ASPIRE_CONTAINER_RUNTIME'] = in_array($runtime, ['docker', 'podman'], true) ? $runtime : 'docker';
        $newCfg['TELEMETRY_MAX_LOG_COUNT'] = (string)max(100, (int)($input['TELEMETRY_MAX_LOG_COUNT'] ?? $cfg['TELEMETRY_MAX_LOG_COUNT']));
        $newCfg['TELEMETRY_MAX_TRACE_COUNT'] = (string)max(100, (int)($input['TELEMETRY_MAX_TRACE_COUNT'] ?? $cfg['TELEMETRY_MAX_TRACE_COUNT']));
        $newCfg['TELEMETRY_MAX_METRICS_COUNT'] = (string)max(1000, (int)($input['TELEMETRY_MAX_METRICS_COUNT'] ?? $cfg['TELEMETRY_MAX_METRICS_COUNT']));
        $newCfg['ASPIRE_TELEMETRY_OPTOUT'] = (!empty($input['ASPIRE_TELEMETRY_OPTOUT']) && $input['ASPIRE_TELEMETRY_OPTOUT'] !== 'false') ? 'true' : 'false';
        $newCfg['ASPIRE_APPHOST_SERVER_V2'] = (!empty($input['ASPIRE_APPHOST_SERVER_V2']) && $input['ASPIRE_APPHOST_SERVER_V2'] !== 'false') ? 'true' : 'false';
        $newCfg['ASPIRE_LOCALE_OVERRIDE'] = trim((string)($input['ASPIRE_LOCALE_OVERRIDE'] ?? $cfg['ASPIRE_LOCALE_OVERRIDE']));
        $newCfg['AUTO_START_PROJECTS'] = (!empty($input['AUTO_START_PROJECTS']) && $input['AUTO_START_PROJECTS'] !== 'false') ? 'true' : 'false';
        $newCfg['AUTO_START_HUB'] = (!isset($input['AUTO_START_HUB']) || ($input['AUTO_START_HUB'] !== 'false' && $input['AUTO_START_HUB'] !== false)) ? 'true' : 'false';
        $newCfg['UNRAID_NOTIFY_ENABLED'] = (!empty($input['UNRAID_NOTIFY_ENABLED']) && $input['UNRAID_NOTIFY_ENABLED'] !== 'false') ? 'true' : 'false';
        $newCfg['PROXY_ENABLED'] = (!empty($input['PROXY_ENABLED']) && $input['PROXY_ENABLED'] !== 'false') ? 'true' : 'false';
        $newCfg['HTTP_PROXY_URL'] = trim((string)($input['HTTP_PROXY_URL'] ?? $cfg['HTTP_PROXY_URL']));
        $newCfg['HTTPS_PROXY_URL'] = trim((string)($input['HTTPS_PROXY_URL'] ?? $cfg['HTTPS_PROXY_URL']));
        $newCfg['NO_PROXY_LIST'] = trim((string)($input['NO_PROXY_LIST'] ?? $cfg['NO_PROXY_LIST'])) ?: 'localhost,127.0.0.1,::1,192.168.0.0/16,10.0.0.0/8,172.16.0.0/12,.local';
        $newCfg['WATCHDOG_CRON_ENABLED'] = (!empty($input['WATCHDOG_CRON_ENABLED']) && $input['WATCHDOG_CRON_ENABLED'] !== 'false') ? 'true' : 'false';
        $wdSched = trim((string)($input['WATCHDOG_CRON_SCHEDULE'] ?? $cfg['WATCHDOG_CRON_SCHEDULE'] ?? '*/5 * * * *'));
        $newCfg['WATCHDOG_CRON_SCHEDULE'] = aspire_cron_schedule_valid($wdSched) ? $wdSched : '*/5 * * * *';
        $newCfg['AUTO_BACKUP_ENABLED'] = (!empty($input['AUTO_BACKUP_ENABLED']) && $input['AUTO_BACKUP_ENABLED'] !== 'false') ? 'true' : 'false';
        $bkSched = trim((string)($input['AUTO_BACKUP_SCHEDULE'] ?? $cfg['AUTO_BACKUP_SCHEDULE'] ?? '0 3 * * *'));
        $newCfg['AUTO_BACKUP_SCHEDULE'] = aspire_cron_schedule_valid($bkSched) ? $bkSched : '0 3 * * *';
        $newCfg['AUTO_BACKUP_KEEP'] = (string)max(1, min(50, (int)($input['AUTO_BACKUP_KEEP'] ?? ($cfg['AUTO_BACKUP_KEEP'] ?? 5))));

        if (!aspire_save_config($newCfg)) {
            json_response(['ok' => false, 'error' => 'Failed to write config file to /boot/config/plugins/aspire-unraid/.'], 500);
        }
        aspire_sync_cron_files($newCfg);
        // Re-sync Hub apphost.run.json so updated global Aspire settings apply on next restart
        aspire_sync_hub(aspire_load_projects(), $newCfg);
        json_response(['ok' => true, 'config' => $newCfg]);
    }

    case 'test_proxy': {
        $proxyUrl = trim((string)($input['proxy_url'] ?? ''));
        $proxyArg = $proxyUrl !== '' ? (' -x ' . escapeshellarg($proxyUrl)) : '';
        $results = [];
        foreach (['GitHub API' => 'https://api.github.com', 'NuGet' => 'https://api.nuget.org/v3/index.json'] as $label => $url) {
            $cmd = 'curl -sS -o /dev/null -w "%{http_code} %{time_total}" --max-time 8' . $proxyArg . ' ' . escapeshellarg($url) . ' 2>&1';
            $out = [];
            $code = 0;
            exec($cmd, $out, $code);
            $raw = trim(implode(' ', $out));
            $results[$label] = ($code === 0) ? "OK ({$raw}s)" : "失败 ({$raw})";
        }
        json_response(['ok' => true, 'results' => $results]);
    }

    case 'generate_token': {
        json_response(['ok' => true, 'token' => aspire_generate_token(24)]);
    }

    case 'export_backup': {
        $redact = (!empty($input['redact']) && $input['redact'] !== 'false');
        $projects = aspire_load_projects();
        $outCfg = $cfg;
        if ($redact) {
            if (!empty($outCfg['DEFAULT_DASHBOARD_TOKEN'])) {
                $outCfg['DEFAULT_DASHBOARD_TOKEN'] = '***REDACTED***';
            }
            foreach ($projects as &$bp) {
                if (!empty($bp['fixed_token'])) {
                    $bp['fixed_token'] = '***REDACTED***';
                }
                if (!empty($bp['env_vars']) && is_array($bp['env_vars'])) {
                    foreach ($bp['env_vars'] as $ek => $_) {
                        $bp['env_vars'][$ek] = '***REDACTED***';
                    }
                }
            }
            unset($bp);
        }
        json_response([
            'ok' => true,
            'redacted' => $redact,
            'exported_at' => date('c'),
            'host' => $host,
            'config' => $outCfg,
            'projects' => $projects,
        ]);
    }

    case 'import_backup': {
        $rawJson = (string)($input['backup_json'] ?? '');
        $overwrite = (!empty($input['overwrite']) && $input['overwrite'] !== 'false');
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded) || (!isset($decoded['projects']) && !isset($decoded['config']))) {
            json_response(['ok' => false, 'error' => '无效的备份 JSON 格式（缺少 config 或 projects 字段）。'], 400);
        }

        $restoredConfig = false;
        if (!empty($decoded['config']) && is_array($decoded['config'])) {
            $newCfg = $cfg;
            foreach (aspire_default_config() as $k => $_) {
                if (isset($decoded['config'][$k])) {
                    $val = trim((string)$decoded['config'][$k]);
                    if (($k === 'APPDATA_DIR' || $k === 'PROJECTS_DIR') && aspire_validate_unraid_path($val) !== null) {
                        continue;
                    }
                    $newCfg[$k] = $val;
                }
            }
            if (aspire_save_config($newCfg)) {
                $cfg = $newCfg;
                $restoredConfig = true;
            }
        }

        $added = 0;
        $updated = 0;
        if (isset($decoded['projects']) && is_array($decoded['projects'])) {
            $existing = $overwrite ? [] : aspire_load_projects();
            $byId = [];
            foreach ($existing as $idx => $ep) {
                if (!empty($ep['id'])) $byId[$ep['id']] = $idx;
            }
            foreach ($decoded['projects'] as $rp) {
                if (!is_array($rp) || empty($rp['name'])) continue;
                if (!empty($rp['path']) && aspire_validate_unraid_path((string)$rp['path']) !== null) {
                    continue;
                }
                if (empty($rp['id'])) {
                    $rp['id'] = uniqid('proj_', true);
                }
                if (isset($byId[$rp['id']])) {
                    $existing[$byId[$rp['id']]] = $rp;
                    $updated++;
                } else {
                    $existing[] = $rp;
                    $byId[$rp['id']] = count($existing) - 1;
                    $added++;
                }
                if (!empty($rp['env_vars']) && is_array($rp['env_vars'])) {
                    aspire_write_project_env_file((string)$rp['id'], $rp['env_vars']);
                    if (($rp['project_type'] ?? '') === 'docker-compose' && !empty($rp['path'])) {
                        aspire_sync_compose_dotenv((string)$rp['path'], $rp['env_vars']);
                    }
                }
            }
            aspire_save_projects($existing);
            aspire_sync_hub($existing, $cfg);
        }

        json_response([
            'ok' => true,
            'restored_config' => $restoredConfig,
            'added' => $added,
            'updated' => $updated,
            'reload_pending' => aspire_is_hub_reload_pending($cfg),
        ]);
    }

    case 'scan_projects_dir': {
        $baseDir = rtrim((string)($cfg['PROJECTS_DIR'] ?? ''), '/');
        if ($err = aspire_validate_unraid_path($baseDir)) {
            json_response(['ok' => false, 'error' => $err], 400);
        }
        if (!is_dir($baseDir)) {
            json_response(['ok' => false, 'error' => "项目目录不存在: {$baseDir}"], 404);
        }

        $projects = aspire_load_projects();
        $registeredPaths = [];
        foreach ($projects as $p) {
            if (!empty($p['path'])) {
                $registeredPaths[rtrim((string)$p['path'], '/')] = true;
            }
        }

        $entries = @scandir($baseDir) ?: [];
        $imported = [];
        $hubTouched = false;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.') continue;
            $fullPath = $baseDir . '/' . $entry;
            if (!is_dir($fullPath) || isset($registeredPaths[$fullPath])) continue;

            $res = aspire_run_script('project.sh', ['detect', $fullPath]);
            if (empty($res['ok'])) continue;

            $mode = $res['mode'] ?? (!empty($res['apphost']) ? 'standalone' : 'hub');
            $pType = $res['project_type'] ?? 'unknown';
            $pLabel = $res['project_type_label'] ?? '通用项目';
            $projId = uniqid('proj_', true);
            $dataDir = aspire_project_data_dir(['id' => $projId, 'name' => $entry], $cfg);
            $rawDockerPorts = array_filter(array_map('trim', explode(',', (string)($res['docker_ports'] ?? ''))));
            $rawDockerVols = array_filter(array_map('trim', explode(',', (string)($res['docker_volumes'] ?? ''))));
            $dockerPorts = !empty($rawDockerPorts) ? aspire_build_default_docker_ports($rawDockerPorts, $projects, $cfg) : [];
            $dockerVolumes = !empty($rawDockerVols) ? aspire_build_default_docker_volumes($rawDockerVols, $dataDir) : [];
            $seedEnv = !empty($res['env_example']) ? aspire_parse_env_file((string)$res['env_example']) : [];
            $port = aspire_allocate_port($projects, (int)$cfg['DEFAULT_DASHBOARD_PORT_BASE'] + 1);

            $project = [
                'id' => $projId,
                'name' => $entry,
                'path' => $fullPath,
                'mode' => $mode,
                'project_type' => $pType,
                'project_type_label' => $pLabel,
                'native_project_type' => in_array($pType, ['docker-dockerfile', 'docker-compose', 'docker-image'], true) ? '' : $pType,
                'native_project_type_label' => in_array($pType, ['docker-dockerfile', 'docker-compose', 'docker-image'], true) ? '' : $pLabel,
                'apphost' => $res['apphost'] ?? '',
                'csproj' => $res['csproj'] ?? '',
                'dockerfile' => $res['dockerfile'] ?? '',
                'compose_file' => $res['compose_file'] ?? '',
                'docker_ports' => $dockerPorts,
                'docker_volumes' => $dockerVolumes,
                'docker_persistent' => false,
                'env_vars' => $seedEnv,
                'explicit_start' => false,
                'repo_url' => '',
                'git_branch' => $res['branch'] ?? '',
                'sdk_version' => $res['sdk'] ?? '',
                'dashboard_port' => $port,
                'fixed_token' => '',
                'auto_start' => false,
                'created_at' => date('c'),
            ];
            $projects[] = $project;
            $registeredPaths[$fullPath] = true;
            if (!empty($seedEnv)) {
                aspire_write_project_env_file($projId, $seedEnv);
            }
            if ($mode === 'hub') {
                $hubTouched = true;
            }
            $imported[] = ['name' => $entry, 'type' => $pLabel, 'mode' => $mode];
        }

        if (!empty($imported)) {
            aspire_save_projects($projects);
            if ($hubTouched) {
                aspire_sync_hub($projects, $cfg);
            }
        }

        json_response([
            'ok' => true,
            'count' => count($imported),
            'imported' => $imported,
            'reload_pending' => ($hubTouched && aspire_is_hub_reload_pending($cfg)),
        ]);
    }

    // -------------------------------------------------------------------------
    // Unified Aspire Hub Management (One AppHost orchestrating multiple projects)
    // -------------------------------------------------------------------------
    case 'hub_status': {
        $projects = aspire_load_projects();
        $hubCount = 0;
        foreach ($projects as $p) {
            if (($p['mode'] ?? 'standalone') === 'hub') {
                $hubCount++;
            }
        }
        $st = aspire_run_script('hub.sh', ['status']);
        $running = !empty($st['running']);
        $port = (int)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?: 18888);
        $token = $cfg['DEFAULT_DASHBOARD_TOKEN'] ?? '';
        $ready = $running ? aspire_probe_port($port) : false;

        $isUnsecured = (($cfg['DASHBOARD_AUTH_MODE'] ?? 'BrowserToken') === 'Unsecured');
        $reloadPending = $running ? aspire_is_hub_reload_pending($cfg) : false;
        json_response([
            'ok' => true,
            'running' => $running,
            'reload_pending' => $reloadPending,
            'pid' => $st['pid'] ?? 0,
            'uptime' => $st['uptime'] ?? '',
            'hub_dir' => $st['hub_dir'] ?? (rtrim($cfg['APPDATA_DIR'], '/') . '/hub'),
            'apphost_exists' => !empty($st['apphost_exists']),
            'project_count' => $hubCount,
            'dashboard_port' => $port,
            'dashboard_ready' => $ready,
            'dashboard_url' => "http://{$host}:{$port}",
            'dashboard_login_url' => (!$isUnsecured && $token !== '')
                ? "http://{$host}:{$port}/login?t=" . rawurlencode($token)
                : "http://{$host}:{$port}",
        ]);
    }

    case 'hub_sync': {
        $projects = aspire_load_projects();
        $sync = aspire_sync_hub($projects, $cfg);
        json_response($sync, !empty($sync['ok']) ? 200 : 500);
    }

    case 'hub_start': {
        $projects = aspire_load_projects();
        $sync = aspire_sync_hub($projects, $cfg);
        if (empty($sync['ok'])) {
            json_response($sync, 500);
        }
        $port = (string)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?: '18888');
        $res = aspire_run_script('hub.sh', [
            'start',
            $port,
            $cfg['DEFAULT_DASHBOARD_TOKEN'] ?? '',
            $cfg['DASHBOARD_BIND_HOST'] ?? '0.0.0.0',
            $cfg['ALLOW_UNSECURED_TRANSPORT'] ?? 'true',
        ]);
        json_response($res, !empty($res['ok']) ? 200 : 500);
    }

    case 'hub_stop': {
        $res = aspire_run_script('hub.sh', ['stop']);
        json_response($res);
    }

    case 'hub_restart': {
        aspire_run_script('hub.sh', ['stop']);
        $projects = aspire_load_projects();
        $sync = aspire_sync_hub($projects, $cfg);
        if (empty($sync['ok'])) {
            json_response($sync, 500);
        }
        $port = (string)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?: '18888');
        $res = aspire_run_script('hub.sh', [
            'start',
            $port,
            $cfg['DEFAULT_DASHBOARD_TOKEN'] ?? '',
            $cfg['DASHBOARD_BIND_HOST'] ?? '0.0.0.0',
            $cfg['ALLOW_UNSECURED_TRANSPORT'] ?? 'true',
        ]);
        json_response($res, !empty($res['ok']) ? 200 : 500);
    }

    case 'hub_logs': {
        $lines = (string)min(500, max(20, (int)($input['lines'] ?? $_GET['lines'] ?? 150)));
        $res = aspire_run_script('hub.sh', ['logs', $lines]);
        json_response($res);
    }

    case 'hub_inspect': {
        $hubDir = rtrim($cfg['APPDATA_DIR'], '/') . '/hub';
        $apphostFile = $hubDir . '/apphost.cs';
        $runJsonFile = $hubDir . '/apphost.run.json';
        $customFile = $hubDir . '/apphost.custom.cs';
        $apphostContent = is_file($apphostFile) ? (string)@file_get_contents($apphostFile) : '(apphost.cs 尚未生成，请点击「同步编排并重载」)';
        $runJsonContent = is_file($runJsonFile) ? (string)@file_get_contents($runJsonFile) : '(apphost.run.json 尚未生成)';
        $customContent = is_file($customFile) ? (string)@file_get_contents($customFile) : '';
        json_response([
            'ok' => true,
            'apphost_path' => $apphostFile,
            'apphost_cs' => $apphostContent,
            'apphost_run_json' => $runJsonContent,
            'apphost_custom_cs' => $customContent,
        ]);
    }

    // -------------------------------------------------------------------------
    // Project Management (List, New, VS-Style Git Clone, Import, Pull, Build, Start/Stop)
    // -------------------------------------------------------------------------
    case 'list_projects': {
        $projects = aspire_load_projects();
        $hubSt = aspire_run_script('hub.sh', ['status']);
        $hubRunning = !empty($hubSt['running']);
        $hubPort = (int)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?: 18888);
        $hubToken = $cfg['DEFAULT_DASHBOARD_TOKEN'] ?? '';
        $isUnsecured = (($cfg['DASHBOARD_AUTH_MODE'] ?? 'BrowserToken') === 'Unsecured');
        $hubLoginUrl = (!$isUnsecured && $hubToken !== '')
            ? "http://{$host}:{$hubPort}/login?t=" . rawurlencode($hubToken)
            : "http://{$host}:{$hubPort}";

        // Fetch live Aspire resource telemetry (state, health, LAN URLs, PID) in one call when Hub is running
        $liveResources = [];
        if ($hubRunning) {
            $desc = aspire_run_script('hub.sh', ['describe']);
            if (!empty($desc['resources']) && is_array($desc['resources'])) {
                foreach ($desc['resources'] as $r) {
                    $disp = $r['displayName'] ?? ($r['name'] ?? '');
                    if ($disp !== '') {
                        $liveResources[$disp] = $r;
                    }
                }
            }
        }

        // Fetch live Docker CPU/Memory stats only when not skipped (frontend loads stats asynchronously)
        $skipStats = (!empty($input['skip_stats']) && $input['skip_stats'] !== 'false');
        $hasDockerProject = false;
        $hasComposeProject = false;
        foreach ($projects as $chkP) {
            $pt = $chkP['project_type'] ?? '';
            if (in_array($pt, ['docker-dockerfile', 'docker-image', 'docker-compose'], true)) {
                $hasDockerProject = true;
            }
            if ($pt === 'docker-compose') {
                $hasComposeProject = true;
            }
        }
        $dockerStatsMap = [];
        if ($hasDockerProject && !$skipStats) {
            $stRes = aspire_run_script('project.sh', ['docker-stats']);
            $rawLines = explode("\n", trim((string)($stRes['stats'] ?? '')));
            foreach ($rawLines as $line) {
                $parts = explode('|', $line);
                if (count($parts) >= 3 && $parts[0] !== '') {
                    $dockerStatsMap[$parts[0]] = [
                        'cpu' => trim($parts[1]),
                        'mem' => trim(explode('/', $parts[2])[0]),
                    ];
                }
            }
        }

        // Batch-fetch all Docker Compose container statuses in a single docker ps call
        $batchComposeMap = [];
        if ($hasComposeProject) {
            $bcRes = aspire_run_script('project.sh', ['batch-compose-status']);
            foreach (explode("\n", trim((string)($bcRes['rows'] ?? ''))) as $bLine) {
                if ($bLine === '') continue;
                $bParts = explode('|', $bLine, 4);
                if (count($bParts) < 3 || $bParts[0] === '') continue;
                $cProj = $bParts[0];
                $cSvc = $bParts[1];
                $cState = $bParts[2];
                $cPorts = $bParts[3] ?? '';
                if (!isset($batchComposeMap[$cProj])) {
                    $batchComposeMap[$cProj] = ['running_count' => 0, 'total_count' => 0, 'ports' => [], 'services' => []];
                }
                $batchComposeMap[$cProj]['total_count']++;
                if ($cState === 'running') {
                    $batchComposeMap[$cProj]['running_count']++;
                    if (preg_match_all('/(?:0\.0\.0\.0|\[::\]|::|127\.0\.0\.1):(\d+)->/', $cPorts, $pm)) {
                        foreach ($pm[1] as $hp) {
                            $batchComposeMap[$cProj]['ports'][(int)$hp] = true;
                        }
                    }
                }
                if ($cSvc !== '') {
                    $batchComposeMap[$cProj]['services'][] = ['name' => $cSvc, 'state' => $cState];
                }
            }
        }

        $usedHubNames = [];
        $enriched = [];
        foreach ($projects as $p) {
            $pType = $p['project_type'] ?? '';
            $isCompose = ($pType === 'docker-compose');
            $isDockerImage = ($pType === 'docker-image');
            $port = (int)($p['dashboard_port'] ?? 18888);
            $token = !empty($p['fixed_token']) ? $p['fixed_token'] : $cfg['DEFAULT_DASHBOARD_TOKEN'];

            if ($isCompose) {
                $compKey = 'aspire_' . preg_replace('/[^a-z0-9_-]+/', '_', strtolower((string)$p['id']));
                $cm = $batchComposeMap[$compKey] ?? ['running_count' => 0, 'total_count' => 0, 'ports' => [], 'services' => []];
                $running = ($cm['running_count'] > 0);
                $p['running'] = $running;
                $p['pid'] = 0;
                $p['compose_running_count'] = $cm['running_count'];
                $p['compose_total_count'] = $cm['total_count'];
                $composeUrls = [];
                foreach (array_keys($cm['ports']) as $cpInt) {
                    if ($cpInt > 0) {
                        $sch = ($cpInt === 443 || $cpInt === 8443) ? 'https' : 'http';
                        $composeUrls[] = "{$sch}://{$host}:{$cpInt}";
                    }
                }
                $p['compose_urls'] = $composeUrls;
                $p['compose_services'] = $cm['services'];
                $dashboardReady = $running;
                $status = (!empty($p['path']) && is_dir($p['path'] . '/.git'))
                    ? aspire_run_script('project.sh', ['status', $p['id'], $p['path']])
                    : [];
            } elseif ($isDockerImage) {
                $status = [];
                $running = false;
                $p['running'] = false;
                $p['pid'] = 0;
                $dashboardReady = false;
            } else {
                $status = aspire_run_script('project.sh', ['status', $p['id'], $p['path'] ?? '']);
                $running = !empty($status['running']);
                $dashboardReady = $running ? aspire_probe_port($port) : false;
                $p['running'] = $running;
                $p['pid'] = $status['pid'] ?? 0;
                $p['uptime'] = $status['uptime'] ?? '';
            }

            $p['git_branch'] = $status['branch'] ?? ($p['git_branch'] ?? '');
            $p['git_commit'] = $status['commit'] ?? '';
            $p['git_dirty'] = (int)($status['dirty'] ?? 0);
            $p['env_vars'] = isset($p['env_vars']) && is_array($p['env_vars']) ? $p['env_vars'] : [];
            $p['docker_ports'] = isset($p['docker_ports']) && is_array($p['docker_ports']) ? $p['docker_ports'] : [];
            $p['docker_volumes'] = isset($p['docker_volumes']) && is_array($p['docker_volumes']) ? $p['docker_volumes'] : [];
            $p['docker_persistent'] = !empty($p['docker_persistent']);
            $p['docker_args'] = (string)($p['docker_args'] ?? '');
            $p['docker_icon'] = (string)($p['docker_icon'] ?? '');
            $p['health_check_path'] = (string)($p['health_check_path'] ?? '');
            $p['custom_command'] = (string)($p['custom_command'] ?? '');
            $p['custom_args'] = (string)($p['custom_args'] ?? '');
            $p['custom_workdir'] = (string)($p['custom_workdir'] ?? '');
            $p['notes'] = (string)($p['notes'] ?? '');
            $p['tags'] = isset($p['tags']) && is_array($p['tags']) ? array_values($p['tags']) : [];
            $p['pinned'] = !empty($p['pinned']);
            $p['enable_terminal'] = !empty($p['enable_terminal']);
            $p['hub_references'] = isset($p['hub_references']) && is_array($p['hub_references']) ? array_values($p['hub_references']) : [];
            $p['hub_wait_for'] = !array_key_exists('hub_wait_for', $p) || !empty($p['hub_wait_for']);
            $p['docker_stat'] = null;
            if ($isCompose && !empty($dockerStatsMap)) {
                $compPrefix = 'aspire_' . preg_replace('/[^a-z0-9_-]+/', '_', strtolower($p['id']));
                $matched = [];
                foreach ($dockerStatsMap as $cName => $cStat) {
                    if (strpos($cName, $compPrefix) === 0) {
                        $matched[] = "{$cStat['cpu']} / {$cStat['mem']}";
                    }
                }
                if (!empty($matched)) {
                    $p['docker_stat'] = implode(' · ', array_slice($matched, 0, 3));
                }
            }
            $p['data_dir'] = aspire_project_data_dir($p, $cfg);
            $p['hub_running'] = $hubRunning;
            $p['hub_dashboard_login_url'] = $hubLoginUrl;
            if (($p['mode'] ?? 'standalone') === 'hub') {
                $resName = aspire_sanitize_resource_name($p['name'] ?? 'project', $usedHubNames);
                $p['hub_resource_name'] = $resName;
                $cName = 'aspire-hub-' . $resName;
                if (isset($dockerStatsMap[$cName])) {
                    $p['docker_stat'] = "{$dockerStatsMap[$cName]['cpu']} / {$dockerStatsMap[$cName]['mem']}";
                }
                if (isset($liveResources[$resName])) {
                    $lr = $liveResources[$resName];
                    $p['hub_state'] = $lr['state'] ?? '';
                    $p['hub_health'] = $lr['healthStatus'] ?? '';
                    $p['hub_exit_code'] = isset($lr['exitCode']) ? $lr['exitCode'] : ($lr['properties']['resource.exitCode'] ?? null);
                    $p['hub_pid'] = $lr['properties']['executable.pid'] ?? 0;
                    $urls = [];
                    foreach (($lr['urls'] ?? []) as $u) {
                        if (!empty($u['url'])) {
                            $urls[] = $u['url'];
                        }
                    }
                    $p['hub_urls'] = $urls;
                } else {
                    $p['hub_state'] = '';
                    $p['hub_health'] = '';
                    $p['hub_pid'] = 0;
                    $p['hub_urls'] = [];
                }
            }
            $p['dashboard_ready'] = $dashboardReady;
            $p['effective_token'] = $token;
            $p['dashboard_url'] = "http://{$host}:{$port}";
            $p['dashboard_login_url'] = $token !== ''
                ? "http://{$host}:{$port}/login?t=" . rawurlencode($token)
                : "http://{$host}:{$port}";
            $enriched[] = $p;
        }
        json_response(['ok' => true, 'projects' => $enriched, 'host' => $host]);
    }

    case 'new_project': {
        $name = trim((string)($input['name'] ?? ''));
        $template = trim((string)($input['template'] ?? 'aspire-starter'));
        $parentDir = rtrim(trim((string)($input['parent_dir'] ?? $cfg['PROJECTS_DIR'])), '/');
        $sdkVersion = trim((string)($input['sdk_version'] ?? ''));
        $initGit = (!isset($input['init_git']) || ($input['init_git'] !== 'false' && $input['init_git'] !== false)) ? 'true' : 'false';
        $fixedToken = trim((string)($input['fixed_token'] ?? ''));
        $templateRepo = trim((string)($input['template_repository'] ?? ''));
        $templateRef = trim((string)($input['template_repository_ref'] ?? ''));

        if ($name === '' || !preg_match('/^[a-zA-Z0-9._-]+$/', $name)) {
            json_response(['ok' => false, 'error' => 'Invalid project name (use letters, numbers, ., _, -).'], 400);
        }
        if ($err = aspire_validate_unraid_path($parentDir)) {
            json_response(['ok' => false, 'error' => $err], 400);
        }

        $targetDir = $parentDir . '/' . $name;
        $res = aspire_run_script('project.sh', ['new', $name, $template, $targetDir, $sdkVersion, $initGit, $templateRepo, $templateRef]);
        if (empty($res['ok'])) {
            json_response($res, 500);
        }

        $projects = aspire_load_projects();
        // Reserve DEFAULT_DASHBOARD_PORT_BASE for Unified Hub; standalone projects start at base + 1
        $port = aspire_allocate_port($projects, (int)$cfg['DEFAULT_DASHBOARD_PORT_BASE'] + 1);
        $project = [
            'id' => uniqid('proj_', true),
            'name' => $name,
            'path' => $targetDir,
            'mode' => 'standalone',
            'project_type' => ($template === 'aspire-starter' || $template === 'aspire-empty') ? 'aspire-csharp' : 'aspire-polyglot',
            'project_type_label' => ($template === 'aspire-starter' || $template === 'aspire-empty') ? 'C# Aspire 聚合解决方案' : '多语言 Aspire 聚合项目',
            'apphost' => $res['apphost'] ?? '',
            'csproj' => '',
            'explicit_start' => false,
            'repo_url' => '',
            'git_branch' => $initGit === 'true' ? 'main' : '',
            'sdk_version' => $sdkVersion,
            'dashboard_port' => $port,
            'fixed_token' => $fixedToken,
            'auto_start' => false,
            'created_at' => date('c'),
        ];
        $projects[] = $project;
        aspire_save_projects($projects);

        json_response(['ok' => true, 'project' => $project, 'log' => $res['log'] ?? '']);
    }

    case 'new_dotnet_project': {
        $name = trim((string)($input['name'] ?? ''));
        $template = trim((string)($input['template'] ?? 'webapi'));
        $parentDir = rtrim(trim((string)($input['parent_dir'] ?? $cfg['PROJECTS_DIR'])), '/');
        $sdkVersion = trim((string)($input['sdk_version'] ?? ''));
        $initGit = (!isset($input['init_git']) || ($input['init_git'] !== 'false' && $input['init_git'] !== false)) ? 'true' : 'false';
        $explicitStart = (!empty($input['explicit_start']) && $input['explicit_start'] !== 'false');

        if ($name === '' || !preg_match('/^[a-zA-Z0-9._-]+$/', $name)) {
            json_response(['ok' => false, 'error' => 'Invalid project name (use letters, numbers, ., _, -).'], 400);
        }
        if ($err = aspire_validate_unraid_path($parentDir)) {
            json_response(['ok' => false, 'error' => $err], 400);
        }

        $targetDir = $parentDir . '/' . $name;
        $res = aspire_run_script('project.sh', ['new-dotnet', $name, $template, $targetDir, $sdkVersion, $initGit]);
        if (empty($res['ok'])) {
            json_response($res, 500);
        }

        $projects = aspire_load_projects();
        $port = aspire_allocate_port($projects, (int)$cfg['DEFAULT_DASHBOARD_PORT_BASE'] + 1);
        $typeMap = [
            'webapi'  => ['dotnet-web', '.NET Web / API / Blazor'],
            'blazor'  => ['dotnet-web', '.NET Web / API / Blazor'],
            'mvc'     => ['dotnet-web', '.NET Web / API / Blazor'],
            'worker'  => ['dotnet-worker', '.NET Worker 后台服务'],
            'console' => ['dotnet-console', '.NET 控制台应用'],
        ];
        [$pType, $pLabel] = $typeMap[$template] ?? ['dotnet-web', '.NET 项目'];
        $project = [
            'id' => uniqid('proj_', true),
            'name' => $name,
            'path' => $targetDir,
            'mode' => 'hub',
            'project_type' => $pType,
            'project_type_label' => $pLabel,
            'apphost' => '',
            'csproj' => $res['csproj'] ?? '',
            'explicit_start' => $explicitStart,
            'repo_url' => '',
            'git_branch' => $initGit === 'true' ? 'main' : '',
            'sdk_version' => $sdkVersion,
            'dashboard_port' => $port,
            'fixed_token' => '',
            'auto_start' => false,
            'created_at' => date('c'),
        ];
        $projects[] = $project;
        aspire_save_projects($projects);
        aspire_sync_hub($projects, $cfg);

        json_response(['ok' => true, 'project' => $project, 'reload_pending' => aspire_is_hub_reload_pending($cfg), 'log' => $res['log'] ?? '']);
    }

    case 'new_docker_image': {
        $imageRef = trim((string)($input['image'] ?? ''));
        if ($imageRef === '' || !preg_match('/^[a-zA-Z0-9._\/:@-]+$/', $imageRef)) {
            json_response(['ok' => false, 'error' => '请输入合法的 Docker 镜像名称（如 redis:7-alpine 或 ghcr.io/org/app:latest）。'], 400);
        }
        $parsed = aspire_parse_docker_image_ref($imageRef);
        $imgName = $parsed['image'];
        $imgTag = $parsed['tag'];
        $fullRef = "{$imgName}:{$imgTag}";

        $name = trim((string)($input['name'] ?? ''));
        if ($name === '') {
            $base = basename($imgName);
            $name = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $base) ?: 'docker-app';
        } elseif (!preg_match('/^[a-zA-Z0-9._-]+$/', $name)) {
            json_response(['ok' => false, 'error' => 'Invalid project name (use letters, numbers, ., _, -).'], 400);
        }

        $explicitStart = (!empty($input['explicit_start']) && $input['explicit_start'] !== 'false');
        $dockerPersistent = (!empty($input['docker_persistent']) && $input['docker_persistent'] !== 'false');
        $autoInspect = (!isset($input['auto_inspect']) || ($input['auto_inspect'] !== 'false' && $input['auto_inspect'] !== false));
        $portsStr = trim((string)($input['ports'] ?? ''));
        $volumesStr = trim((string)($input['volumes'] ?? ''));

        $projects = aspire_load_projects();
        $tempProj = ['id' => uniqid('proj_', true), 'name' => $name];
        $dataDir = aspire_project_data_dir($tempProj, $cfg);

        // Parse user-specified ports (e.g. "8080:80, 6379:6379/tcp" or "8080")
        $dockerPorts = [];
        $extraUsed = [];
        if ($portsStr !== '') {
            foreach (preg_split('/[\s,;]+/', $portsStr) as $tok) {
                $tok = trim($tok);
                if ($tok === '') continue;
                $scheme = '';
                if (preg_match('/^(.+)\/(http|https|tcp)$/i', $tok, $sm)) {
                    $tok = $sm[1];
                    $scheme = strtolower($sm[2]);
                }
                if (strpos($tok, ':') !== false) {
                    [$hp, $cp] = explode(':', $tok, 2);
                    $hPort = (int)$hp;
                    $cPort = (int)$cp;
                } else {
                    $cPort = (int)$tok;
                    $hPort = aspire_allocate_container_port($projects, $cPort, $cfg, $extraUsed);
                }
                if ($cPort >= 1 && $cPort <= 65535) {
                    if ($hPort < 1 || $hPort > 65535) {
                        $hPort = aspire_allocate_container_port($projects, $cPort, $cfg, $extraUsed);
                    } else {
                        $extraUsed[$hPort] = true;
                    }
                    $dockerPorts[] = [
                        'host' => $hPort,
                        'container' => $cPort,
                        'scheme' => $scheme ?: aspire_infer_port_scheme($cPort),
                    ];
                }
            }
        }

        // Parse user-specified volumes (e.g. "/data, /mnt/user/custom:/config")
        $dockerVolumes = [];
        if ($volumesStr !== '') {
            foreach (preg_split('/[\r\n,;]+/', $volumesStr) as $tok) {
                $tok = trim($tok);
                if ($tok === '') continue;
                if (strpos($tok, ':') !== false) {
                    [$hv, $cv] = explode(':', $tok, 2);
                    $hv = trim($hv);
                    $cv = trim($cv);
                    if ($cv !== '' && $cv[0] === '/' && strpos($hv, '/mnt/') === 0) {
                        if (!is_dir($hv)) @mkdir($hv, 0755, true);
                        $dockerVolumes[] = ['host' => $hv, 'container' => $cv];
                    }
                } elseif ($tok[0] === '/') {
                    $built = aspire_build_default_docker_volumes([$tok], $dataDir);
                    if (!empty($built)) {
                        $dockerVolumes[] = $built[0];
                    }
                }
            }
        }

        // Auto-inspect image when ports or volumes were not manually supplied
        $inspected = false;
        $inspectWarning = '';
        if ($autoInspect && (empty($dockerPorts) || empty($dockerVolumes))) {
            $ins = aspire_run_script('project.sh', ['inspect-image', $fullRef, 'true']);
            if (!empty($ins['ok']) && !empty($ins['config']) && is_array($ins['config'])) {
                $inspected = true;
                $ic = $ins['config'];
                if (empty($dockerPorts)) {
                    $detectedCPorts = [];
                    if (!empty($ic['ExposedPorts']) && is_array($ic['ExposedPorts'])) {
                        foreach (array_keys($ic['ExposedPorts']) as $epKey) {
                            if (preg_match('/^(\d+)/', (string)$epKey, $pm)) {
                                $detectedCPorts[] = (int)$pm[1];
                            }
                        }
                    }
                    // Fallback: inspect ASPNETCORE_HTTP_PORTS / PORT in image Env (common in .NET 8+/Node/Go images)
                    if (empty($detectedCPorts) && !empty($ic['Env']) && is_array($ic['Env'])) {
                        foreach ($ic['Env'] as $envLine) {
                            if (preg_match('/^(ASPNETCORE_HTTP_PORTS|ASPNETCORE_HTTPS_PORTS|PORT)=([0-9;,\s]+)$/i', (string)$envLine, $em)) {
                                foreach (preg_split('/[;,\s]+/', $em[2]) as $pStr) {
                                    $pNum = (int)$pStr;
                                    if ($pNum >= 1 && $pNum <= 65535 && !in_array($pNum, $detectedCPorts, true)) {
                                        $detectedCPorts[] = $pNum;
                                    }
                                }
                            }
                        }
                    }
                    if (!empty($detectedCPorts)) {
                        $dockerPorts = aspire_build_default_docker_ports($detectedCPorts, $projects, $cfg);
                    }
                }
                if (empty($dockerVolumes) && !empty($ic['Volumes']) && is_array($ic['Volumes'])) {
                    $dockerVolumes = aspire_build_default_docker_volumes(array_keys($ic['Volumes']), $dataDir);
                }
            } elseif (!empty($ins['error'])) {
                $inspectWarning = $ins['error'];
            }
        }

        $port = aspire_allocate_port($projects, (int)$cfg['DEFAULT_DASHBOARD_PORT_BASE'] + 1);
        $presetEnv = [];
        if (!empty($input['preset_env_json'])) {
            $decodedEnv = json_decode((string)$input['preset_env_json'], true);
            if (is_array($decodedEnv)) {
                foreach ($decodedEnv as $ek => $ev) {
                    $k = trim((string)$ek);
                    if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $k)) {
                        $presetEnv[$k] = (string)$ev;
                    }
                }
            }
        }
        $project = [
            'id' => $tempProj['id'],
            'name' => $name,
            'path' => '',
            'mode' => 'hub',
            'project_type' => 'docker-image',
            'project_type_label' => 'Docker 镜像',
            'apphost' => '',
            'csproj' => '',
            'dockerfile' => '',
            'compose_file' => '',
            'docker_image' => $imgName,
            'docker_tag' => $imgTag,
            'docker_ports' => $dockerPorts,
            'docker_volumes' => $dockerVolumes,
            'docker_persistent' => $dockerPersistent,
            'env_vars' => $presetEnv,
            'explicit_start' => $explicitStart,
            'repo_url' => '',
            'git_branch' => '',
            'sdk_version' => '',
            'dashboard_port' => $port,
            'fixed_token' => '',
            'auto_start' => false,
            'created_at' => date('c'),
        ];
        $projects[] = $project;
        aspire_save_projects($projects);
        aspire_sync_hub($projects, $cfg);

        json_response([
            'ok' => true,
            'project' => $project,
            'inspected' => $inspected,
            'inspect_warning' => $inspectWarning,
            'reload_pending' => aspire_is_hub_reload_pending($cfg),
        ]);
    }

    case 'new_compose_project': {
        $name = trim((string)($input['name'] ?? ''));
        $composeYaml = (string)($input['compose_yaml'] ?? '');
        $parentDir = rtrim(trim((string)($input['parent_dir'] ?? $cfg['PROJECTS_DIR'])), '/');
        $autoStart = (!empty($input['auto_start']) && $input['auto_start'] !== 'false');

        if ($name === '' || !preg_match('/^[a-zA-Z0-9._-]+$/', $name)) {
            json_response(['ok' => false, 'error' => 'Invalid project name (use letters, numbers, ., _, -).'], 400);
        }
        if (trim($composeYaml) === '') {
            json_response(['ok' => false, 'error' => '请粘贴 docker-compose.yml 配置内容。'], 400);
        }
        if ($err = aspire_validate_unraid_path($parentDir)) {
            json_response(['ok' => false, 'error' => $err], 400);
        }

        $targetDir = $parentDir . '/' . $name;
        if (is_dir($targetDir) && count(array_diff(@scandir($targetDir) ?: [], ['.', '..'])) > 0) {
            json_response(['ok' => false, 'error' => "目标目录已存在且非空: {$targetDir}"], 400);
        }
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true)) {
            json_response(['ok' => false, 'error' => "无法创建目录: {$targetDir}"], 500);
        }

        $composeFile = $targetDir . '/docker-compose.yml';
        $normalizedYaml = str_replace("\r\n", "\n", $composeYaml);
        if (file_put_contents($composeFile, rtrim($normalizedYaml) . "\n", LOCK_EX) === false) {
            json_response(['ok' => false, 'error' => "写入 {$composeFile} 失败"], 500);
        }

        $projects = aspire_load_projects();
        $port = aspire_allocate_port($projects, (int)$cfg['DEFAULT_DASHBOARD_PORT_BASE'] + 1);
        $project = [
            'id' => uniqid('proj_', true),
            'name' => $name,
            'path' => $targetDir,
            'mode' => 'standalone',
            'project_type' => 'docker-compose',
            'project_type_label' => 'Docker Compose 多容器项目',
            'apphost' => '',
            'csproj' => '',
            'dockerfile' => '',
            'compose_file' => $composeFile,
            'docker_ports' => [],
            'docker_volumes' => [],
            'docker_persistent' => false,
            'env_vars' => [],
            'explicit_start' => false,
            'repo_url' => '',
            'git_branch' => '',
            'sdk_version' => '',
            'dashboard_port' => $port,
            'fixed_token' => '',
            'auto_start' => $autoStart,
            'created_at' => date('c'),
        ];
        aspire_project_data_dir($project, $cfg);
        $projects[] = $project;
        aspire_save_projects($projects);

        json_response(['ok' => true, 'project' => $project]);
    }

    case 'clone_project': {
        // Visual Studio-style Git Clone: repo URL + local path + optional branch & PAT
        $repoUrl = trim((string)($input['repo_url'] ?? ''));
        $localPath = rtrim(trim((string)($input['local_path'] ?? '')), '/');
        $branch = trim((string)($input['branch'] ?? ''));
        $gitUser = trim((string)($input['git_user'] ?? ''));
        $gitToken = trim((string)($input['git_token'] ?? ''));
        $fixedToken = trim((string)($input['fixed_token'] ?? ''));

        if ($repoUrl === '') {
            json_response(['ok' => false, 'error' => 'Git repository URL is required.'], 400);
        }

        if ($localPath === '') {
            $repoName = preg_replace('/\.git$/i', '', basename($repoUrl));
            $repoName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $repoName ?: 'aspire-repo');
            $localPath = rtrim($cfg['PROJECTS_DIR'], '/') . '/' . $repoName;
        }

        if ($err = aspire_validate_unraid_path($localPath)) {
            json_response(['ok' => false, 'error' => $err], 400);
        }

        $res = aspire_run_script('project.sh', ['clone', $repoUrl, $localPath, $branch, $gitUser, $gitToken]);
        if (empty($res['ok'])) {
            json_response($res, 500);
        }

        $projects = aspire_load_projects();
        $port = aspire_allocate_port($projects, (int)$cfg['DEFAULT_DASHBOARD_PORT_BASE'] + 1);
        $mode = $res['mode'] ?? (!empty($res['apphost']) ? 'standalone' : 'hub');
        $pType = $res['project_type'] ?? 'unknown';
        $pLabel = $res['project_type_label'] ?? '通用项目';
        $projId = uniqid('proj_', true);
        $projName = $res['name'] ?? basename($localPath);
        $dataDir = aspire_project_data_dir(['id' => $projId, 'name' => $projName], $cfg);

        $rawDockerPorts = array_filter(array_map('trim', explode(',', (string)($res['docker_ports'] ?? ''))));
        $rawDockerVols = array_filter(array_map('trim', explode(',', (string)($res['docker_volumes'] ?? ''))));
        $dockerPorts = !empty($rawDockerPorts) ? aspire_build_default_docker_ports($rawDockerPorts, $projects, $cfg) : [];
        $dockerVolumes = !empty($rawDockerVols) ? aspire_build_default_docker_volumes($rawDockerVols, $dataDir) : [];
        $seedEnv = !empty($res['env_example']) ? aspire_parse_env_file((string)$res['env_example']) : [];

        $project = [
            'id' => $projId,
            'name' => $projName,
            'path' => $localPath,
            'mode' => $mode,
            'project_type' => $pType,
            'project_type_label' => $pLabel,
            'native_project_type' => in_array($pType, ['docker-dockerfile', 'docker-compose', 'docker-image'], true) ? '' : $pType,
            'native_project_type_label' => in_array($pType, ['docker-dockerfile', 'docker-compose', 'docker-image'], true) ? '' : $pLabel,
            'apphost' => $res['apphost'] ?? '',
            'csproj' => $res['csproj'] ?? '',
            'dockerfile' => $res['dockerfile'] ?? '',
            'compose_file' => $res['compose_file'] ?? '',
            'docker_ports' => $dockerPorts,
            'docker_volumes' => $dockerVolumes,
            'docker_persistent' => false,
            'env_vars' => $seedEnv,
            'explicit_start' => false,
            'repo_url' => $repoUrl,
            'git_branch' => $res['branch'] ?? $branch,
            'sdk_version' => $res['sdk'] ?? '',
            'dashboard_port' => $port,
            'fixed_token' => $fixedToken,
            'auto_start' => false,
            'created_at' => date('c'),
        ];
        $projects[] = $project;
        aspire_save_projects($projects);
        if (!empty($seedEnv)) {
            aspire_write_project_env_file($projId, $seedEnv);
        }
        if ($mode === 'hub') {
            aspire_sync_hub($projects, $cfg);
        }

        json_response(['ok' => true, 'project' => $project, 'reload_pending' => ($mode === 'hub' && aspire_is_hub_reload_pending($cfg)), 'log' => $res['log'] ?? '']);
    }

    case 'import_project': {
        $localPath = rtrim(trim((string)($input['local_path'] ?? '')), '/');
        $name = trim((string)($input['name'] ?? basename($localPath)));
        $fixedToken = trim((string)($input['fixed_token'] ?? ''));

        if ($err = aspire_validate_unraid_path($localPath)) {
            json_response(['ok' => false, 'error' => $err], 400);
        }

        $res = aspire_run_script('project.sh', ['detect', $localPath]);
        if (empty($res['ok'])) {
            json_response($res, 400);
        }

        $projects = aspire_load_projects();
        $port = aspire_allocate_port($projects, (int)$cfg['DEFAULT_DASHBOARD_PORT_BASE'] + 1);
        $mode = $res['mode'] ?? (!empty($res['apphost']) ? 'standalone' : 'hub');
        $pType = $res['project_type'] ?? 'unknown';
        $pLabel = $res['project_type_label'] ?? '通用项目';
        $projId = uniqid('proj_', true);
        $projName = $name ?: basename($localPath);
        $dataDir = aspire_project_data_dir(['id' => $projId, 'name' => $projName], $cfg);

        $rawDockerPorts = array_filter(array_map('trim', explode(',', (string)($res['docker_ports'] ?? ''))));
        $rawDockerVols = array_filter(array_map('trim', explode(',', (string)($res['docker_volumes'] ?? ''))));
        $dockerPorts = !empty($rawDockerPorts) ? aspire_build_default_docker_ports($rawDockerPorts, $projects, $cfg) : [];
        $dockerVolumes = !empty($rawDockerVols) ? aspire_build_default_docker_volumes($rawDockerVols, $dataDir) : [];
        $seedEnv = !empty($res['env_example']) ? aspire_parse_env_file((string)$res['env_example']) : [];

        $project = [
            'id' => $projId,
            'name' => $projName,
            'path' => $localPath,
            'mode' => $mode,
            'project_type' => $pType,
            'project_type_label' => $pLabel,
            'native_project_type' => in_array($pType, ['docker-dockerfile', 'docker-compose', 'docker-image'], true) ? '' : $pType,
            'native_project_type_label' => in_array($pType, ['docker-dockerfile', 'docker-compose', 'docker-image'], true) ? '' : $pLabel,
            'apphost' => $res['apphost'] ?? '',
            'csproj' => $res['csproj'] ?? '',
            'dockerfile' => $res['dockerfile'] ?? '',
            'compose_file' => $res['compose_file'] ?? '',
            'docker_ports' => $dockerPorts,
            'docker_volumes' => $dockerVolumes,
            'docker_persistent' => false,
            'env_vars' => $seedEnv,
            'explicit_start' => false,
            'repo_url' => '',
            'git_branch' => $res['branch'] ?? '',
            'sdk_version' => $res['sdk'] ?? '',
            'dashboard_port' => $port,
            'fixed_token' => $fixedToken,
            'auto_start' => false,
            'created_at' => date('c'),
        ];
        $projects[] = $project;
        aspire_save_projects($projects);
        if (!empty($seedEnv)) {
            aspire_write_project_env_file($projId, $seedEnv);
        }
        if ($mode === 'hub') {
            aspire_sync_hub($projects, $cfg);
        }

        json_response(['ok' => true, 'project' => $project, 'reload_pending' => ($mode === 'hub' && aspire_is_hub_reload_pending($cfg))]);
    }

    case 'update_project': {
        $id = (string)($input['id'] ?? '');
        $projects = aspire_load_projects();
        $found = false;
        foreach ($projects as &$p) {
            if ($p['id'] === $id) {
                if (isset($input['name'])) {
                    $newName = trim((string)$input['name']);
                    if ($newName !== '' && preg_match('/^[a-zA-Z0-9._-]+$/', $newName) && $newName !== ($p['name'] ?? '')) {
                        // Lock existing data_dir before renaming so persistent data stays attached
                        if (empty($p['data_dir'])) {
                            $p['data_dir'] = aspire_project_data_dir($p, $cfg);
                        }
                        $p['name'] = $newName;
                    }
                }
                if (isset($input['dashboard_port'])) {
                    $p['dashboard_port'] = max(1024, (int)$input['dashboard_port']);
                }
                if (array_key_exists('fixed_token', $input)) {
                    $p['fixed_token'] = trim((string)$input['fixed_token']);
                }
                if (isset($input['apphost'])) {
                    $p['apphost'] = trim((string)$input['apphost']);
                }
                if (isset($input['mode']) && in_array($input['mode'], ['hub', 'standalone'], true)) {
                    $p['mode'] = $input['mode'];
                }
                if (isset($input['explicit_start'])) {
                    $p['explicit_start'] = ($input['explicit_start'] === true || $input['explicit_start'] === 'true' || $input['explicit_start'] === '1');
                }
                if (isset($input['disable_proxy'])) {
                    $p['disable_proxy'] = ($input['disable_proxy'] === true || $input['disable_proxy'] === 'true' || $input['disable_proxy'] === '1');
                }
                if (isset($input['auto_start'])) {
                    $p['auto_start'] = ($input['auto_start'] === true || $input['auto_start'] === 'true' || $input['auto_start'] === '1');
                }
                if (isset($input['docker_persistent'])) {
                    $p['docker_persistent'] = ($input['docker_persistent'] === true || $input['docker_persistent'] === 'true' || $input['docker_persistent'] === '1');
                }
                if (array_key_exists('docker_args', $input)) {
                    $p['docker_args'] = trim((string)$input['docker_args']);
                }
                if (array_key_exists('docker_icon', $input)) {
                    $p['docker_icon'] = trim((string)$input['docker_icon']);
                }
                if (array_key_exists('health_check_path', $input)) {
                    $hc = trim((string)$input['health_check_path']);
                    $p['health_check_path'] = ($hc !== '' && $hc[0] !== '/') ? ('/' . $hc) : $hc;
                }
                if (array_key_exists('custom_command', $input)) {
                    $p['custom_command'] = trim((string)$input['custom_command']);
                }
                if (array_key_exists('custom_args', $input)) {
                    $p['custom_args'] = trim((string)$input['custom_args']);
                }
                if (array_key_exists('custom_workdir', $input)) {
                    $wd = rtrim(trim((string)$input['custom_workdir']), '/');
                    $p['custom_workdir'] = ($wd === '' || strpos($wd, '/mnt/') === 0) ? $wd : '';
                }
                if (array_key_exists('notes', $input)) {
                    $p['notes'] = mb_substr(trim((string)$input['notes']), 0, 200, 'UTF-8');
                }
                if (array_key_exists('tags', $input)) {
                    $rawTags = preg_split('/[,，;；]+/u', trim((string)$input['tags']));
                    $cleanTags = [];
                    foreach ($rawTags as $t) {
                        $t = mb_substr(trim($t, " \t\r\n#"), 0, 20, 'UTF-8');
                        if ($t !== '' && !in_array($t, $cleanTags, true)) {
                            $cleanTags[] = $t;
                            if (count($cleanTags) >= 6) break;
                        }
                    }
                    $p['tags'] = $cleanTags;
                }
                if (isset($input['pinned'])) {
                    $p['pinned'] = ($input['pinned'] === true || $input['pinned'] === 'true' || $input['pinned'] === '1');
                }
                if (isset($input['enable_terminal'])) {
                    $p['enable_terminal'] = ($input['enable_terminal'] === true || $input['enable_terminal'] === 'true' || $input['enable_terminal'] === '1');
                }
                if (isset($input['hub_references_json'])) {
                    $refList = json_decode((string)$input['hub_references_json'], true);
                    if (is_array($refList)) {
                        $validIds = [];
                        foreach ($projects as $cand) {
                            if (($cand['mode'] ?? 'standalone') === 'hub' && $cand['id'] !== $id) {
                                $validIds[$cand['id']] = true;
                            }
                        }
                        $cleanRefs = [];
                        foreach ($refList as $rid) {
                            $rid = (string)$rid;
                            if (isset($validIds[$rid]) && !in_array($rid, $cleanRefs, true)) {
                                $cleanRefs[] = $rid;
                            }
                        }
                        $p['hub_references'] = $cleanRefs;
                    }
                }
                if (isset($input['hub_wait_for'])) {
                    $p['hub_wait_for'] = ($input['hub_wait_for'] === true || $input['hub_wait_for'] === 'true' || $input['hub_wait_for'] === '1');
                }
                if (isset($input['docker_image'])) {
                    $imgVal = trim((string)$input['docker_image']);
                    if ($imgVal !== '') {
                        $parsed = aspire_parse_docker_image_ref($imgVal);
                        $p['docker_image'] = $parsed['image'];
                        if (!isset($input['docker_tag']) || trim((string)$input['docker_tag']) === '') {
                            $p['docker_tag'] = $parsed['tag'];
                        }
                    }
                }
                if (isset($input['docker_tag'])) {
                    $tagVal = trim((string)$input['docker_tag']);
                    if ($tagVal !== '') {
                        $p['docker_tag'] = $tagVal;
                    }
                }
                if (isset($input['docker_ports_json'])) {
                    $dpList = json_decode((string)$input['docker_ports_json'], true);
                    if (is_array($dpList)) {
                        $cleanPorts = [];
                        foreach ($dpList as $dp) {
                            $cPort = (int)($dp['container'] ?? 0);
                            $hPort = (int)($dp['host'] ?? 0);
                            $sch = strtolower(trim((string)($dp['scheme'] ?? 'http')));
                            if (!in_array($sch, ['http', 'https', 'tcp'], true)) {
                                $sch = 'http';
                            }
                            if ($cPort >= 1 && $cPort <= 65535) {
                                $cleanPorts[] = ['host' => max(0, $hPort), 'container' => $cPort, 'scheme' => $sch];
                            }
                        }
                        $p['docker_ports'] = $cleanPorts;
                    }
                }
                if (isset($input['docker_volumes_json'])) {
                    $dvList = json_decode((string)$input['docker_volumes_json'], true);
                    if (is_array($dvList)) {
                        $dataDir = aspire_project_data_dir($p, $cfg);
                        $cleanVols = [];
                        foreach ($dvList as $dv) {
                            $hVol = trim((string)($dv['host'] ?? ''));
                            $cVol = trim((string)($dv['container'] ?? ''));
                            if ($cVol === '' || $cVol[0] !== '/') continue;
                            if ($hVol === '' || strpos($hVol, '/mnt/') !== 0) {
                                $sub = trim(preg_replace('/[^a-zA-Z0-9._-]+/', '_', trim($cVol, '/')), '_') ?: 'data';
                                $hVol = rtrim($dataDir, '/') . '/' . $sub;
                            }
                            if (!is_dir($hVol)) @mkdir($hVol, 0755, true);
                            $cleanVols[] = ['host' => $hVol, 'container' => $cVol];
                        }
                        $p['docker_volumes'] = $cleanVols;
                    }
                }
                if (!empty($input['switch_runtime'])) {
                    $targetRt = trim((string)$input['switch_runtime']);
                    if ($targetRt === 'docker' && !empty($p['dockerfile'])) {
                        if (!in_array($p['project_type'] ?? '', ['docker-dockerfile', 'docker-compose', 'docker-image'], true)) {
                            $p['native_project_type'] = $p['project_type'] ?? '';
                            $p['native_project_type_label'] = $p['project_type_label'] ?? '';
                        }
                        $p['mode'] = 'hub';
                        $p['project_type'] = 'docker-dockerfile';
                        $p['project_type_label'] = 'Docker (Dockerfile)';
                        // Auto-populate ports/volumes from Dockerfile if currently empty
                        if (empty($p['docker_ports']) || empty($p['docker_volumes'])) {
                            $det = aspire_run_script('project.sh', ['detect', $p['path'] ?? '']);
                            $dataDir = aspire_project_data_dir($p, $cfg);
                            if (empty($p['docker_ports']) && !empty($det['docker_ports'])) {
                                $rawP = array_filter(array_map('trim', explode(',', (string)$det['docker_ports'])));
                                $p['docker_ports'] = aspire_build_default_docker_ports($rawP, $projects, $cfg);
                            }
                            if (empty($p['docker_volumes']) && !empty($det['docker_volumes'])) {
                                $rawV = array_filter(array_map('trim', explode(',', (string)$det['docker_volumes'])));
                                $p['docker_volumes'] = aspire_build_default_docker_volumes($rawV, $dataDir);
                            }
                        }
                    } elseif ($targetRt === 'compose' && !empty($p['compose_file'])) {
                        if (!in_array($p['project_type'] ?? '', ['docker-dockerfile', 'docker-compose', 'docker-image'], true)) {
                            $p['native_project_type'] = $p['project_type'] ?? '';
                            $p['native_project_type_label'] = $p['project_type_label'] ?? '';
                        }
                        $p['mode'] = 'standalone';
                        $p['project_type'] = 'docker-compose';
                        $p['project_type_label'] = 'Docker Compose 多容器项目';
                    } elseif ($targetRt === 'native') {
                        if (!empty($p['native_project_type'])) {
                            $p['mode'] = 'hub';
                            $p['project_type'] = $p['native_project_type'];
                            $p['project_type_label'] = $p['native_project_type_label'] ?: $p['native_project_type'];
                        } elseif (!empty($p['path'])) {
                            $det = aspire_run_script('project.sh', ['detect', $p['path']]);
                            if (!empty($det['ok'])) {
                                $p['mode'] = $det['mode'] ?? 'hub';
                                $p['project_type'] = $det['project_type'] ?? 'unknown';
                                $p['project_type_label'] = $det['project_type_label'] ?? '通用项目';
                            }
                        }
                    }
                }
                $found = true;
                break;
            }
        }
        unset($p);
        if (!$found) {
            json_response(['ok' => false, 'error' => 'Project not found.'], 404);
        }
        aspire_save_projects($projects);
        aspire_sync_hub($projects, $cfg);
        json_response(['ok' => true, 'reload_pending' => aspire_is_hub_reload_pending($cfg)]);
    }

    case 'redetect_project': {
        $id = (string)($input['id'] ?? '');
        $projects = aspire_load_projects();
        $updated = null;
        foreach ($projects as &$p) {
            if ($p['id'] === $id) {
                if (($p['project_type'] ?? '') === 'docker-image') {
                    json_response(['ok' => true, 'project' => $p, 'reload_pending' => false]);
                }
                $res = aspire_run_script('project.sh', ['detect', $p['path'] ?? '']);
                if (empty($res['ok'])) {
                    json_response($res, 400);
                }
                $p['mode'] = $res['mode'] ?? $p['mode'];
                $p['project_type'] = $res['project_type'] ?? 'unknown';
                $p['project_type_label'] = $res['project_type_label'] ?? '通用项目';
                $p['apphost'] = $res['apphost'] ?? '';
                $p['csproj'] = $res['csproj'] ?? '';
                $p['dockerfile'] = $res['dockerfile'] ?? '';
                $p['compose_file'] = $res['compose_file'] ?? '';
                if (!empty($res['sdk'])) {
                    $p['sdk_version'] = $res['sdk'];
                }
                $updated = $p;
                break;
            }
        }
        unset($p);
        if ($updated === null) {
            json_response(['ok' => false, 'error' => 'Project not found.'], 404);
        }
        aspire_save_projects($projects);
        aspire_sync_hub($projects, $cfg);
        json_response(['ok' => true, 'project' => $updated, 'reload_pending' => aspire_is_hub_reload_pending($cfg)]);
    }

    case 'save_project_env': {
        $id = (string)($input['id'] ?? '');
        $envJson = (string)($input['env_json'] ?? '{}');
        $decoded = json_decode($envJson, true);
        if (!is_array($decoded)) {
            json_response(['ok' => false, 'error' => 'Invalid env_json payload.'], 400);
        }
        $cleanEnv = [];
        foreach ($decoded as $k => $v) {
            $key = trim((string)$k);
            if ($key === '') continue;
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $key)) {
                json_response(['ok' => false, 'error' => "环境变量名不合法: {$key}（仅允许字母、数字、下划线，且不能以数字开头）"], 400);
            }
            $cleanEnv[$key] = (string)$v;
        }
        $projects = aspire_load_projects();
        $found = false;
        $composeDir = '';
        foreach ($projects as &$p) {
            if ($p['id'] === $id) {
                $p['env_vars'] = $cleanEnv;
                if (($p['project_type'] ?? '') === 'docker-compose') {
                    $composeDir = (string)($p['path'] ?? '');
                }
                $found = true;
                break;
            }
        }
        unset($p);
        if (!$found) {
            json_response(['ok' => false, 'error' => 'Project not found.'], 404);
        }
        aspire_save_projects($projects);
        aspire_write_project_env_file($id, $cleanEnv);
        if ($composeDir !== '') {
            aspire_sync_compose_dotenv($composeDir, $cleanEnv);
        }
        aspire_sync_hub($projects, $cfg);
        json_response(['ok' => true, 'count' => count($cleanEnv), 'reload_pending' => aspire_is_hub_reload_pending($cfg)]);
    }

    case 'inspect_project_file': {
        $id = (string)($input['id'] ?? '');
        $kind = trim((string)($input['kind'] ?? 'dockerfile'));
        $projects = aspire_load_projects();
        $target = null;
        foreach ($projects as $p) {
            if ($p['id'] === $id) {
                $target = $p;
                break;
            }
        }
        if ($target === null) {
            json_response(['ok' => false, 'error' => 'Project not found.'], 404);
        }
        $dir = rtrim((string)($target['path'] ?? ''), '/');
        $resolveAppsettings = static function (array $proj, string $rootDir): string {
            $candidates = [];
            if (!empty($proj['csproj'])) $candidates[] = dirname($proj['csproj']) . '/appsettings.json';
            if (!empty($proj['apphost'])) $candidates[] = dirname($proj['apphost']) . '/appsettings.json';
            if ($rootDir !== '') $candidates[] = $rootDir . '/appsettings.json';
            foreach ($candidates as $cand) {
                if (strpos($cand, '/mnt/') === 0 && is_file($cand)) return $cand;
            }
            return ($rootDir !== '' && strpos($rootDir, '/mnt/') === 0 && is_dir($rootDir)) ? ($rootDir . '/appsettings.json') : '';
        };
        $availKinds = [];
        if ($dir !== '' && strpos($dir, '/mnt/') === 0 && is_dir($dir)) {
            $availKinds[] = ['kind' => 'dotenv', 'label' => '.env'];
            $appJson = $resolveAppsettings($target, $dir);
            if ($appJson !== '' && (is_file($appJson) || str_starts_with((string)($target['project_type'] ?? ''), 'dotnet-') || str_starts_with((string)($target['project_type'] ?? ''), 'aspire-'))) {
                $availKinds[] = ['kind' => 'appsettings', 'label' => 'appsettings.json'];
            }
        }
        if (!empty($target['dockerfile']) && is_file($target['dockerfile'])) {
            $availKinds[] = ['kind' => 'dockerfile', 'label' => 'Dockerfile'];
        }
        if (!empty($target['compose_file']) && is_file($target['compose_file'])) {
            $availKinds[] = ['kind' => 'compose', 'label' => 'docker-compose.yml'];
        }

        if ($kind === 'dotenv') {
            if ($dir === '' || strpos($dir, '/mnt/') !== 0 || !is_dir($dir)) {
                json_response(['ok' => false, 'error' => '项目目录无效。'], 400);
            }
            $filePath = $dir . '/.env';
            if (($pathErr = aspire_validate_file_under_root($filePath, $dir)) !== null) {
                json_response(['ok' => false, 'error' => $pathErr], 400);
            }
            $content = is_file($filePath) ? (string)@file_get_contents($filePath, false, null, 0, 131072) : "# .env for {$target['name']}\n";
            json_response(['ok' => true, 'path' => $filePath, 'content' => $content, 'available_kinds' => $availKinds]);
        }
        if ($kind === 'appsettings') {
            $filePath = $resolveAppsettings($target, $dir);
            if ($filePath === '' || strpos($filePath, '/mnt/') !== 0) {
                json_response(['ok' => false, 'error' => '未找到有效的 appsettings.json 路径。'], 404);
            }
            $appRoot = $dir !== '' ? $dir : rtrim((string)($cfg['PROJECTS_DIR'] ?? ''), '/');
            if (($pathErr = aspire_validate_file_under_root($filePath, $appRoot)) !== null) {
                json_response(['ok' => false, 'error' => $pathErr], 400);
            }
            $content = is_file($filePath) ? (string)@file_get_contents($filePath, false, null, 0, 131072) : "{\n  \"Logging\": {\n    \"LogLevel\": {\n      \"Default\": \"Information\"\n    }\n  }\n}\n";
            json_response(['ok' => true, 'path' => $filePath, 'content' => $content, 'available_kinds' => $availKinds]);
        }
        $filePath = ($kind === 'compose') ? (string)($target['compose_file'] ?? '') : (string)($target['dockerfile'] ?? '');
        if ($filePath === '' || strpos($filePath, '/mnt/') !== 0 || !is_file($filePath)) {
            json_response(['ok' => false, 'error' => '未找到对应的配置文件。'], 404);
        }
        $fileRoot = $dir !== '' ? $dir : rtrim((string)($cfg['PROJECTS_DIR'] ?? ''), '/');
        if (($pathErr = aspire_validate_file_under_root($filePath, $fileRoot)) !== null) {
            json_response(['ok' => false, 'error' => $pathErr], 400);
        }
        $content = (string)@file_get_contents($filePath, false, null, 0, 131072);
        json_response(['ok' => true, 'path' => $filePath, 'content' => $content, 'available_kinds' => $availKinds]);
    }

    case 'save_project_file': {
        $id = (string)($input['id'] ?? '');
        $kind = trim((string)($input['kind'] ?? 'compose'));
        $content = (string)($input['content'] ?? '');
        $projects = aspire_load_projects();
        $target = null;
        foreach ($projects as $p) {
            if ($p['id'] === $id) {
                $target = $p;
                break;
            }
        }
        if ($target === null) {
            json_response(['ok' => false, 'error' => 'Project not found.'], 404);
        }
        if ($kind === 'dotenv') {
            $dir = rtrim((string)($target['path'] ?? ''), '/');
            if ($dir === '' || strpos($dir, '/mnt/') !== 0 || !is_dir($dir)) {
                json_response(['ok' => false, 'error' => '项目目录无效。'], 400);
            }
            $filePath = $dir . '/.env';
            if (($pathErr = aspire_validate_file_under_root($filePath, $dir)) !== null) {
                json_response(['ok' => false, 'error' => $pathErr], 400);
            }
            $normalized = str_replace("\r\n", "\n", $content);
            if (file_put_contents($filePath, rtrim($normalized) . "\n", LOCK_EX) === false) {
                json_response(['ok' => false, 'error' => "保存失败: {$filePath}"], 500);
            }
            @chmod($filePath, 0600);
            json_response(['ok' => true, 'path' => $filePath]);
        }
        if ($kind === 'appsettings') {
            $decoded = json_decode($content, true);
            if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
                json_response(['ok' => false, 'error' => 'JSON 语法错误: ' . json_last_error_msg()], 400);
            }
            $dir = rtrim((string)($target['path'] ?? ''), '/');
            $appRoot = $dir !== '' ? $dir : rtrim((string)($cfg['PROJECTS_DIR'] ?? ''), '/');
            $candidates = [];
            if (!empty($target['csproj'])) $candidates[] = dirname($target['csproj']) . '/appsettings.json';
            if (!empty($target['apphost'])) $candidates[] = dirname($target['apphost']) . '/appsettings.json';
            if ($dir !== '') $candidates[] = $dir . '/appsettings.json';
            $filePath = '';
            foreach ($candidates as $cand) {
                if (strpos($cand, '/mnt/') === 0 && is_file($cand) && aspire_validate_file_under_root($cand, $appRoot) === null) {
                    $filePath = $cand;
                    break;
                }
            }
            if ($filePath === '' && $dir !== '' && strpos($dir, '/mnt/') === 0 && is_dir($dir)) {
                $filePath = $dir . '/appsettings.json';
            }
            $pathErr = null;
            if ($filePath === '' || ($pathErr = aspire_validate_file_under_root($filePath, $appRoot)) !== null) {
                json_response(['ok' => false, 'error' => $pathErr ?: '目标 appsettings.json 路径非法。'], 400);
            }
            $normalized = str_replace("\r\n", "\n", $content);
            if (file_put_contents($filePath, rtrim($normalized) . "\n", LOCK_EX) === false) {
                json_response(['ok' => false, 'error' => "保存失败: {$filePath}"], 500);
            }
            json_response(['ok' => true, 'path' => $filePath]);
        }
        $filePath = ($kind === 'compose') ? (string)($target['compose_file'] ?? '') : (string)($target['dockerfile'] ?? '');
        if ($filePath === '' || strpos($filePath, '/mnt/') !== 0 || !is_file($filePath)) {
            json_response(['ok' => false, 'error' => '目标配置文件不存在或路径非法。'], 400);
        }
        $fileRoot = rtrim((string)($target['path'] ?? ''), '/');
        if ($fileRoot === '') {
            $fileRoot = rtrim((string)($cfg['PROJECTS_DIR'] ?? ''), '/');
        }
        if (($pathErr = aspire_validate_file_under_root($filePath, $fileRoot)) !== null) {
            json_response(['ok' => false, 'error' => $pathErr], 400);
        }
        $normalized = str_replace("\r\n", "\n", $content);
        if (file_put_contents($filePath, rtrim($normalized) . "\n", LOCK_EX) === false) {
            json_response(['ok' => false, 'error' => "保存失败: {$filePath}"], 500);
        }
        json_response(['ok' => true, 'path' => $filePath]);
    }

    case 'hub_resource_action': {
        $resource = trim((string)($input['resource'] ?? ''));
        $cmd = trim((string)($input['command'] ?? ''));
        $res = aspire_run_script('hub.sh', ['resource', $resource, $cmd]);
        json_response($res, !empty($res['ok']) ? 200 : 500);
    }

    case 'hub_restart_unhealthy': {
        $desc = aspire_run_script('hub.sh', ['describe']);
        $rawList = [];
        if (isset($desc['resources']) && is_array($desc['resources'])) {
            $rawList = $desc['resources'];
        } elseif (is_array($desc) && array_is_list($desc)) {
            $rawList = $desc;
        }
        $restarted = [];
        $failed = [];
        foreach ($rawList as $item) {
            if (!is_array($item)) continue;
            $rName = (string)($item['name'] ?? ($item['Name'] ?? ''));
            if ($rName === '') continue;
            $state = strtolower((string)($item['state'] ?? ($item['State'] ?? '')));
            $health = strtolower((string)($item['healthStatus'] ?? ($item['HealthStatus'] ?? '')));
            $isUnhealthy = ($health === 'unhealthy') || in_array($state, ['exited', 'failedtostart', 'finished', 'runtimeunhealthy'], true);
            if (!$isUnhealthy) continue;
            $rr = aspire_run_script('hub.sh', ['resource', $rName, 'restart']);
            if (!empty($rr['ok'])) {
                $restarted[] = $rName;
            } else {
                $failed[] = $rName;
            }
        }
        json_response([
            'ok' => true,
            'restarted' => $restarted,
            'failed' => $failed,
            'total_checked' => count($rawList),
        ]);
    }

    case 'hub_resource_logs': {
        $resource = trim((string)($input['resource'] ?? ''));
        $lines = (string)min(500, max(20, (int)($input['lines'] ?? 150)));
        $res = aspire_run_script('hub.sh', ['resource-logs', $resource, $lines]);
        json_response($res, !empty($res['ok']) ? 200 : 500);
    }

    case 'list_branches':
    case 'checkout_branch':
    case 'pull_project':
    case 'pull_and_rebuild':
    case 'build_project':
    case 'start_project':
    case 'stop_project':
    case 'project_logs':
    case 'delete_project': {
        $id = (string)($input['id'] ?? ($_GET['id'] ?? ''));
        $projects = aspire_load_projects();
        $target = null;
        $targetIndex = -1;
        foreach ($projects as $idx => $p) {
            if ($p['id'] === $id) {
                $target = $p;
                $targetIndex = $idx;
                break;
            }
        }
        if ($target === null) {
            json_response(['ok' => false, 'error' => 'Project not found.'], 404);
        }

        if ($action === 'list_branches') {
            $res = aspire_run_script('project.sh', ['branches', $target['path']]);
            json_response($res);
        } elseif ($action === 'checkout_branch') {
            $branch = trim((string)($input['branch'] ?? ''));
            $res = aspire_run_script('project.sh', ['checkout', $target['path'], $branch]);
            json_response($res);
        } elseif ($action === 'pull_project') {
            $res = aspire_run_script('project.sh', ['pull', $target['path']]);
            json_response($res);
        } elseif ($action === 'pull_and_rebuild') {
            $pullRes = aspire_run_script('project.sh', ['pull', $target['path']]);
            if (empty($pullRes['ok'])) {
                json_response($pullRes, 500);
            }
            $tType = $target['project_type'] ?? '';
            if ($tType === 'docker-compose') {
                $dataDir = aspire_project_data_dir($target, $cfg);
                $buildRes = aspire_run_script('project.sh', ['compose-start', $target['id'], $target['path'], $target['compose_file'] ?? '', $dataDir, 'true']);
                $buildRes['restarted'] = !empty($buildRes['ok']);
            } else {
                $buildTarget = ($tType === 'docker-dockerfile')
                    ? ($target['dockerfile'] ?? '')
                    : (!empty($target['apphost']) ? $target['apphost'] : ($target['csproj'] ?? ''));
                $isHub = (($target['mode'] ?? 'standalone') === 'hub');
                $hubResource = '';
                if ($isHub) {
                    $usedNames = [];
                    foreach ($projects as $item) {
                        if (($item['mode'] ?? 'standalone') !== 'hub') continue;
                        $rn = aspire_sanitize_resource_name($item['name'] ?? 'project', $usedNames);
                        if ($item['id'] === $target['id']) {
                            $hubResource = $rn;
                            break;
                        }
                    }
                }
                $buildRes = aspire_run_script('project.sh', ['build', $target['id'], $target['path'] ?? '', $buildTarget, $hubResource, $tType]);
            }
            $combinedLog = "=== Git Pull ===\n" . ($pullRes['log'] ?? '') . "\n\n=== Build & Restart ===\n" . ($buildRes['log'] ?? '');
            $buildRes['log'] = $combinedLog;
            $buildRes['branch'] = $pullRes['branch'] ?? '';
            $buildRes['commit'] = $pullRes['commit'] ?? '';
            json_response($buildRes, !empty($buildRes['ok']) ? 200 : 500);
        } elseif ($action === 'build_project') {
            $tType = $target['project_type'] ?? '';
            if ($tType === 'docker-compose') {
                $dataDir = aspire_project_data_dir($target, $cfg);
                $res = aspire_run_script('project.sh', ['compose-start', $target['id'], $target['path'], $target['compose_file'] ?? '', $dataDir, 'true']);
                $res['restarted'] = !empty($res['ok']);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            }
            $buildTarget = ($tType === 'docker-image')
                ? (($target['docker_image'] ?? '') . ':' . ($target['docker_tag'] ?? 'latest'))
                : (($tType === 'docker-dockerfile')
                    ? ($target['dockerfile'] ?? '')
                    : (!empty($target['apphost']) ? $target['apphost'] : ($target['csproj'] ?? '')));
            $isHub = (($target['mode'] ?? 'standalone') === 'hub');
            if ($isHub) {
                // Compute deterministic Hub resource name matching aspire_sync_hub
                $usedNames = [];
                $hubResource = '';
                foreach ($projects as $item) {
                    if (($item['mode'] ?? 'standalone') !== 'hub') continue;
                    $rn = aspire_sanitize_resource_name($item['name'] ?? 'project', $usedNames);
                    if ($item['id'] === $target['id']) {
                        $hubResource = $rn;
                        break;
                    }
                }
                $res = aspire_run_script('project.sh', ['build', $target['id'], $target['path'] ?? '', $buildTarget, $hubResource, $tType]);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            } else {
                // Standalone project: stop if running -> build -> restart if it was running
                $st = aspire_run_script('project.sh', ['status', $target['id'], $target['path']]);
                $wasRunning = !empty($st['running']);
                if ($wasRunning) {
                    aspire_run_script('project.sh', ['stop', $target['id']]);
                }
                $res = aspire_run_script('project.sh', ['build', $target['id'], $target['path'], $buildTarget, '', $tType]);
                if (!empty($res['ok']) && $wasRunning) {
                    $token = !empty($target['fixed_token']) ? $target['fixed_token'] : $cfg['DEFAULT_DASHBOARD_TOKEN'];
                    $port = (string)($target['dashboard_port'] ?? $cfg['DEFAULT_DASHBOARD_PORT_BASE']);
                    $dataDir = aspire_project_data_dir($target, $cfg);
                    $startRes = aspire_run_script('project.sh', [
                        'start',
                        $target['id'],
                        $target['path'],
                        $target['apphost'] ?? '',
                        $port,
                        $token,
                        $cfg['DASHBOARD_BIND_HOST'],
                        $cfg['ALLOW_UNSECURED_TRANSPORT'],
                        $dataDir,
                    ]);
                    $res['restarted'] = !empty($startRes['ok']);
                }
                json_response($res, !empty($res['ok']) ? 200 : 500);
            }
        } elseif ($action === 'start_project') {
            $dataDir = aspire_project_data_dir($target, $cfg);
            if (($target['project_type'] ?? '') === 'docker-compose') {
                $res = aspire_run_script('project.sh', [
                    'compose-start',
                    $target['id'],
                    $target['path'],
                    $target['compose_file'] ?? '',
                    $dataDir,
                    'false',
                ]);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            }
            $token = !empty($target['fixed_token']) ? $target['fixed_token'] : $cfg['DEFAULT_DASHBOARD_TOKEN'];
            $port = (string)($target['dashboard_port'] ?? $cfg['DEFAULT_DASHBOARD_PORT_BASE']);
            $res = aspire_run_script('project.sh', [
                'start',
                $target['id'],
                $target['path'],
                $target['apphost'] ?? '',
                $port,
                $token,
                $cfg['DASHBOARD_BIND_HOST'],
                $cfg['ALLOW_UNSECURED_TRANSPORT'],
                $dataDir,
            ]);
            json_response($res);
        } elseif ($action === 'stop_project') {
            if (($target['project_type'] ?? '') === 'docker-compose') {
                $res = aspire_run_script('project.sh', ['compose-stop', $target['id'], $target['path'], $target['compose_file'] ?? '']);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            }
            $res = aspire_run_script('project.sh', ['stop', $target['id']]);
            json_response($res);
        } elseif ($action === 'project_logs') {
            $lines = (string)min(500, max(20, (int)($input['lines'] ?? $_GET['lines'] ?? 150)));
            if (($target['project_type'] ?? '') === 'docker-compose') {
                $res = aspire_run_script('project.sh', ['compose-logs', $target['id'], $target['path'], $target['compose_file'] ?? '', $lines]);
                json_response($res);
            }
            $res = aspire_run_script('project.sh', ['logs', $target['id'], $lines]);
            json_response($res);
        } elseif ($action === 'delete_project') {
            $wasHub = (($target['mode'] ?? 'standalone') === 'hub');
            $deleteFiles = (!empty($input['delete_files']) && $input['delete_files'] !== 'false');
            $reloadHub = (!empty($input['reload_hub']) && $input['reload_hub'] !== 'false');

            // Count remaining Hub projects after removal
            $remainingHub = 0;
            foreach ($projects as $idx => $item) {
                if ($idx !== $targetIndex && ($item['mode'] ?? 'standalone') === 'hub') {
                    $remainingHub++;
                }
            }

            if (!$wasHub) {
                if (($target['project_type'] ?? '') === 'docker-compose') {
                    aspire_run_script('project.sh', ['compose-stop', $target['id'], $target['path'] ?? '', $target['compose_file'] ?? '']);
                } else {
                    aspire_run_script('project.sh', ['stop', $target['id']]);
                }
            } else {
                // Clean up persistent/named Docker container if this was a Docker Hub resource
                $tType = $target['project_type'] ?? '';
                if ($tType === 'docker-dockerfile' || $tType === 'docker-image') {
                    $usedNames = [];
                    foreach ($projects as $item) {
                        if (($item['mode'] ?? 'standalone') !== 'hub') continue;
                        $rn = aspire_sanitize_resource_name($item['name'] ?? 'project', $usedNames);
                        if ($item['id'] === $target['id']) {
                            aspire_run_script('project.sh', ['docker-rm', 'aspire-hub-' . $rn]);
                            break;
                        }
                    }
                }
                if ($remainingHub === 0 || $reloadHub) {
                    // Stop Hub first when removing last Hub project or when user explicitly requested immediate reload
                    aspire_run_script('hub.sh', ['stop']);
                }
            }

            if ($deleteFiles && !empty($target['path']) && is_dir($target['path'])) {
                if (aspire_is_safe_delete_path((string)$target['path'], $cfg)) {
                    exec('rm -rf ' . escapeshellarg($target['path']));
                }
            }

            aspire_write_project_env_file($target['id'], []);
            array_splice($projects, $targetIndex, 1);
            aspire_save_projects($projects);
            aspire_sync_hub($projects, $cfg);

            $hubReloaded = false;
            $hubStopped = ($wasHub && $remainingHub === 0);
            if ($wasHub && $remainingHub > 0 && $reloadHub) {
                $res = aspire_run_script('hub.sh', [
                    'start',
                    (string)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?: '18888'),
                    $cfg['DEFAULT_DASHBOARD_TOKEN'] ?? '',
                    $cfg['DASHBOARD_BIND_HOST'] ?? '0.0.0.0',
                    $cfg['ALLOW_UNSECURED_TRANSPORT'] ?? 'true',
                ]);
                $hubReloaded = !empty($res['ok']);
            }

            json_response([
                'ok' => true,
                'hub_stopped' => $hubStopped,
                'hub_reloaded' => $hubReloaded,
                'reload_pending' => (!$hubStopped && !$hubReloaded && $wasHub && aspire_is_hub_reload_pending($cfg)),
            ]);
        }
        break;
    }

    case 'batch_project_action': {
        $cmd = trim((string)($input['command'] ?? ''));
        if (!in_array($cmd, ['start', 'stop'], true)) {
            json_response(['ok' => false, 'error' => 'Unsupported batch command.'], 400);
        }
        $idsRaw = $input['ids'] ?? '';
        if (is_array($idsRaw)) {
            $ids = array_values(array_filter(array_map('strval', $idsRaw)));
        } else {
            $ids = array_values(array_filter(array_map('trim', explode(',', (string)$idsRaw))));
        }
        if (count($ids) === 0) {
            json_response(['ok' => false, 'error' => '未选择任何项目。'], 400);
        }
        $projects = aspire_load_projects();
        // Deterministic Hub resource names matching aspire_sync_hub()
        $hubNames = [];
        $usedNames = [];
        foreach ($projects as $item) {
            if (($item['mode'] ?? 'standalone') !== 'hub') continue;
            $hubNames[$item['id']] = aspire_sanitize_resource_name($item['name'] ?? 'project', $usedNames);
        }
        $results = [];
        $okCount = 0;
        foreach ($ids as $pid) {
            $target = null;
            foreach ($projects as $p) {
                if (($p['id'] ?? '') === $pid) { $target = $p; break; }
            }
            if ($target === null) {
                $results[] = ['id' => $pid, 'name' => $pid, 'ok' => false, 'error' => 'Project not found.'];
                continue;
            }
            $name = (string)($target['name'] ?? $pid);
            $isHub = (($target['mode'] ?? 'standalone') === 'hub');
            $ptype = (string)($target['project_type'] ?? '');
            $res = ['ok' => false, 'error' => 'Unsupported project mode.'];
            if ($isHub) {
                $rName = $hubNames[$pid] ?? '';
                if ($rName === '') {
                    $res = ['ok' => false, 'error' => 'Hub resource name unavailable.'];
                } else {
                    $res = aspire_run_script('hub.sh', ['resource', $rName, $cmd]);
                }
            } elseif ($cmd === 'start') {
                $dataDir = aspire_project_data_dir($target, $cfg);
                if ($ptype === 'docker-compose') {
                    $res = aspire_run_script('project.sh', ['compose-start', $pid, $target['path'] ?? '', $target['compose_file'] ?? '', $dataDir, 'false']);
                } else {
                    $token = !empty($target['fixed_token']) ? $target['fixed_token'] : $cfg['DEFAULT_DASHBOARD_TOKEN'];
                    $port = (string)($target['dashboard_port'] ?? $cfg['DEFAULT_DASHBOARD_PORT_BASE']);
                    $res = aspire_run_script('project.sh', ['start', $pid, $target['path'] ?? '', $target['apphost'] ?? '', $port, $token, $cfg['DASHBOARD_BIND_HOST'], $cfg['ALLOW_UNSECURED_TRANSPORT'], $dataDir]);
                }
            } else {
                if ($ptype === 'docker-compose') {
                    $res = aspire_run_script('project.sh', ['compose-stop', $pid, $target['path'] ?? '', $target['compose_file'] ?? '']);
                } else {
                    $res = aspire_run_script('project.sh', ['stop', $pid]);
                }
            }
            $ok = !empty($res['ok']);
            if ($ok) $okCount++;
            $results[] = ['id' => $pid, 'name' => $name, 'ok' => $ok, 'error' => $ok ? null : (string)($res['error'] ?? '操作失败')];
        }
        json_response(['ok' => true, 'command' => $cmd, 'total' => count($ids), 'succeeded' => $okCount, 'results' => $results]);
    }

    default:
        if (aspire_handle_extra_action($action, $input, $cfg, $host)) {
            exit;
        }
        json_response(['ok' => false, 'error' => "Unknown action: {$action}"], 400);
}
