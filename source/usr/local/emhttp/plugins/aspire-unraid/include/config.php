<?php
/**
 * Aspire Unraid Plugin - Configuration & Project Registry Helper
 * Follows Unraid storage norms:
 *   - Lightweight config & metadata on USB flash: /boot/config/plugins/aspire-unraid/
 *   - Heavy toolchains, caches, logs & projects on array/cache: /mnt/user/appdata/aspire-unraid/
 */

define('ASPIRE_PLUGIN_NAME', 'aspire-unraid');
define('ASPIRE_BOOT_DIR', '/boot/config/plugins/' . ASPIRE_PLUGIN_NAME);
define('ASPIRE_CFG_FILE', ASPIRE_BOOT_DIR . '/' . ASPIRE_PLUGIN_NAME . '.cfg');
define('ASPIRE_PROJECTS_FILE', ASPIRE_BOOT_DIR . '/projects.json');
define('ASPIRE_SCRIPTS_DIR', '/usr/local/emhttp/plugins/' . ASPIRE_PLUGIN_NAME . '/scripts');

function aspire_default_config(): array {
    return [
        'APPDATA_DIR'                 => '/mnt/user/appdata/aspire-unraid',
        'PROJECTS_DIR'                => '/mnt/user/appdata/aspire-unraid/projects',
        'DEFAULT_DASHBOARD_TOKEN'     => 'aspire-unraid',
        'DEFAULT_DASHBOARD_PORT_BASE' => '18888',
        'ALLOW_UNSECURED_TRANSPORT'   => 'true',
        'DASHBOARD_BIND_HOST'         => '0.0.0.0',
        'DASHBOARD_AUTH_MODE'         => 'BrowserToken',
        'DASHBOARD_APP_NAME'          => 'Unraid Aspire Hub',
        'ASPIRE_CONTAINER_RUNTIME'    => 'docker',
        'TELEMETRY_MAX_LOG_COUNT'     => '10000',
        'TELEMETRY_MAX_TRACE_COUNT'   => '10000',
        'TELEMETRY_MAX_METRICS_COUNT' => '50000',
        'ASPIRE_TELEMETRY_OPTOUT'     => 'true',
        'ASPIRE_LOCALE_OVERRIDE'      => '',
        'AUTO_START_PROJECTS'         => 'false',
        'PROXY_ENABLED'               => 'false',
        'HTTP_PROXY_URL'              => '',
        'HTTPS_PROXY_URL'             => '',
        'NO_PROXY_LIST'               => 'localhost,127.0.0.1,::1,192.168.0.0/16,10.0.0.0/8,172.16.0.0/12,.local',
    ];
}

function aspire_generate_token(int $bytes = 24): string {
    return bin2hex(random_bytes($bytes));
}

function aspire_load_config(): array {
    $cfg = aspire_default_config();
    if (is_file(ASPIRE_CFG_FILE)) {
        $parsed = @parse_ini_file(ASPIRE_CFG_FILE, false, INI_SCANNER_RAW);
        if (is_array($parsed)) {
            foreach ($cfg as $k => $v) {
                if (isset($parsed[$k])) {
                    $cfg[$k] = trim((string)$parsed[$k], "\"' \t\r\n");
                }
            }
        }
    }
    // Fall back to readable default fixed Dashboard token if empty
    if ($cfg['DEFAULT_DASHBOARD_TOKEN'] === '') {
        $cfg['DEFAULT_DASHBOARD_TOKEN'] = 'aspire-unraid';
        aspire_save_config($cfg);
    }
    return $cfg;
}

function aspire_save_config(array $cfg): bool {
    if (!is_dir(ASPIRE_BOOT_DIR)) {
        @mkdir(ASPIRE_BOOT_DIR, 0755, true);
    }
    $defaults = aspire_default_config();
    $lines = [];
    foreach ($defaults as $k => $defaultVal) {
        $val = isset($cfg[$k]) ? (string)$cfg[$k] : $defaultVal;
        $val = str_replace(['"', "\r", "\n", '$', '`'], '', $val);
        $lines[] = $k . '="' . $val . '"';
    }
    return file_put_contents(ASPIRE_CFG_FILE, implode("\n", $lines) . "\n", LOCK_EX) !== false;
}

