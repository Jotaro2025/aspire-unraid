/**
 * Aspire Unraid Plugin - Persistent Doctor Status Badge
 * Runs `run_diagnostics` on load and every 5 minutes, surfacing warning/error
 * counts directly in the header so problems are visible without opening About.
 */
(function () {
  'use strict';

  const badge = document.getElementById('header-doctor-badge');
  if (!badge) return;

  let lastChecks = [];

  function updateBadge(checks) {
    lastChecks = checks || [];
    const errors = lastChecks.filter((c) => c.level === 'error');
    const warns = lastChecks.filter((c) => c.level === 'warn');
    if (errors.length > 0) {
      badge.className = 'aspire-badge unhealthy';
      badge.textContent = `诊断: ${errors.length} 项异常${warns.length ? ` · ${warns.length} 项警告` : ''}`;
    } else if (warns.length > 0) {
      badge.className = 'aspire-badge starting';
      badge.textContent = `诊断: ${warns.length} 项警告`;
    } else {
      badge.className = 'aspire-badge running';
      badge.textContent = '诊断: 正常';
    }
    const issues = [...errors, ...warns].map((c) => `[${c.level.toUpperCase()}] ${c.name}: ${c.detail}`);
    badge.title = issues.length ? issues.join('\n') : '所有环境诊断项均正常，点击查看完整报告';
  }

  async function refresh() {
    if (!window.AspireApp) return;
    try {
      const res = await window.AspireApp.apiCall('run_diagnostics');
      updateBadge(res.checks || []);
    } catch (e) {
      badge.className = 'aspire-badge stopped';
      badge.textContent = '诊断: 不可用';
      badge.title = '环境诊断失败: ' + (e.message || 'unknown error');
    }
  }

  badge.addEventListener('click', () => {
    document.querySelector('.aspire-tab[data-tab="about"]')?.click();
    const btn = document.getElementById('btn-run-diagnostics');
    if (btn) btn.click();
  });

  window.addEventListener('load', () => {
    setTimeout(refresh, 1200);
  });
  setInterval(() => {
    if (!document.hidden) refresh();
  }, 300000);
})();
