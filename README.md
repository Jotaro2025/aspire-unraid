# Aspire & .NET Toolchain Manager for Unraid (`aspire-unraid`)

一个面向科研与自托管实验场景的 **Unraid 原生插件**，已在 **Unraid 7.4.1 + PHP 8.4 + .NET 10.0 + Aspire CLI 17.0.2** 实机验证跑通。

## 核心能力

1. **两类清晰分区的 Aspire 与 Docker 项目托管**
   - **一类 · 统一 Hub 聚合托管（独立小项目与 Docker 容器集合）**：自动维护单一常驻 Aspire 17 `apphost.cs` + `apphost.run.json`（支持 `apphost.custom.cs` 自定义 C# 扩展片段不被覆盖），通过 `AddDotnetProject` / `AddExecutable`（支持自定义启动命令与参数，兼容 `uv`/`uvicorn`/`pnpm`/`bun`）/ `AddDockerfile` / `AddContainer` 将多个项目聚合在**同一个固定端口 + 同一个固定密钥**的 Aspire 仪表盘中；支持跨服务依赖（`WithReference` + `WaitFor`）、**SVG 依赖拓扑图**、**宿主机端口分配与 HTTP 探活总览（支持导出 Homepage YAML 与浏览器书签）**、**受管 Docker 容器总览与僵尸清理**、保存前端口冲突检测、一键克隆实例、**单项目 `APP_DATA_DIR` 快照备份下载与安全恢复（含恢复前自动 `pre-restore` 保护快照）**、项目原地重命名、置顶收藏、紧凑/详细视图与持久化排序、自定义 `#标签` 分组筛选与用途备注、HTTP 健康检查（`WithHttpHealthCheck`）与红/绿/黄健康状态徽章、一键生成多阶段 `Dockerfile`、自动解析 `EXPOSE` / `ASPNETCORE_HTTP_PORTS` / `VOLUME` / `.env.example`、自定义 Docker 运行参数（GPU / Intel 核显 / `--shm-size` / `--network` / `--restart` / 内存与 CPU 限额）、注入 Unraid Docker 标签与图标（`net.unraid.docker.icon`）、镜像元数据检视、异步实时 CPU/内存占用展示、一键切换原生/Dockerfile 运行模式与 `WithExplicitStart()`（按需启动）。
   - **二类 · 独立聚合项目（自带 AppHost / Docker Compose）**：针对本身包含 `*AppHost*.csproj` / `apphost.cs` 的完整 Aspire 解决方案，以及 `docker-compose.yml` / `compose.yaml` 多容器项目（支持直接粘贴 YAML 创建、内置预设模板、在线编辑 `docker-compose.yml` / `appsettings.json` / `.env` / `Dockerfile` 并支持多文件头部切换与 JSON/YAML 语法校验、不中断服务预拉取最新镜像 `compose pull`、自动 `.env` 初始化与 `.env.example` 一键导入、逐服务状态徽章点击查看单服务日志或单独重启、一键拉取镜像重建、局域网端口直达、一键启动全部自启项与批量停止）。
2. **极简新建 + Visual Studio 风格 Git 克隆 + 后台异步任务与版本回滚**
   - 新建/克隆默认仅展示核心必填项，其余选项收纳在折叠的「高级选项」中；支持免 Unraid XML 模板快捷托管现成 Docker 镜像（支持 Unraid 本地已有镜像下拉选择 + Redis/PostgreSQL/MySQL/MongoDB/MinIO/Qdrant/Ollama/RabbitMQ/Seq/Nginx/Adminer/OpenWebUI 12 种快捷预设 + 自动 `docker image inspect` 探测端口与卷）。
   - Git 克隆自动按仓库名拼接路径，支持 GitHub CLI (`gh`) 设备码 OAuth 登录并下拉选择私人仓库；支持 `/mnt/...` 图形化目录路径选择器、一键扫描 `PROJECTS_DIR` 批量导入未登记目录、批量远端 Git 新提交检测与一键批量拉取重建、**Git 提交历史回滚与工作区 Diff/Stash 暂存管理**、容器运行状态 `docker inspect` 与异步 `APP_DATA_DIR` 磁盘占用展示、Nginx/Caddy 反向代理配置一键生成、**全局共享环境变量库（600 权限隔离，支持任意项目一键导入）**、环境变量批量粘贴/`.env` 导出与防肩窥掩码、重型构建/SDK 安装后台异步执行 + 实时日志流（支持 100/200/500 行切换与关键字过滤）、全量巡检自愈脚本（`health_watchdog.sh` 支持 Hub 与自启独立/Compose 项）、**一键环境诊断 (Doctor) 与脱敏诊断包下载**、以及全局配置与项目清单 JSON 导出（支持脱敏导出）/导入恢复。
