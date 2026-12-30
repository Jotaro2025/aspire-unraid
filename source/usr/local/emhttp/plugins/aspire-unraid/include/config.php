<?php
/**
 * Aspire Unraid Plugin - Configuration & Project Registry Helper
 * Follows Unraid storage norms:
 *   - Lightweight config & metadata on USB flash: /boot/config/plugins/aspire-unraid/
 *   - Heavy toolchains, caches, logs & projects on array/cache: /mnt/user/appdata/aspire-unraid/
 */

define('ASPIRE_PLUGIN_NAME', 'aspire-unraid');
define('ASPIRE_PLUGIN_REPO', 'https://github.com/Jotaro2025/aspire-unraid');
define('ASPIRE_PLUGIN_PLG_URL', 'https://raw.githubusercontent.com/Jotaro2025/aspire-unraid/main/aspire-unraid.plg');
define('ASPIRE_BOOT_DIR', '/boot/config/plugins/' . ASPIRE_PLUGIN_NAME);
define('ASPIRE_CFG_FILE', ASPIRE_BOOT_DIR . '/' . ASPIRE_PLUGIN_NAME . '.cfg');
define('ASPIRE_PROJECTS_FILE', ASPIRE_BOOT_DIR . '/projects.json');
define('ASPIRE_SCRIPTS_DIR', '/usr/local/emhttp/plugins/' . ASPIRE_PLUGIN_NAME . '/scripts');

function aspire_get_plugin_version(): string {
    $plgFile = '/boot/config/plugins/' . ASPIRE_PLUGIN_NAME . '.plg';
    if (is_file($plgFile)) {
        $raw = (string)@file_get_contents($plgFile, false, null, 0, 2048);
        if (preg_match('/<!ENTITY\s+version\s+"([^"]+)"/', $raw, $m)) {
            return $m[1];
        }
    }
    $verFile = '/usr/local/emhttp/plugins/' . ASPIRE_PLUGIN_NAME . '/VERSION';
    if (is_file($verFile)) {
        $v = trim((string)@file_get_contents($verFile));
        if ($v !== '') {
            return $v;
        }
    }
    return '2026.12.27';
}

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
        'ASPIRE_APPHOST_SERVER_V2'    => 'false',
        'ASPIRE_LOCALE_OVERRIDE'      => '',
        'AUTO_START_PROJECTS'         => 'false',
        'AUTO_START_HUB'              => 'true',
        'UNRAID_NOTIFY_ENABLED'       => 'false',
        'PROXY_ENABLED'               => 'false',
        'HTTP_PROXY_URL'              => '',
        'HTTPS_PROXY_URL'             => '',
        'NO_PROXY_LIST'               => 'localhost,127.0.0.1,::1,192.168.0.0/16,10.0.0.0/8,172.16.0.0/12,.local',
        'WATCHDOG_CRON_ENABLED'       => 'false',
        'WATCHDOG_CRON_SCHEDULE'      => '*/5 * * * *',
        'AUTO_BACKUP_ENABLED'         => 'false',
        'AUTO_BACKUP_SCHEDULE'        => '0 3 * * *',
        'AUTO_BACKUP_KEEP'            => '5',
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
        $val = str_replace(['\\', '"', "\r", "\n", '$', '`'], '', $val);
        $lines[] = $k . '="' . $val . '"';
    }
    return file_put_contents(ASPIRE_CFG_FILE, implode("\n", $lines) . "\n", LOCK_EX) !== false;
}

function aspire_get_csrf_token(): string {
    if (isset($GLOBALS['var']) && is_array($GLOBALS['var']) && !empty($GLOBALS['var']['csrf_token'])) {
        return (string)$GLOBALS['var']['csrf_token'];
    }
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $cached = '';
    $varIni = '/var/local/emhttp/var.ini';
    if (is_file($varIni)) {
        $vars = @parse_ini_file($varIni);
        if (is_array($vars) && !empty($vars['csrf_token'])) {
            $cached = (string)$vars['csrf_token'];
        }
    }
    return $cached;
}

function aspire_validate_csrf_token(string $provided, ?string $expected = null): bool {
    if ($provided === '') {
        return false;
    }
    $token = $expected !== null ? $expected : aspire_get_csrf_token();
    if ($token === '') {
        return false;
    }
    return hash_equals($token, $provided);
}

function aspire_normalize_path(string $path): string {
    $path = str_replace('\\', '/', trim($path));
    return (string)preg_replace('#/+#', '/', $path);
}

/**
 * Validate that $filePath stays inside $rootDir (both under /mnt/), rejecting
 * traversal segments, absolute escapes, NUL bytes and symlink escapes.
 */
