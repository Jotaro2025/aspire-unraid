/**
 * Aspire Unraid Plugin - Lightweight UI i18n (中文 / English)
 * Translates exact-match Chinese UI phrases (text nodes + placeholder/title/aria-label)
 * via a MutationObserver so dynamically rendered cards/modals are covered too.
 * Persists the selected language in localStorage (`aspire_ui_lang`).
 */
(function () {
  'use strict';

  const STORAGE_KEY = 'aspire_ui_lang';
  const root = document.getElementById('aspire-app');
  if (!root) return;

  const PHRASES = {
    // Header / tabs / KPI
    '项目管理 & 仪表盘': 'Projects & Dashboard',
    '新建 / Git 克隆': 'New / Git Clone',
    '工具链 & .NET 版本': 'Toolchain & .NET',
    'Git & SSH 凭据': 'Git & SSH Credentials',
    '目录与全局设置': 'Storage & Global Settings',
    '关于与诊断': 'About & Diagnostics',
    '刷新状态': 'Refresh',
    '操作记录': 'Activity',
    '资源趋势': 'Resource Trends',
    '诊断检测中...': 'Checking diagnostics...',
    '诊断: 正常': 'Diagnostics: OK',
    '诊断: 不可用': 'Diagnostics: Unavailable',
    '存储检测中...': 'Checking storage...',
    '自动刷新: 15s': 'Auto-refresh: 15s',
    '自动刷新: 30s': 'Auto-refresh: 30s',
    '自动刷新: 60s': 'Auto-refresh: 60s',
    '自动刷新: 关': 'Auto-refresh: Off',
    '统一 Aspire Hub': 'Unified Aspire Hub',
    '托管项目': 'Managed Projects',
    '工具链': 'Toolchain',
    '持久化存储': 'Persistent Storage',
    '管理 ↗': 'Manage ↗',
    '端口总览 ↗': 'Port Map ↗',
    '版本管理 ↗': 'Versions ↗',
    '空间分析 ↗': 'Storage ↗',
    // Projects tab
    '一类 · 统一 Hub 聚合托管（独立小项目 & 容器集合）': 'Category 1 · Unified Hub (Small Projects & Containers)',
    '二类 · 独立聚合项目（自带 AppHost / Docker Compose）': 'Category 2 · Standalone Projects (AppHost / Docker Compose)',
    '已接入 Hub 的项目': 'Projects in Hub',
    '打开 Aspire 仪表盘 ↗': 'Open Aspire Dashboard ↗',
    '复制链接': 'Copy Link',
    '启动统一 Hub': 'Start Unified Hub',
    '停止 Hub': 'Stop Hub',
    '同步编排并重载': 'Sync & Reload Hub',
    '重启异常资源': 'Restart Unhealthy',
    'apphost.cs': 'apphost.cs',
    '自定义 C#': 'Custom C#',
    '语法预检': 'Preflight Check',
    'aspire.config': 'aspire.config',
    'Hub 机密': 'Hub Secrets',
    '发布导出': 'Publish Export',
    '依赖拓扑': 'Topology',
    '端口总览': 'Port Map',
    '容器总览': 'Containers',
    'AppHost 列表': 'AppHost List',
    'Hub 日志': 'Hub Logs',
    '全部': 'All',
    '已置顶': 'Pinned',
    '运行中': 'Running',
    '已停/异常': 'Stopped/Error',
    '重置筛选': 'Reset Filters',
    '排序: 置顶优先': 'Sort: Pinned first',
    '排序: 名称 A-Z': 'Sort: Name A-Z',
    '排序: 运行中优先': 'Sort: Running first',
    '排序: 最近创建': 'Sort: Newest',
    '紧凑视图': 'Compact View',
    '详细视图': 'Detailed View',
    '检查全部 Git 更新': 'Check All Git Updates',
    '一键更新全部过期仓库': 'Update All Outdated Repos',
    '启动全部自启项': 'Start All Auto-Start',
    '停止全部独立项目': 'Stop All Standalone',
    '批量启动': 'Batch Start',
    '批量停止': 'Batch Stop',
    '全选当前筛选': 'Select All Visible',
    '清除选择': 'Clear Selection',
    '启动': 'Start',
    '停止': 'Stop',
    '重启': 'Restart',
    '重构': 'Rebuild',
    '重建更新': 'Rebuild & Update',
    '拉取并更新': 'Pull & Update',
    '拉取镜像': 'Pull Image',
    '重建镜像': 'Rebuild Image',
    '运行日志': 'Runtime Logs',
    '日志': 'Logs',
    '环境变量': 'Env Vars',
    '分支': 'Branches',
    '更多 ▾': 'More ▾',
    '容器配置': 'Container Config',
    '启动/健康': 'Startup / Health',
    '依赖': 'References',
    '属性 / 标签 / 备注': 'Notes / Tags',
    '移除项目': 'Remove Project',
    '镜像详情': 'Image Details',
    '容器状态': 'Container State',
    '编辑 Dockerfile': 'Edit Dockerfile',
    '生成 Dockerfile': 'Generate Dockerfile',
    '转为 Aspire 17': 'Convert to Aspire 17',
    '改用 Dockerfile': 'Use Dockerfile',
    '改用原生运行': 'Use Native Run',
    '改用 Compose': 'Use Compose',
    'Git 提交历史': 'Git History',
    '检查远端更新': 'Check Remote Updates',
    '设为按需启动': 'Set On-Demand Start',
    '改为随 Hub 自启': 'Start With Hub',
    '切换为代理模式': 'Switch to Proxy Mode',
    '切换为直绑模式': 'Switch to Direct Bind',
    '重新探测目录': 'Re-detect Directory',
    '清理 bin/obj 缓存': 'Clean bin/obj',
    '克隆实例配置': 'Duplicate Config',
    '数据目录备份': 'Data Backups',
    '编辑 appsettings.json': 'Edit appsettings.json',
    '复制终端调试命令': 'Copy Debug CLI',
    '导出配置 (JSON)': 'Export Config (JSON)',
    '反代配置': 'Reverse Proxy',
    '打开独立仪表盘 ↗': 'Open Standalone Dashboard ↗',
    '编辑 Compose': 'Edit Compose',
    '编辑 .env': 'Edit .env',
    '端口/密钥': 'Port / Token',
    '自启: 开': 'Auto-Start: On',
    '自启: 关': 'Auto-Start: Off',
    '预拉最新镜像': 'Pre-pull Images',
    '校验 YAML 语法': 'Validate YAML',
    '复制 Compose 命令': 'Copy Compose Cmd',
    'Aspire 17 机密': 'Aspire 17 Secrets',
    '添加托管集成': 'Add Integration',
    '升级 Aspire 包': 'Update Aspire Packages',
    '发布部署工件': 'Publish Artifacts',
    '切换 Git 分支': 'Switch Git Branch',
    '复制终端命令': 'Copy Terminal Command',
    '关闭': 'Close',
    '刷新': 'Refresh',
    '下载': 'Download',
    '复制': 'Copy',
    '重新扫描': 'Rescan',
    '立即巡检': 'Run Watchdog Now',
    '巡检日志': 'Watchdog Logs',
    '开机自启日志': 'Autostart Logs',
    // Settings / About
    '保存配置到 U 盘': 'Save to USB Flash',
    '恢复推荐默认': 'Restore Defaults',
    '全局共享环境变量库': 'Global Shared Env Library',
    '检视生效环境变量': 'Inspect Effective Env',
    '导出配置与项目清单 (JSON 备份)': 'Export Backup (JSON)',
    '导入恢复备份 (JSON)': 'Import Backup (JSON)',
    '立即备份全部项目': 'Backup All Projects Now',
    '显示/隐藏': 'Show / Hide',
    '随机生成': 'Generate',
    '复制路径': 'Copy Path',
    '复制脚本路径': 'Copy Script Path',
    '一键环境诊断': 'Run Diagnostics',
    '磁盘空间分析': 'Storage Breakdown',
    '下载诊断包': 'Download Diag Bundle',
    '复制摘要': 'Copy Summary',
    'Unraid 插件页 ↗': 'Unraid Plugins ↗',
    'Unraid 存储规范与 Aspire 全局设置': 'Unraid Storage & Global Aspire Settings',
    'Aspire 仪表盘鉴权与网络': 'Aspire Dashboard Auth & Network',
    'Aspire 运行时与遥测配额（官方文档全局项）': 'Aspire Runtime & Telemetry Limits',
    '全局网络代理设置（统一作用于 dotnetup / NuGet / Aspire CLI / gh / Git）': 'Global Proxy Settings (dotnetup / NuGet / Aspire CLI / gh / Git)',
    '定时巡检自愈与自动备份（写入 Unraid 插件 Cron 文件，自动生效）': 'Scheduled Watchdog & Auto Backup (Unraid plugin cron file)',
    '测试代理连通性（GitHub & NuGet）': 'Test Proxy Connectivity (GitHub & NuGet)',
    '关于插件 (': 'About Plugin (',
    // Common placeholders / titles
    '筛选名称 / 端口 / 标签 / 备注 (按 / 聚焦)': 'Filter name / port / tag / notes (press /)',
    '打开全局快捷命令面板 (Ctrl+K / Cmd+K)': 'Open command palette (Ctrl+K / Cmd+K)',
    '查看键盘快捷键 (按 ?)': 'Keyboard shortcuts (press ?)',
    '刷新全部状态（快捷键 R）': 'Refresh all status (shortcut R)',
    '自动刷新状态间隔（后台标签页自动暂停）': 'Auto-refresh interval (pauses in background tabs)',
    '切换界面语言 中文 / English': 'Switch UI language 中文 / English',
    '查看宿主机 CPU / 内存 / 磁盘 历史趋势': 'View host CPU / Memory / Disk trends',
    '点击查看环境诊断 (Doctor) 详情': 'View environment diagnostics (Doctor)',
    '切换紧凑/详细卡片视图': 'Toggle compact/detailed card view',
    '批量检查全部 Git 项目是否有远端新提交': 'Check all Git projects for remote updates',
    '一键清空筛选胶囊、标签与搜索关键字': 'Clear filter pills, tags and search',
    '一键启动所有已标记「阵列自启」且当前未运行的二类独立项目': 'Start all auto-start standalone projects',
    '选择用于批量启动/停止': 'Select for batch start/stop',
    '点击跳转到统一 Hub': 'Open Unified Hub',
    '点击打开宿主机端口总览': 'Open host port map',
    '点击打开工具链与 .NET 版本管理': 'Open toolchain & .NET versions',
    '点击查看持久化目录磁盘占用分布分析': 'View storage breakdown analysis',
    '关闭提示': 'Close notification',
  };

  let lang = 'zh';
  try {
    lang = localStorage.getItem(STORAGE_KEY) === 'en' ? 'en' : 'zh';
  } catch {}

  const textOriginals = new WeakMap();
  const attrOriginals = new WeakMap();
  const ATTRS = ['placeholder', 'title', 'aria-label'];
  let scheduled = false;

  function translatePhrase(str) {
    const key = String(str || '').trim();
    if (!key) return null;
    return Object.prototype.hasOwnProperty.call(PHRASES, key) ? PHRASES[key] : null;
  }

  function processTextNode(node) {
    if (!node || node.nodeType !== 3) return;
    const parent = node.parentElement;
    if (!parent) return;
    const tag = parent.tagName;
    if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'TEXTAREA' || tag === 'CODE' || tag === 'PRE') return;
    if (parent.closest('[data-no-i18n]')) return;
    if (!textOriginals.has(node)) textOriginals.set(node, node.nodeValue);
    const orig = textOriginals.get(node);
    let desired = orig;
    if (lang === 'en') {
      const m = orig.match(/^(\s*)([\s\S]*?)(\s*)$/);
      if (m) {
        const t = translatePhrase(m[2]);
        if (t !== null) desired = m[1] + t + m[3];
      }
    }
    if (node.nodeValue !== desired) node.nodeValue = desired;
  }

  function processAttrs(el) {
    if (!el || el.nodeType !== 1) return;
    if (el.closest('[data-no-i18n]')) return;
    let store = attrOriginals.get(el);
    if (!store) {
      store = {};
      attrOriginals.set(el, store);
    }
    ATTRS.forEach((attr) => {
      if (!el.hasAttribute(attr)) return;
      if (!(attr in store)) store[attr] = el.getAttribute(attr);
      const orig = store[attr];
      let desired = orig;
      if (lang === 'en') {
        const t = translatePhrase(orig);
        if (t !== null) desired = t;
      }
      if (el.getAttribute(attr) !== desired) el.setAttribute(attr, desired);
    });
  }

  function processNode(node) {
    if (!node) return;
    if (node.nodeType === 3) {
      processTextNode(node);
      return;
    }
    if (node.nodeType !== 1) return;
    if (node.tagName === 'SCRIPT' || node.tagName === 'STYLE') return;
    processAttrs(node);
    const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
    let t;
    while ((t = walker.nextNode())) processTextNode(t);
    node.querySelectorAll('*').forEach(processAttrs);
  }

  function applyAll() {
    if (!root) return;
    processNode(root);
    const toggle = document.getElementById('btn-lang-toggle');
    if (toggle) {
      toggle.textContent = lang === 'en' ? '中文' : 'EN';
      toggle.setAttribute('aria-label', lang === 'en' ? '切换到中文界面' : 'Switch to English UI');
    }
  }

  function scheduleApply() {
    if (scheduled) return;
    scheduled = true;
    requestAnimationFrame(() => {
      scheduled = false;
      applyAll();
    });
  }

  function setLang(next) {
    lang = next === 'en' ? 'en' : 'zh';
    try {
      localStorage.setItem(STORAGE_KEY, lang);
    } catch {}
    applyAll();
  }

  document.getElementById('btn-lang-toggle')?.addEventListener('click', () => {
    setLang(lang === 'en' ? 'zh' : 'en');
  });

  const observer = new MutationObserver((mutations) => {
    let relevant = false;
    for (const m of mutations) {
      if (m.type === 'childList' && (m.addedNodes.length > 0 || m.removedNodes.length > 0)) {
        relevant = true;
        break;
      }
      if (m.type === 'characterData') {
        relevant = true;
        break;
      }
      if (m.type === 'attributes') {
        relevant = true;
        break;
      }
    }
    if (relevant) scheduleApply();
  });

  applyAll();
  observer.observe(root, {
    childList: true,
    subtree: true,
    characterData: true,
    attributes: true,
    attributeFilter: ATTRS,
  });
})();