3. **`.NET` 多版本管理（`dotnetup`）+ `Aspire 17 CLI` + `NuGet.Config` + `Git` + `Docker` 镜像与空间清理**
   - WebGUI 顶部提供 5 步环境就绪清单条，支持后台异步一键安装 `dotnetup`、按通道或版本安装/卸载 `.NET SDK`（含 `.NET 10+` 前置检查）、安装与自更新 `Aspire 17 CLI`（`aspire update --self` / `aspire doctor` / `aspire config` / `aspire docs api search` / `aspire template source` / 自动注入 SSH Bash 命令补全）、在线编辑隔离 `NuGet.Config`（内置官方/华为云/腾讯云镜像源预设）、检测宿主机 `libicu`、Docker / Compose 状态与空间占用，并提供**本地 Docker 镜像管理器（搜索与安全 `docker rmi` 删除未使用镜像）**、单项目 `bin/obj` 清理以及一键清理 Docker 悬空镜像/BuildKit 缓存、插件日志与 NuGet 缓存。
   - 原生支持 Aspire 17.0 全套能力：官方 Mermaid 架构图导出（`aspire describe --format mermaid`）、按环境安全管理机密（`aspire secret --environment --envvar`）、图形化托管集成安装器（`aspire add`）、一键 `aspire init` 升级已有项目、`aspire ps`、`aspire publish` 部署工件导出、`aspire.config.json` 在线编辑、`WithTags` / `WithDisplayOrder` / `WithTerminal()` 同步至新版仪表盘、**一键重启 Hub 异常/不健康子资源**、**持久化目录磁盘空间分布分析弹窗**、**全局 `Ctrl+K` 快捷命令面板**、实时进程运行时长（`uptime`）、正则/反向排除日志查看器，以及键盘快捷键（`Ctrl+K`、`/`、`R`、`1-6`、`?`、`Esc`）与清爽的卡片「更多 ▾」操作收纳。
   - 独立 **「Git 设置与 SSH 密钥」** 标签页：图形化配置 `user.name`、`user.email`、`pull.rebase`、`http/https proxy`、`http.sslVerify`、`safe.directory=*`、隔离 HTTPS 凭据以及插件专用 `ed25519` SSH 密钥（不污染宿主机 `/root/.gitconfig` 与 `/root/.ssh`）。
4. **Aspire 官方全局设置与固定密钥**
   - 默认固定密钥为易记的 `aspire-unraid`（可自定义或随机生成），同时支持 `BrowserToken` / `Unsecured`（匿名免密）鉴权模式、仪表盘标题 `DASHBOARD__APPLICATIONNAME`、容器运行时 `ASPIRE_CONTAINER_RUNTIME`、遥测条数上限 `MaxLogCount / MaxTraceCount / MaxMetricsCount`、语言覆盖与遥测 Opt-Out。
5. **严格遵循 Unraid 存储与阵列生命周期规范**
   - 轻量配置在 `/boot/config/plugins/aspire-unraid/`；重型工具链、SDK、NuGet 缓存、Hub 与项目在 `/mnt/.../appdata/aspire-unraid/`（强制校验 `/mnt/` 路径，并在顶栏实时显示磁盘可用空间与可写状态）。
   - `event/started` 与 `event/stopping_svcs` 自动处理终端环境注入、Hub/独立项目分控自启（含持久化 `logs/autostart.log` 启动日志查看器）、Unraid 系统通知推送及停阵列前优雅终止全部 Aspire 进程组。插件更新遵循 Unraid 原生规范，统一通过 Unraid **Plugins** 页面管理。
   - **插件托管 Cron 定时任务**：在设置页勾选即可自动写入 `/boot/config/plugins/aspire-unraid/aspire-unraid.cron` 并调用 `update_cron`，支持定时健康巡检自愈与**全部项目 `APP_DATA_DIR` 自动快照备份（可配置 Cron 表达式与每项目保留份数，自动清理旧快照）**，也可随时点击「立即备份全部项目」。