function aspire_validate_file_under_root(string $filePath, string $rootDir): ?string {
    $filePath = trim($filePath);
    $rootDir = trim($rootDir);
    if ($filePath === '' || strpos($filePath, "\0") !== false) {
        return '文件路径为空或非法。';
    }
    if (strpos($filePath, '/mnt/') !== 0) {
        return '文件路径必须位于 /mnt/ 下。';
    }
    if (preg_match('#(^|/)\.\.(/|$)#', aspire_normalize_path($filePath))) {
        return '文件路径不允许包含 ".."。';
    }
    if ($rootDir === '' || strpos($rootDir, '/mnt/') !== 0) {
        return '项目根目录非法。';
    }
    $rootNorm = rtrim(aspire_normalize_path($rootDir), '/');
    $pathNorm = aspire_normalize_path($filePath);
    $realRoot = realpath($rootDir);
    $realPath = realpath($filePath);
    if ($realRoot !== false && $realPath !== false) {
        $realRoot = rtrim(aspire_normalize_path($realRoot), '/');
        $realPath = aspire_normalize_path($realPath);
        if ($realPath !== $realRoot && strpos($realPath, $realRoot . '/') !== 0) {
            return '目标文件不在项目目录范围内。';
        }
        return null;
    }
    if ($pathNorm !== $rootNorm && strpos($pathNorm, $rootNorm . '/') !== 0) {
        return '目标文件不在项目目录范围内。';
    }
    return null;
}

function aspire_backup_file_safe(string $backupDir, string $fname): bool {
    if ($fname === '' || basename($fname) !== $fname) {
        return false;
    }
    if (!preg_match('/^[a-zA-Z0-9._-]+\.tar\.gz$/', $fname)) {
        return false;
    }
    $realDir = realpath($backupDir);
    $realFile = realpath($backupDir . '/' . $fname);
    if ($realDir === false || $realFile === false) {
        return false;
    }
    $realDir = rtrim(aspire_normalize_path($realDir), '/');
    $realFile = aspire_normalize_path($realFile);
    return strpos($realFile, $realDir . '/') === 0;
}

function aspire_cron_schedule_valid(string $expr): bool {
    $expr = trim($expr);
    if ($expr === '' || strlen($expr) > 120) {
        return false;
    }
    if (count(preg_split('/\s+/', $expr) ?: []) !== 5) {
        return false;
    }
    return (bool)preg_match('/^[0-9*\/,\- ]+$/', $expr);
}

/**
 * Synchronize the Unraid plugin cron file (/boot/config/plugins/aspire-unraid/aspire-unraid.cron)
 * and ask Unraid to reload cron entries. Removes the file when both jobs are disabled.
 */