function aspire_validate_unraid_path(string $path): ?string {
    $path = rtrim(trim($path), '/');
    if ($path === '' || strpos($path, '..') !== false) {
        return 'Path cannot be empty or contain "..".';
    }
    if (strpos($path, '/mnt/') !== 0) {
        return 'Per Unraid guidelines, persistent data/project directories must reside under /mnt/ (e.g., /mnt/user/appdata/... or /mnt/cache/...).';
    }
    return null;
}

function aspire_load_projects(): array {
    if (!is_file(ASPIRE_PROJECTS_FILE)) {
        return [];
    }
    $raw = @file_get_contents(ASPIRE_PROJECTS_FILE);
    $data = json_decode($raw ?: '[]', true);
    return is_array($data) ? $data : [];
}

function aspire_save_projects(array $projects): bool {
    if (!is_dir(ASPIRE_BOOT_DIR)) {
        @mkdir(ASPIRE_BOOT_DIR, 0755, true);
    }
    $json = json_encode(array_values($projects), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return file_put_contents(ASPIRE_PROJECTS_FILE, $json . "\n", LOCK_EX) !== false;
}

function aspire_allocate_port(array $projects, int $basePort = 18888): int {
    $used = [];
    foreach ($projects as $p) {
        if (!empty($p['dashboard_port'])) {
            $used[(int)$p['dashboard_port']] = true;
        }
    }
    $port = max(1024, $basePort);
    while (isset($used[$port])) {
        $port++;
    }
    return $port;
}

function aspire_get_unraid_host(): string {
    if (!empty($_SERVER['HTTP_HOST'])) {
        $host = $_SERVER['HTTP_HOST'];
        // Strip port if present (e.g. 192.168.1.10:8080 -> 192.168.1.10)
        if (strpos($host, ':') !== false && strpos($host, '[') === false) {
            $host = explode(':', $host)[0];
        }
        return $host;
    }
    $varIni = '/var/local/emhttp/var.ini';
    if (is_file($varIni)) {
        $vars = @parse_ini_file($varIni);
        if (!empty($vars['IPADDR'])) {
            return $vars['IPADDR'];
        }
    }
    $netIni = '/var/local/emhttp/network.ini';
    if (is_file($netIni)) {
        $net = @parse_ini_file($netIni, true);
        if (!empty($net['eth0']['IPADDR:0'])) {
            return $net['eth0']['IPADDR:0'];
        }
        if (!empty($net['br0']['IPADDR:0'])) {
            return $net['br0']['IPADDR:0'];
        }
    }
    $ip = trim((string)@shell_exec("ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if(\$i==\"src\") {print \$(i+1); exit}}'"));
    if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
        return $ip;
    }
    return '127.0.0.1';
}

function aspire_probe_port(int $port, float $timeout = 0.35): bool {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, $timeout);
    if ($fp) {
        fclose($fp);
        return true;
    }
    return false;
}

function aspire_run_script(string $script, array $args = []): array {
    $cmd = escapeshellcmd('/bin/bash') . ' ' . escapeshellarg(ASPIRE_SCRIPTS_DIR . '/' . $script);
    foreach ($args as $arg) {
        $cmd .= ' ' . escapeshellarg((string)$arg);
    }
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return ['ok' => false, 'error' => 'Failed to start script process.'];
    }
    fclose($pipes[0]);
    $stdout = trim((string)stream_get_contents($pipes[1]));
    $stderr = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    $decoded = json_decode($stdout, true);
    if (is_array($decoded)) {
        if ($stderr !== '' && empty($decoded['stderr'])) {
            $decoded['stderr'] = $stderr;
        }
        return $decoded;
    }
    return [
        'ok' => ($exitCode === 0),
        'raw' => $stdout,
        'stderr' => $stderr,
        'error' => ($exitCode !== 0) ? ($stderr ?: $stdout ?: "Script exited with code {$exitCode}") : null,
    ];
}

