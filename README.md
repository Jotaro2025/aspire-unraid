# Aspire & .NET Toolchain Manager for Unraid (`aspire-unraid`)

一个面向科研与自托管实验场景的 **Unraid 原生插件**，在 Unraid WebGUI（Dynamix）中提供：

1. **`.NET` 多版本管理（基于 `dotnetup`）**：一键安装 `dotnetup`，按通道（`latest` / `lts` / `10.0` / `9.0` / `preview`）或精确版本安装/卸载 .NET SDK。
2. **`Aspire CLI` 与 `Git` 工具链管理**：一键安装和检测 `aspire` CLI、Slackware `git` 及 Unraid Docker 环境。
3. **项目管理与新建（`aspire new`）**：支持从 Aspire 模板创建新项目、指定 `global.json` 固定 SDK 版本、自动初始化 Git。
4. **Visual Studio 风格 Git 克隆导入**：输入仓库 URL 时自动按仓库名拼接本地项目路径（可编辑），支持分支选择、HTTPS PAT 临时认证（克隆后自动从 `.git/config` 清除令牌），并自动探测 `*AppHost*.csproj` / `apphost.cs` 与 `global.json`。
5. **一键构建与运行 + Aspire 固定密钥管理**：通过 `DOTNET_DASHBOARD_FRONTEND_BROWSERTOKEN` 管理全局或项目级固定仪表盘令牌，支持 `ASPIRE_ALLOW_UNSECURED_TRANSPORT=true` 局域网 HTTP 直连，点击「打开 Aspire 仪表盘」即可携带 `?t=<token>` 免手输令牌查看服务状态与遥测。
6. **严格遵循 Unraid 目录与阵列生命周期规范**。

---

## Unraid 目录存储规范设计

Unraid 操作系统运行在内存根文件系统（RAMFS）中，且引导 U 盘（`/boot`）不宜高频写入。本插件严格分离三类存储：

| 存储位置 | 路径 | 用途 |
| :--- | :--- | :--- |
| **U 盘配置区**（低频写入） | `/boot/config/plugins/aspire-unraid/` | 仅存放 `.plg`、`.txz`、`aspire-unraid.cfg`（含固定密钥与路径配置）、`projects.json` |
| **阵列/缓存持久化区**（高频读写） | `/mnt/user/appdata/aspire-unraid/`（可自定义，强制校验位于 `/mnt/` 下） | 存放 `toolchain/dotnetup_bin`、`toolchain/xdg_data`（`DOTNET_ROOT`）、`toolchain/aspire`、`toolchain/nuget/packages`（`NUGET_PACKAGES`）、`logs/` 与默认 `projects/` |
| **内存运行态区** | `/usr/local/emhttp/plugins/aspire-unraid/` 与 `/var/run/aspire-unraid/` | Dynamix WebGUI 页面、PHP API、脚本、进程 PID 文件 |

### Unraid 阵列事件钩子（`event/`）
- `event/started`：阵列启动后自动初始化持久化目录、写入 `/etc/profile.d/aspire-unraid.sh`（让 SSH / WebTerminal 直接使用 `dotnetup`、`dotnet`、`aspire`），并按需自启标记项目。
- `event/stopping_svcs`：在 Unraid 停止阵列卸载磁盘前，优雅终止所有由插件启动的 Aspire 进程组，避免 `/mnt/user` 占用导致无法卸载。

---

## 目录结构

```text
aspire-unraid/
├── aspire-unraid.plg                                  # Unraid 插件安装清单
├── build.ps1 / build.sh                               # 打包 .txz 并更新 .plg MD5
├── archive/                                           # 打包产物 (.txz)
└── source/usr/local/emhttp/plugins/aspire-unraid/
    ├── AspireUnraid.page                              # Dynamix WebGUI 主页面
    ├── assets/
    │   ├── style.css                                  # 兼容 Unraid 明/暗主题样式
    │   └── app.js                                     # 前端交互（VS 风格克隆、实时状态、日志弹窗）
    ├── include/
    │   ├── config.php                                 # Unraid 配置、路径校验、密钥生成、端口探测
    │   ├── api.php                                    # AJAX JSON 接口
    │   └── autostart.php                              # 阵列启动自启脚本
    ├── scripts/
    │   ├── env.sh                                     # 统一环境变量加载（XDG / DOTNET_ROOT / NUGET）
    │   ├── toolchain.sh                               # dotnetup / Aspire CLI / Git 安装与状态
    │   └── project.sh                                 # new / clone / pull / build / start / stop / logs
    └── event/
        ├── started                                    # Unraid 阵列启动钩子
        └── stopping_svcs                              # Unraid 阵列停止钩子
```

---

## 打包与在 Unraid 上安装

### 1. 构建插件包
在 Windows PowerShell 中运行：
```powershell
.\build.ps1
```
或在 Linux / WSL 中运行：
```bash
./build.sh
```
脚本会将 `source/` 打包为 `archive/aspire-unraid-<version>-x86_64-1.txz`，并自动计算 MD5 写回 `aspire-unraid.plg`。

### 2. 部署到 Unraid
- **方式 A（GitHub 远程安装）**：将本仓库推送到 GitHub，修改 `aspire-unraid.plg` 中的 `gitURL` 为你的仓库地址，然后在 Unraid WebGUI → **Plugins** → **Install Plugin** 中填入 `.plg` Raw URL 即可安装。
- **方式 B（本地局域网调试安装）**：将 `aspire-unraid.plg` 和 `archive/aspire-unraid-*.txz` 复制到 Unraid（例如 `/boot/config/plugins/aspire-unraid/`），在 Unraid 终端执行：
  ```bash
  upgradepkg --install-new --reinstall /boot/config/plugins/aspire-unraid/aspire-unraid-*.txz
  ```

安装完成后，在 Unraid WebGUI 的 **Settings → Aspire & .NET 管理** 即可使用。