function aspire_sync_cron_files(array $cfg): bool {
    $cronFile = ASPIRE_BOOT_DIR . '/' . ASPIRE_PLUGIN_NAME . '.cron';
    $lines = [];
    if (($cfg['WATCHDOG_CRON_ENABLED'] ?? 'false') === 'true') {
        $sched = trim((string)($cfg['WATCHDOG_CRON_SCHEDULE'] ?? '*/5 * * * *'));
        if (!aspire_cron_schedule_valid($sched)) {
            $sched = '*/5 * * * *';
        }
        $lines[] = $sched . ' /bin/bash /usr/local/emhttp/plugins/aspire-unraid/scripts/health_watchdog.sh >/dev/null 2>&1';
    }
    if (($cfg['AUTO_BACKUP_ENABLED'] ?? 'false') === 'true') {
        $sched = trim((string)($cfg['AUTO_BACKUP_SCHEDULE'] ?? '0 3 * * *'));
        if (!aspire_cron_schedule_valid($sched)) {
            $sched = '0 3 * * *';
        }
        $lines[] = $sched . ' /bin/bash /usr/local/emhttp/plugins/aspire-unraid/scripts/project.sh backup-all >/dev/null 2>&1';
    }
    if (!is_dir(ASPIRE_BOOT_DIR)) {
        @mkdir(ASPIRE_BOOT_DIR, 0755, true);
    }
    if (count($lines) === 0) {
        if (is_file($cronFile)) {
            @unlink($cronFile);
        }
    } else {
        $content = "# Managed by aspire-unraid plugin settings; do not edit manually.\n" . implode("\n", $lines) . "\n";
        if (file_put_contents($cronFile, $content, LOCK_EX) === false) {
            return false;
        }
    }
    if (is_executable('/usr/local/sbin/update_cron')) {
        @exec('/usr/local/sbin/update_cron >/dev/null 2>&1 &');
    }
    return true;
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

function aspire_is_safe_delete_path(string $path, array $cfg): bool {
    $norm = rtrim(trim($path), '/');
    if ($norm === '' || strpos($norm, '/mnt/') !== 0 || strpos($norm, '..') !== false) {
        return false;
    }
    $parts = array_values(array_filter(explode('/', $norm), 'strlen'));
    if (count($parts) < 4) {
        return false;
    }
    $protected = [
        '/mnt/user',
        '/mnt/user/appdata',
        '/mnt/cache',
        '/mnt/cache/appdata',
        rtrim((string)($cfg['APPDATA_DIR'] ?? ''), '/'),
        rtrim((string)($cfg['PROJECTS_DIR'] ?? ''), '/'),
    ];
    foreach ($protected as $p) {
        if ($p === '') continue;
        if ($norm === $p || strpos($p, $norm . '/') === 0) {
            return false;
        }
    }
    return true;
}

function aspire_send_unraid_notify(array $cfg, string $subject, string $description, string $importance = 'normal'): void {
    if (($cfg['UNRAID_NOTIFY_ENABLED'] ?? 'false') !== 'true') {
        return;
    }
    $notifyBin = '/usr/local/emhttp/webGui/scripts/notify';
    if (!is_executable($notifyBin)) {
        return;
    }
    $imp = in_array($importance, ['normal', 'warning', 'alert'], true) ? $importance : 'normal';
    $cmd = escapeshellcmd($notifyBin)
        . ' -e ' . escapeshellarg('Aspire & .NET Manager')
        . ' -s ' . escapeshellarg($subject)
        . ' -d ' . escapeshellarg($description)
        . ' -i ' . escapeshellarg($imp)
        . ' >/dev/null 2>&1 &';
    @exec($cmd);
}

function aspire_nuget_config_path(array $cfg): string {
    return rtrim((string)($cfg['APPDATA_DIR'] ?? '/mnt/user/appdata/aspire-unraid'), '/') . '/toolchain/dotnet_home/.nuget/NuGet/NuGet.Config';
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

function aspire_parse_docker_image_ref(string $imageRef): array {
    $ref = trim($imageRef);
    $lastSlash = strrpos($ref, '/');
    $lastColon = strrpos($ref, ':');
    if ($lastColon !== false && ($lastSlash === false || $lastColon > $lastSlash)) {
        $image = substr($ref, 0, $lastColon);
        $tag = substr($ref, $lastColon + 1) ?: 'latest';
    } else {
        $image = $ref;
        $tag = 'latest';
    }
    return ['image' => $image, 'tag' => $tag];
}

function aspire_parse_env_file(string $filePath): array {
    if ($filePath === '' || !is_file($filePath)) {
        return [];
    }
    $lines = @file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return [];
    }
    $result = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || $trimmed[0] === '#') {
            continue;
        }
        if (strpos($trimmed, 'export ') === 0) {
            $trimmed = trim(substr($trimmed, 7));
        }
        $eqPos = strpos($trimmed, '=');
        if ($eqPos === false) {
            continue;
        }
        $key = trim(substr($trimmed, 0, $eqPos));
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $key)) {
            continue;
        }
        $val = trim(substr($trimmed, $eqPos + 1));
        if ((strlen($val) >= 2) && (($val[0] === '"' && substr($val, -1) === '"') || ($val[0] === "'" && substr($val, -1) === "'"))) {
            $val = substr($val, 1, -1);
        }
        $result[$key] = $val;
        if (count($result) >= 60) {
            break;
        }
    }
    return $result;
}

function aspire_allocate_container_port(array $projects, int $preferredPort, array $cfg = [], array &$extraUsed = []): int {
    $used = $extraUsed;
    $hubPort = (int)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?? 18888);
    if ($hubPort > 0) {
        $used[$hubPort] = true;
    }
    foreach ($projects as $p) {
        if (!empty($p['dashboard_port'])) {
            $used[(int)$p['dashboard_port']] = true;
        }
        if (!empty($p['docker_ports']) && is_array($p['docker_ports'])) {
            foreach ($p['docker_ports'] as $dp) {
                if (!empty($dp['host'])) {
                    $used[(int)$dp['host']] = true;
                }
            }
        }
    }
    // Avoid privileged ports (<1024) on Unraid host (e.g. Unraid WebGUI uses 80/443)
    $port = $preferredPort;
    if ($port === 80) {
        $port = 8080;
    } elseif ($port === 443) {
        $port = 8443;
    } elseif ($port < 1024) {
        $port = 10000 + $port;
    }
    while (isset($used[$port]) || aspire_probe_port($port, 0.08)) {
        $port++;
        if ($port > 65000) {
            $port = 20000;
            break;
        }
    }
    $extraUsed[$port] = true;
    return $port;
}

