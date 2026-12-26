<?php
/**
 * Aspire Unraid Plugin - AJAX JSON API Endpoint
 */
@set_time_limit(300);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';

function json_response(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Parse JSON body or form POST/GET
$input = $_POST;
if (empty($input)) {
    $rawBody = file_get_contents('php://input');
    if ($rawBody) {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $input = $decoded;
        }
    }
}

$action = $input['action'] ?? ($_GET['action'] ?? '');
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
        $newCfg['ASPIRE_LOCALE_OVERRIDE'] = trim((string)($input['ASPIRE_LOCALE_OVERRIDE'] ?? $cfg['ASPIRE_LOCALE_OVERRIDE']));
        $newCfg['AUTO_START_PROJECTS'] = (!empty($input['AUTO_START_PROJECTS']) && $input['AUTO_START_PROJECTS'] !== 'false') ? 'true' : 'false';
        $newCfg['PROXY_ENABLED'] = (!empty($input['PROXY_ENABLED']) && $input['PROXY_ENABLED'] !== 'false') ? 'true' : 'false';
        $newCfg['HTTP_PROXY_URL'] = trim((string)($input['HTTP_PROXY_URL'] ?? $cfg['HTTP_PROXY_URL']));
        $newCfg['HTTPS_PROXY_URL'] = trim((string)($input['HTTPS_PROXY_URL'] ?? $cfg['HTTPS_PROXY_URL']));
        $newCfg['NO_PROXY_LIST'] = trim((string)($input['NO_PROXY_LIST'] ?? $cfg['NO_PROXY_LIST'])) ?: 'localhost,127.0.0.1,::1,192.168.0.0/16,10.0.0.0/8,172.16.0.0/12,.local';

        if (!aspire_save_config($newCfg)) {
            json_response(['ok' => false, 'error' => 'Failed to write config file to /boot/config/plugins/aspire-unraid/.'], 500);
        }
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
        $apphostContent = is_file($apphostFile) ? (string)@file_get_contents($apphostFile) : '(apphost.cs 尚未生成，请点击「同步编排并重载」)';
        $runJsonContent = is_file($runJsonFile) ? (string)@file_get_contents($runJsonFile) : '(apphost.run.json 尚未生成)';
        json_response([
            'ok' => true,
            'apphost_path' => $apphostFile,
            'apphost_cs' => $apphostContent,
            'apphost_run_json' => $runJsonContent,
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

        $usedHubNames = [];
        $enriched = [];
        foreach ($projects as $p) {
            $status = aspire_run_script('project.sh', ['status', $p['id'], $p['path'] ?? '']);
            $running = !empty($status['running']);
            $port = (int)($p['dashboard_port'] ?? 18888);
            $token = !empty($p['fixed_token']) ? $p['fixed_token'] : $cfg['DEFAULT_DASHBOARD_TOKEN'];
            $dashboardReady = $running ? aspire_probe_port($port) : false;

            $p['running'] = $running;
            $p['pid'] = $status['pid'] ?? 0;
            $p['git_branch'] = $status['branch'] ?? ($p['git_branch'] ?? '');
            $p['git_commit'] = $status['commit'] ?? '';
            $p['git_dirty'] = (int)($status['dirty'] ?? 0);
            $p['env_vars'] = isset($p['env_vars']) && is_array($p['env_vars']) ? $p['env_vars'] : [];
            $p['data_dir'] = aspire_project_data_dir($p, $cfg);
            $p['hub_running'] = $hubRunning;
            $p['hub_dashboard_login_url'] = $hubLoginUrl;
            if (($p['mode'] ?? 'standalone') === 'hub') {
                $resName = aspire_sanitize_resource_name($p['name'] ?? 'project', $usedHubNames);
                $p['hub_resource_name'] = $resName;
                if (isset($liveResources[$resName])) {
                    $lr = $liveResources[$resName];
                    $p['hub_state'] = $lr['state'] ?? '';
                    $p['hub_health'] = $lr['healthStatus'] ?? '';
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

        if ($name === '' || !preg_match('/^[a-zA-Z0-9._-]+$/', $name)) {
            json_response(['ok' => false, 'error' => 'Invalid project name (use letters, numbers, ., _, -).'], 400);
        }
        if ($err = aspire_validate_unraid_path($parentDir)) {
            json_response(['ok' => false, 'error' => $err], 400);
        }

        $targetDir = $parentDir . '/' . $name;
        $res = aspire_run_script('project.sh', ['new', $name, $template, $targetDir, $sdkVersion, $initGit]);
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
        $project = [
            'id' => uniqid('proj_', true),
            'name' => $res['name'] ?? basename($localPath),
            'path' => $localPath,
            'mode' => $mode,
            'project_type' => $res['project_type'] ?? 'unknown',
            'project_type_label' => $res['project_type_label'] ?? '通用项目',
            'apphost' => $res['apphost'] ?? '',
            'csproj' => $res['csproj'] ?? '',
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
        $project = [
            'id' => uniqid('proj_', true),
            'name' => $name ?: basename($localPath),
            'path' => $localPath,
            'mode' => $mode,
            'project_type' => $res['project_type'] ?? 'unknown',
            'project_type_label' => $res['project_type_label'] ?? '通用项目',
            'apphost' => $res['apphost'] ?? '',
            'csproj' => $res['csproj'] ?? '',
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
                $res = aspire_run_script('project.sh', ['detect', $p['path'] ?? '']);
                if (empty($res['ok'])) {
                    json_response($res, 400);
                }
                $p['mode'] = $res['mode'] ?? $p['mode'];
                $p['project_type'] = $res['project_type'] ?? 'unknown';
                $p['project_type_label'] = $res['project_type_label'] ?? '通用项目';
                $p['apphost'] = $res['apphost'] ?? '';
                $p['csproj'] = $res['csproj'] ?? '';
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
        foreach ($projects as &$p) {
            if ($p['id'] === $id) {
                $p['env_vars'] = $cleanEnv;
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
        aspire_sync_hub($projects, $cfg);
        json_response(['ok' => true, 'count' => count($cleanEnv), 'reload_pending' => aspire_is_hub_reload_pending($cfg)]);
    }

    case 'hub_resource_action': {
        $resource = trim((string)($input['resource'] ?? ''));
        $cmd = trim((string)($input['command'] ?? ''));
        $res = aspire_run_script('hub.sh', ['resource', $resource, $cmd]);
        json_response($res, !empty($res['ok']) ? 200 : 500);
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
            $buildTarget = !empty($target['apphost']) ? $target['apphost'] : ($target['csproj'] ?? '');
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
            $buildRes = aspire_run_script('project.sh', ['build', $target['id'], $target['path'], $buildTarget, $hubResource]);
            $combinedLog = "=== Git Pull ===\n" . ($pullRes['log'] ?? '') . "\n\n=== Build & Restart ===\n" . ($buildRes['log'] ?? '');
            $buildRes['log'] = $combinedLog;
            $buildRes['branch'] = $pullRes['branch'] ?? '';
            $buildRes['commit'] = $pullRes['commit'] ?? '';
            json_response($buildRes, !empty($buildRes['ok']) ? 200 : 500);
        } elseif ($action === 'build_project') {
            $buildTarget = !empty($target['apphost']) ? $target['apphost'] : ($target['csproj'] ?? '');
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
                $res = aspire_run_script('project.sh', ['build', $target['id'], $target['path'], $buildTarget, $hubResource]);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            } else {
                // Standalone project: stop if running -> build -> restart if it was running
                $st = aspire_run_script('project.sh', ['status', $target['id'], $target['path']]);
                $wasRunning = !empty($st['running']);
                if ($wasRunning) {
                    aspire_run_script('project.sh', ['stop', $target['id']]);
                }
                $res = aspire_run_script('project.sh', ['build', $target['id'], $target['path'], $buildTarget, '']);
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
            $token = !empty($target['fixed_token']) ? $target['fixed_token'] : $cfg['DEFAULT_DASHBOARD_TOKEN'];
            $port = (string)($target['dashboard_port'] ?? $cfg['DEFAULT_DASHBOARD_PORT_BASE']);
            $dataDir = aspire_project_data_dir($target, $cfg);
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
            $res = aspire_run_script('project.sh', ['stop', $target['id']]);
            json_response($res);
        } elseif ($action === 'project_logs') {
            $lines = (string)min(500, max(20, (int)($input['lines'] ?? $_GET['lines'] ?? 150)));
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
                aspire_run_script('project.sh', ['stop', $target['id']]);
            } elseif ($remainingHub === 0 || $reloadHub) {
                // Stop Hub first when removing last Hub project or when user explicitly requested immediate reload
                aspire_run_script('hub.sh', ['stop']);
            }

            if ($deleteFiles && !empty($target['path']) && strpos($target['path'], '/mnt/') === 0 && is_dir($target['path'])) {
                exec('rm -rf ' . escapeshellarg($target['path']));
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

    default:
        json_response(['ok' => false, 'error' => "Unknown action: {$action}"], 400);
}
