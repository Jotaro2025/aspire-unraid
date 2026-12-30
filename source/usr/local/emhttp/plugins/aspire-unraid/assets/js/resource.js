/**
 * Aspire Unraid Plugin - Resource History Trend Modal
 * Renders lightweight SVG sparklines (CPU load / memory / disk usage) from
 * the ring-buffer samples recorded by the `resource_history` API action.
 */
(function () {
  'use strict';

  const modal = document.getElementById('aspire-resource-modal');
  const body = document.getElementById('resource-history-body');
  if (!modal || !body) return;

  let refreshTimer = null;

  function svgSparkline(values, color, maxValue) {
    const w = 640;
    const h = 110;
    const pad = 8;
    const vals = values.map((v) => (typeof v === 'number' && isFinite(v) ? v : 0));
    if (vals.length === 0) return '<div class="aspire-muted">暂无采样数据</div>';
    const max = Math.max(maxValue || 0, ...vals, 1);
    const stepX = vals.length > 1 ? (w - pad * 2) / (vals.length - 1) : 0;
    const pts = vals.map((v, i) => {
      const x = pad + i * stepX;
      const y = h - pad - (v / max) * (h - pad * 2);
      return `${x.toFixed(1)},${y.toFixed(1)}`;
    });
    const polyline = pts.join(' ');
    const area = `${pad},${h - pad} ${polyline} ${(pad + (vals.length - 1) * stepX).toFixed(1)},${h - pad}`;
    return `
      <svg viewBox="0 0 ${w} ${h}" preserveAspectRatio="none" role="img" aria-label="trend" style="width:100%;height:110px;display:block;">
        <polygon points="${area}" fill="${color}" opacity="0.12"></polygon>
        <polyline points="${polyline}" fill="none" stroke="${color}" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"></polyline>
      </svg>`;
  }

  function renderMetric(title, samples, key, unit, color, maxValue) {
    const vals = samples.map((s) => s[key]).filter((v) => typeof v === 'number');
    const latest = vals.length ? vals[vals.length - 1] : null;
    const avg = vals.length ? vals.reduce((a, b) => a + b, 0) / vals.length : null;
    const peak = vals.length ? Math.max(...vals) : null;
    return `
      <div class="aspire-card" style="padding:10px 12px;margin-bottom:10px;">
        <div style="display:flex;justify-content:space-between;align-items:baseline;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
          <strong>${title}</strong>
          <span class="aspire-muted">当前 ${latest === null ? '--' : latest + unit} · 平均 ${avg === null ? '--' : avg.toFixed(1) + unit} · 峰值 ${peak === null ? '--' : peak + unit}</span>
        </div>
        ${svgSparkline(vals, color, maxValue)}
      </div>`;
  }

  function renderSamples(samples) {
    if (!Array.isArray(samples) || samples.length === 0) {
      body.innerHTML = '<div class="aspire-empty">尚无资源历史采样。保持页面打开后约每分钟会自动记录一次（最多保留 120 个采样点）。</div>';
      return;
    }
    const first = samples[0];
    const last = samples[samples.length - 1];
    const fmt = (t) => new Date(t * 1000).toLocaleString('zh-CN', { hour12: false });
    const latest = samples[samples.length - 1];
    body.innerHTML = `
      <div class="aspire-muted" style="margin-bottom:10px;">
        采样点：<strong>${samples.length}</strong> / 120 · 区间：${fmt(first.t)} → ${fmt(last.t)} · 最近项目数：${latest.projects ?? '--'} · 统一 Hub：${latest.hub ? '运行中' : '未运行'}
      </div>
      ${renderMetric('CPU 负载占比 (1 分钟 Load / 核心数)', samples, 'cpu', '%', '#3b82f6', 100)}
      ${renderMetric('内存使用率 (MemAvailable)', samples, 'mem', '%', '#8b5cf6', 100)}
      ${renderMetric('持久化目录磁盘使用率', samples, 'disk', '%', '#10b981', 100)}
      <div class="aspire-muted" style="font-size:12px;">说明：本页面打开期间每分钟自动采样一次（最多保留 120 个采样点），历史数据持久化在 APPDATA_DIR/logs/resource_history.json。</div>`;
  }

  async function loadHistory(force = false) {
    if (!window.AspireApp) return;
    try {
      const res = await window.AspireApp.apiCall('resource_history', force ? { force: true } : {});
      if (modal.style.display !== 'none') {
        renderSamples(res.samples || []);
      }
    } catch (e) {
      if (modal.style.display !== 'none') {
        body.innerHTML = `<div class="aspire-empty">加载资源趋势失败: ${window.AspireApp.escapeHtml(e.message)}</div>`;
      }
    }
  }

  function stopAuto() {
    if (refreshTimer) {
      clearInterval(refreshTimer);
      refreshTimer = null;
    }
  }

  function openModal() {
    modal.style.display = 'flex';
    body.textContent = '正在加载资源趋势...';
    loadHistory(false);
  }

  // Background sampler: keeps the ring buffer warm even when the modal is closed.
  setInterval(() => {
    if (!document.hidden) loadHistory(false);
  }, 60000);
  window.addEventListener('load', () => {
    setTimeout(() => loadHistory(false), 2500);
  });

  document.getElementById('btn-resource-history')?.addEventListener('click', openModal);
  document.getElementById('btn-close-resource-modal')?.addEventListener('click', () => {
    stopAuto();
    modal.style.display = 'none';
  });
  document.getElementById('btn-refresh-resource-modal')?.addEventListener('click', () => loadHistory(true));
})();
