# Changelog

All notable changes to `aspire-unraid` (most recent first). Full history lives here; the plugin manifest `.plg` keeps only the latest entries to stay small.

## 2027.01.01
- Fixed: server-side CSRF validation rejected every POST API call with HTTP 403 (`CSRF 校验失败，请刷新页面后重试。`) on Unraid 7.4.1 because Unraid's global `auto_prepend_file` (`webGui/include/local_prepend.php`) validates `csrf_token` and then unsets `$_POST['csrf_token']` and `$_SERVER['HTTP_X_CSRF_TOKEN']` before `include/api.php` runs. The API now recovers the token from the raw request body (`php://input` / `parse_str`) and query string as fallback while keeping its own defense-in-depth validation (GET downloads remain protected).
- This restores all dashboard/status loading (project list, Hub status, storage detection, diagnostics, settings, toolchain) that was blocked by the 403 responses.

## 2026.12.28.25
- Milestone v2026.12.28.25 release: automatic 10-archive retention in `build.ps1`, File Editor live line/char counter with `Ctrl+S` save, Env Editor duplicate-key validation, live running/total ratios and unhealthy alert in Projects KPI card, "恢复推荐默认" in Global Settings, quick Compose YAML validation shortcut, persistent session Activity Log with count badge, last array-boot autostart summary on Unraid Home Dashboard widget, and GitHub Actions DOM/API consistency CI check.
- Full automated audit passed: 441 DOM IDs, 122 API actions, JS/Bash syntax, and strict `.plg` XML validation with zero errors.
## 2026.12.28.24
- Added automated DOM ID and API Action consistency verification step to `.github/workflows/ci.yml` so GitHub Actions enforces zero dangling frontend/backend references on every push.
## 2026.12.28.23
- Added pure-PHP last array-boot auto-start summary row (`logs/autostart.log`) to the Unraid Home Dashboard widget (`AspireDashboard.page`).
## 2026.12.28.22
- Persisted up to 60 session Activity Log entries across page reloads via `sessionStorage`, added live count badge on the header "操作记录" button, and added "清空本次会话操作记录" to the Command Palette.
## 2026.12.28.21
- Added one-click "校验 YAML 语法" shortcut directly inside Docker Compose project card menus (`docker compose config` validation without opening the file editor).
## 2026.12.28.20
- Added "恢复推荐默认" button in Global Settings to restore recommended Unraid/Aspire defaults (port 18888, bind 0.0.0.0, telemetry opt-out, NO_PROXY) while preserving custom storage paths and tokens.
## 2026.12.28.19
- Enhanced top Projects KPI card to display live running/total ratios for both Category 1 Hub and Category 2 Standalone projects plus an unhealthy alert indicator.
## 2026.12.28.18
- Added duplicate key detection and red border highlighting before saving in the Environment Variables Editor modal to prevent silent overwrites.
## 2026.12.28.17
- Added live line/character counter and `Ctrl+S` / `Cmd+S` quick-save shortcut inside the Project File Editor modal.
## 2026.12.28.16
- Added automatic archive retention (`-KeepArchives 10`) in `build.ps1` to prune stale historical `.txz` packages beyond the latest 10 releases and keep the repository lean.
## 2026.12.28.15
- Milestone v2026.12.28.15 release: persistent Log Viewer prefs and fixed Regex/Invert filter wiring, one-click reset filters button, Aspire 17 C# snippet presets for `apphost.custom.cs`, quick git pull in Git Status modal, 40-commit searchable Git History, show/hide toggle and 24-char random secret generator, live per-container logs in Managed Containers modal, quick-clean buttons in Storage Breakdown modal, and Unraid Plugins shortcut with copyable terminal install command.
- Full automated audit passed: 439 DOM IDs, 122 API actions, JS/Bash syntax, and strict `.plg` XML validation with zero errors.
## 2026.12.28.14
- Added direct "Unraid 插件页 ↗" (`/Plugins`) link and one-click "复制终端命令" (`plugin install ...?t=$(date +%s)`) button in the About tab.
## 2026.12.28.13
- Added direct quick-clean buttons ("清理历史日志", "清理 NuGet 缓存", "清理 Docker 悬空镜像") with automatic re-scan inside the Storage Breakdown modal.
## 2026.12.28.12
- Added direct per-container live logs viewer (`managed_container_logs` API and "日志" button) inside the Managed Docker Containers Overview modal.
## 2026.12.28.11
- Added show/hide password toggle and one-click 24-char cryptographically random secret generator inside the Aspire 17 Secrets modal (`aspire secret`).
## 2026.12.28.10
- Expanded Git Commit History modal from 20 to 40 commits with real-time search filtering by commit message, author, or hash.
## 2026.12.28.9
- Added direct "拉取远端 (git pull)" button inside the Git Worktree Status modal for seamless inspect, stash, and pull workflow.
## 2026.12.28.8
- Added Aspire 17 C# quick-append snippet bar (`AddContainer`, `AddParameter`, Docker Compose Environment, `AddExecutable`) when editing Unified Hub `apphost.custom.cs`.
## 2026.12.28.7
- Added contextual "重置筛选" button in the Projects filter bar that appears whenever any pill, tag, or search filter is active to clear all filters in one click.
## 2026.12.28.6
- Fixed Regex and Invert checkboxes in Log Viewer to invoke `applyModalLogFilter(false)` properly, and persisted Log Viewer line-wrap, regex mode, and default line-count preferences in `localStorage`.
## 2026.12.28.5
- Milestone v2026.12.28.5 release: custom backup snapshot labels and total size summary, Traefik YAML snippet and config download in Reverse Proxy Generator, auto-derived Docker project name with form reset buttons, and non-disruptive Hub `apphost.cs` compile preflight check.
- Full automated audit passed: 429 DOM IDs, 121 API actions, JS/Bash syntax, and strict `.plg` XML validation with zero errors.
## 2026.12.28.4
- Added non-disruptive Hub `apphost.cs` compile validation (`hub_validate` / "语法预检" button and Command Palette entry) to verify C# syntax and custom snippets before reloading the running Hub.
## 2026.12.28.3
- Auto-derived project name from selected or entered Docker image reference when creating a container project, and added "清空" reset buttons to both Git Clone and New Project forms.
## 2026.12.28.2
- Added Traefik Dynamic Provider YAML snippet and one-click `.txt` config download to the Reverse Proxy Snippet Generator modal (Nginx / Caddy / Traefik).
## 2026.12.28.1
- Added optional custom snapshot label input (`#backup-label-input`, e.g. `before-upgrade`) and total backup count/size summary in the Project Data Backup modal.
## 2026.12.27.86
- Milestone v2026.12.27.86 release: Docker image summary counter and size/name sorting, one-click Hub topology SVG export, `dotnet --info` runtime inspector, and expanded `Ctrl+K` Command Palette covering all ops and diagnostic tools.
- Full automated audit passed: 425 DOM IDs, 120 API actions, JS/Bash syntax, and strict `.plg` XML validation with zero errors.
## 2026.12.27.85
- Expanded global `Ctrl+K` Command Palette with 7 additional quick actions: Local Docker Images Manager, `dotnet --info`, Effective Runtime Environment Inspector, GitHub SSH Test, Array Boot Autostart Logs, Watchdog Logs, and Batch Start Auto-Start Standalone Projects.
## 2026.12.27.84
- Added "dotnet --info" (`dotnet_info`) button in the Toolchain tab to inspect installed .NET SDKs, runtimes, host RID, and workloads in one click.
## 2026.12.27.83
- Added one-click "下载 SVG" export button inside the Unified Aspire Hub Dependency Topology modal to save the live architecture diagram as a standalone `.svg` file.
## 2026.12.27.82
- Enhanced Local Docker Image Manager with total/dangling image summary counter and Size-descending / Name A-Z sorting.
## 2026.12.27.81
- Milestone v2026.12.27.81 release: sanitized effective runtime environment inspector in Global Settings, one-click standalone dashboard URL copy button, search and status filters in both Managed Docker Containers Overview and Host Port Map modals.
- Full automated audit passed: 421 DOM IDs, 119 API actions, JS/Bash syntax, and strict `.plg` XML validation with zero errors.
## 2026.12.27.80
- Added real-time search filter (port/owner/process) plus "仅看监听中" and "仅看冲突" toggles inside the Host Port Map modal.
## 2026.12.27.79
- Added real-time search filter (name/image/ports) and "仅看运行中" toggle inside the Managed Docker Containers Overview modal.
## 2026.12.27.78
- Added one-click "复制链接" button next to "打开独立仪表盘" on running standalone Aspire project cards to copy the token-authenticated dashboard URL.
## 2026.12.27.77
- Added "检视生效环境变量" (`inspect_effective_env`) in Global Settings to inspect the exact sanitized runtime environment (`DOTNET_*`, `ASPIRE_*`, `HTTP_PROXY`, `NO_PROXY`, `GIT_*`, `PATH`) resolved by `scripts/env.sh`.
## 2026.12.27.76
- Milestone v2026.12.27.76 release: host listening process lookup and conflict highlight in Port Map, Unraid Home Dashboard widget with pure-PHP Hub uptime and disk usage percentage, multi-stage Dockerfile starter templates, one-click GitHub SSH connection test, and copyable SSH debug CLI commands with direct `appsettings.json` access.
- Full automated audit passed: 415 DOM IDs, 118 API actions, JS/Bash syntax, and strict `.plg` XML validation with zero errors.
## 2026.12.27.75
- Added one-click "复制终端调试命令" (`aspire logs` / `aspire run` / `docker compose logs`) and direct "编辑 appsettings.json" entry in project card "More" menus.
## 2026.12.27.74
- Added one-click "测试 GitHub SSH" (`test_ssh_connection` / `git_config.sh test-ssh`) in the Git and SSH Credentials tab to verify plugin-isolated `ed25519` key authentication against `git@github.com`.
## 2026.12.27.73
- Added one-click multi-stage Dockerfile starter templates (`.NET 10`, `Python (uv)`, `Node 22`, `Go 1.24`) inside the Project File Editor modal when editing a `Dockerfile`.
## 2026.12.27.72
- Upgraded Unraid Home Dashboard widget (`AspireDashboard.page`) with zero-overhead pure-PHP Hub uptime from `/proc/PID`, storage usage percentage, and direct "前往启动" quick link when Hub is stopped.
## 2026.12.27.71
- Enhanced Host Port Map (`port_map`) with live host listening process lookup (`ss -tlnpH`) showing process name/PID badges and highlighting conflicting host port rows.
## 2026.12.27.70
- Milestone v2026.12.27.70 release: one-click unhealthy Hub resource restart, live filter-pill counts with Git/Pinned pills, Env Editor search and Aspire/Unraid presets, per-image Docker pull and prune shortcut, Regex/Invert Log Viewer with Top/Bottom jump, `appsettings.json` multi-file editor with JSON formatter, persistent array boot `autostart.log` viewer, and updated README.
- Full automated audit passed: 412 DOM IDs, 117 API actions, JS/Bash syntax, and strict `.plg` XML validation with zero errors.
## 2026.12.27.69
- Added persistent timestamped logging (`logs/autostart.log`) to the Unraid array boot auto-start hook (`autostart.php`), plus an `autostart_logs` API and "开机自启日志" viewer button in Global Settings.
## 2026.12.27.68
- Enhanced Project File Editor modal with `appsettings.json` editing and JSON syntax validation/formatting, plus a quick-switch dropdown in the editor header to jump seamlessly between `.env`, `appsettings.json`, `Dockerfile`, and `docker-compose.yml`.
## 2026.12.27.67
- Upgraded Log Viewer modal with Regex mode, Invert-exclude mode (for hiding noisy health-check lines), total line count display, and one-click Scroll-to-Top / Scroll-to-Bottom buttons.
## 2026.12.27.66
- Added one-click "拉取更新" (`docker_pull_image`) per image and "清理悬空镜像" (`docker_prune`) shortcut inside the Local Docker Images manager modal.
## 2026.12.27.65
- Added real-time key/value search filter and one-click common presets (`TZ=Asia/Shanghai`, `ASPNETCORE_ENVIRONMENT=Production`, `OTEL_EXPORTER_OTLP_PROTOCOL=grpc`, Unraid `PUID=99`/`PGID=100`) to the Environment Variables Editor modal.
## 2026.12.27.64
- Added live project counts inside all filter pills plus new "Git" and "已置顶" (`pinned`) quick-filter pills in the Projects dashboard.
## 2026.12.27.63
- Added one-click "重启异常资源" (`hub_restart_unhealthy`) in the Unified Hub toolbar and Command Palette to restart only exited, failed, or unhealthy Aspire Hub child resources without disrupting healthy services.
## 2026.12.27.62
- Removed in-plugin update checking and one-click updater (`check_plugin_update` / `update_plugin_now`) to follow standard Unraid Plugins Manager conventions.
## 2026.12.27.61
- Fixed in-app one-click plugin update (`update_plugin_now`) failing with "Not reinstalling same version": now downloads the fresh `.plg` manifest (with CDN cache-busting and proxy support) to `/tmp/plugins/aspire-unraid.plg` before invoking Unraid `plugin update`.
## 2026.12.27.60
- Milestone v2026.12.27.60 release: MIT license and open-source polish, batch start for auto-start standalone projects, Aspire 17 `aspire publish` manifest export, persistent Storage Breakdown analysis modal, global `Ctrl+K` Command Palette, live process uptime reporting, and stopped/unhealthy project filter.
- Full automated audit passed: 405 DOM IDs, 116 API actions, JS/Bash syntax, and strict `.plg` XML validation with zero errors.
## 2026.12.27.59
- Added live process uptime reporting (`ps -o etime=`) to Unified Hub and standalone project status checks, displayed live uptime in Hub metadata, and added a "已停/异常" (`stopped`) filter pill to quickly isolate stopped or unhealthy services.
## 2026.12.27.58
- Added global Command Palette (`Ctrl+K` / `Cmd+K` and header `⌘K` button) with instant fuzzy filtering and keyboard navigation across all tabs, Hub/Aspire tools, and live managed projects.
## 2026.12.27.57
- Added Storage Breakdown analysis (`storage_breakdown` API and interactive modal) accessible from the Persistent Storage KPI card and About tab, showing category bar charts (`.NET SDK`, `NuGet`, `Aspire`, `Hub`, `projects`, `data`, `backups`, `logs`) and Top-12 largest subdirectories.
## 2026.12.27.56
- Added Aspire 17 `aspire publish` export action (`hub_publish`) and "发布导出" button in the Unified Hub toolbar to generate deployment manifests (Docker Compose / Kubernetes) into `hub/publish-output` and inspect the generated file list and CLI log.
## 2026.12.27.55
- Added one-click "启动全部自启项" (`start_autostart_standalone`) batch action in Category 2 standalone projects header to start all stopped auto-start Aspire solutions and Docker Compose stacks at once.
## 2026.12.27.54
- Added MIT `LICENSE` and displayed open-source license info in the About tab, replaced private LAN IP placeholder in proxy settings with `127.0.0.1`, and added CDN cache-busting to fallback `plugin install` updates.
## 2026.12.27.53
- Added cache-busting query parameter and `Cache-Control: no-cache` headers to `check_plugin_update` so GitHub Raw CDN (`max-age=300`) does not serve stale `.plg` versions when checking for updates.
## 2026.12.27.52
- Fixed Unraid Dynamix global `select` / `input` CSS bleed that stretched the header auto-refresh dropdown (`#auto-refresh-interval`) and broke header button alignment, unified compact dropdown styling (`.aspire-select-compact`), fixed `.plg` URL input border, and prevented mid-word title wrapping in the About card.
## 2026.12.27.51
- Fixed XML syntax in `aspire-unraid.plg` changelog (escaped `&lt;code&gt;` and `&lt;service&gt;` tags that caused Unraid `plugin install` XML parse failure) and added automated `.plg` XML validation to `build.ps1` and CI.
## 2026.12.27.50
- Milestone v2026.12.27.50 release: click-to-copy path chips, configurable visibility-aware auto-refresh, Git release tags checkout, Hub Dashboard URL copy, single-project redacted JSON export, Aspire 17 PG 18.6 + Redis 8.10 Compose presets, clipboard Git URL paste, log viewer line-wrap toggle, and `/mnt` dir picker in Global Settings.
- Full automated DOM/API/JS/Bash consistency audit passed with zero errors.
## 2026.12.27.49
- Wired the `/mnt` Directory Path Picker directly to `APPDATA_DIR` and `PROJECTS_DIR` inputs in Global Settings.
## 2026.12.27.48
- Added line-wrap toggle ("自动换行") in the Log Viewer toolbar for clean horizontal reading of wide CLI tables (`aspire ps`, `docker ps`, build logs).
## 2026.12.27.47
- Added one-click "粘贴" button next to Git Clone Repository URL to paste from clipboard and auto-derive the local project directory.
## 2026.12.27.46
- Upgraded Compose starter presets to Aspire 17.0 official container versions: PostgreSQL 18.6 + pgAdmin 9.19 and Redis 8.10 + RedisInsight 3.8.
## 2026.12.27.45
- Added one-click single-project redacted JSON export inside the card More menu (directly importable via Settings → Import Backup on any Unraid host).
## 2026.12.27.44
- Added one-click "复制链接" button next to "打开 Aspire 仪表盘" to copy the tokenized Hub Dashboard URL for mobile/LAN sharing.
## 2026.12.27.43
- Added recent Git release tags (latest 15 tags) to the Branch Switcher modal for one-click tag checkout.
## 2026.12.27.42
- Added configurable auto-refresh interval selector (15s / 30s / 60s / Off, persisted in localStorage) with automatic pause when the browser tab is hidden.
## 2026.12.27.41
- Added click-to-copy on all project card path/image/port `&lt;code&gt;` chips for effortless clipboard copying.
## 2026.12.27.40
- Milestone v2026.12.27.40 consolidation: live status pulse dots, Compose single-service exec command copy, unsaved form change indicators, Markdown environment summary copy, port-number project search, and full DOM/API/JS/Bash consistency audit.
## 2026.12.27.39
- Enhanced live project search to match host/container/dashboard port numbers and URLs, and show exact filtered counts ("匹配 X / 共 Y 个") in section summaries.
## 2026.12.27.38
- Added unsaved-change ("• 未保存") indicator on Settings and Git Config submit buttons to prevent accidental tab switches without saving.
- Added one-click Markdown environment summary table copier in the About tab.
## 2026.12.27.37
- Added one-click "Copy Exec Shell Command" (`docker compose exec &lt;service&gt; sh`) inside the Compose Single-Service Action modal.
## 2026.12.27.36
- Added subtle live green pulse indicator dot to running status badges for immediate visual scanning across Hub, projects, and services.
## 2026.12.27.35
- Final milestone release of the UI/UX &amp; Aspire 17 polish cycle: card "更多 ▾" popover decluttering, 5-step toolchain readiness checklist, guided empty states, keyboard shortcuts (`?`, `1`-`6`, `/`, `R`, `Esc`), safe `bin/obj` cleaner, topology legend, full DOM/API/JS/Bash audit, and README synchronization.
## 2026.12.27.34
- Added safe one-click `bin/` &amp; `obj/` build artifact cleaner for .NET &amp; Aspire projects inside the card More menu.
- Added visual color-coded legend bar to the Hub Dependency Topology SVG modal.
## 2026.12.27.33
- Added keyboard shortcuts quick-reference modal (press `?` or click header `?` button) and numeric `1`-`6` tab switching shortcuts.
## 2026.12.27.32
- Added a 5-step Environment Readiness Checklist strip at the top of the Toolchain tab (dotnetup → .NET 10+ SDK → Aspire 17 CLI → Docker → Git).
- Upgraded empty states in Hub and Standalone project lists with actionable quick-start buttons (Create/Clone, Scan PROJECTS_DIR, and Reset Filters).
## 2026.12.27.31
- Decluttered project cards by organizing secondary management actions into a clean "更多 ▾" popover dropdown menu, keeping high-frequency controls immediately accessible.
## 2026.12.27.30
- UI &amp; copy refinement: grouped Hub action toolbar into clear Core / Config / Observability pill groups with helpful tooltips, added actionable click hints on KPI strip cards, streamlined tab titles, unified "属性/标签" button copy, and polished modal entrance animation, badge alignment, and dark scrollbars.
## 2026.12.27.29
- Added one-click `aspire init` upgrade on Hub native projects (auto-selects C# / Go / TypeScript / Python and re-detects into a standalone Aspire 17 AppHost).
- Added Aspire 17 built-in API docs search modal (`aspire docs api search` for C# / Go / TypeScript / Python) and Template Sources viewer (`aspire template source list`) in Toolchain tab.
## 2026.12.27.28
- Added graphical Aspire 17 hosting integration installer (`aspire add`) modal with popular presets (Redis, PostgreSQL, MongoDB, Qdrant, RabbitMQ, Docker Compose, Kubernetes, Python, Node.js) running as async background tasks.
- Upgraded Aspire CLI Config modal to support interactive `aspire config set/delete` (including `containerTunnel.baseImage` &amp; `features.appHostServerV2`) and added online Hub `aspire.config.json` JSON editor.
## 2026.12.27.27
- Added Aspire 17.0 Environment-Specific Secrets manager (`aspire secret list/set/delete --environment` using `--envvar` so secrets never leak in CLI args) for both Unified Hub and standalone Aspire solutions.
- Added `aspire ps` viewer (inspect all running AppHosts on host), `aspire config list` viewer, `aspire publish` async deployment artifact exporter, and red non-zero `exitCode` badges on Hub resources.
## 2026.12.27.26
- Deep Aspire 17.0 native feature integration:
  - Official Mermaid resource graph export (`aspire describe --format mermaid`) inside the Hub Topology modal.
  - Official `aspire update --self`, per-project `aspire update`, and `aspire doctor` integrated into Toolchain &amp; Standalone project cards.
  - Automatic Bash shell completions (`aspire completions script bash`) in Unraid SSH/WebTerminal via env.sh.
  - Synced plugin custom #tags &amp; pinned order directly into Aspire 17.0 Dashboard (`WithTags` / `WithDisplayOrder`), added stable `WithTerminal()` opt-in for Hub apps, `DASHBOARD_TELEMETRY_OPTOUT=true`, and preview `appHostServerV2` feature flag.
  - Added `aspire-go-empty` template, custom `--template-repository` / `--template-repository-ref` scaffolding, and upgraded container presets to Aspire 17.0 defaults (PostgreSQL 18.6, Redis 8.10, MongoDB 9.0, Qdrant 1.20, RabbitMQ 4.4).
## 2026.12.27.25
- Milestone release consolidating 10 rounds of enhancements (snapshot restore, Hub health badges, batch Git pull-rebuild, Compose .env editor &amp; pre-pull, compact view &amp; sorting, safe rename, local Docker image manager, global shared env library, Dashboard low-disk warnings, and redacted diagnostics bundle).
- Full automated DOM/API/JS/Bash consistency audit passed with zero mismatches and README fully synchronized.
## 2026.12.27.24
- Added one-click redacted Diagnostics Bundle downloader in About tab (redacted config, toolchain status, project summary, Hub log tail, and watchdog log tail).
## 2026.12.27.23
- Enhanced Unraid Home Dashboard tile with installed plugin version display and color-coded low disk space warnings (&lt;30GB yellow / &lt;10GB red).
## 2026.12.27.22
- Added Global Shared Environment Variables library (stored with 600 permissions) in Settings tab and one-click "Import Global Env" button in every project's env editor.
## 2026.12.27.21
- Added Local Docker Image Manager modal in Toolchain tab with search filtering, size badges, and safe non-forced `docker rmi` removal to reclaim Unraid docker.img space.
## 2026.12.27.20
- Added safe in-place project renaming (automatically locks existing APP_DATA_DIR so persistent data is never orphaned) inside the Notes &amp; Tags modal.
## 2026.12.27.19
- Added Compact / Detailed card view toggle and project sorting selector (Pinned first / Name A-Z / Running first / Newest) persisted in browser localStorage.
## 2026.12.27.18
- Added direct `.env` file online editor and non-disruptive `docker compose pull` pre-pull button for Docker Compose stacks.
## 2026.12.27.17
- Added color-coded Aspire Hub health status badges (Healthy green / Unhealthy red / Degraded yellow).
- Added one-click batch "Pull &amp; Rebuild All Outdated" button after running batch Git update checks.
## 2026.12.27.16
- Added one-click APP_DATA_DIR snapshot restore in Data Backup modal with automatic pre-restore safety snapshot before extraction.
## 2026.12.27.15
- Added automatic pruning of stale async task files in RAM tmpfs (/var/run/aspire-unraid) and extended log cleanup to prune expired cache files.
- Completed full DOM/API cross-audit, syntax verification across all JS/Bash files, and synced README documentation.
## 2026.12.27.14
- Added live HTTP endpoint probe (status code + latency ms) on Port Allocation Map rows.
- Added one-click Homepage `services.yaml` snippet and Netscape browser bookmarks HTML exporter.
## 2026.12.27.13
- Added custom project tags system (up to 6 tags per project with preset chips in Notes &amp; Tags modal), purple #tag pills on project cards, and an automatic dynamic tag filter bar.
## 2026.12.27.12
- Added Managed Docker Containers Overview modal listing all plugin-managed Hub &amp; Compose containers with live state, one-click inspect, restart, remove, and batch prune of exited containers.
## 2026.12.27.11
- Added per-project APP_DATA_DIR snapshot backup (.tar.gz) modal with one-click archive creation, history list, direct browser download, and deletion.
## 2026.12.27.10
- UI/UX polish: interactive KPI hover feedback, subtle gold left-border highlight for pinned projects, focus rings for form inputs, and responsive mobile/narrow-screen layout rules.
- Full cross-audit verified 299 DOM IDs and 81 API actions with zero mismatches, and synced README documentation.
## 2026.12.27.9
- Upgraded health_watchdog.sh to monitor and auto-heal both Unified Hub and auto_start standalone/Compose projects, with rotating watchdog.log and Unraid notifications.
- Added one-click "Run Watchdog Now" and "Watchdog Logs" controls in Settings tab.
- Made top KPI strip cards interactive quick-nav triggers (Hub tab, Port Map, Toolchain tab, and Doctor Diagnostics).
## 2026.12.27.8
- Expanded Docker image presets (MySQL 8, MongoDB 8, MinIO S3, Qdrant, Ollama, RabbitMQ, Seq) and Docker Compose starter presets (Ollama + OpenWebUI, MinIO + Redis).
- Added one-click Reverse Proxy Config Snippet generator (Caddyfile &amp; Nginx with WebSocket/SSE/SignalR support) for running Hub and Compose HTTP services.
## 2026.12.27.7
- Added Docker live container inspect modal (IP, networks, restart count, restart policy, mounts, exit code) for Hub containers.
- Added async cached APP_DATA_DIR disk usage display on every project card.
- Added selectable log tail line count (100 / 200 / 500 lines) in the log viewer modal.
## 2026.12.27.6
- Added Git Worktree Status &amp; Stash modal: click the dirty-count indicator on any Git project to inspect `git status --short`, `git diff --stat`, and run one-click `git stash` / `git stash pop` before pulling updates.
## 2026.12.27.5
- Added one-click System Diagnostics (Doctor) report in About tab checking array storage, .plg registration, SDK/Aspire/Docker/Compose, Hub port, proxy NO_PROXY safety, and cache sizes.
- Added Compose YAML syntax validator (`docker compose config --quiet`) inside the online file editor.
- Added one-click multi-stage Dockerfile generator for .NET / Node / Python / Go projects without a Dockerfile.
- Added project pinning/favorites (★ sorted to top), session activity history viewer, and keyboard shortcuts (`/` to search, `r` to refresh).
## 2026.12.27.4
- Fixed in-place plugin update when installed via upgradepkg (.txz) without /boot/config/plugins/aspire-unraid.plg (automatically falls back to `plugin install` to register the .plg on flash).
- Added VERSION stamp in .txz so installed version displays accurately even without a .plg file.
## 2026.12.27.3
- Added host Port Allocation &amp; Listening Map modal (Hub, OTLP/Resource, Docker mappings, Compose, standalone dashboards with conflict &amp; live listening indicators).
- Added Git Commit History &amp; one-click Rollback/Checkout modal (last 20 commits with copy hash &amp; detached HEAD checkout).
- Added one-click Hub instance duplication (auto-allocates non-conflicting host ports and isolated APP_DATA_DIR).
- Added Docker image metadata inspector (digest, arch, size, entrypoint, ports, volumes), Env editor value mask toggle &amp; .env download, and optional health_watchdog.sh for Unraid User Scripts / cron self-healing.
## 2026.12.27.2
- Added Hub interactive SVG dependency topology graph (WithReference / WaitFor DAG visualization).
- Added real-time log viewer keyword search &amp; Error/Warn filter chips (live compatible with streaming async logs).
- Added pre-save host port conflict detector for Docker container mappings and standalone Aspire Dashboard ports.
- Added bulk actions: batch check all Git repos for remote updates &amp; one-click stop all standalone projects.
- Added per-project notes (searchable), one-click .env.example import in env editor, and enhanced Unraid Home Dashboard tile with free disk space &amp; running standalone quick links.
## 2026.12.27.1
- Performance: fast Aspire version check in Hub sync, single-call batch Docker Compose status, and async cached Docker CPU/Memory stats.
- Async background task runner with 2s live log streaming for dotnetup, Aspire CLI, .NET SDK installs, and project/Docker builds (prevents Nginx 504 timeouts).
- Security &amp; reliability: automatic 10MB log rotation, one-click log &amp; NuGet cache cleanup, strict path depth guard on project deletion, escaped Git credential host matching, and redacted JSON backup export.
- New features: custom Hub executable command/args/workdir &amp; HTTP health checks, preserved apphost.custom.cs snippet editor, clickable Compose single-service logs &amp; restart, Docker network/restart/CPU/memory presets &amp; Unraid icon label, Unraid system notifications, /mnt directory browser, remote Git update checker, and isolated NuGet.Config editor.
## 2026.12.27
- Full Docker project support: Git + Dockerfile (AddDockerfile), prebuilt Docker images (AddContainer with one-click presets &amp; auto-inspect), and Docker Compose stacks (paste YAML, online editor, auto .env bootstrap, per-service status &amp; pull/rebuild).
- Hub cross-service references (WithReference + WaitFor) verified on Aspire 17.0.2, live Docker CPU/Memory stats, Docker disk usage &amp; safe image/builder prune.
- Added bulk .env paste parser, auto-scan PROJECTS_DIR for unregistered projects, quick type/running filter pills, container shell command copy, and JSON backup/restore.
## 2026.12.26
- Initial research release of Aspire &amp; .NET Toolchain Manager for Unraid.
- Supports dotnetup SDK version management, Aspire CLI, and Git installation on persistent Unraid appdata storage.
- Includes Dynamix WebGUI for creating Aspire projects, Visual Studio-style Git cloning, building, running, fixed Aspire Dashboard token management, and one-click Dashboard access.
- Integrates Unraid array lifecycle hooks (started / stopping_svcs) for clean disk unmounting.
