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
        case 'compose_pull':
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
            if ($action === 'compose_pull') {
                $res = aspire_run_script('project.sh', ['compose-pull', $target['id'], $target['path'] ?? '', $target['compose_file'] ?? '']);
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
            } elseif ($kind === 'aspire_update_self') {
                $res = aspire_run_script('async_task.sh', ['start', $taskId, "{$logsDir}/update-aspire-self.log", 'toolchain.sh', 'aspire-update-self']);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            } elseif ($kind === 'aspire_update_project') {
                $id = (string)($input['id'] ?? '');
                $projects = aspire_load_projects();
                $target = null;
                foreach ($projects as $p) {
                    if ($p['id'] === $id) { $target = $p; break; }
                }
                if ($target === null) {
                    json_response(['ok' => false, 'error' => 'Project not found.'], 404);
                }
                $res = aspire_run_script('async_task.sh', ['start', $taskId, "{$logsDir}/aspire-update-{$id}.log", 'project.sh', 'aspire-update-project', $id, $target['path'] ?? '']);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            } elseif ($kind === 'aspire_publish') {
                $id = (string)($input['id'] ?? '');
                $projects = aspire_load_projects();
                $target = null;
                foreach ($projects as $p) {
                    if ($p['id'] === $id) { $target = $p; break; }
                }
                if ($target === null) {
                    json_response(['ok' => false, 'error' => 'Project not found.'], 404);
                }
                $safeName = preg_replace('/[^a-zA-Z0-9._-]+/', '_', (string)($target['name'] ?? $id)) ?: $id;
                $outDir = rtrim($cfg['APPDATA_DIR'], '/') . '/publish/' . $safeName;
                $res = aspire_run_script('async_task.sh', ['start', $taskId, "{$logsDir}/publish-{$id}.log", 'project.sh', 'aspire-publish', $id, $target['path'] ?? '', $outDir]);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            } elseif ($kind === 'aspire_add') {
                $id = (string)($input['id'] ?? '');
                $pkg = trim((string)($input['package'] ?? ''));
                if ($pkg === '' || !preg_match('/^[a-zA-Z0-9._\/@-]+$/', $pkg)) {
                    json_response(['ok' => false, 'error' => '集成包名称不合法。'], 400);
                }
                $projects = aspire_load_projects();
                $target = null;
                foreach ($projects as $p) {
                    if ($p['id'] === $id) { $target = $p; break; }
                }
                if ($target === null) {
                    json_response(['ok' => false, 'error' => 'Project not found.'], 404);
                }
                $res = aspire_run_script('async_task.sh', ['start', $taskId, "{$logsDir}/aspire-add-{$id}.log", 'project.sh', 'aspire-add', $id, $target['path'] ?? '', $pkg]);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            } elseif ($kind === 'aspire_init') {
                $id = (string)($input['id'] ?? '');
                $lang = trim((string)($input['language'] ?? 'csharp'));
                if (!in_array($lang, ['csharp', 'go', 'typescript', 'python'], true)) {
                    $lang = 'csharp';
                }
                $projects = aspire_load_projects();
                $target = null;
                foreach ($projects as $p) {
                    if ($p['id'] === $id) { $target = $p; break; }
                }
                if ($target === null || empty($target['path'])) {
                    json_response(['ok' => false, 'error' => 'Project not found.'], 404);
                }
                $res = aspire_run_script('async_task.sh', ['start', $taskId, "{$logsDir}/aspire-init-{$id}.log", 'project.sh', 'aspire-init', $id, $target['path'], $lang]);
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

        case 'start_autostart_standalone': {
            $onlyAuto = ($input['only_autostart'] ?? true) !== false;
            $projects = aspire_load_projects();
            $started = 0;
            $skipped = 0;
            $failed = [];
            foreach ($projects as $p) {
                if (($p['mode'] ?? 'standalone') === 'hub') continue;
                if ($onlyAuto && empty($p['auto_start'])) continue;
                $tType = $p['project_type'] ?? '';
                if ($tType === 'docker-compose') {
                    $st = aspire_run_script('project.sh', ['compose-status', $p['id'], $p['path'] ?? '', $p['compose_file'] ?? '']);
                    if (!empty($st['running'])) { $skipped++; continue; }
                    $dataDir = aspire_project_data_dir($p, $cfg);
                    $r = aspire_run_script('project.sh', ['compose-start', $p['id'], $p['path'] ?? '', $p['compose_file'] ?? '', $dataDir, 'false']);
                } else {
                    $st = aspire_run_script('project.sh', ['status', $p['id'], $p['path'] ?? '']);
                    if (!empty($st['running'])) { $skipped++; continue; }
                    $token = !empty($p['fixed_token']) ? $p['fixed_token'] : $cfg['DEFAULT_DASHBOARD_TOKEN'];
                    $port = (string)($p['dashboard_port'] ?? $cfg['DEFAULT_DASHBOARD_PORT_BASE']);
                    $dataDir = aspire_project_data_dir($p, $cfg);
                    $r = aspire_run_script('project.sh', [
                        'start',
                        $p['id'],
                        $p['path'] ?? '',
                        $p['apphost'] ?? '',
                        $port,
                        $token,
                        $cfg['DASHBOARD_BIND_HOST'],
                        $cfg['ALLOW_UNSECURED_TRANSPORT'],
                        $dataDir,
                    ]);
                }
                if (!empty($r['ok'])) {
                    $started++;
                } else {
                    $failed[] = $p['name'] ?? $p['id'];
                }
            }
            json_response(['ok' => true, 'started' => $started, 'skipped' => $skipped, 'failed' => $failed]);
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

        case 'git_status_detail':
        case 'git_stash': {
            $id = (string)($input['id'] ?? '');
            $projects = aspire_load_projects();
            $target = null;
            foreach ($projects as $p) {
                if ($p['id'] === $id) { $target = $p; break; }
            }
            if ($target === null) {
                json_response(['ok' => false, 'error' => 'Project not found.'], 404);
            }
            if ($action === 'git_status_detail') {
                $res = aspire_run_script('project.sh', ['git-status-detail', $target['path'] ?? '']);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            }
            $mode = trim((string)($input['mode'] ?? 'push')) === 'pop' ? 'pop' : 'push';
            $res = aspire_run_script('project.sh', ['git-stash', $target['path'] ?? '', $mode]);
            json_response($res, !empty($res['ok']) ? 200 : 500);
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

        case 'container_inspect': {
            $resName = trim((string)($input['resource'] ?? ''));
            $rawName = trim((string)($input['container'] ?? ''));
            $cName = $rawName !== '' ? $rawName : ('aspire-hub-' . $resName);
            if ($cName === 'aspire-hub-' || !preg_match('/^(aspire-hub-|aspire_)[a-zA-Z0-9._-]+$/', $cName)) {
                json_response(['ok' => false, 'error' => 'Invalid container name.'], 400);
            }
            $res = aspire_run_script('project.sh', ['container-inspect', $cName]);
            json_response($res, !empty($res['ok']) ? 200 : 404);
        }

        case 'managed_containers': {
            $res = aspire_run_script('project.sh', ['managed-containers']);
            $list = [];
            foreach (explode("\n", trim((string)($res['rows'] ?? ''))) as $line) {
                if ($line === '') continue;
                $parts = explode('|', $line, 5);
                if (count($parts) >= 4) {
                    $list[] = [
                        'name' => $parts[0],
                        'image' => $parts[1],
                        'state' => $parts[2],
                        'status' => $parts[3],
                        'ports' => $parts[4] ?? '',
                    ];
                }
            }
            json_response(['ok' => true, 'containers' => $list]);
        }

        case 'managed_container_action': {
            $cName = trim((string)($input['container'] ?? ''));
            $cmd = trim((string)($input['command'] ?? ''));
            if (!preg_match('/^(aspire-hub-|aspire_)[a-zA-Z0-9._-]+$/', $cName)) {
                json_response(['ok' => false, 'error' => '仅允许操作本插件托管容器。'], 400);
            }
            if ($cmd === 'restart') {
                $res = aspire_run_script('project.sh', ['container-restart', $cName]);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            } elseif ($cmd === 'remove') {
                $res = aspire_run_script('project.sh', ['docker-rm', $cName]);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            }
            json_response(['ok' => false, 'error' => 'Invalid container command.'], 400);
        }

        case 'managed_container_logs': {
            $cName = trim((string)($input['container'] ?? ''));
            $lines = min(500, max(20, (int)($input['lines'] ?? 150)));
            if (!preg_match('/^(aspire-hub-|aspire_)[a-zA-Z0-9._-]+$/', $cName)) {
                json_response(['ok' => false, 'error' => '仅允许查看本插件托管容器日志。'], 400);
            }
            $out = [];
            $code = 0;
            exec('docker logs --tail ' . (int)$lines . ' --timestamps ' . escapeshellarg($cName) . ' 2>&1', $out, $code);
            $text = preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', implode("\n", $out));
            if ($code !== 0 && trim($text) === '') {
                json_response(['ok' => false, 'error' => '读取容器日志失败'], 500);
            }
            json_response(['ok' => true, 'log' => $text !== '' ? $text : '(容器暂无日志输出)']);
        }

        case 'docker_rmi': {
            $imgRef = trim((string)($input['image'] ?? ''));
            if ($imgRef === '' || !preg_match('/^[a-zA-Z0-9._\/:@-]+$/', $imgRef)) {
                json_response(['ok' => false, 'error' => 'Invalid image reference.'], 400);
            }
            $res = aspire_run_script('project.sh', ['docker-rmi', $imgRef]);
            json_response($res, !empty($res['ok']) ? 200 : 400);
        }

        case 'docker_pull_image': {
            $imgRef = trim((string)($input['image'] ?? ''));
            if ($imgRef === '' || !preg_match('/^[a-zA-Z0-9._\/:@-]+$/', $imgRef)) {
                json_response(['ok' => false, 'error' => 'Invalid image reference.'], 400);
            }
            $out = [];
            $code = 0;
            exec('docker pull ' . escapeshellarg($imgRef) . ' 2>&1', $out, $code);
            $log = implode("\n", $out);
            if ($code !== 0) {
                json_response(['ok' => false, 'error' => 'docker pull 失败', 'log' => $log], 500);
            }
            json_response(['ok' => true, 'image' => $imgRef, 'log' => $log]);
        }

        case 'project_disk_usage': {
            $cacheFile = '/var/run/' . ASPIRE_PLUGIN_NAME . '/disk_usage.cache.json';
            $now = time();
            if (is_file($cacheFile) && ($now - (int)@filemtime($cacheFile)) <= 30) {
                $cached = json_decode((string)@file_get_contents($cacheFile), true);
                if (is_array($cached)) {
                    json_response(['ok' => true, 'sizes' => $cached, 'cached' => true]);
                }
            }
            $projects = aspire_load_projects();
            $sizes = [];
            foreach ($projects as $p) {
                $d = aspire_project_data_dir($p, $cfg);
                if ($d !== '' && is_dir($d)) {
                    $out = trim((string)@shell_exec('du -sh ' . escapeshellarg($d) . ' 2>/dev/null | awk \'{print $1}\''));
                    if ($out !== '') {
                        $sizes[$p['id']] = $out;
                    }
                }
            }
            @mkdir(dirname($cacheFile), 0755, true);
            @file_put_contents($cacheFile, json_encode($sizes), LOCK_EX);
            json_response(['ok' => true, 'sizes' => $sizes]);
        }

        case 'port_map': {
            $projects = aspire_load_projects();
            $hubPort = (int)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?? 18888);
            $rows = [];
            $portCounts = [];
            $procByPort = [];
            $ssLines = [];
            @exec('ss -tlnpH 2>/dev/null', $ssLines);
            foreach ($ssLines as $sl) {
                if (preg_match('/:(\d+)\s+/', $sl, $pm)) {
                    $lp = (int)$pm[1];
                    if ($lp > 0 && !isset($procByPort[$lp])) {
                        if (preg_match('/users:\(\("([^"]+)",pid=(\d+)/', $sl, $um)) {
                            $procByPort[$lp] = $um[1] . ' (#' . $um[2] . ')';
                        }
                    }
                }
            }

            $addRow = function (int $port, string $owner, string $category, string $scheme, string $target, string $url = '') use (&$rows, &$portCounts, $procByPort) {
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
                    'process' => $procByPort[$port] ?? '',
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

        case 'validate_compose_yaml': {
            $id = (string)($input['id'] ?? '');
            $content = (string)($input['content'] ?? '');
            $projects = aspire_load_projects();
            $target = null;
            foreach ($projects as $p) {
                if ($p['id'] === $id) { $target = $p; break; }
            }
            if ($target === null || empty($target['path']) || !is_dir($target['path'])) {
                json_response(['ok' => false, 'error' => 'Project directory not found.'], 404);
            }
            $tmpFile = '/var/run/' . ASPIRE_PLUGIN_NAME . '/validate_' . bin2hex(random_bytes(4)) . '.yml';
            @mkdir(dirname($tmpFile), 0755, true);
            file_put_contents($tmpFile, str_replace("\r\n", "\n", $content));
            $res = aspire_run_script('project.sh', ['compose-validate', $target['path'], $tmpFile]);
            @unlink($tmpFile);
            json_response($res, !empty($res['ok']) ? 200 : 400);
        }

        case 'generate_dockerfile': {
            $id = (string)($input['id'] ?? '');
            $projects = aspire_load_projects();
            $targetIdx = -1;
            foreach ($projects as $idx => $p) {
                if ($p['id'] === $id) { $targetIdx = $idx; break; }
            }
            if ($targetIdx < 0) {
                json_response(['ok' => false, 'error' => 'Project not found.'], 404);
            }
            $p = $projects[$targetIdx];
            $dir = rtrim((string)($p['path'] ?? ''), '/');
            if ($dir === '' || strpos($dir, '/mnt/') !== 0 || !is_dir($dir)) {
                json_response(['ok' => false, 'error' => '项目源码目录无效。'], 400);
            }
            $dfPath = $dir . '/Dockerfile';
            if (is_file($dfPath)) {
                json_response(['ok' => false, 'error' => '项目目录已存在 Dockerfile，可直接点击编辑或切换运行方式。'], 400);
            }
            $pt = (string)($p['project_type'] ?? '');
            $tpl = '';
            if (strpos($pt, 'dotnet-') === 0) {
                $csprojName = !empty($p['csproj']) ? basename((string)$p['csproj']) : '*.csproj';
                $dllName = preg_replace('/\.csproj$/i', '', $csprojName) . '.dll';
                if ($csprojName === '*.csproj') $dllName = 'App.dll';
                $tpl = "FROM mcr.microsoft.com/dotnet/sdk:10.0 AS build\nWORKDIR /src\nCOPY . .\nRUN dotnet publish -c Release -o /app/publish\n\nFROM mcr.microsoft.com/dotnet/aspnet:10.0\nWORKDIR /app\nCOPY --from=build /app/publish .\nENV ASPNETCORE_URLS=http://+:8080\nEXPOSE 8080\nENTRYPOINT [\"dotnet\", \"{$dllName}\"]\n";
            } elseif ($pt === 'node') {
                $tpl = "FROM node:22-alpine\nWORKDIR /app\nCOPY package*.json ./\nRUN npm ci --omit=dev || npm install\nCOPY . .\nEXPOSE 3000\nCMD [\"npm\", \"start\"]\n";
            } elseif ($pt === 'python') {
                $entry = is_file($dir . '/app.py') ? 'app.py' : 'main.py';
                $tpl = "FROM python:3.12-slim\nWORKDIR /app\nCOPY requirements.txt* ./\nRUN if [ -f requirements.txt ]; then pip install --no-cache-dir -r requirements.txt; fi\nCOPY . .\nEXPOSE 8000\nCMD [\"python\", \"{$entry}\"]\n";
            } elseif ($pt === 'go') {
                $tpl = "FROM golang:1.23-alpine AS build\nWORKDIR /src\nCOPY go.mod go.sum* ./\nRUN go mod download\nCOPY . .\nRUN CGO_ENABLED=0 go build -o /app/server .\n\nFROM alpine:3.20\nWORKDIR /app\nCOPY --from=build /app/server .\nEXPOSE 8080\nCMD [\"/app/server\"]\n";
            } else {
                $tpl = "FROM alpine:3.20\nWORKDIR /app\nCOPY . .\nEXPOSE 8080\nCMD [\"sh\"]\n";
            }
            if (file_put_contents($dfPath, $tpl, LOCK_EX) === false) {
                json_response(['ok' => false, 'error' => "写入 {$dfPath} 失败"], 500);
            }
            $projects[$targetIdx]['dockerfile'] = $dfPath;
            aspire_save_projects($projects);
            json_response(['ok' => true, 'path' => $dfPath, 'content' => $tpl]);
        }

        case 'run_diagnostics': {
            $checks = [];
            $addCheck = function (string $name, string $level, string $detail) use (&$checks) {
                $checks[] = ['name' => $name, 'level' => $level, 'detail' => $detail];
            };

            $tc = aspire_run_script('toolchain.sh', ['status']);
            $hubSt = aspire_run_script('hub.sh', ['status']);
            $plgExists = is_file('/boot/config/plugins/' . ASPIRE_PLUGIN_NAME . '.plg');
            $addCheck('插件版本与 .plg 注册', $plgExists ? 'ok' : 'warn', '当前 v' . aspire_get_plugin_version() . ($plgExists ? ' · .plg 已注册到 U 盘' : ' · 未检测到 /boot/config/plugins/aspire-unraid.plg（在线更新将自动注册）'));
            $addCheck('Unraid 阵列与存储目录', !empty($tc['host']['appdata_writable']) ? 'ok' : 'error', ($cfg['APPDATA_DIR'] ?? '') . ' · 可用 ' . ($tc['host']['disk_avail'] ?? '?') . ' (' . ($tc['host']['disk_use_pct'] ?? '?') . ')');
            $addCheck('.NET SDK & dotnetup', !empty($tc['dotnet']['has_sdk10']) ? 'ok' : 'warn', 'dotnetup: ' . (!empty($tc['dotnetup']['installed']) ? $tc['dotnetup']['version'] : '未安装') . ' · dotnet: ' . ($tc['dotnet']['version'] ?: '未安装'));
            $addCheck('Aspire CLI', !empty($tc['aspire']['installed']) ? 'ok' : 'error', !empty($tc['aspire']['installed']) ? ($tc['aspire']['version'] ?: '已安装') : '未安装（请在工具链页安装）');
            $addCheck('Git & libicu', !empty($tc['git']['installed']) ? 'ok' : 'warn', ($tc['git']['version'] ?: 'Git 未安装') . ' · ' . (!empty($tc['host']['has_libicu']) ? 'libicu 正常' : '缺失 libicu（已自动启用 Invariant 模式）'));
            $addCheck('Docker & Compose', !empty($tc['docker']['running']) ? 'ok' : 'warn', !empty($tc['docker']['running']) ? ($tc['docker']['version'] . ' · Compose ' . ($tc['docker']['compose_version'] ?: '未安装')) : 'Docker 服务未运行');

            $hubPort = (int)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?: 18888);
            $hubRunning = !empty($hubSt['running']);
            $hubReady = $hubRunning ? aspire_probe_port($hubPort) : false;
            $addCheck('统一 Aspire Hub', $hubRunning ? ($hubReady ? 'ok' : 'warn') : 'ok', $hubRunning ? ("运行中 PID {$hubSt['pid']} · 端口 :{$hubPort} " . ($hubReady ? '监听正常' : '尚未就绪')) : '当前未运行');

            if (($cfg['PROXY_ENABLED'] ?? 'false') === 'true') {
                $noProxy = (string)($cfg['NO_PROXY_LIST'] ?? '');
                $hasLocal = (strpos($noProxy, 'localhost') !== false && strpos($noProxy, '127.0.0.1') !== false);
                $addCheck('全局网络代理配置', $hasLocal ? 'ok' : 'error', ($cfg['HTTPS_PROXY_URL'] ?: $cfg['HTTP_PROXY_URL'] ?: '(空)') . ($hasLocal ? ' · NO_PROXY 包含本地回环' : ' · 警告：NO_PROXY 缺少 localhost/127.0.0.1，可能阻断 Aspire 内部通信！'));
            } else {
                $addCheck('全局网络代理配置', 'ok', '未启用（直连）');
            }

            $logsSz = $tc['host']['logs_size'] ?? '?';
            $nugetSz = $tc['host']['nuget_size'] ?? '?';
            $addCheck('日志与 NuGet 缓存空间', 'ok', "日志目录: {$logsSz} · NuGet 缓存: {$nugetSz}");

            json_response(['ok' => true, 'timestamp' => date('c'), 'php_version' => PHP_VERSION, 'host' => $host, 'checks' => $checks]);
        }

        case 'run_watchdog': {
            $checkOnly = (!empty($input['check_only']) && $input['check_only'] !== 'false');
            $args = $checkOnly ? ['--check-only'] : [];
            $res = aspire_run_script('health_watchdog.sh', $args);
            $log = trim((string)($res['raw'] ?? '')) ?: trim((string)($res['stderr'] ?? '')) ?: '(巡检完成，无异常输出)';
            json_response(['ok' => true, 'log' => $log]);
        }

        case 'watchdog_logs': {
            $logFile = rtrim($cfg['APPDATA_DIR'], '/') . '/logs/watchdog.log';
            $lines = min(400, max(20, (int)($input['lines'] ?? 150)));
            if (!is_file($logFile)) {
                json_response(['ok' => true, 'log' => '(尚无巡检日志，点击「立即巡检」或配置定时任务后生成)']);
            }
            $out = (string)@shell_exec('tail -n ' . (int)$lines . ' ' . escapeshellarg($logFile) . ' 2>/dev/null');
            json_response(['ok' => true, 'log' => $out ?: '(巡检日志为空)']);
        }

        case 'autostart_logs': {
            $logFile = rtrim($cfg['APPDATA_DIR'], '/') . '/logs/autostart.log';
            $lines = min(400, max(20, (int)($input['lines'] ?? 150)));
            if (!is_file($logFile)) {
                json_response(['ok' => true, 'log' => '(尚无阵列开机自启日志，下次 Unraid 阵列启动时将自动记录)']);
            }
            $out = (string)@shell_exec('tail -n ' . (int)$lines . ' ' . escapeshellarg($logFile) . ' 2>/dev/null');
            json_response(['ok' => true, 'log' => $out ?: '(开机自启日志为空)']);
        }

        case 'inspect_effective_env': {
            $cmd = 'bash -c ' . escapeshellarg('source /usr/local/emhttp/plugins/aspire-unraid/scripts/env.sh && env | grep -E "^(APPDATA_DIR|PROJECTS_DIR|DOTNET_|NUGET_|ASPIRE_|DASHBOARD_|HTTP_PROXY|HTTPS_PROXY|NO_PROXY|http_proxy|https_proxy|no_proxy|GIT_|GH_CONFIG_DIR|PATH)=" | sort');
            $lines = [];
            @exec($cmd . ' 2>/dev/null', $lines);
            $sanitized = [];
            foreach ($lines as $l) {
                if (preg_match('/^([^=]+)=(.*)$/', $l, $m)) {
                    $k = $m[1];
                    $v = $m[2];
                    if (preg_match('/TOKEN|SECRET|PASSWORD|KEY/i', $k)) {
                        $v = '***REDACTED***';
                    } else {
                        $v = preg_replace('/(https?:\/\/[^:\/\s]+):([^@\/\s]+)@/i', '$1:***@', $v);
                    }
                    $sanitized[] = "{$k}={$v}";
                }
            }
            json_response(['ok' => true, 'output' => implode("\n", $sanitized) ?: '(未读取到环境变量)']);
        }

        case 'dotnet_info': {
            $cmd = 'bash -c ' . escapeshellarg('source /usr/local/emhttp/plugins/aspire-unraid/scripts/env.sh && command -v dotnet >/dev/null 2>&1 && dotnet --info 2>&1');
            $out = [];
            $code = 0;
            exec($cmd, $out, $code);
            $text = implode("\n", $out);
            if ($code !== 0 || trim($text) === '') {
                json_response(['ok' => false, 'error' => '未检测到可用的 dotnet 命令，请先安装 .NET SDK。', 'log' => $text], 404);
            }
            json_response(['ok' => true, 'output' => $text]);
        }

        case 'backup_project_data':
        case 'restore_project_data':
        case 'list_project_backups':
        case 'delete_project_backup':
        case 'download_project_backup': {
            $backupDir = rtrim($cfg['APPDATA_DIR'], '/') . '/backups';
            if ($action === 'download_project_backup') {
                $fname = basename(trim((string)($input['file'] ?? ($_GET['file'] ?? ''))));
                if (!aspire_backup_file_safe($backupDir, $fname)) {
                    json_response(['ok' => false, 'error' => '无效的备份文件名。'], 400);
                }
                $full = $backupDir . '/' . $fname;
                if (!is_file($full)) {
                    json_response(['ok' => false, 'error' => '备份文件不存在。'], 404);
                }
                header('Content-Type: application/gzip');
                header('Content-Disposition: attachment; filename="' . $fname . '"');
                header('Content-Length: ' . filesize($full));
                readfile($full);
                exit;
            }
            if ($action === 'delete_project_backup') {
                $fname = basename(trim((string)($input['file'] ?? '')));
                if (!aspire_backup_file_safe($backupDir, $fname)) {
                    json_response(['ok' => false, 'error' => '无效的备份文件名。'], 400);
                }
                $full = $backupDir . '/' . $fname;
                if (is_file($full)) @unlink($full);
                json_response(['ok' => true, 'deleted' => $fname]);
            }
            $id = (string)($input['id'] ?? '');
            $projects = aspire_load_projects();
            $target = null;
            foreach ($projects as $p) {
                if ($p['id'] === $id) { $target = $p; break; }
            }
            if ($target === null) {
                json_response(['ok' => false, 'error' => 'Project not found.'], 404);
            }
            $safeName = preg_replace('/[^a-zA-Z0-9._-]+/', '_', (string)($target['name'] ?? 'app')) ?: 'app';
            if ($action === 'backup_project_data') {
                $dataDir = aspire_project_data_dir($target, $cfg);
                $label = trim((string)($input['label'] ?? ''));
                $res = aspire_run_script('project.sh', ['backup-data', $safeName, $dataDir, $label]);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            }
            if ($action === 'restore_project_data') {
                $fname = basename(trim((string)($input['file'] ?? '')));
                if (!aspire_backup_file_safe($backupDir, $fname)) {
                    json_response(['ok' => false, 'error' => '无效的备份文件名。'], 400);
                }
                $dataDir = aspire_project_data_dir($target, $cfg);
                $res = aspire_run_script('project.sh', ['restore-data', $safeName, $dataDir, $fname]);
                json_response($res, !empty($res['ok']) ? 200 : 500);
            }
            $list = [];
            if (is_dir($backupDir)) {
                $prefix = $safeName . '-';
                foreach ((@scandir($backupDir) ?: []) as $f) {
                    if (strpos($f, $prefix) !== 0 || substr($f, -7) !== '.tar.gz') continue;
                    $full = $backupDir . '/' . $f;
                    if (!is_file($full)) continue;
                    $szBytes = (int)@filesize($full);
                    $szStr = $szBytes >= 1048576 ? (round($szBytes / 1048576, 1) . ' MB') : (round($szBytes / 1024, 1) . ' KB');
                    $list[] = [
                        'file' => $f,
                        'size' => $szStr,
                        'mtime' => date('Y-m-d H:i:s', (int)@filemtime($full)),
                    ];
                }
                usort($list, fn($a, $b) => strcmp($b['file'], $a['file']));
            }
            json_response(['ok' => true, 'backups' => $list, 'backup_dir' => $backupDir]);
        }

        case 'probe_http_port': {
            $port = (int)($input['port'] ?? 0);
            $scheme = strtolower(trim((string)($input['scheme'] ?? 'http'))) === 'https' ? 'https' : 'http';
            if ($port < 1 || $port > 65535) {
                json_response(['ok' => false, 'error' => 'Invalid port.'], 400);
            }
            $url = "{$scheme}://127.0.0.1:{$port}/";
            $cmd = 'curl -k -sS -o /dev/null -w "%{http_code} %{time_total}" --max-time 3 ' . escapeshellarg($url) . ' 2>&1';
            $out = [];
            $code = 0;
            exec($cmd, $out, $code);
            $raw = trim(implode(' ', $out));
            if ($code !== 0 || !preg_match('/^(\d{3})\s+([0-9.]+)/', $raw, $m)) {
                json_response(['ok' => false, 'error' => "无 HTTP 响应 ({$raw})"]);
            }
            $httpCode = (int)$m[1];
            $ms = (int)round((float)$m[2] * 1000);
            json_response(['ok' => true, 'http_code' => $httpCode, 'latency_ms' => $ms]);
        }

        case 'export_service_links': {
            $projects = aspire_load_projects();
            $hubPort = (int)($cfg['DEFAULT_DASHBOARD_PORT_BASE'] ?? 18888);
            $items = [
                ['name' => 'Aspire Hub Dashboard', 'url' => "http://{$host}:{$hubPort}", 'desc' => '统一 Aspire 仪表盘'],
            ];
            foreach ($projects as $p) {
                $pName = (string)($p['name'] ?? 'App');
                $pDesc = (string)($p['notes'] ?? ($p['project_type_label'] ?? 'Aspire Service'));
                if (($p['mode'] ?? 'standalone') === 'hub') {
                    foreach (($p['docker_ports'] ?? []) as $dp) {
                        $hp = (int)($dp['host'] ?? 0);
                        $sch = strtolower((string)($dp['scheme'] ?? 'http'));
                        if ($hp > 0 && ($sch === 'http' || $sch === 'https')) {
                            $items[] = ['name' => $pName, 'url' => "{$sch}://{$host}:{$hp}", 'desc' => $pDesc];
                            break;
                        }
                    }
                } elseif (($p['project_type'] ?? '') !== 'docker-compose') {
                    $sp = (int)($p['dashboard_port'] ?? 0);
                    if ($sp > 0) {
                        $items[] = ['name' => $pName . ' Dashboard', 'url' => "http://{$host}:{$sp}", 'desc' => $pDesc];
                    }
                }
            }
            $yamlLines = ["- Unraid Aspire & Docker:"];
            $htmlLines = [
                '<!DOCTYPE NETSCAPE-Bookmark-file-1>',
                '<META HTTP-EQUIV="Content-Type" CONTENT="text/html; charset=UTF-8">',
                '<TITLE>Aspire Unraid Services</TITLE>',
                '<H1>Aspire Unraid Services</H1>',
                '<DL><p>',
                '  <DT><H3>Unraid Aspire &amp; Docker</H3>',
                '  <DL><p>',
            ];
            foreach ($items as $it) {
                $safeName = str_replace('"', "'", $it['name']);
                $safeDesc = str_replace('"', "'", $it['desc']);
                $yamlLines[] = "    - {$safeName}:";
                $yamlLines[] = "        href: {$it['url']}";
                $yamlLines[] = "        description: \"{$safeDesc}\"";
                $htmlLines[] = '    <DT><A HREF="' . htmlspecialchars($it['url'], ENT_QUOTES) . '">' . htmlspecialchars($it['name'], ENT_QUOTES) . '</A>';
            }
            $htmlLines[] = '  </DL><p>';
            $htmlLines[] = '</DL><p>';
            json_response([
                'ok' => true,
                'count' => count($items),
                'homepage_yaml' => implode("\n", $yamlLines) . "\n",
                'bookmarks_html' => implode("\n", $htmlLines) . "\n",
            ]);
        }

        case 'get_global_env':
        case 'save_global_env': {
            $gFile = ASPIRE_BOOT_DIR . '/global_env.json';
            if ($action === 'get_global_env') {
                $env = [];
                if (is_file($gFile)) {
                    $dec = json_decode((string)@file_get_contents($gFile), true);
                    if (is_array($dec)) $env = $dec;
                }
                json_response(['ok' => true, 'env' => $env]);
            }
            $decoded = json_decode((string)($input['env_json'] ?? '{}'), true);
            if (!is_array($decoded)) {
                json_response(['ok' => false, 'error' => 'Invalid env_json payload.'], 400);
            }
            $clean = [];
            foreach ($decoded as $k => $v) {
                $key = trim((string)$k);
                if ($key === '') continue;
                if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $key)) {
                    json_response(['ok' => false, 'error' => "环境变量名不合法: {$key}"], 400);
                }
                $clean[$key] = (string)$v;
            }
            @mkdir(ASPIRE_BOOT_DIR, 0755, true);
            file_put_contents($gFile, json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
            @chmod($gFile, 0600);
            json_response(['ok' => true, 'count' => count($clean)]);
        }

        case 'download_diagnostics_bundle': {
            $tc = aspire_run_script('toolchain.sh', ['status']);
            $hubSt = aspire_run_script('hub.sh', ['status']);
            $projects = aspire_load_projects();
            $redactedCfg = $cfg;
            if (!empty($redactedCfg['DEFAULT_DASHBOARD_TOKEN'])) {
                $redactedCfg['DEFAULT_DASHBOARD_TOKEN'] = '***REDACTED***';
            }
            $projSummary = array_map(fn($p) => [
                'name' => $p['name'] ?? '',
                'mode' => $p['mode'] ?? '',
                'type' => $p['project_type'] ?? '',
                'tags' => $p['tags'] ?? [],
                'auto_start' => !empty($p['auto_start']),
                'env_count' => is_array($p['env_vars'] ?? null) ? count($p['env_vars']) : 0,
            ], $projects);

            $logsDir = rtrim($cfg['APPDATA_DIR'], '/') . '/logs';
            $hubLog = is_file("{$logsDir}/hub.log") ? (string)@shell_exec('tail -n 120 ' . escapeshellarg("{$logsDir}/hub.log") . ' 2>/dev/null') : '(no hub.log)';
            $wdLog = is_file("{$logsDir}/watchdog.log") ? (string)@shell_exec('tail -n 60 ' . escapeshellarg("{$logsDir}/watchdog.log") . ' 2>/dev/null') : '(no watchdog.log)';

            $sections = [
                '============================================================',
                'Aspire & .NET Toolchain Manager for Unraid - Diagnostics Bundle',
                'Generated: ' . date('c') . ' | Version: ' . aspire_get_plugin_version() . ' | PHP: ' . PHP_VERSION,
                '============================================================',
                '',
                '=== 1. Redacted Config ===',
                json_encode($redactedCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                '',
                '=== 2. Toolchain Status ===',
                json_encode($tc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                '',
                '=== 3. Hub Status ===',
                json_encode($hubSt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                '',
                '=== 4. Registered Projects Summary (' . count($projSummary) . ') ===',
                json_encode($projSummary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                '',
                '=== 5. Hub Log (last 120 lines) ===',
                $hubLog,
                '',
                '=== 6. Watchdog Log (last 60 lines) ===',
                $wdLog,
            ];
            json_response([
                'ok' => true,
                'filename' => 'aspire-unraid-diagnostics-' . date('Ymd-His') . '.txt',
                'content' => implode("\n", $sections) . "\n",
            ]);
        }

        case 'hub_mermaid': {
            $res = aspire_run_script('hub.sh', ['mermaid']);
            json_response($res, !empty($res['ok']) ? 200 : 500);
        }

        case 'hub_publish': {
            $res = aspire_run_script('hub.sh', ['publish']);
            json_response($res, !empty($res['ok']) ? 200 : 500);
        }

        case 'hub_validate': {
            $projects = aspire_load_projects();
            $sync = aspire_sync_hub($projects, $cfg);
            if (empty($sync['ok'])) {
                json_response($sync, 500);
            }
            $res = aspire_run_script('hub.sh', ['validate']);
            json_response($res, !empty($res['ok']) ? 200 : 500);
        }

        case 'storage_breakdown': {
            $appdata = rtrim((string)($cfg['APPDATA_DIR'] ?? '/mnt/user/appdata/aspire-unraid'), '/');
            $projDir = rtrim((string)($cfg['PROJECTS_DIR'] ?? ($appdata . '/projects')), '/');
            $fmtKb = static function (int $kb): string {
                if ($kb >= 1048576) return round($kb / 1048576, 2) . ' GB';
                if ($kb >= 1024) return round($kb / 1024, 1) . ' MB';
                return $kb . ' KB';
            };
            $duKb = static function (string $dir): int {
                if (!is_dir($dir)) return 0;
                $o = [];
                @exec('du -sk ' . escapeshellarg($dir) . ' 2>/dev/null', $o);
                if (!empty($o[0]) && preg_match('/^(\d+)/', trim($o[0]), $m)) {
                    return (int)$m[1];
                }
                return 0;
            };
            $bucketDefs = [
                ['label' => '.NET SDK 与工具链 (dotnet)', 'path' => $appdata . '/dotnet'],
                ['label' => 'NuGet 包缓存 (nuget)', 'path' => $appdata . '/nuget'],
                ['label' => 'Aspire CLI 与配置 (aspire)', 'path' => $appdata . '/aspire'],
                ['label' => '统一 Hub 编排 (hub)', 'path' => $appdata . '/hub'],
                ['label' => '项目源码目录 (projects)', 'path' => $projDir],
                ['label' => '项目持久化数据 (data)', 'path' => $appdata . '/data'],
                ['label' => '归档备份文件 (backups)', 'path' => $appdata . '/backups'],
                ['label' => '运行日志 (logs)', 'path' => $appdata . '/logs'],
            ];
            $categories = [];
            $totalKb = 0;
            foreach ($bucketDefs as $b) {
                $kb = $duKb($b['path']);
                $totalKb += $kb;
                $categories[] = [
                    'label' => $b['label'],
                    'path' => $b['path'],
                    'kb' => $kb,
                    'human' => $fmtKb($kb),
                ];
            }
            foreach ($categories as &$c) {
                $c['pct'] = $totalKb > 0 ? round(($c['kb'] / $totalKb) * 100, 1) : 0;
            }
            unset($c);
            usort($categories, static fn($a, $b) => $b['kb'] <=> $a['kb']);

            $topDirs = [];
            foreach ([$appdata . '/data', $projDir] as $scanRoot) {
                if (!is_dir($scanRoot)) continue;
                $entries = @scandir($scanRoot) ?: [];
                foreach ($entries as $e) {
                    if ($e === '.' || $e === '..') continue;
                    $full = $scanRoot . '/' . $e;
                    if (!is_dir($full)) continue;
                    $kb = $duKb($full);
                    if ($kb <= 0) continue;
                    $topDirs[] = [
                        'name' => basename($scanRoot) . '/' . $e,
                        'path' => $full,
                        'kb' => $kb,
                        'human' => $fmtKb($kb),
                    ];
                }
            }
            usort($topDirs, static fn($a, $b) => $b['kb'] <=> $a['kb']);
            $topDirs = array_slice($topDirs, 0, 12);

            json_response([
                'ok' => true,
                'appdata_dir' => $appdata,
                'total_kb' => $totalKb,
                'total_human' => $fmtKb($totalKb),
                'categories' => $categories,
                'top_dirs' => $topDirs,
            ]);
        }

        case 'aspire_doctor': {
            $res = aspire_run_script('toolchain.sh', ['aspire-doctor']);
            json_response($res, !empty($res['ok']) ? 200 : 500);
        }

        case 'aspire_ps': {
            $res = aspire_run_script('toolchain.sh', ['aspire-ps']);
            json_response($res, !empty($res['ok']) ? 200 : 500);
        }

        case 'aspire_config_list': {
            $res = aspire_run_script('toolchain.sh', ['aspire-config-list']);
            json_response($res, !empty($res['ok']) ? 200 : 500);
        }

        case 'aspire_config_set': {
            $key = trim((string)($input['key'] ?? ''));
            $val = trim((string)($input['value'] ?? ''));
            $res = aspire_run_script('toolchain.sh', ['aspire-config-set', $key, $val]);
            json_response($res, !empty($res['ok']) ? 200 : 400);
        }

        case 'aspire_secret': {
            $id = (string)($input['id'] ?? '');
            $subcmd = trim((string)($input['subcmd'] ?? 'list'));
            $envName = trim((string)($input['environment'] ?? 'Development')) ?: 'Development';
            $key = trim((string)($input['key'] ?? ''));
            $val = (string)($input['value'] ?? '');

            $targetDir = '';
            if ($id === '__HUB__') {
                $targetDir = rtrim($cfg['APPDATA_DIR'], '/') . '/hub';
            } else {
                foreach (aspire_load_projects() as $p) {
                    if ($p['id'] === $id) {
                        $targetDir = !empty($p['apphost']) && is_file($p['apphost']) ? dirname((string)$p['apphost']) : (string)($p['path'] ?? '');
                        break;
                    }
                }
            }
            if ($targetDir === '' || !is_dir($targetDir)) {
                json_response(['ok' => false, 'error' => 'AppHost 目录不存在。'], 404);
            }
            $res = aspire_run_script('project.sh', ['aspire-secret', $targetDir, $subcmd, $envName, $key, $val]);
            json_response($res, !empty($res['ok']) ? 200 : 400);
        }

        case 'hub_aspire_config': {
            $hubDir = rtrim($cfg['APPDATA_DIR'], '/') . '/hub';
            $cfgFile = $hubDir . '/aspire.config.json';
            $mode = trim((string)($input['mode'] ?? 'get'));
            if ($mode === 'save') {
                $content = (string)($input['content'] ?? '');
                $dec = json_decode($content, true);
                if (!is_array($dec)) {
                    json_response(['ok' => false, 'error' => 'aspire.config.json 不是合法的 JSON 格式。'], 400);
                }
                @mkdir($hubDir, 0755, true);
                file_put_contents($cfgFile, json_encode($dec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
                json_response(['ok' => true, 'path' => $cfgFile]);
            }
            $content = is_file($cfgFile) ? (string)@file_get_contents($cfgFile) : json_encode(['appHost' => ['path' => 'apphost.cs']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            json_response(['ok' => true, 'path' => $cfgFile, 'content' => $content]);
        }

        case 'aspire_docs_search': {
            $query = trim((string)($input['query'] ?? ''));
            $lang = trim((string)($input['language'] ?? 'csharp'));
            $res = aspire_run_script('toolchain.sh', ['aspire-docs-search', $query, $lang]);
            json_response($res, !empty($res['ok']) ? 200 : 400);
        }

        case 'aspire_template_sources': {
            $res = aspire_run_script('toolchain.sh', ['aspire-template-sources']);
            json_response($res, !empty($res['ok']) ? 200 : 500);
        }

        case 'clean_project_build': {
            $id = (string)($input['id'] ?? '');
            $projects = aspire_load_projects();
            $target = null;
            foreach ($projects as $p) {
                if ($p['id'] === $id) { $target = $p; break; }
            }
            if ($target === null || empty($target['path']) || !is_dir($target['path'])) {
                json_response(['ok' => false, 'error' => '项目源码目录不存在。'], 404);
            }
            $dir = (string)$target['path'];
            if (!aspire_is_safe_delete_path($dir, $cfg)) {
                json_response(['ok' => false, 'error' => '路径安全校验未通过，拒绝清理。'], 400);
            }
            $cmd = 'find ' . escapeshellarg($dir) . ' -maxdepth 4 -type d \( -name bin -o -name obj \) ! -path "*/node_modules/*" ! -path "*/.git/*" -print -exec rm -rf {} + 2>/dev/null';
            $out = [];
            exec($cmd, $out);
            $removed = count(array_filter(array_map('trim', $out)));
            json_response(['ok' => true, 'removed' => $removed]);
        }

        case 'resource_history': {
            $histFile = rtrim($cfg['APPDATA_DIR'], '/') . '/logs/resource_history.json';
            $force = (!empty($input['force']) && $input['force'] !== 'false');
            $samples = [];
            if (is_file($histFile)) {
                $decoded = json_decode((string)@file_get_contents($histFile), true);
                if (is_array($decoded)) {
                    $samples = array_values(array_filter($decoded, 'is_array'));
                }
            }
            $now = time();
            $last = count($samples) ? (int)($samples[count($samples) - 1]['t'] ?? 0) : 0;
            if ($force || ($now - $last) >= 60) {
                $cores = 1;
                if (is_readable('/proc/cpuinfo')) {
                    $cpuinfo = (string)@file_get_contents('/proc/cpuinfo');
                    $cores = max(1, substr_count($cpuinfo, "\nprocessor"));
                }
                $loads = function_exists('sys_getloadavg') ? (sys_getloadavg() ?: [0.0, 0.0, 0.0]) : [0.0, 0.0, 0.0];
                $cpuPct = min(100.0, round(((float)$loads[0] / $cores) * 100, 1));
                $memPct = null;
                if (is_readable('/proc/meminfo')) {
                    $mi = (string)@file_get_contents('/proc/meminfo');
                    if (preg_match('/MemTotal:\s+(\d+)/', $mi, $m1) && preg_match('/MemAvailable:\s+(\d+)/', $mi, $m2) && (int)$m1[1] > 0) {
                        $memPct = round((1 - ((int)$m2[1] / (int)$m1[1])) * 100, 1);
                    }
                }
                $diskPct = null;
                $appdata = rtrim((string)($cfg['APPDATA_DIR'] ?? ''), '/');
                if ($appdata !== '' && is_dir($appdata) && function_exists('disk_total_space')) {
                    $total = @disk_total_space($appdata);
                    $free = @disk_free_space($appdata);
                    if ($total && $free !== false && $total > 0) {
                        $diskPct = round((1 - ($free / $total)) * 100, 1);
                    }
                }
                $hubPidFile = '/var/run/' . ASPIRE_PLUGIN_NAME . '/hub.pid';
                $hubRunning = false;
                if (is_file($hubPidFile)) {
                    $hp = trim((string)@file_get_contents($hubPidFile));
                    if ($hp !== '' && ctype_digit($hp) && is_dir('/proc/' . $hp)) {
                        $hubRunning = true;
                    }
                }
                $projects = aspire_load_projects();
                $samples[] = [
                    't' => $now,
                    'cpu' => $cpuPct,
                    'mem' => $memPct,
                    'disk' => $diskPct,
                    'projects' => count($projects),
                    'hub' => $hubRunning ? 1 : 0,
                ];
                if (count($samples) > 120) {
                    $samples = array_slice($samples, -120);
                }
                @mkdir(dirname($histFile), 0755, true);
                @file_put_contents($histFile, json_encode($samples, JSON_UNESCAPED_SLASHES), LOCK_EX);
            }
            json_response(['ok' => true, 'samples' => $samples, 'interval_sec' => 60, 'max_samples' => 120]);
        }

        case 'backup_all_projects': {
            $res = aspire_run_script('project.sh', ['backup-all']);
            json_response($res, !empty($res['ok']) ? 200 : 500);
        }

        default:
            return false;
    }
}