6. **安全加固、可观测性与质量保障**
   - 所有 API 请求在服务端校验 Unraid `csrf_token`（403 拒绝伪造请求）；`gh` CLI 下载强制校验官方 SHA256，dotnetup / Aspire CLI / Git 安装包改为先落盘再执行并记录 SHA256（支持环境变量固定校验值）；项目文件编辑与备份下载/删除/恢复均执行 `/mnt/` 路径与 `realpath` 越界校验。
   - 顶栏常驻 **Doctor 环境诊断徽章**（正常 / 警告 / 异常计数，点击查看报告）；**宿主机资源使用趋势弹窗**（CPU 负载 / 内存 / 磁盘 历史 Sparkline，每分钟自动采样，最多保留 120 点）；项目卡片支持**复选框批量启动/停止**。
   - 界面支持**中文 / English 一键切换**（记忆在浏览器 `localStorage`）；所有弹窗具备 `role="dialog"` / `aria-modal`、Tab 焦点锁定与关闭后焦点恢复；日志查看器支持下载当前筛选结果。
   - CI 覆盖 PHP 语法、Bash/ShellCheck、JS 语法、`.plg` XML、DOM/API 一致性脚本，以及 **`tests/php/run_tests.php` 纯函数单元测试**（`php tests/php/run_tests.php` 可直接运行，无第三方依赖）。

---

## 开源协议

本项目基于 [MIT License](LICENSE) 开源。

---

## 目录结构

```text
aspire-unraid/
├── .github/workflows/ci.yml                           # PHP / Bash / JS / .plg / DOM-API 一致性与 PHP 单元测试 CI
├── aspire-unraid.plg                                  # Unraid 插件清单（仅保留近期更新记录）
├── CHANGELOG.md                                       # 完整版本更新历史
├── build.ps1 / build.sh                               # 打包 .txz 并更新 .plg MD5
├── tests/
│   ├── php/run_tests.php                              # 纯函数 PHP 单元测试（无依赖）
│   └── js/check_consistency.js                        # DOM ID / API Action 一致性检查脚本
├── archive/                                           # 打包产物 (.txz)
└── source/usr/local/emhttp/plugins/aspire-unraid/
    ├── AspireUnraid.page                              # Dynamix WebGUI 主页面（6 标签页）
    ├── AspireDashboard.page                           # Unraid 首页 Dashboard 状态卡片
    ├── assets/
    │   ├── style.css                                  # 适配 Unraid 明/暗主题与按钮样式
    │   ├── app.js                                     # 前端核心交互（filemtime 自动防缓存）
    │   └── js/
    │       ├── i18n.js                                # 中文 / English 界面切换
    │       ├── a11y.js                                # 弹窗 ARIA / 焦点锁定 / 焦点恢复
    │       ├── resource.js                            # 宿主机资源使用趋势 Sparkline 弹窗
    │       └── doctor.js                              # 顶栏 Doctor 诊断状态徽章
    ├── include/
    │   ├── config.php                                 # Unraid 配置、Hub 生成器、安全校验、通知
    │   ├── api.php                                    # AJAX JSON 主接口（适配 Unraid CSRF）
    │   ├── api_extra.php                              # 扩展接口（异步任务/NuGet/目录浏览/Compose 单服务）
    │   └── autostart.php                              # 阵列启动自启脚本（独立控制 Hub 与项目）
    ├── scripts/
    │   ├── env.sh                                     # 统一环境变量加载（隔离存储、SSH 与日志轮转）
    │   ├── async_task.sh                              # 后台异步任务执行与实时日志轮询
    │   ├── health_watchdog.sh                         # Unraid User Scripts / Cron 定时巡检自愈脚本
    │   ├── toolchain.sh                               # dotnetup / Aspire CLI / Git / 磁盘与缓存清理
    │   ├── hub.sh                                     # 统一 Aspire Hub 生命周期管理
    │   ├── project.sh                                 # 项目创建/克隆/检测/构建/Compose/Git 更新检测
    │   ├── git_config.sh                              # 隔离 Git 配置与 ed25519 SSH 密钥管理
    │   └── gh_auth.sh                                 # 隔离 GitHub CLI (gh) 设备码 OAuth 管理
    └── event/
        ├── started                                    # Unraid 阵列启动钩子
        └── stopping_svcs                              # Unraid 阵列停止钩子
```

---

## 打包与部署

```powershell
# Windows 打包
.\build.ps1

# Linux / WSL 打包
./build.sh
```

在 Unraid 上可通过 **Plugins → Install Plugin** 粘贴 `.plg` Raw URL 安装，或将 `archive/aspire-unraid-*.txz` 复制到 `/boot/config/plugins/aspire-unraid/` 后执行：

```bash
upgradepkg --install-new --reinstall /boot/config/plugins/aspire-unraid/aspire-unraid-*.txz
```

安装完成后访问 Unraid WebGUI → **Settings → Aspire & .NET 管理**。
