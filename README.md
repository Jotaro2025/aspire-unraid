# Aspire & .NET Toolchain Manager for Unraid (`aspire-unraid`)

一个面向科研与自托管实验场景的 **Unraid 原生插件**，已在 **Unraid 7.4.1 + PHP 8.4 + .NET 10.0 + Aspire CLI 17.0.2** 实机验证跑通。

## 核心能力

1. **两类清晰分区的 Aspire 与 Docker 项目托管**
   - **一类 · 统一 Hub 聚合托管（独立小项目与 Docker 容器集合）**：自动维护单一常驻 Aspire 17 `apphost.cs` + `apphost.run.json`，通过 `AddDotnetProject` / `AddExecutable` / `AddDockerfile` / `AddContainer` 将多个 `.NET`（WebAPI / Blazor / MVC / Worker / Console）、Node / Python / Go、`Dockerfile` 源码仓库以及现成 Docker 镜像聚合在**同一个固定端口 + 同一个固定密钥**的 Aspire 仪表盘中；支持自由增删、自动解析 `EXPOSE` / `VOLUME` / `.env.example`（自动避开 Unraid 80/443 并挂载到 `APP_DATA_DIR`）、注入 Unraid Docker 标签、一键切换原生/Dockerfile 运行模式与 `WithExplicitStart()`（按需启动）、在线预览 `apphost.cs`。
   - **二类 · 独立聚合项目（自带 AppHost / Docker Compose）**：针对本身包含 `*AppHost*.csproj` / `apphost.cs` 的完整 Aspire 解决方案，以及 `docker-compose.yml` / `compose.yaml` 多容器项目，各自独立启停、查看日志、拉取重建、局域网端口直达与阵列自启开关。
2. **极简新建 + Visual Studio 风格 Git 克隆 + 项目类型自检测**
   - 新建/克隆默认仅展示核心必填项，其余选项收纳在折叠的「高级选项」中；支持免 Unraid XML 模板快捷托管现成 Docker 镜像（自动 `docker image inspect` 探测端口与数据卷）。
   - Git 克隆自动按仓库名拼接路径，克隆后自动探测项目类型（C# Aspire / 多语言 Aspire / .NET Web / .NET Worker / .NET Console / Node / Python / Go / `Dockerfile` / `docker-compose.yml`）并自动归入一类或二类，且支持一键重新检测与运行方式切换。
3. **`.NET` 多版本管理（`dotnetup`）+ `Aspire CLI` + `Git` 图形化管理**
   - WebGUI 一键安装 `dotnetup`、按通道或版本安装/卸载 `.NET SDK`（含 `.NET 10+` 前置检查）、安装 `Aspire CLI`、检测宿主机 `libicu` 与存储空间健康状态。
   - 独立 **「Git 设置与 SSH 密钥」** 标签页：图形化配置 `user.name`、`user.email`、`pull.rebase`、`http/https proxy`、`http.sslVerify`、`safe.directory=*`、隔离 HTTPS 凭据以及插件专用 `ed25519` SSH 密钥（不污染宿主机 `/root/.gitconfig` 与 `/root/.ssh`）。
4. **Aspire 官方全局设置与固定密钥**
   - 默认固定密钥为易记的 `aspire-unraid`（可自定义或随机生成），同时支持 `BrowserToken` / `Unsecured`（匿名免密）鉴权模式、仪表盘标题 `DASHBOARD__APPLICATIONNAME`、容器运行时 `ASPIRE_CONTAINER_RUNTIME`、遥测条数上限 `MaxLogCount / MaxTraceCount / MaxMetricsCount`、语言覆盖与遥测 Opt-Out。
5. **严格遵循 Unraid 存储与阵列生命周期规范**
   - 轻量配置在 `/boot/config/plugins/aspire-unraid/`；重型工具链、SDK、NuGet 缓存、Hub 与项目在 `/mnt/.../appdata/aspire-unraid/`（强制校验 `/mnt/` 路径，并在顶栏实时显示磁盘可用空间与可写状态）。
   - `event/started` 与 `event/stopping_svcs` 自动处理终端环境注入、项目自启及停阵列前优雅终止全部 Aspire 进程组。

---

## 目录结构

```text
aspire-unraid/
├── aspire-unraid.plg                                  # Unraid 插件清单
├── build.ps1 / build.sh                               # 打包 .txz 并更新 .plg MD5
├── archive/                                           # 打包产物 (.txz)
└── source/usr/local/emhttp/plugins/aspire-unraid/
    ├── AspireUnraid.page                              # Dynamix WebGUI 主页面（5 标签页）
    ├── assets/
    │   ├── style.css                                  # 适配 Unraid 明/暗主题与按钮样式
    │   └── app.js                                     # 前端交互（filemtime 自动防缓存）
    ├── include/
    │   ├── config.php                                 # Unraid 配置、Hub 生成器、proc_open 执行器
    │   ├── api.php                                    # AJAX JSON 接口（适配 Unraid CSRF）
    │   └── autostart.php                              # 阵列启动自启脚本
    ├── scripts/
    │   ├── env.sh                                     # 统一环境变量加载（隔离存储与 SSH）
    │   ├── toolchain.sh                               # dotnetup / Aspire CLI / Git / 磁盘健康检测
    │   ├── hub.sh                                     # 统一 Aspire Hub 生命周期管理
    │   ├── project.sh                                 # new / new-dotnet / clone / detect / build / run
    │   └── git_config.sh                              # 隔离 Git 配置与 ed25519 SSH 密钥管理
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