function aspire_infer_port_scheme(int $containerPort): string {
    if ($containerPort === 443 || $containerPort === 8443) {
        return 'https';
    }
    $tcpPorts = [21, 22, 25, 53, 1433, 3306, 5432, 5672, 6379, 9092, 11211, 27017];
    if (in_array($containerPort, $tcpPorts, true)) {
        return 'tcp';
    }
    return 'http';
}

function aspire_build_default_docker_ports(array $containerPorts, array $projects, array $cfg): array {
    $result = [];
    $extraUsed = [];
    foreach ($containerPorts as $raw) {
        $cPort = (int)trim((string)$raw);
        if ($cPort < 1 || $cPort > 65535) {
            continue;
        }
        $hPort = aspire_allocate_container_port($projects, $cPort, $cfg, $extraUsed);
        $result[] = [
            'host' => $hPort,
            'container' => $cPort,
            'scheme' => aspire_infer_port_scheme($cPort),
        ];
    }
    return $result;
}

function aspire_build_default_docker_volumes(array $containerPaths, string $dataDir): array {
    $result = [];
    $seen = [];
    foreach ($containerPaths as $raw) {
        $cPath = trim((string)$raw);
        if ($cPath === '' || $cPath[0] !== '/') {
            continue;
        }
        $cPath = rtrim($cPath, '/') ?: '/';
        if ($cPath === '/' || isset($seen[$cPath])) {
            continue;
        }
        $seen[$cPath] = true;
        $sub = trim(preg_replace('/[^a-zA-Z0-9._-]+/', '_', trim($cPath, '/')), '_');
        if ($sub === '') {
            $sub = 'vol_' . count($result);
        }
        $hostPath = rtrim($dataDir, '/') . '/' . $sub;
        if (!is_dir($hostPath)) {
            @mkdir($hostPath, 0755, true);
        }
        $result[] = [
            'host' => $hostPath,
            'container' => $cPath,
        ];
    }
    return $result;
}