function aspire_project_data_dir(array $project, array $cfg): string {
    if (!empty($project['data_dir']) && strpos($project['data_dir'], '/mnt/') === 0) {
        $dir = rtrim($project['data_dir'], '/');
    } else {
        $safeName = preg_replace('/[^a-zA-Z0-9._-]+/', '_', (string)($project['name'] ?? $project['id'] ?? 'app'));
        $safeName = trim($safeName, '._-') ?: 'app';
        $dir = rtrim($cfg['APPDATA_DIR'], '/') . '/data/' . $safeName;
    }
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return $dir;
}

function aspire_sanitize_resource_name(string $name, array &$used): string {
    $clean = strtolower(preg_replace('/[^a-zA-Z0-9-]+/', '-', $name));
    $clean = trim($clean, '-');
    if ($clean === '' || !preg_match('/^[a-z]/', $clean)) {
        $clean = 'app-' . ($clean ?: 'svc');
    }
    $clean = substr($clean, 0, 58);
    $candidate = $clean;
    $suffix = 2;
    while (isset($used[$candidate])) {
        $candidate = $clean . '-' . $suffix;
        $suffix++;
    }
    $used[$candidate] = true;
    return $candidate;
}

function aspire_sync_hub(array $projects, array $cfg): array {
    $hubDir = rtrim($cfg['APPDATA_DIR'], '/') . '/hub';
    if (!is_dir($hubDir) && !@mkdir($hubDir, 0755, true)) {
        return ['ok' => false, 'error' => "无法创建 Hub 目录: {$hubDir}"];
    }

    // Detect installed Aspire CLI version to pin matching package version (fallback to *)
    $tc = aspire_run_script('toolchain.sh', ['status']);
    $pkgVer = '*';
    if (!empty($tc['aspire']['version']) && preg_match('/^(\d+\.\d+\.\d+)/', $tc['aspire']['version'], $m)) {
        $pkgVer = $m[1];
    }

    $lines = [
        "#:package Aspire.Hosting.AppHost@{$pkgVer}",
        "#:package Aspire.Hosting.Dotnet@{$pkgVer}",
        "",
        "using System.Linq;",
        "using Aspire.Hosting.ApplicationModel;",
        "",
        "// Auto-generated by Aspire & .NET Toolchain Manager for Unraid",
        "// Unified Aspire Hub AppHost - manages multiple projects under one fixed Dashboard.",
        "var builder = DistributedApplication.CreateBuilder(args);",
        "",
    ];

    $usedNames = [];
    $hubProjects = [];
    $lanIp = aspire_get_unraid_host();
    $escapedLanIp = str_replace(['\\', '"'], ['\\\\', '\\"'], $lanIp);
    foreach ($projects as $p) {
        if (($p['mode'] ?? 'standalone') !== 'hub') {
            continue;
        }
        $targetPath = !empty($p['csproj']) ? $p['csproj'] : ($p['path'] ?? '');
        if ($targetPath === '') {
            continue;
        }
        $resName = aspire_sanitize_resource_name($p['name'] ?? 'project', $usedNames);
        $varName = 'res_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $resName);
        $projType = $p['project_type'] ?? '';
        $projDir = $p['path'] ?? '';
        $escapedTarget = str_replace(['\\', '"'], ['\\\\', '\\"'], $targetPath);
        $escapedDir = str_replace(['\\', '"'], ['\\\\', '\\"'], $projDir);
        $explicit = !empty($p['explicit_start']);

        // Auto-detect port/scheme from appsettings.json "Urls" or Properties/launchSettings.json
        $disableProxy = !empty($p['disable_proxy']);
        $detectedPort = 0;
        $detectedScheme = 'http';
        $csprojDir = is_file($targetPath) ? dirname($targetPath) : $projDir;
        $appSettings = rtrim($csprojDir, '/') . '/appsettings.json';
        if (is_file($appSettings)) {
            $rawSettings = (string)@file_get_contents($appSettings);
            if (preg_match('/"Urls"\s*:\s*"([^"]+)"/i', $rawSettings, $um)) {
                if (!array_key_exists('disable_proxy', $p)) {
                    $disableProxy = true;
                }
                if (preg_match('/(https?):\/\/[^:;\/\s]+:(\d+)/i', $um[1], $pm)) {
                    $detectedScheme = strtolower($pm[1]);
                    $detectedPort = (int)$pm[2];
                }
            }
        }
        if ($detectedPort === 0) {
            $launchSettings = rtrim($csprojDir, '/') . '/Properties/launchSettings.json';
            if (is_file($launchSettings)) {
                $rawLaunch = (string)@file_get_contents($launchSettings);
                if (preg_match('/"applicationUrl"\s*:\s*"([^"]+)"/i', $rawLaunch, $lm)) {
                    if (preg_match('/http:\/\/[^:;\/\s]+:(\d+)/i', $lm[1], $pm)) {
                        $detectedScheme = 'http';
                        $detectedPort = (int)$pm[1];
                    } elseif (preg_match('/https:\/\/[^:;\/\s]+:(\d+)/i', $lm[1], $pm)) {
                        $detectedScheme = 'https';
                        $detectedPort = (int)$pm[1];
                    }
                }
            }
        }

        // On Unraid NAS, default to LAN-accessible binding (0.0.0.0) when a port is known
        $lanBindHost = trim((string)($cfg['DASHBOARD_BIND_HOST'] ?? '0.0.0.0')) ?: '0.0.0.0';
        if ($detectedPort > 0 && $lanBindHost === '0.0.0.0' && !array_key_exists('disable_proxy', $p)) {
            $disableProxy = true;
        }

        if ($projType === 'node') {
            $script = 'start';
            $pkgFile = rtrim($projDir, '/') . '/package.json';
            if (is_file($pkgFile)) {
                $pkg = json_decode((string)@file_get_contents($pkgFile), true);
                if (!empty($pkg['scripts']['dev'])) {
                    $script = 'dev';
                }
            }
            $stmt = "var {$varName} = builder.AddExecutable(\"{$resName}\", \"npm\", \"{$escapedDir}\", \"run\", \"{$script}\")";
        } elseif ($projType === 'python') {
            $entryPy = is_file(rtrim($projDir, '/') . '/app.py') ? 'app.py' : 'main.py';
            $stmt = "var {$varName} = builder.AddExecutable(\"{$resName}\", \"python3\", \"{$escapedDir}\", \"{$entryPy}\")";
        } elseif ($projType === 'go') {
            $stmt = "var {$varName} = builder.AddExecutable(\"{$resName}\", \"go\", \"{$escapedDir}\", \"run\", \".\")";
        } else {
            $stmt = "var {$varName} = builder.AddDotnetProject(\"{$resName}\", \"{$escapedTarget}\")\n    .WithExternalHttpEndpoints()";
        }

        if ($explicit) {
            $stmt .= "\n    .WithExplicitStart()";
        }
        $dataDir = aspire_project_data_dir($p, $cfg);
        $escapedDataDir = str_replace(['\\', '"'], ['\\\\', '\\"'], $dataDir);
        $stmt .= "\n    .WithEnvironment(\"APP_DATA_DIR\", \"{$escapedDataDir}\")";
        $stmt .= "\n    .WithEnvironment(\"ASPIRE_UNRAID_DATA_DIR\", \"{$escapedDataDir}\")";
        // Bind project to LAN (0.0.0.0:<port>) by default so Unraid NAS services are reachable on LAN
        if ($disableProxy && $detectedPort > 0 && $lanBindHost === '0.0.0.0') {
            $lanUrl = "{$detectedScheme}://0.0.0.0:{$detectedPort}";
            $stmt .= "\n    .WithEnvironment(\"Urls\", \"{$lanUrl}\")";
            $stmt .= "\n    .WithEnvironment(\"ASPNETCORE_URLS\", \"{$lanUrl}\")";
        }
        if (!empty($p['env_vars']) && is_array($p['env_vars'])) {
            foreach ($p['env_vars'] as $ek => $ev) {
                $k = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], (string)$ek);
                $v = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], (string)$ev);
                if ($k !== '') {
                    $stmt .= "\n    .WithEnvironment(\"{$k}\", \"{$v}\")";
                }
            }
        }
        $stmt .= ";";
        if ($disableProxy) {
            $stmt .= "\nvar {$varName}_eps = {$varName}.Resource.Annotations.OfType<EndpointAnnotation>().ToList();";
            if ($detectedPort > 0) {
                $epMethod = ($detectedScheme === 'https') ? 'WithHttpsEndpoint' : 'WithHttpEndpoint';
                $stmt .= "\nif ({$varName}_eps.Count == 0) { {$varName}.{$epMethod}(port: {$detectedPort}, targetPort: {$detectedPort}, isProxied: false); }";
                $stmt .= "\nelse { foreach (var ep in {$varName}_eps) { ep.IsProxied = false; if (ep.UriScheme == \"{$detectedScheme}\") { ep.Port = {$detectedPort}; ep.TargetPort = {$detectedPort}; } } }";
            } else {
                $stmt .= "\nforeach (var ep in {$varName}_eps) { ep.IsProxied = false; }";
            }
        }
        if ($lanBindHost === '0.0.0.0' && $lanIp !== '127.0.0.1' && $lanIp !== 'localhost') {
            $stmt .= "\n{$varName}.WithUrls(ctx => { foreach (var u in ctx.Urls) { if (!string.IsNullOrEmpty(u.Url)) { u.Url = u.Url.Replace(\"://localhost:\", \"://{$escapedLanIp}:\").Replace(\"://127.0.0.1:\", \"://{$escapedLanIp}:\").Replace(\"://0.0.0.0:\", \"://{$escapedLanIp}:\"); } } });";
        }
        $lines[] = $stmt;
        $lines[] = "";
        $hubProjects[] = ['id' => $p['id'], 'resource' => $resName, 'path' => $targetPath, 'disable_proxy' => $disableProxy];
    }

    $lines[] = "builder.Build().Run();";
    $apphostPath = $hubDir . '/apphost.cs';
    if (file_put_contents($apphostPath, implode("\n", $lines) . "\n", LOCK_EX) === false) {
        return ['ok' => false, 'error' => "写入 {$apphostPath} 失败"];
    }

    $aspireCfgPath = $hubDir . '/aspire.config.json';
    if (!is_file($aspireCfgPath)) {
        file_put_contents($aspireCfgPath, json_encode(['appHost' => ['path' => 'apphost.cs']], JSON_PRETTY_PRINT) . "\n", LOCK_EX);
    }

    // Generate apphost.run.json so Aspire 17 binds directly to our fixed LAN host & port
    $port = (int)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?: 18888);
    $bindHost = trim((string)($cfg['DASHBOARD_BIND_HOST'] ?? '0.0.0.0')) ?: '0.0.0.0';
    $allowUnsecured = (($cfg['ALLOW_UNSECURED_TRANSPORT'] ?? 'true') === 'true') ? 'true' : 'false';
    $scheme = ($allowUnsecured === 'true') ? 'http' : 'https';
    $envVars = [
        'ASPNETCORE_ENVIRONMENT' => 'Development',
        'DOTNET_ENVIRONMENT' => 'Development',
        'ASPIRE_ALLOW_UNSECURED_TRANSPORT' => $allowUnsecured,
        'ASPIRE_CONTAINER_RUNTIME' => $cfg['ASPIRE_CONTAINER_RUNTIME'] ?? 'docker',
        'DOTNET_DASHBOARD_OTLP_ENDPOINT_URL' => "{$scheme}://localhost:" . ($port + 1000),
        'DOTNET_RESOURCE_SERVICE_ENDPOINT_URL' => "{$scheme}://localhost:" . ($port + 2000),
        'DASHBOARD__APPLICATIONNAME' => $cfg['DASHBOARD_APP_NAME'] ?? 'Unraid Aspire Hub',
        'DASHBOARD__TELEMETRYLIMITS__MAXLOGCOUNT' => (string)($cfg['TELEMETRY_MAX_LOG_COUNT'] ?? '10000'),
        'DASHBOARD__TELEMETRYLIMITS__MAXTRACECOUNT' => (string)($cfg['TELEMETRY_MAX_TRACE_COUNT'] ?? '10000'),
        'DASHBOARD__TELEMETRYLIMITS__MAXMETRICSCOUNT' => (string)($cfg['TELEMETRY_MAX_METRICS_COUNT'] ?? '50000'),
    ];
    if (($cfg['DASHBOARD_AUTH_MODE'] ?? 'BrowserToken') === 'Unsecured') {
        $envVars['DOTNET_DASHBOARD_UNSECURED_ALLOW_ANONYMOUS'] = 'true';
    }
    if (!empty($cfg['ASPIRE_LOCALE_OVERRIDE'])) {
        $envVars['ASPIRE_LOCALE_OVERRIDE'] = $cfg['ASPIRE_LOCALE_OVERRIDE'];
    }
    $runJson = [
        'profiles' => [
            'unraid-hub' => [
                'commandName' => 'Project',
                'dotnetRunMessages' => true,
                'launchBrowser' => false,
                'applicationUrl' => "{$scheme}://{$bindHost}:{$port}",
                'environmentVariables' => $envVars,
            ],
        ],
    ];
    file_put_contents($hubDir . '/apphost.run.json', json_encode($runJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);

    return [
        'ok' => true,
        'apphost' => $apphostPath,
        'count' => count($hubProjects),
        'resources' => $hubProjects,
    ];
}

