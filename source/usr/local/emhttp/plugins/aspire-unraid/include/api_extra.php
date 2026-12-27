<?php
/**
 * Aspire Unraid Plugin - Extended API Handlers
 * Modularized handlers for async tasks, NuGet config, dir browser,
 * Docker stats/networks, Compose service control, Git update checks, and Hub custom C#.
 */

function aspire_handle_extra_action(string $action, array $input, array $cfg, string $host): bool {
    switch ($action) {
        case 'clean_logs': {
            $res = aspire_run_script('toolchain.sh', ['clean-logs']);
            json_response($res, !empty($res['ok']) ? 200 : 500);
        }

        case 'clean_nuget': {
            $res = aspire_run_script('toolchain.sh', ['clean-nuget']);
            json_response($res, !empty($res['ok']) ? 200 : 500);
        }

        case 'docker_networks': {
            $res = aspire_run_script('toolchain.sh', ['docker-networks']);
            $nets = [];
            foreach (explode("\n", trim((string)($res['networks'] ?? ''))) as $line) {
                if ($line === '' || strpos($line, '|') === false) continue;
                [$name, $driver] = explode('|', $line, 2);
                if ($name !== '') {
                    $nets[] = ['name' => $name, 'driver' => $driver];
                }
            }
            json_response(['ok' => true, 'networks' => $nets]);
        }

        case 'docker_stats': {
            $cacheFile = '/var/run/' . ASPIRE_PLUGIN_NAME . '/docker_stats.cache.json';
            $now = time();
            $statsMap = null;
            if (is_file($cacheFile) && ($now - (int)@filemtime($cacheFile)) <= 5) {
                $cached = json_decode((string)@file_get_contents($cacheFile), true);
                if (is_array($cached)) {
                    $statsMap = $cached;
                }
            }
            if ($statsMap === null) {
                $statsMap = [];
                $stRes = aspire_run_script('project.sh', ['docker-stats']);
                foreach (explode("\n", trim((string)($stRes['stats'] ?? ''))) as $line) {
                    $parts = explode('|', $line);
                    if (count($parts) >= 3 && $parts[0] !== '') {
                        $statsMap[$parts[0]] = [
                            'cpu' => trim($parts[1]),
                            'mem' => trim(explode('/', $parts[2])[0]),
                        ];
                    }
                }
                @mkdir(dirname($cacheFile), 0755, true);
                @file_put_contents($cacheFile, json_encode($statsMap), LOCK_EX);
            }

            $projects = aspire_load_projects();
            $usedHubNames = [];
            $byId = [];
            foreach ($projects as $p) {
                $pType = $p['project_type'] ?? '';
                if (($p['mode'] ?? 'standalone') === 'hub') {
                    $resName = aspire_sanitize_resource_name($p['name'] ?? 'project', $usedHubNames);
                    $cName = 'aspire-hub-' . $resName;
                    if (isset($statsMap[$cName])) {
                        $byId[$p['id']] = "{$statsMap[$cName]['cpu']} / {$statsMap[$cName]['mem']}";
                    }
                } elseif ($pType === 'docker-compose') {
                    $compPrefix = 'aspire_' . preg_replace('/[^a-z0-9_-]+/', '_', strtolower((string)$p['id']));
                    $matched = [];
                    foreach ($statsMap as $cName => $cStat) {
                        if (strpos($cName, $compPrefix) === 0) {
                            $matched[] = "{$cStat['cpu']} / {$cStat['mem']}";
                        }
                    }
                    if (!empty($matched)) {
                        $byId[$p['id']] = implode(' · ', array_slice($matched, 0, 3));
                    }
                }
            }
            json_response(['ok' => true, 'stats' => $byId]);
        }

        case 'get_nuget_config': {
            $path = aspire_nuget_config_path($cfg);
            $defaultXml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<configuration>\n  <packageSources>\n    <clear />\n    <add key=\"nuget.org\" value=\"https://api.nuget.org/v3/index.json\" protocolVersion=\"3\" />\n  </packageSources>\n</configuration>\n";
            $content = is_file($path) ? (string)@file_get_contents($path) : $defaultXml;
            json_response(['ok' => true, 'path' => $path, 'exists' => is_file($path), 'content' => $content]);
        }

        case 'save_nuget_config': {
            $content = (string)($input['content'] ?? '');
            if (trim($content) === '' || strpos($content, '<configuration') === false) {
                json_response(['ok' => false, 'error' => 'NuGet.Config 内容无效（缺少 <configuration> 根节点）。'], 400);
            }
            $path = aspire_nuget_config_path($cfg);
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                json_response(['ok' => false, 'error' => "无法创建目录: {$dir}"], 500);
            }
            $norm = str_replace("\r\n", "\n", $content);
            if (file_put_contents($path, rtrim($norm) . "\n", LOCK_EX) === false) {
                json_response(['ok' => false, 'error' => "写入 {$path} 失败"], 500);
            }
            json_response(['ok' => true, 'path' => $path]);
        }

        case 'browse_dirs': {
            $reqPath = rtrim(trim((string)($input['path'] ?? '/mnt/user')), '/');
            if ($reqPath === '' || $reqPath === '/mnt') {
                $reqPath = '/mnt';
            } elseif (strpos($reqPath, '/mnt/') !== 0 || strpos($reqPath, '..') !== false) {
                $reqPath = '/mnt/user';
            }
            if (!is_dir($reqPath)) {
                $reqPath = is_dir('/mnt/user') ? '/mnt/user' : '/mnt';
            }
            $entries = @scandir($reqPath) ?: [];
            $dirs = [];
            foreach ($entries as $e) {
                if ($e === '.' || $e === '..') continue;
                $full = $reqPath . '/' . $e;
                if (is_dir($full)) {
                    $dirs[] = ['name' => $e, 'path' => $full];
                }
                if (count($dirs) >= 120) break;
            }
            $parent = ($reqPath === '/mnt') ? '/mnt' : dirname($reqPath);
            if (strpos($parent, '/mnt') !== 0) $parent = '/mnt';
            json_response(['ok' => true, 'path' => $reqPath, 'parent' => $parent, 'dirs' => $dirs]);
        }

        case 'hub_save_custom': {
            $content = (string)($input['content'] ?? '');
            $hubDir = rtrim($cfg['APPDATA_DIR'], '/') . '/hub';
            if (!is_dir($hubDir) && !@mkdir($hubDir, 0755, true)) {
                json_response(['ok' => false, 'error' => "无法创建 Hub 目录: {$hubDir}"], 500);
            }
            $customFile = $hubDir . '/apphost.custom.cs';
            $norm = str_replace("\r\n", "\n", $content);
            if (trim($norm) === '') {
                @unlink($customFile);
            } else {
                if (file_put_contents($customFile, rtrim($norm) . "\n", LOCK_EX) === false) {
                    json_response(['ok' => false, 'error' => "写入 {$customFile} 失败"], 500);
                }
            }
            $sync = aspire_sync_hub(aspire_load_projects(), $cfg);
            if (empty($sync['ok'])) {
                json_response($sync, 500);
            }
            json_response(['ok' => true, 'reload_pending' => aspire_is_hub_reload_pending($cfg)]);
        }

        case 'compose_service_logs':
        case 'compose_service_restart':
        case 'git_check_updates': {
            $id = (string)($input['id'] ?? '');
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
            if ($action === 'git_check_updates') {
                $res = aspire_run_script('project.sh', ['git-check-updates', $target['path'] ?? '']);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            }
            $svc = trim((string)($input['service'] ?? ''));
            if ($action === 'compose_service_logs') {
                $lines = (string)min(500, max(20, (int)($input['lines'] ?? 150)));
                $res = aspire_run_script('project.sh', ['compose-service-logs', $target['id'], $target['path'] ?? '', $target['compose_file'] ?? '', $svc, $lines]);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            }
            $res = aspire_run_script('project.sh', ['compose-service-restart', $target['id'], $target['path'] ?? '', $target['compose_file'] ?? '', $svc]);
            json_response($res, !empty($res['ok']) ? 200 : 500);
        }

        case 'start_async_task': {
            $kind = trim((string)($input['kind'] ?? ''));
            $taskId = 't_' . date('His') . '_' . bin2hex(random_bytes(4));
            $logsDir = rtrim($cfg['APPDATA_DIR'], '/') . '/logs';

            if ($kind === 'install_dotnetup') {
                $res = aspire_run_script('async_task.sh', ['start', $taskId, "{$logsDir}/install-dotnetup.log", 'toolchain.sh', 'install-dotnetup']);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            } elseif ($kind === 'install_aspire') {
                $res = aspire_run_script('async_task.sh', ['start', $taskId, "{$logsDir}/install-aspire.log", 'toolchain.sh', 'install-aspire']);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            } elseif ($kind === 'install_sdk') {
                $channel = trim((string)($input['channel'] ?? 'latest'));
                if (!preg_match('/^[a-zA-Z0-9._-]+$/', $channel)) {
                    json_response(['ok' => false, 'error' => 'Invalid SDK channel.'], 400);
                }
                $res = aspire_run_script('async_task.sh', ['start', $taskId, "{$logsDir}/dotnetup-sdk-{$channel}.log", 'toolchain.sh', 'install-sdk', $channel]);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            } elseif ($kind === 'build_project') {
                $id = (string)($input['id'] ?? '');
                $projects = aspire_load_projects();
                $target = null;
                foreach ($projects as $p) {
                    if ($p['id'] === $id) { $target = $p; break; }
                }
                if ($target === null) {
                    json_response(['ok' => false, 'error' => 'Project not found.'], 404);
                }
                $tType = $target['project_type'] ?? '';
                if ($tType === 'docker-compose') {
                    $dataDir = aspire_project_data_dir($target, $cfg);
                    $res = aspire_run_script('async_task.sh', ['start', $taskId, "{$logsDir}/run-{$id}.log", 'project.sh', 'compose-start', $target['id'], $target['path'], $target['compose_file'] ?? '', $dataDir, 'true']);
                    json_response($res, !empty($res['ok']) ? 200 : 500);
                }
                $buildTarget = ($tType === 'docker-image')
                    ? (($target['docker_image'] ?? '') . ':' . ($target['docker_tag'] ?? 'latest'))
                    : (($tType === 'docker-dockerfile')
                        ? ($target['dockerfile'] ?? '')
                        : (!empty($target['apphost']) ? $target['apphost'] : ($target['csproj'] ?? '')));
                $hubResource = '';
                if (($target['mode'] ?? 'standalone') === 'hub') {
                    $usedNames = [];
                    foreach ($projects as $item) {
                        if (($item['mode'] ?? 'standalone') !== 'hub') continue;
                        $rn = aspire_sanitize_resource_name($item['name'] ?? 'project', $usedNames);
                        if ($item['id'] === $target['id']) { $hubResource = $rn; break; }
                    }
                }
                $res = aspire_run_script('async_task.sh', ['start', $taskId, "{$logsDir}/build-{$id}.log", 'project.sh', 'build', $target['id'], $target['path'] ?? '', $buildTarget, $hubResource, $tType]);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            }
            json_response(['ok' => false, 'error' => "Unsupported async task kind: {$kind}"], 400);
        }

        case 'poll_async_task': {
            $taskId = trim((string)($input['task_id'] ?? ''));
            $lines = (string)min(400, max(40, (int)($input['lines'] ?? 150)));
            $res = aspire_run_script('async_task.sh', ['poll', $taskId, $lines]);
            if (!empty($res['done']) && !empty($res['result']) && is_array($res['result']) && empty($res['result']['ok'])) {
                $errMsg = (string)($res['result']['error'] ?? '后台任务执行失败');
                aspire_send_unraid_notify($cfg, 'Aspire 后台任务失败', $errMsg, 'warning');
            }
            json_response($res, !empty($res['ok']) ? 200 : 400);
        }

        case 'check_port_conflicts': {
            $selfId = (string)($input['id'] ?? '');
            $portsRaw = trim((string)($input['ports'] ?? ''));
            $ports = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;]+/', $portsRaw)), fn($p) => $p >= 1 && $p <= 65535)));
            $projects = aspire_load_projects();
            $hubPort = (int)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?? 18888);
            $conflicts = [];

            foreach ($ports as $port) {
                $reasons = [];
                if ($port === $hubPort) {
                    $reasons[] = '与统一 Aspire Hub 固定端口冲突';
                }
                if ($port === 80 || $port === 443) {
                    $reasons[] = '可能与 Unraid WebGUI 默认端口 (80/443) 冲突';
                }
                foreach ($projects as $p) {
                    if ($p['id'] === $selfId) continue;
                    $pName = $p['name'] ?? $p['id'];
                    if (($p['mode'] ?? 'standalone') !== 'hub' && ($p['project_type'] ?? '') !== 'docker-compose' && (int)($p['dashboard_port'] ?? 0) === $port) {
                        $reasons[] = "与独立项目「{$pName}」仪表盘端口冲突";
                    }
                    if (!empty($p['docker_ports']) && is_array($p['docker_ports'])) {
                        foreach ($p['docker_ports'] as $dp) {
                            if ((int)($dp['host'] ?? 0) === $port) {
                                $reasons[] = "与项目「{$pName}」的宿主机映射端口冲突";
                                break;
                            }
                        }
                    }
                }
                if (empty($reasons) && aspire_probe_port($port, 0.08)) {
                    $reasons[] = '宿主机当前已有进程监听该端口（如非本项目自身监听，可能导致冲突）';
                }
                if (!empty($reasons)) {
                    $conflicts[] = ['port' => $port, 'reasons' => $reasons];
                }
            }
            json_response(['ok' => true, 'conflicts' => $conflicts]);
        }

        case 'stop_all_standalone': {
            $projects = aspire_load_projects();
            $stopped = 0;
            foreach ($projects as $p) {
                if (($p['mode'] ?? 'standalone') === 'hub') continue;
                if (($p['project_type'] ?? '') === 'docker-compose') {
                    $r = aspire_run_script('project.sh', ['compose-stop', $p['id'], $p['path'] ?? '', $p['compose_file'] ?? '']);
                } else {
                    $r = aspire_run_script('project.sh', ['stop', $p['id']]);
                }
                if (!empty($r['ok'])) $stopped++;
            }
            json_response(['ok' => true, 'stopped' => $stopped]);
        }

        case 'get_env_example': {
            $id = (string)($input['id'] ?? '');
            $projects = aspire_load_projects();
            $target = null;
            foreach ($projects as $p) {
                if ($p['id'] === $id) { $target = $p; break; }
            }
            if ($target === null || empty($target['path']) || !is_dir($target['path'])) {
                json_response(['ok' => false, 'error' => '项目目录不存在。'], 404);
            }
            $dir = rtrim((string)$target['path'], '/');
            $foundFile = '';
            foreach (['.env.example', '.env.sample', '.env.template', 'env.example'] as $cand) {
                if (is_file($dir . '/' . $cand)) {
                    $foundFile = $dir . '/' . $cand;
                    break;
                }
            }
            if ($foundFile === '') {
                json_response(['ok' => false, 'error' => '项目根目录未找到 .env.example / .env.sample / .env.template。'], 404);
            }
            $parsed = aspire_parse_env_file($foundFile);
            json_response(['ok' => true, 'file' => basename($foundFile), 'env' => $parsed]);
        }

        case 'git_log': {
            $id = (string)($input['id'] ?? '');
            $limit = (string)min(50, max(5, (int)($input['limit'] ?? 20)));
            $projects = aspire_load_projects();
            $target = null;
            foreach ($projects as $p) {
                if ($p['id'] === $id) { $target = $p; break; }
            }
            if ($target === null) {
                json_response(['ok' => false, 'error' => 'Project not found.'], 404);
            }
            $res = aspire_run_script('project.sh', ['git-log', $target['path'] ?? '', $limit]);
            $commits = [];
            foreach (explode("\n", trim((string)($res['log'] ?? ''))) as $line) {
                if ($line === '') continue;
                $parts = explode('|', $line, 4);
                if (count($parts) >= 4) {
                    $commits[] = [
                        'hash' => $parts[0],
                        'ago' => $parts[1],
                        'author' => $parts[2],
                        'subject' => $parts[3],
                    ];
                }
            }
            json_response(['ok' => !empty($res['ok']), 'commits' => $commits, 'error' => $res['error'] ?? null]);
        }

        case 'image_meta': {
            $id = (string)($input['id'] ?? '');
            $projects = aspire_load_projects();
            $target = null;
            foreach ($projects as $p) {
                if ($p['id'] === $id) { $target = $p; break; }
            }
            if ($target === null || empty($target['docker_image'])) {
                json_response(['ok' => false, 'error' => '未找到对应的 Docker 镜像项目。'], 404);
            }
            $ref = $target['docker_image'] . ':' . ($target['docker_tag'] ?: 'latest');
            $res = aspire_run_script('project.sh', ['image-meta', $ref]);
            json_response($res, !empty($res['ok']) ? 200 : 404);
        }

        case 'port_map': {
            $projects = aspire_load_projects();
            $hubPort = (int)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?? 18888);
            $rows = [];
            $portCounts = [];

            $addRow = function (int $port, string $owner, string $category, string $scheme, string $target, string $url = '') use (&$rows, &$portCounts) {
                if ($port < 1 || $port > 65535) return;
                $portCounts[$port] = ($portCounts[$port] ?? 0) + 1;
                $rows[] = [
                    'port' => $port,
                    'owner' => $owner,
                    'category' => $category,
                    'scheme' => $scheme,
                    'target' => $target,
                    'url' => $url,
                    'listening' => aspire_probe_port($port, 0.06),
                ];
            };

            $addRow($hubPort, '统一 Aspire Hub', 'Hub 仪表盘', 'http', 'Dashboard UI', "http://{$host}:{$hubPort}");
            $addRow($hubPort + 1000, '统一 Aspire Hub', 'Hub 内部 OTLP', 'tcp', 'OTLP Receiver');
            $addRow($hubPort + 2000, '统一 Aspire Hub', 'Hub 内部 Resource', 'tcp', 'Resource Service');

            $bcRes = aspire_run_script('project.sh', ['batch-compose-status']);
            $composePortsByKey = [];
            foreach (explode("\n", trim((string)($bcRes['rows'] ?? ''))) as $bLine) {
                if ($bLine === '') continue;
                $bParts = explode('|', $bLine, 4);
                if (count($bParts) < 4 || $bParts[2] !== 'running') continue;
                if (preg_match_all('/(?:0\.0\.0\.0|\[::\]|::|127\.0\.0\.1):(\d+)->(\d+)/', $bParts[3], $pm, PREG_SET_ORDER)) {
                    foreach ($pm as $m) {
                        $composePortsByKey[$bParts[0]][(int)$m[1]] = $bParts[1] . ':' . $m[2];
                    }
                }
            }

            foreach ($projects as $p) {
                $pName = (string)($p['name'] ?? 'App');
                $pType = (string)($p['project_type'] ?? '');
                if (($p['mode'] ?? 'standalone') === 'hub') {
                    foreach (($p['docker_ports'] ?? []) as $dp) {
                        $hp = (int)($dp['host'] ?? 0);
                        $cp = (int)($dp['container'] ?? 0);
                        $sch = (string)($dp['scheme'] ?? 'http');
                        $u = ($sch === 'http' || $sch === 'https') ? "{$sch}://{$host}:{$hp}" : '';
                        $addRow($hp, $pName, 'Hub Docker 映射', $sch, "容器 :{$cp}", $u);
                    }
                } elseif ($pType === 'docker-compose') {
                    $compKey = 'aspire_' . preg_replace('/[^a-z0-9_-]+/', '_', strtolower((string)$p['id']));
                    foreach (($composePortsByKey[$compKey] ?? []) as $hp => $svcTarget) {
                        $sch = ($hp === 443 || $hp === 8443) ? 'https' : 'http';
                        $addRow((int)$hp, $pName, 'Compose 运行端口', $sch, $svcTarget, "{$sch}://{$host}:{$hp}");
                    }
                } else {
                    $sp = (int)($p['dashboard_port'] ?? 0);
                    $addRow($sp, $pName, '独立 Aspire 仪表盘', 'http', 'Dashboard UI', "http://{$host}:{$sp}");
                }
            }

            usort($rows, fn($a, $b) => $a['port'] <=> $b['port']);
            foreach ($rows as &$r) {
                $r['conflict'] = ($portCounts[$r['port']] ?? 0) > 1;
            }
            unset($r);
            json_response(['ok' => true, 'ports' => $rows]);
        }

        case 'duplicate_project': {
            $id = (string)($input['id'] ?? '');
            $projects = aspire_load_projects();
            $src = null;
            foreach ($projects as $p) {
                if ($p['id'] === $id) { $src = $p; break; }
            }
            if ($src === null) {
                json_response(['ok' => false, 'error' => 'Project not found.'], 404);
            }
            if (($src['mode'] ?? 'standalone') !== 'hub') {
                json_response(['ok' => false, 'error' => '目前仅支持对一类 Hub 项目快速克隆实例配置。'], 400);
            }

            $existingNames = array_flip(array_map(fn($x) => strtolower((string)($x['name'] ?? '')), $projects));
            $baseName = (string)($src['name'] ?? 'app');
            $newName = $baseName . '-copy';
            $idx = 2;
            while (isset($existingNames[strtolower($newName)])) {
                $newName = $baseName . '-copy-' . $idx;
                $idx++;
            }

            $clone = $src;
            $clone['id'] = uniqid('proj_', true);
            $clone['name'] = $newName;
            $clone['dashboard_port'] = aspire_allocate_port($projects, (int)$cfg['DEFAULT_DASHBOARD_PORT_BASE'] + 1);
            $clone['created_at'] = date('c');
            $clone['data_dir'] = '';
            $newDataDir = aspire_project_data_dir($clone, $cfg);

            // Auto-allocate non-conflicting host ports for cloned Docker container
            if (!empty($clone['docker_ports']) && is_array($clone['docker_ports'])) {
                $extraUsed = [];
                foreach ($clone['docker_ports'] as &$dp) {
                    $cPort = (int)($dp['container'] ?? 0);
                    $pref = (int)($dp['host'] ?? $cPort);
                    if ($cPort > 0) {
                        $dp['host'] = aspire_allocate_container_port($projects, $pref + 1, $cfg, $extraUsed);
                    }
                }
                unset($dp);
            }
            // Re-point container volumes to the new isolated APP_DATA_DIR
            if (!empty($clone['docker_volumes']) && is_array($clone['docker_volumes'])) {
                $cPaths = array_values(array_filter(array_map(fn($v) => (string)($v['container'] ?? ''), $clone['docker_volumes'])));
                $clone['docker_volumes'] = aspire_build_default_docker_volumes($cPaths, $newDataDir);
            }

            $projects[] = $clone;
            aspire_save_projects($projects);
            if (!empty($clone['env_vars']) && is_array($clone['env_vars'])) {
                aspire_write_project_env_file((string)$clone['id'], $clone['env_vars']);
            }
            aspire_sync_hub($projects, $cfg);
            json_response(['ok' => true, 'project' => $clone, 'reload_pending' => aspire_is_hub_reload_pending($cfg)]);
        }

        default:
            return false;
    }
}