function aspire_sync_hub(array $projects, array $cfg): array {
    $hubDir = rtrim($cfg['APPDATA_DIR'], '/') . '/hub';
    if (!is_dir($hubDir) && !@mkdir($hubDir, 0755, true)) {
        return ['ok' => false, 'error' => "无法创建 Hub 目录: {$hubDir}"];
    }

    // Fast Aspire CLI version check (avoids running full toolchain.sh status / docker system df)
    $tc = aspire_run_script('toolchain.sh', ['aspire-version']);
    $pkgVer = '*';
    if (!empty($tc['version']) && preg_match('/^(\d+\.\d+\.\d+)/', (string)$tc['version'], $m)) {
        $pkgVer = $m[1];
    }

    $hasTraits = false;
    foreach ($projects as $chkT) {
        if (($chkT['mode'] ?? 'standalone') === 'hub' && (!empty($chkT['tags']) || !empty($chkT['pinned']))) {
            $hasTraits = true;
            break;
        }
    }

    $lines = [
        "#:package Aspire.Hosting.AppHost@{$pkgVer}",
        "#:package Aspire.Hosting.Dotnet@{$pkgVer}",
        "",
        "using System.Linq;",
        "using Aspire.Hosting.ApplicationModel;",
        "",
    ];
    if ($hasTraits) {
        $lines[] = "#pragma warning disable ASPIRERESOURCETRAITS001";
    }
    $lines[] = "// Auto-generated by Aspire & .NET Toolchain Manager for Unraid";
    $lines[] = "// Unified Aspire Hub AppHost - manages multiple projects under one fixed Dashboard.";
    $lines[] = "var builder = DistributedApplication.CreateBuilder(args);";
    $lines[] = "";

    $usedNames = [];
    $hubProjects = [];
    $idToVar = [];
    $pendingRefs = [];
    $lanIp = aspire_get_unraid_host();
    $escapedLanIp = str_replace(['\\', '"'], ['\\\\', '\\"'], $lanIp);
    foreach ($projects as $p) {
        if (($p['mode'] ?? 'standalone') !== 'hub') {
            continue;
        }
        $projType = $p['project_type'] ?? '';
        $isDockerHub = ($projType === 'docker-dockerfile' || $projType === 'docker-image');
        $targetPath = !empty($p['csproj']) ? $p['csproj'] : ($p['path'] ?? '');
        if (!$isDockerHub && $targetPath === '') {
            continue;
        }
        $resName = aspire_sanitize_resource_name($p['name'] ?? 'project', $usedNames);
        $varName = 'res_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $resName);
        $projDir = $p['path'] ?? '';
        $escapedTarget = str_replace(['\\', '"'], ['\\\\', '\\"'], $targetPath);
        $escapedDir = str_replace(['\\', '"'], ['\\\\', '\\"'], $projDir);
        $explicit = !empty($p['explicit_start']);
        $lanBindHost = trim((string)($cfg['DASHBOARD_BIND_HOST'] ?? '0.0.0.0')) ?: '0.0.0.0';
        $dataDir = aspire_project_data_dir($p, $cfg);
        $escapedDataDir = str_replace(['\\', '"'], ['\\\\', '\\"'], $dataDir);

        if ($isDockerHub) {
            if ($projType === 'docker-image') {
                $img = trim((string)($p['docker_image'] ?? ''));
                $tag = trim((string)($p['docker_tag'] ?? 'latest')) ?: 'latest';
                if ($img === '') {
                    continue;
                }
                $escapedImg = str_replace(['\\', '"'], ['\\\\', '\\"'], $img);
                $escapedTag = str_replace(['\\', '"'], ['\\\\', '\\"'], $tag);
                $stmt = "var {$varName} = builder.AddContainer(\"{$resName}\", \"{$escapedImg}\", \"{$escapedTag}\")";
            } else {
                $dfFull = trim((string)($p['dockerfile'] ?? ''));
                $contextDir = $projDir !== '' ? $projDir : ($dfFull !== '' ? dirname($dfFull) : '');
                if ($contextDir === '') {
                    continue;
                }
                $escapedCtx = str_replace(['\\', '"'], ['\\\\', '\\"'], $contextDir);
                $relDf = '';
                if ($dfFull !== '' && strpos($dfFull, rtrim($contextDir, '/') . '/') === 0) {
                    $relDf = substr($dfFull, strlen(rtrim($contextDir, '/') . '/'));
                } elseif ($dfFull !== '' && basename($dfFull) !== 'Dockerfile') {
                    $relDf = $dfFull;
                }
                if ($relDf !== '' && $relDf !== 'Dockerfile') {
                    $escapedDf = str_replace(['\\', '"'], ['\\\\', '\\"'], $relDf);
                    $stmt = "var {$varName} = builder.AddDockerfile(\"{$resName}\", \"{$escapedCtx}\", \"{$escapedDf}\")";
                } else {
                    $stmt = "var {$varName} = builder.AddDockerfile(\"{$resName}\", \"{$escapedCtx}\")";
                }
                // Forward global proxy settings as Docker build-args when proxy is enabled
                if (($cfg['PROXY_ENABLED'] ?? 'false') === 'true') {
                    $pHttp = trim((string)($cfg['HTTP_PROXY_URL'] ?? ''));
                    $pHttps = trim((string)($cfg['HTTPS_PROXY_URL'] ?? '')) ?: $pHttp;
                    $pNo = trim((string)($cfg['NO_PROXY_LIST'] ?? ''));
                    if ($pHttp !== '') {
                        $eHttp = str_replace(['\\', '"'], ['\\\\', '\\"'], $pHttp);
                        $stmt .= "\n    .WithBuildArg(\"HTTP_PROXY\", \"{$eHttp}\")\n    .WithBuildArg(\"http_proxy\", \"{$eHttp}\")";
                    }
                    if ($pHttps !== '') {
                        $eHttps = str_replace(['\\', '"'], ['\\\\', '\\"'], $pHttps);
                        $stmt .= "\n    .WithBuildArg(\"HTTPS_PROXY\", \"{$eHttps}\")\n    .WithBuildArg(\"https_proxy\", \"{$eHttps}\")";
                    }
                    if ($pNo !== '') {
                        $eNo = str_replace(['\\', '"'], ['\\\\', '\\"'], $pNo);
                        $stmt .= "\n    .WithBuildArg(\"NO_PROXY\", \"{$eNo}\")\n    .WithBuildArg(\"no_proxy\", \"{$eNo}\")";
                    }
                }
            }

            $containerName = 'aspire-hub-' . $resName;
            $stmt .= "\n    .WithContainerName(\"{$containerName}\")";

            // Unraid Docker Tab metadata labels (managed flag + WebUI quick link)
            $firstWebUi = '';
            $dockerPorts = is_array($p['docker_ports'] ?? null) ? $p['docker_ports'] : [];
            foreach ($dockerPorts as $dp) {
                $hPort = (int)($dp['host'] ?? 0);
                $sch = strtolower(trim((string)($dp['scheme'] ?? 'http')));
                if ($hPort > 0 && ($sch === 'http' || $sch === 'https')) {
                    $firstWebUi = "{$sch}://{$escapedLanIp}:{$hPort}";
                    break;
                }
            }
            $labelArgs = ["\"--label\"", "\"net.unraid.docker.managed=aspire-unraid\""];
            if ($firstWebUi !== '') {
                $labelArgs[] = "\"--label\"";
                $labelArgs[] = "\"net.unraid.docker.webui={$firstWebUi}\"";
            }
            $iconUrl = trim((string)($p['docker_icon'] ?? ''));
            if ($iconUrl !== '') {
                $eIcon = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $iconUrl);
                $labelArgs[] = "\"--label\"";
                $labelArgs[] = "\"net.unraid.docker.icon={$eIcon}\"";
            }
            $extraArgsRaw = trim((string)($p['docker_args'] ?? ''));
            if ($extraArgsRaw !== '') {
                preg_match_all('/"([^"]*)"|\'([^\']*)\'|(\S+)/', $extraArgsRaw, $am);
                foreach ($am[0] as $idx => $_) {
                    $tok = $am[1][$idx] !== '' ? $am[1][$idx] : ($am[2][$idx] !== '' ? $am[2][$idx] : $am[3][$idx]);
                    if ($tok !== '') {
                        $et = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $tok);
                        $labelArgs[] = "\"{$et}\"";
                    }
                }
            }
            $stmt .= "\n    .WithContainerRuntimeArgs(" . implode(', ', $labelArgs) . ")";

            // Port mappings (direct host bind when on Unraid LAN)
            $useDirectBind = ($lanBindHost === '0.0.0.0' || !empty($p['disable_proxy']));
            $isProxiedStr = $useDirectBind ? 'false' : 'true';
            $usedEpNames = [];
            foreach ($dockerPorts as $idx => $dp) {
                $hPort = (int)($dp['host'] ?? 0);
                $cPort = (int)($dp['container'] ?? 0);
                $sch = strtolower(trim((string)($dp['scheme'] ?? 'http')));
                if ($cPort < 1 || $cPort > 65535) {
                    continue;
                }
                $epBase = ($sch === 'https' ? 'https' : ($sch === 'tcp' ? 'tcp' : 'http'));
                $epName = isset($usedEpNames[$epBase]) ? "{$epBase}-{$cPort}" : $epBase;
                if (isset($usedEpNames[$epName])) {
                    $epName = "{$epBase}-{$cPort}-{$idx}";
                }
                $usedEpNames[$epName] = true;
                $portArg = $hPort > 0 ? "port: {$hPort}, " : "";
                if ($sch === 'https') {
                    $stmt .= "\n    .WithHttpsEndpoint({$portArg}targetPort: {$cPort}, name: \"{$epName}\", isProxied: {$isProxiedStr})";
                } elseif ($sch === 'tcp') {
                    $stmt .= "\n    .WithEndpoint({$portArg}targetPort: {$cPort}, scheme: \"tcp\", name: \"{$epName}\", isProxied: {$isProxiedStr})";
                } else {
                    $stmt .= "\n    .WithHttpEndpoint({$portArg}targetPort: {$cPort}, name: \"{$epName}\", isProxied: {$isProxiedStr})";
                }
            }

            // Persistent volume bind mounts under Unraid /mnt/...
            $dockerVolumes = is_array($p['docker_volumes'] ?? null) ? $p['docker_volumes'] : [];
            foreach ($dockerVolumes as $dv) {
                $hVol = trim((string)($dv['host'] ?? ''));
                $cVol = trim((string)($dv['container'] ?? ''));
                if ($cVol === '' || $cVol[0] !== '/') {
                    continue;
                }
                if ($hVol === '' || strpos($hVol, '/mnt/') !== 0) {
                    $sub = trim(preg_replace('/[^a-zA-Z0-9._-]+/', '_', trim($cVol, '/')), '_') ?: 'data';
                    $hVol = rtrim($dataDir, '/') . '/' . $sub;
                }
                if (!is_dir($hVol)) {
                    @mkdir($hVol, 0755, true);
                }
                $eh = str_replace(['\\', '"'], ['\\\\', '\\"'], $hVol);
                $ec = str_replace(['\\', '"'], ['\\\\', '\\"'], $cVol);
                $stmt .= "\n    .WithBindMount(\"{$eh}\", \"{$ec}\")";
            }

            if (!empty($p['docker_persistent'])) {
                $stmt .= "\n    .WithLifetime(ContainerLifetime.Persistent)";
            }
            if ($explicit) {
                $stmt .= "\n    .WithExplicitStart()";
            }
            $hcPath = trim((string)($p['health_check_path'] ?? ''));
            if ($hcPath !== '' && $hcPath[0] === '/') {
                $eHc = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $hcPath);
                $stmt .= "\n    .WithHttpHealthCheck(\"{$eHc}\")";
            }
            if (!empty($p['tags']) && is_array($p['tags'])) {
                $tagArgs = array_map(fn($t) => '"' . str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], (string)$t) . '"', $p['tags']);
                $stmt .= "\n    .WithTags(" . implode(', ', $tagArgs) . ")";
            }
            if (!empty($p['pinned'])) {
                $stmt .= "\n    .WithDisplayOrder(1)";
            }
            $stmt .= "\n    .WithEnvironment(\"APP_DATA_DIR\", \"{$escapedDataDir}\")";
            $stmt .= "\n    .WithEnvironment(\"ASPIRE_UNRAID_DATA_DIR\", \"{$escapedDataDir}\")";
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
            if ($lanBindHost === '0.0.0.0' && $lanIp !== '127.0.0.1' && $lanIp !== 'localhost') {
                $stmt .= "\n{$varName}.WithUrls(ctx => { foreach (var u in ctx.Urls) { if (!string.IsNullOrEmpty(u.Url)) { u.Url = u.Url.Replace(\"://localhost:\", \"://{$escapedLanIp}:\").Replace(\"://127.0.0.1:\", \"://{$escapedLanIp}:\").Replace(\"://0.0.0.0:\", \"://{$escapedLanIp}:\"); } } });";
            }
            $lines[] = $stmt;
            $lines[] = "";
            $idToVar[$p['id']] = $varName;
            if (!empty($p['hub_references']) && is_array($p['hub_references'])) {
                $pendingRefs[$p['id']] = [
                    'refs' => $p['hub_references'],
                    'wait_for' => !array_key_exists('hub_wait_for', $p) || !empty($p['hub_wait_for']),
                ];
            }
            $hubProjects[] = ['id' => $p['id'], 'resource' => $resName, 'path' => $targetPath, 'type' => $projType];
            continue;
        }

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
        if ($detectedPort > 0 && $lanBindHost === '0.0.0.0' && !array_key_exists('disable_proxy', $p)) {
            $disableProxy = true;
        }

        $customCmd = trim((string)($p['custom_command'] ?? ''));
        if ($customCmd !== '') {
            $eCmd = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $customCmd);
            $cWorkDir = trim((string)($p['custom_workdir'] ?? ''));
            $effWorkDir = ($cWorkDir !== '' && strpos($cWorkDir, '/mnt/') === 0) ? $cWorkDir : $projDir;
            $eWorkDir = str_replace(['\\', '"'], ['\\\\', '\\"'], $effWorkDir);
            $argParts = [];
            $customArgsRaw = trim((string)($p['custom_args'] ?? ''));
            if ($customArgsRaw !== '') {
                preg_match_all('/"([^"]*)"|\'([^\']*)\'|(\S+)/', $customArgsRaw, $cam);
                foreach ($cam[0] as $cIdx => $_) {
                    $tok = $cam[1][$cIdx] !== '' ? $cam[1][$cIdx] : ($cam[2][$cIdx] !== '' ? $cam[2][$cIdx] : $cam[3][$cIdx]);
                    if ($tok !== '') {
                        $et = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $tok);
                        $argParts[] = "\"{$et}\"";
                    }
                }
            }
            $argsSuffix = !empty($argParts) ? (', ' . implode(', ', $argParts)) : '';
            $stmt = "var {$varName} = builder.AddExecutable(\"{$resName}\", \"{$eCmd}\", \"{$eWorkDir}\"{$argsSuffix})";
        } elseif ($projType === 'node') {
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
        $hcPath = trim((string)($p['health_check_path'] ?? ''));
        if ($hcPath !== '' && $hcPath[0] === '/') {
            $eHc = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $hcPath);
            $stmt .= "\n    .WithHttpHealthCheck(\"{$eHc}\")";
        }
        if (!empty($p['enable_terminal'])) {
            $stmt .= "\n    .WithTerminal()";
        }
        if (!empty($p['tags']) && is_array($p['tags'])) {
            $tagArgs = array_map(fn($t) => '"' . str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], (string)$t) . '"', $p['tags']);
            $stmt .= "\n    .WithTags(" . implode(', ', $tagArgs) . ")";
        }
        if (!empty($p['pinned'])) {
            $stmt .= "\n    .WithDisplayOrder(1)";
        }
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
        $idToVar[$p['id']] = $varName;
        if (!empty($p['hub_references']) && is_array($p['hub_references'])) {
            $pendingRefs[$p['id']] = [
                'refs' => $p['hub_references'],
                'wait_for' => !array_key_exists('hub_wait_for', $p) || !empty($p['hub_wait_for']),
            ];
        }
        $hubProjects[] = ['id' => $p['id'], 'resource' => $resName, 'path' => $targetPath, 'disable_proxy' => $disableProxy];
    }

    // Second pass: wire cross-service Aspire references (WithReference + optional WaitFor)
    if (!empty($pendingRefs)) {
        $lines[] = "// Cross-service Aspire references (service discovery, startup ordering & Dashboard topology)";
        foreach ($pendingRefs as $srcId => $refCfg) {
            if (!isset($idToVar[$srcId])) continue;
            $srcVar = $idToVar[$srcId];
            $refIds = is_array($refCfg['refs'] ?? null) ? $refCfg['refs'] : [];
            $waitFor = !empty($refCfg['wait_for']);
            $validTargets = [];
            foreach ($refIds as $refId) {
                $refId = (string)$refId;
                if ($refId !== $srcId && isset($idToVar[$refId])) {
                    $validTargets[] = $idToVar[$refId];
                }
            }
            if (!empty($validTargets)) {
                foreach ($validTargets as $tv) {
                    $lines[] = "foreach (var ep in {$tv}.Resource.Annotations.OfType<EndpointAnnotation>()) { {$srcVar}.WithReference({$tv}.GetEndpoint(ep.Name)); }";
                    if ($waitFor) {
                        $lines[] = "{$srcVar}.WaitFor({$tv});";
                    }
                }
            }
        }
        $lines[] = "";
    }

    // Optional user custom C# snippet (apphost.custom.cs) preserved across syncs
    $customSnippetFile = $hubDir . '/apphost.custom.cs';
    if (is_file($customSnippetFile)) {
        $customCode = trim((string)@file_get_contents($customSnippetFile));
        if ($customCode !== '') {
            $lines[] = "// --- BEGIN apphost.custom.cs ---";
            $lines[] = $customCode;
            $lines[] = "// --- END apphost.custom.cs ---";
            $lines[] = "";
        }
    }

    $lines[] = "builder.Build().Run();";
    $apphostPath = $hubDir . '/apphost.cs';
    if (file_put_contents($apphostPath, implode("\n", $lines) . "\n", LOCK_EX) === false) {
        return ['ok' => false, 'error' => "写入 {$apphostPath} 失败"];
    }

    $aspireCfgPath = $hubDir . '/aspire.config.json';
    $aspireCfgObj = is_file($aspireCfgPath) ? (json_decode((string)@file_get_contents($aspireCfgPath), true) ?: []) : [];
    $aspireCfgObj['appHost'] = ['path' => 'apphost.cs'];
    if (($cfg['ASPIRE_APPHOST_SERVER_V2'] ?? 'false') === 'true') {
        $aspireCfgObj['features']['appHostServerV2'] = true;
    } elseif (isset($aspireCfgObj['features']['appHostServerV2'])) {
        unset($aspireCfgObj['features']['appHostServerV2']);
    }
    file_put_contents($aspireCfgPath, json_encode($aspireCfgObj, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);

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
        'DASHBOARD_TELEMETRY_OPTOUT' => (($cfg['ASPIRE_TELEMETRY_OPTOUT'] ?? 'true') === 'true') ? 'true' : 'false',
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

function aspire_sync_compose_dotenv(string $projectDir, array $envVars): void {
    if ($projectDir === '' || strpos($projectDir, '/mnt/') !== 0 || !is_dir($projectDir)) {
        return;
    }
    $dotEnv = rtrim($projectDir, '/') . '/.env';
    if (empty($envVars)) {
        return;
    }
    $lines = ["# Auto-synced by aspire-unraid"];
    foreach ($envVars as $k => $v) {
        $key = trim((string)$k);
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $key)) {
            continue;
        }
        $val = str_replace(["\r", "\n"], ['', ''], (string)$v);
        if (preg_match('/[\s#"\'=]/', $val)) {
            $val = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $val) . '"';
        }
        $lines[] = "{$key}={$val}";
    }
    @file_put_contents($dotEnv, implode("\n", $lines) . "\n", LOCK_EX);
    @chmod($dotEnv, 0600);
}