function aspire_is_hub_reload_pending(array $cfg): bool {
    $pidFile = '/var/run/' . ASPIRE_PLUGIN_NAME . '/hub.pid';
    if (!is_file($pidFile)) {
        return false;
    }
    $pidMtime = (int)@filemtime($pidFile);
    $hubDir = rtrim($cfg['APPDATA_DIR'], '/') . '/hub';
    $csMtime = (int)@filemtime($hubDir . '/apphost.cs');
    $runMtime = (int)@filemtime($hubDir . '/apphost.run.json');
    return ($csMtime > $pidMtime) || ($runMtime > $pidMtime);
}

function aspire_reload_hub_if_running(array $cfg): bool {
    $st = aspire_run_script('hub.sh', ['status']);
    if (empty($st['running'])) {
        return false;
    }
    aspire_run_script('hub.sh', ['stop']);
    $res = aspire_run_script('hub.sh', [
        'start',
        (string)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?: '18888'),
        $cfg['DEFAULT_DASHBOARD_TOKEN'] ?? '',
        $cfg['DASHBOARD_BIND_HOST'] ?? '0.0.0.0',
        $cfg['ALLOW_UNSECURED_TRANSPORT'] ?? 'true',
    ]);
    return !empty($res['ok']);
}

function aspire_write_project_env_file(string $projectId, array $envVars): void {
    $safeId = preg_replace('/[^a-zA-Z0-9._-]/', '_', $projectId);
    $file = ASPIRE_BOOT_DIR . '/env_' . $safeId . '.env';
    if (empty($envVars)) {
        if (is_file($file)) {
            @unlink($file);
        }
        return;
    }
    if (!is_dir(ASPIRE_BOOT_DIR)) {
        @mkdir(ASPIRE_BOOT_DIR, 0755, true);
    }
    $lines = [];
    foreach ($envVars as $k => $v) {
        $key = trim((string)$k);
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $key)) {
            continue;
        }
        $val = str_replace(["'", "\r", "\n"], ["'\\''", '', ''], (string)$v);
        $lines[] = "{$key}='{$val}'";
    }
    file_put_contents($file, implode("\n", $lines) . "\n", LOCK_EX);
    @chmod($file, 0600);
}
