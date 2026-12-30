/**
 * Aspire Unraid Plugin - Core Frontend Controller
 * Legacy single-file controller (tabs, projects, Hub, toolchain, modals).
 * Newer self-contained features live in assets/js/*.js (i18n, a11y, resource
 * history, doctor badge) and consume the window.AspireApp facade exposed below.
 */
(function () {
  const API_URL = '/plugins/aspire-unraid/include/api.php';
  const appEl = document.getElementById('aspire-app');
  const csrfToken = appEl ? appEl.dataset.csrf || '' : '';

  let currentConfig = {};
  let clonePathManuallyEdited = false;
  let alertTimer = null;
  let cachedProjects = [];
  const selectedProjectIds = new Set();
  let visibleProjectIds = [];
  const activityHistory = (() => {
    try {
      const saved = JSON.parse(sessionStorage.getItem('aspire_activity_history') || '[]');
      return Array.isArray(saved) ? saved.slice(0, 60) : [];
    } catch { return []; }
  })();
  function updateActivityBtnBadge() {
    const b = document.getElementById('btn-activity-log');
    if (b) b.textContent = activityHistory.length > 0 ? `操作记录 (${activityHistory.length})` : '操作记录';
  }
  updateActivityBtnBadge();
  let currentLogRefreshFn = null;
  let logAutoRefreshTimer = null;
  let asyncTaskPollTimer = null;
  let rawModalLogText = '';

  function applyModalLogFilter(scrollToBottom = false) {
    const pre = document.getElementById('modal-log-body');
    const filterInput = document.getElementById('modal-log-filter');
    const countEl = document.getElementById('modal-log-filter-count');
    if (!pre) return;
    const qRaw = (filterInput ? filterInput.value : '').trim();
    const q = qRaw.toLowerCase();
    const useRegex = !!document.getElementById('chk-log-regex')?.checked;
    const invert = !!document.getElementById('chk-log-invert')?.checked;
    const atBottom = scrollToBottom || (pre.scrollHeight - pre.scrollTop - pre.clientHeight < 40);
    const allLines = (rawModalLogText || '').split('\n');
    if (!qRaw) {
      pre.textContent = rawModalLogText || '(无日志输出)';
      if (countEl) countEl.textContent = rawModalLogText ? `共 ${allLines.length} 行` : '';
    } else {
      let matcher = (l) => l.toLowerCase().includes(q);
      if (useRegex) {
        try {
          const re = new RegExp(qRaw, 'i');
          matcher = (l) => re.test(l);
        } catch (err) {
          pre.textContent = `(无效正则表达式: ${err.message})`;
          if (countEl) countEl.textContent = '正则语法错误';
          return;
        }
      }
      const matched = allLines.filter((l) => (invert ? !matcher(l) : matcher(l)));
      pre.textContent = matched.length ? matched.join('\n') : `(未匹配到${invert ? '排除' : '包含'} "${qRaw}" 的日志行)`;
      if (countEl) countEl.textContent = `${invert ? '保留' : '匹配'} ${matched.length} / ${allLines.length} 行`;
    }
    if (atBottom) pre.scrollTop = pre.scrollHeight;
  }

  async function confirmPortConflicts(projectId, portsArr) {
    const valid = portsArr.filter((n) => Number.isInteger(n) && n >= 1 && n <= 65535);
    if (valid.length === 0) return true;
    try {
      const res = await apiCall('check_port_conflicts', { id: projectId || '', ports: valid.join(',') });
      const conflicts = res.conflicts || [];
      if (conflicts.length === 0) return true;
      const lines = conflicts.map((c) => `• 端口 ${c.port}: ${(c.reasons || []).join('；')}`).join('\n');
      return await showConfirmModal('检测到宿主机端口冲突风险', `${lines}\n\n是否仍要强制保存该端口配置？`, '仍要保存');
    } catch {
      return true;
    }
  }

  function stopLogAutoRefresh() {
    if (logAutoRefreshTimer) {
      clearInterval(logAutoRefreshTimer);
      logAutoRefreshTimer = null;
    }
    if (asyncTaskPollTimer) {
      clearInterval(asyncTaskPollTimer);
      asyncTaskPollTimer = null;
    }
    const chk = document.getElementById('chk-auto-refresh-log');
    if (chk) chk.checked = false;
  }

  async function runAsyncTask(kind, payload, title, onSuccess) {
    const startRes = await apiCall('start_async_task', Object.assign({ kind }, payload));
    const taskId = startRes.task_id;
    openLogModal(`${title}（后台执行中...）`, '正在启动后台任务，实时日志每 2 秒刷新...');
    return new Promise((resolve, reject) => {
      let finished = false;
      const pollOnce = async () => {
        if (finished) return;
        try {
          const p = await apiCall('poll_async_task', { task_id: taskId, lines: 200 });
          const pre = document.getElementById('modal-log-body');
          if (pre) {
            rawModalLogText = p.log || (p.result && p.result.log) || '(等待输出...)';
            applyModalLogFilter(false);
          }
          if (p.done) {
            finished = true;
            if (asyncTaskPollTimer) { clearInterval(asyncTaskPollTimer); asyncTaskPollTimer = null; }
            const r = p.result || {};
            const ok = p.exit_code === 0 && r.ok !== false;
            document.getElementById('modal-title').textContent = `${title}（${ok ? '已完成' : '失败'}）`;
            if (r.log && pre && (!p.log || r.log.length > p.log.length)) {
              rawModalLogText = r.log;
              applyModalLogFilter(true);
            }
            if (ok) {
              if (onSuccess) onSuccess(r);
              resolve(r);
            } else {
              const err = new Error(r.error || `任务执行失败 (exit ${p.exit_code})`);
              err.log = r.log || p.log || '';
              reject(err);
            }
          }
        } catch {
          // transient poll failure; retry next tick
        }
      };
      asyncTaskPollTimer = setInterval(pollOnce, 2000);
      pollOnce();
    });
  }

  function showAlert(msg, type = 'info') {
    const ts = new Date().toLocaleTimeString('zh-CN', { hour12: false });
    activityHistory.unshift(`[${ts}] [${type.toUpperCase()}] ${msg}`);
    if (activityHistory.length > 60) activityHistory.length = 60;
    try { sessionStorage.setItem('aspire_activity_history', JSON.stringify(activityHistory)); } catch {}
    updateActivityBtnBadge();
    const el = document.getElementById('aspire-alert');
    const txt = document.getElementById('aspire-alert-text');
    el.className = 'aspire-alert ' + type;
    if (txt) txt.textContent = msg;
    else el.textContent = msg;
    el.style.display = 'flex';
    if (alertTimer) clearTimeout(alertTimer);
    if (type === 'success') {
      alertTimer = setTimeout(() => {
        el.style.display = 'none';
      }, 6500);
    }
  }

  const closeAlertBtn = document.getElementById('btn-close-alert');
  if (closeAlertBtn) {
    closeAlertBtn.addEventListener('click', () => {
      document.getElementById('aspire-alert').style.display = 'none';
    });
  }

  async function withBusy(btn, busyText, fn) {
    if (!btn) return fn();
    if (btn.disabled) return;
    const origHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = `<span class="aspire-spinner"></span> ${escapeHtml(busyText)}`;
    try {
      return await fn();
    } finally {
      btn.disabled = false;
      btn.innerHTML = origHtml;
    }
  }

  function escapeHtml(str) {
    return String(str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  async function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(text);
      return true;
    }
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.cssText = 'position:fixed;left:-9999px;top:0;opacity:0;';
    document.body.appendChild(ta);
    ta.focus();
    ta.select();
    ta.setSelectionRange(0, text.length);
    const ok = document.execCommand('copy');
    document.body.removeChild(ta);
    if (!ok) throw new Error('execCommand copy failed');
    return true;
  }

  async function apiCall(action, payload = {}) {
    const params = new URLSearchParams();
    params.set('action', action);
    if (csrfToken) {
      params.set('csrf_token', csrfToken);
    }
    for (const [k, v] of Object.entries(payload)) {
      if (v !== undefined && v !== null) {
        params.set(k, typeof v === 'boolean' ? (v ? 'true' : 'false') : String(v));
      }
    }
    const resp = await fetch(API_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: params.toString(),
    });
    const data = await resp.json();
    if (!resp.ok || data.ok === false) {
      const errMsg = data.error || '请求失败';
      const err = new Error(errMsg);
      err.log = data.log || '';
      throw err;
    }
    return data;
  }

  function openLogModal(title, content, refreshFn = null) {
    stopLogAutoRefresh();
    currentLogRefreshFn = refreshFn;
    rawModalLogText = content || '(无日志输出)';
    document.getElementById('modal-title').textContent = title;
    const filterInput = document.getElementById('modal-log-filter');
    if (filterInput) filterInput.value = '';
    applyModalLogFilter(true);
    const refreshBtn = document.getElementById('btn-refresh-modal-log');
    const autoWrap = document.getElementById('wrap-auto-refresh-log');
    const linesSel = document.getElementById('modal-log-lines');
    if (refreshBtn) refreshBtn.style.display = refreshFn ? 'inline-flex' : 'none';
    if (autoWrap) autoWrap.style.display = refreshFn ? 'inline-flex' : 'none';
    if (linesSel) linesSel.style.display = refreshFn ? 'inline-flex' : 'none';
    document.getElementById('aspire-modal').style.display = 'flex';
    requestAnimationFrame(() => {
      const pre = document.getElementById('modal-log-body');
      if (pre) pre.scrollTop = pre.scrollHeight;
    });
  }

  const logFilterInput = document.getElementById('modal-log-filter');
  if (logFilterInput) {
    logFilterInput.addEventListener('input', () => applyModalLogFilter(false));
  }
  document.querySelectorAll('.btn-log-filter-chip').forEach((chip) => {
    chip.addEventListener('click', () => {
      if (logFilterInput) {
        logFilterInput.value = chip.dataset.q || '';
        applyModalLogFilter(false);
      }
    });
  });

  const logWrapChk = document.getElementById('chk-log-wrap');
  const logRegexChk = document.getElementById('chk-log-regex');
  const logLinesPrefSel = document.getElementById('modal-log-lines');
  const applyLogWrapStyle = () => {
    const pre = document.getElementById('modal-log-body');
    if (!pre || !logWrapChk) return;
    pre.style.whiteSpace = logWrapChk.checked ? 'pre-wrap' : 'pre';
    pre.style.wordBreak = logWrapChk.checked ? 'break-all' : 'normal';
  };
  try {
    if (logWrapChk && localStorage.getItem('aspire_log_wrap') !== null) {
      logWrapChk.checked = localStorage.getItem('aspire_log_wrap') === '1';
      applyLogWrapStyle();
    }
    if (logRegexChk && localStorage.getItem('aspire_log_regex') === '1') {
      logRegexChk.checked = true;
    }
    const savedLines = localStorage.getItem('aspire_log_lines');
    if (logLinesPrefSel && savedLines && ['100', '200', '500'].includes(savedLines)) {
      logLinesPrefSel.value = savedLines;
    }
  } catch {}
  if (logWrapChk) {
    logWrapChk.addEventListener('change', () => {
      applyLogWrapStyle();
      try { localStorage.setItem('aspire_log_wrap', logWrapChk.checked ? '1' : '0'); } catch {}
    });
  }
  logRegexChk?.addEventListener('change', () => {
    try { localStorage.setItem('aspire_log_regex', logRegexChk.checked ? '1' : '0'); } catch {}
    applyModalLogFilter(false);
  });
  logLinesPrefSel?.addEventListener('change', () => {
    try { localStorage.setItem('aspire_log_lines', logLinesPrefSel.value); } catch {}
  });
  document.getElementById('chk-log-invert')?.addEventListener('change', () => applyModalLogFilter(false));
  document.getElementById('btn-log-scroll-top')?.addEventListener('click', () => {
    const pre = document.getElementById('modal-log-body');
    if (pre) pre.scrollTop = 0;
  });
  document.getElementById('btn-log-scroll-bottom')?.addEventListener('click', () => {
    const pre = document.getElementById('modal-log-body');
    if (pre) pre.scrollTop = pre.scrollHeight;
  });

  document.getElementById('chk-auto-refresh-log').addEventListener('change', (e) => {
    if (logAutoRefreshTimer) {
      clearInterval(logAutoRefreshTimer);
      logAutoRefreshTimer = null;
    }
    if (e.target.checked && currentLogRefreshFn) {
      logAutoRefreshTimer = setInterval(async () => {
        if (!currentLogRefreshFn || document.getElementById('aspire-modal').style.display === 'none') {
          stopLogAutoRefresh();
          return;
        }
        try {
          const lines = parseInt(document.getElementById('modal-log-lines')?.value || '200', 10) || 200;
          const nextLog = await currentLogRefreshFn(lines);
          if (typeof nextLog === 'string') {
            rawModalLogText = nextLog || '(无日志输出)';
            applyModalLogFilter(false);
          }
        } catch {
          // ignore transient poll error
        }
      }, 3000);
    }
  });

  document.getElementById('btn-download-modal-log').addEventListener('click', () => {
    const title = (document.getElementById('modal-title').textContent || 'aspire-log').replace(/[^a-zA-Z0-9._\u4e00-\u9fa5-]+/g, '_');
    const txt = document.getElementById('modal-log-body').textContent || '';
    const blob = new Blob([txt], { type: 'text/plain;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `${title}.log`;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
  });

  document.getElementById('btn-copy-modal-log').addEventListener('click', async () => {
    const txt = document.getElementById('modal-log-body').textContent || '';
    try {
      await copyText(txt);
      showAlert('日志内容已复制到剪贴板', 'success');
    } catch {
      showAlert('复制失败，请手动选中复制', 'info');
    }
  });

  const modalLinesSel = document.getElementById('modal-log-lines');
  if (modalLinesSel) {
    modalLinesSel.addEventListener('change', async () => {
      if (!currentLogRefreshFn) return;
      try {
        const lines = parseInt(modalLinesSel.value || '200', 10) || 200;
        const nextLog = await currentLogRefreshFn(lines);
        if (typeof nextLog === 'string') {
          rawModalLogText = nextLog || '(无日志输出)';
          applyModalLogFilter(true);
        }
      } catch {}
    });
  }

  document.getElementById('btn-refresh-modal-log').addEventListener('click', async (e) => {
    if (!currentLogRefreshFn) return;
    await withBusy(e.currentTarget, '刷新中', async () => {
      const lines = parseInt(document.getElementById('modal-log-lines')?.value || '200', 10) || 200;
      const nextLog = await currentLogRefreshFn(lines);
      if (typeof nextLog === 'string') {
        rawModalLogText = nextLog || '(无日志输出)';
        applyModalLogFilter(true);
      }
    });
  });

  // Tab Switching
  document.querySelectorAll('.aspire-tab').forEach((btn) => {
    btn.addEventListener('click', () => {
      document.querySelectorAll('.aspire-tab').forEach((b) => b.classList.remove('active'));
      document.querySelectorAll('.aspire-tab-panel').forEach((p) => p.classList.remove('active'));
      btn.classList.add('active');
      document.getElementById('tab-' + btn.dataset.tab).classList.add('active');
    });
  });

  document.getElementById('btn-close-modal').addEventListener('click', () => {
    stopLogAutoRefresh();
    document.getElementById('aspire-modal').style.display = 'none';
  });

  // Close open card "More" menus when clicking outside; click-to-copy on project card <code> chips
  document.addEventListener('click', async (e) => {
    document.querySelectorAll('.aspire-more-menu[open]').forEach((det) => {
      if (!det.contains(e.target)) det.open = false;
    });
    const codeEl = e.target && e.target.closest ? e.target.closest('.aspire-project-details code') : null;
    if (codeEl && codeEl.textContent.trim()) {
      const txt = codeEl.textContent.trim();
      try {
        await copyText(txt);
        showAlert(`已复制: ${txt.length > 60 ? txt.slice(0, 60) + '...' : txt}`, 'success');
      } catch {}
    }
  });

  // Global UX: Ctrl+K opens command palette; Escape closes modals; '/' focuses search; 'r' refreshes; '1'-'6' switch tabs; '?' opens shortcuts
  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 'k') {
      e.preventDefault();
      const cp = document.getElementById('aspire-cmd-palette-modal');
      if (cp) {
        if (cp.style.display === 'none') openCommandPalette();
        else cp.style.display = 'none';
      }
      return;
    }
    const tag = (e.target && e.target.tagName) ? e.target.tagName.toLowerCase() : '';
    const isTyping = tag === 'input' || tag === 'textarea' || tag === 'select' || (e.target && e.target.isContentEditable);
    if (!isTyping && !e.ctrlKey && !e.metaKey && !e.altKey) {
      const anyOpen = Array.from(document.querySelectorAll('.aspire-modal')).some((m) => m.style.display !== 'none');
      if (e.key === '?' && !anyOpen) {
        e.preventDefault();
        document.getElementById('aspire-shortcuts-modal').style.display = 'flex';
        return;
      }
      if (e.key === '/' && !anyOpen) {
        const s = document.getElementById('projects-search');
        if (s && s.offsetParent !== null) {
          e.preventDefault();
          s.focus();
          s.select();
        }
        return;
      }
      if ((e.key === 'r' || e.key === 'R') && !anyOpen) {
        document.getElementById('btn-refresh-all')?.click();
        return;
      }
      if (!anyOpen && e.key >= '1' && e.key <= '6') {
        const tabs = document.querySelectorAll('.aspire-tab');
        const idx = parseInt(e.key, 10) - 1;
        if (tabs[idx]) tabs[idx].click();
        return;
      }
    }
    if (e.key !== 'Escape') return;
    document.querySelectorAll('.aspire-modal').forEach((m) => {
      if (m.style.display !== 'none') {
        if (m.id === 'aspire-confirm-modal') closeConfirmModal(false);
        else if (m.id === 'aspire-gh-modal') stopGhPoll();
        else {
          if (m.id === 'aspire-modal') stopLogAutoRefresh();
          m.style.display = 'none';
        }
      }
    });
  });
  document.querySelectorAll('.aspire-modal').forEach((m) => {
    m.addEventListener('click', (e) => {
      if (e.target !== m) return;
      if (m.id === 'aspire-confirm-modal') closeConfirmModal(false);
      else if (m.id === 'aspire-gh-modal') stopGhPoll();
      else {
        if (m.id === 'aspire-modal') stopLogAutoRefresh();
        m.style.display = 'none';
      }
    });
  });

  // Generic Custom Confirm Modal (replaces browser confirm())
  let confirmResolver = null;
  function showConfirmModal(title, message, okText = '确认') {
    return new Promise((resolve) => {
      confirmResolver = resolve;
      document.getElementById('confirm-modal-title').textContent = title;
      document.getElementById('confirm-modal-msg').textContent = message;
      document.getElementById('btn-ok-confirm').textContent = okText;
      document.getElementById('aspire-confirm-modal').style.display = 'flex';
    });
  }
  function closeConfirmModal(result) {
    document.getElementById('aspire-confirm-modal').style.display = 'none';
    if (confirmResolver) {
      const r = confirmResolver;
      confirmResolver = null;
      r(result);
    }
  }
  document.getElementById('btn-close-confirm-modal').addEventListener('click', () => closeConfirmModal(false));
  document.getElementById('btn-cancel-confirm').addEventListener('click', () => closeConfirmModal(false));
  document.getElementById('btn-ok-confirm').addEventListener('click', () => closeConfirmModal(true));

  // Custom Delete Project Modal
  let deletingProject = null;
  function openDeleteModal(proj) {
    deletingProject = proj;
    document.getElementById('delete-modal-title').textContent = `移除项目 — ${proj.name}`;
    const pathLine = proj.path
      ? `<br>源码路径：<code>${escapeHtml(proj.path)}</code>`
      : (proj.docker_image ? `<br>Docker 镜像：<code>${escapeHtml(proj.docker_image)}:${escapeHtml(proj.docker_tag || 'latest')}</code>` : '');
    document.getElementById('delete-modal-desc').innerHTML =
      `确认从插件列表中移除 <strong>${escapeHtml(proj.name)}</strong>？${pathLine}`;
    const depWarn = document.getElementById('delete-modal-dependents');
    if (depWarn) {
      const dependents = cachedProjects.filter((x) => Array.isArray(x.hub_references) && x.hub_references.includes(proj.id));
      if (dependents.length > 0) {
        depWarn.innerHTML = `注意：以下 Hub 项目当前依赖了此服务：<strong>${dependents.map((d) => escapeHtml(d.name)).join('、')}</strong>，移除后请检查其依赖配置。`;
        depWarn.style.display = 'block';
      } else {
        depWarn.style.display = 'none';
      }
    }
    const filesChk = document.getElementById('delete-modal-files');
    filesChk.checked = false;
    filesChk.closest('.aspire-field').style.display = proj.path ? 'block' : 'none';
    document.getElementById('delete-modal-reload-hub').checked = false;
    const isHubRunning = (proj.mode || 'standalone') === 'hub' && !!proj.hub_running;
    document.getElementById('delete-modal-reload-wrap').style.display = isHubRunning ? 'block' : 'none';
    document.getElementById('aspire-delete-modal').style.display = 'flex';
  }
  function closeDeleteModal() {
    document.getElementById('aspire-delete-modal').style.display = 'none';
    deletingProject = null;
  }
  document.getElementById('btn-close-delete-modal').addEventListener('click', closeDeleteModal);
  document.getElementById('btn-cancel-delete').addEventListener('click', closeDeleteModal);
  document.getElementById('btn-confirm-delete').addEventListener('click', async () => {
    if (!deletingProject) return;
    const proj = deletingProject;
    const deleteFiles = document.getElementById('delete-modal-files').checked;
    const reloadHub = document.getElementById('delete-modal-reload-hub').checked;
    closeDeleteModal();
    try {
      const res = await apiCall('delete_project', { id: proj.id, delete_files: deleteFiles, reload_hub: reloadHub });
      let extra = deleteFiles ? '（源码已删，数据目录保留）' : '（源码与数据目录保留）';
      if (res.hub_stopped) {
        extra += '，已自动停止空闲的统一 Hub';
      } else if (res.hub_reloaded) {
        extra += '，已重载统一 Hub';
      } else if (res.reload_pending) {
        extra += '，其他 Hub 项目未受中断（需要时可点「同步编排并重载」刷新仪表盘）';
      }
      showAlert(`已移除项目 "${proj.name}"${extra}`, 'success');
      loadProjects();
      loadHubStatus();
      if (res.hub_reloaded) setTimeout(loadHubStatus, 5000);
    } catch (e) {
      showAlert('移除失败: ' + e.message, 'error');
    }
  });

  // Custom Edit Port & Fixed Key Modal
  let editingKeyProject = null;
  function openKeyModal(proj) {
    editingKeyProject = proj;
    document.getElementById('key-modal-title').textContent = `端口与固定密钥 — ${proj.name}`;
    document.getElementById('key-modal-port').value = String(proj.dashboard_port || 18889);
    document.getElementById('key-modal-token').value = proj.fixed_token || '';
    document.getElementById('aspire-key-modal').style.display = 'flex';
  }
  function closeKeyModal() {
    document.getElementById('aspire-key-modal').style.display = 'none';
    editingKeyProject = null;
  }
  document.getElementById('btn-close-key-modal').addEventListener('click', closeKeyModal);
  document.getElementById('btn-cancel-key').addEventListener('click', closeKeyModal);
  document.getElementById('form-edit-key').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!editingKeyProject) return;
    const proj = editingKeyProject;
    const newPort = parseInt(document.getElementById('key-modal-port').value, 10) || 18889;
    const newToken = document.getElementById('key-modal-token').value.trim();
    if (!(await confirmPortConflicts(proj.id, [newPort]))) return;
    closeKeyModal();
    try {
      await apiCall('update_project', { id: proj.id, dashboard_port: newPort, fixed_token: newToken });
      showAlert(`已更新「${proj.name}」的端口与固定密钥（重启项目后生效）`, 'success');
      loadProjects();
    } catch (err) {
      showAlert('更新失败: ' + err.message, 'error');
    }
  });

  // Custom Git Branch Switcher Modal
  let switchingBranchProject = null;
  async function openBranchModal(proj) {
    try {
      const res = await apiCall('list_branches', { id: proj.id });
      switchingBranchProject = proj;
      document.getElementById('branch-modal-title').textContent = `切换分支 — ${proj.name}`;
      document.getElementById('branch-modal-current').textContent = `当前分支：${res.current || '(未知)'}`;
      const sel = document.getElementById('branch-modal-select');
      const branches = (res.branches || '').split('\n').map((s) => s.trim()).filter(Boolean);
      const tags = (res.tags || '').split('\n').map((s) => s.trim()).filter(Boolean);
      let optsHtml = '';
      if (branches.length) {
        optsHtml += '<optgroup label="本地分支">' + branches.map((b) => `<option value="${escapeHtml(b)}" ${b === res.current ? 'selected' : ''}>${escapeHtml(b)}</option>`).join('') + '</optgroup>';
      }
      if (tags.length) {
        optsHtml += '<optgroup label="最近标签 (Tags)">' + tags.map((t) => `<option value="${escapeHtml(t)}">🏷 ${escapeHtml(t)}</option>`).join('') + '</optgroup>';
      }
      sel.innerHTML = optsHtml || '<option value="">(无本地分支或标签)</option>';
      document.getElementById('branch-modal-input').value = '';
      document.getElementById('aspire-branch-modal').style.display = 'flex';
    } catch (e) {
      showAlert('获取分支列表失败: ' + e.message, 'error');
    }
  }
  function closeBranchModal() {
    document.getElementById('aspire-branch-modal').style.display = 'none';
    switchingBranchProject = null;
  }
  document.getElementById('btn-close-branch-modal').addEventListener('click', closeBranchModal);
  document.getElementById('btn-cancel-branch').addEventListener('click', closeBranchModal);
  document.getElementById('form-switch-branch').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!switchingBranchProject) return;
    const proj = switchingBranchProject;
    const manual = document.getElementById('branch-modal-input').value.trim();
    const selected = document.getElementById('branch-modal-select').value;
    const targetBranch = manual || selected;
    if (!targetBranch) return;
    closeBranchModal();
    try {
      const co = await apiCall('checkout_branch', { id: proj.id, branch: targetBranch });
      showAlert(`已切换「${proj.name}」到分支 ${co.branch} @ ${co.commit}`, 'success');
      loadProjects();
    } catch (err) {
      showAlert('切换分支失败: ' + err.message, 'error');
      if (err.log) openLogModal('Git Checkout 日志', err.log);
    }
  });

  // Per-project Environment Variables Modal Editor
  let editingEnvProjectId = null;
  let editingEnvProjectName = '';
  let envValuesMasked = false;
  function addEnvRow(k = '', v = '') {
    const row = document.createElement('div');
    row.style.cssText = 'display:flex;gap:8px;align-items:center;';
    row.innerHTML = `
      <input type="text" class="env-key" placeholder="KEY（如 ASPNETCORE_ENVIRONMENT）" value="${escapeHtml(k)}" style="flex:1;padding:6px 8px;border-radius:5px;border:1px solid rgba(255,255,255,0.2);background:rgba(255,255,255,0.06);color:inherit;">
      <input type="${envValuesMasked ? 'password' : 'text'}" class="env-val" placeholder="VALUE" value="${escapeHtml(v)}" style="flex:1.4;padding:6px 8px;border-radius:5px;border:1px solid rgba(255,255,255,0.2);background:rgba(255,255,255,0.06);color:inherit;">
      <button type="button" class="aspire-btn aspire-btn-sm aspire-btn-danger btn-del-env-row">删</button>
    `;
    row.querySelector('.btn-del-env-row').addEventListener('click', () => row.remove());
    document.getElementById('env-rows').appendChild(row);
  }
  function openEnvModal(proj) {
    editingEnvProjectId = proj.id;
    editingEnvProjectName = proj.name || 'project';
    envValuesMasked = false;
    const envSearchEl = document.getElementById('env-modal-search');
    if (envSearchEl) envSearchEl.value = '';
    const isGlobal = proj.id === '__GLOBAL__';
    document.getElementById('env-modal-title').textContent = isGlobal ? '全局共享环境变量库（供各项目一键导入）' : `环境变量 — ${proj.name}`;
    const importExBtn = document.getElementById('btn-import-env-example');
    const importGlBtn = document.getElementById('btn-import-global-env');
    if (importExBtn) importExBtn.style.display = (!isGlobal && proj.path) ? 'inline-flex' : 'none';
    if (importGlBtn) importGlBtn.style.display = isGlobal ? 'none' : 'inline-flex';
    const rowsEl = document.getElementById('env-rows');
    rowsEl.innerHTML = '';
    const entries = Object.entries(proj.env_vars || {});
    if (entries.length === 0) {
      addEnvRow();
    } else {
      entries.forEach(([k, v]) => addEnvRow(k, v));
    }
    document.getElementById('aspire-env-modal').style.display = 'flex';
  }
  document.getElementById('btn-edit-global-env')?.addEventListener('click', async () => {
    try {
      const res = await apiCall('get_global_env');
      openEnvModal({ id: '__GLOBAL__', name: 'global-shared', env_vars: res.env || {} });
    } catch (e) { showAlert('读取全局环境变量失败: ' + e.message, 'error'); }
  });
  document.getElementById('btn-import-global-env')?.addEventListener('click', async (e) => {
    await withBusy(e.currentTarget, '读取中', async () => {
      try {
        const res = await apiCall('get_global_env');
        const gEnv = res.env || {};
        if (Object.keys(gEnv).length === 0) {
          showAlert('全局共享环境变量库为空，请先在「设置」页配置', 'info');
          return;
        }
        const existing = {};
        document.querySelectorAll('#env-rows > div').forEach((row) => {
          const k = row.querySelector('.env-key').value.trim();
          const v = row.querySelector('.env-val').value;
          if (k) existing[k] = v;
        });
        let added = 0;
        Object.entries(gEnv).forEach(([k, v]) => {
          if (!(k in existing)) { existing[k] = v; added++; }
        });
        const rowsEl = document.getElementById('env-rows');
        rowsEl.innerHTML = '';
        Object.entries(existing).forEach(([k, v]) => addEnvRow(k, v));
        showAlert(`已从全局共享库补充导入 ${added} 条变量（已有变量保持不变）`, 'success');
      } catch (err) { showAlert('导入失败: ' + err.message, 'error'); }
    });
  });
  const toggleEnvMaskBtn = document.getElementById('btn-toggle-env-mask');
  if (toggleEnvMaskBtn) {
    toggleEnvMaskBtn.addEventListener('click', () => {
      envValuesMasked = !envValuesMasked;
      document.querySelectorAll('#env-rows .env-val').forEach((inp) => {
        inp.type = envValuesMasked ? 'password' : 'text';
      });
    });
  }
  const exportEnvFileBtn = document.getElementById('btn-export-env-file');
  if (exportEnvFileBtn) {
    exportEnvFileBtn.addEventListener('click', () => {
      const lines = [];
      document.querySelectorAll('#env-rows > div').forEach((row) => {
        const k = row.querySelector('.env-key').value.trim();
        const v = row.querySelector('.env-val').value;
        if (!k) return;
        const safeV = /[\s#"'=]/.test(v) ? `"${v.replace(/\\/g, '\\\\').replace(/"/g, '\\"')}"` : v;
        lines.push(`${k}=${safeV}`);
      });
      if (lines.length === 0) {
        showAlert('当前列表没有可导出的环境变量', 'info');
        return;
      }
      const blob = new Blob([lines.join('\n') + '\n'], { type: 'text/plain;charset=utf-8' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `${editingEnvProjectName.replace(/[^a-zA-Z0-9._-]+/g, '_')}.env`;
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      URL.revokeObjectURL(url);
      showAlert(`已导出 ${lines.length} 条环境变量到 .env 文件`, 'success');
    });
  }
  const importEnvExBtn = document.getElementById('btn-import-env-example');
  if (importEnvExBtn) {
    importEnvExBtn.addEventListener('click', async (e) => {
      if (!editingEnvProjectId) return;
      await withBusy(e.currentTarget, '读取中...', async () => {
        try {
          const res = await apiCall('get_env_example', { id: editingEnvProjectId });
          const exEnv = res.env || {};
          const existing = {};
          document.querySelectorAll('#env-rows > div').forEach((row) => {
            const k = row.querySelector('.env-key').value.trim();
            const v = row.querySelector('.env-val').value;
            if (k) existing[k] = v;
          });
          let added = 0;
          Object.entries(exEnv).forEach(([k, v]) => {
            if (!(k in existing)) {
              existing[k] = v;
              added++;
            }
          });
          const rowsEl = document.getElementById('env-rows');
          rowsEl.innerHTML = '';
          Object.entries(existing).forEach(([k, v]) => addEnvRow(k, v));
          showAlert(`已从 ${res.file} 补充导入 ${added} 条新变量（已有变量保持不变），点击「保存环境变量」生效`, 'success');
        } catch (err) {
          showAlert(err.message, 'info');
        }
      });
    });
  }
  document.getElementById('btn-close-env-modal').addEventListener('click', () => {
    document.getElementById('aspire-env-modal').style.display = 'none';
  });
  document.getElementById('btn-add-env-row').addEventListener('click', () => addEnvRow());
  document.getElementById('env-modal-search')?.addEventListener('input', (e) => {
    const q = (e.target.value || '').trim().toLowerCase();
    document.querySelectorAll('#env-rows > div').forEach((row) => {
      const k = (row.querySelector('.env-key')?.value || '').toLowerCase();
      const v = (row.querySelector('.env-val')?.value || '').toLowerCase();
      row.style.display = (!q || k.includes(q) || v.includes(q)) ? 'flex' : 'none';
    });
  });
  document.querySelectorAll('.btn-env-preset').forEach((btn) => {
    btn.addEventListener('click', () => {
      const pairs = (btn.dataset.env || '').split('|').filter(Boolean);
      const existingKeys = new Set();
      document.querySelectorAll('#env-rows .env-key').forEach((inp) => {
        const k = inp.value.trim();
        if (k) existingKeys.add(k);
      });
      let added = 0;
      pairs.forEach((pair) => {
        const idx = pair.indexOf('=');
        if (idx <= 0) return;
        const k = pair.slice(0, idx).trim();
        const v = pair.slice(idx + 1).trim();
        if (!existingKeys.has(k)) {
          addEnvRow(k, v);
          existingKeys.add(k);
          added++;
        }
      });
      showAlert(added > 0 ? `已插入 ${added} 条预设环境变量` : '该预设变量已存在于列表中', added > 0 ? 'success' : 'info');
    });
  });
  document.getElementById('btn-parse-env-bulk').addEventListener('click', () => {
    const raw = document.getElementById('env-bulk-text').value || '';
    const existing = {};
    document.querySelectorAll('#env-rows > div').forEach((row) => {
      const k = row.querySelector('.env-key').value.trim();
      const v = row.querySelector('.env-val').value;
      if (k) existing[k] = v;
    });
    let added = 0;
    raw.split(/\r?\n/).forEach((line) => {
      let s = line.trim();
      if (!s || s.startsWith('#')) return;
      if (s.startsWith('export ')) s = s.slice(7).trim();
      const idx = s.indexOf('=');
      if (idx <= 0) return;
      const k = s.slice(0, idx).trim();
      if (!/^[a-zA-Z_][a-zA-Z0-9_]*$/.test(k)) return;
      let v = s.slice(idx + 1).trim();
      if (v.length >= 2 && ((v.startsWith('"') && v.endsWith('"')) || (v.startsWith("'") && v.endsWith("'")))) {
        v = v.slice(1, -1);
      }
      existing[k] = v;
      added++;
    });
    if (added === 0) {
      showAlert('未解析到有效的 KEY=VALUE 环境变量行', 'info');
      return;
    }
    const rowsEl = document.getElementById('env-rows');
    rowsEl.innerHTML = '';
    Object.entries(existing).forEach(([k, v]) => addEnvRow(k, v));
    document.getElementById('env-bulk-text').value = '';
    const det = document.getElementById('env-bulk-details');
    if (det) det.open = false;
    showAlert(`已解析并填入 ${added} 条环境变量，点击「保存环境变量」生效`, 'success');
  });
  document.getElementById('btn-save-env').addEventListener('click', async () => {
    if (!editingEnvProjectId) return;
    const envObj = {};
    const seen = new Set();
    const dups = new Set();
    document.querySelectorAll('#env-rows > div').forEach((row) => {
      const kInp = row.querySelector('.env-key');
      const k = kInp.value.trim();
      const v = row.querySelector('.env-val').value;
      kInp.style.borderColor = '';
      if (k) {
        if (seen.has(k)) {
          dups.add(k);
          kInp.style.borderColor = '#ef4444';
        }
        seen.add(k);
        envObj[k] = v;
      }
    });
    if (dups.size > 0) {
      showAlert(`检测到重复的环境变量键名：${Array.from(dups).join(', ')}，请删除或合并重复项后再保存`, 'error');
      return;
    }
    try {
      if (editingEnvProjectId === '__GLOBAL__') {
        const res = await apiCall('save_global_env', { env_json: JSON.stringify(envObj) });
        document.getElementById('aspire-env-modal').style.display = 'none';
        showAlert(`已保存 ${res.count} 条全局共享环境变量（600 权限隔离存储）`, 'success');
        return;
      }
      const res = await apiCall('save_project_env', { id: editingEnvProjectId, env_json: JSON.stringify(envObj) });
      document.getElementById('aspire-env-modal').style.display = 'none';
      showAlert(`已保存 ${res.count} 条环境变量（Hub 项目请点「同步编排并重载」，独立项目重启后生效）`, 'success');
      loadProjects();
    } catch (e) {
      showAlert('保存环境变量失败: ' + e.message, 'error');
    }
  });

  // Docker Container Config Modal Editor (Ports, Volumes, Image/Tag, Lifetime)
  let editingDockerProject = null;
  function addDockerPortRow(host = '', container = '', scheme = 'http') {
    const row = document.createElement('div');
    row.style.cssText = 'display:flex;gap:8px;align-items:center;';
    row.innerHTML = `
      <input type="number" class="dp-host" placeholder="宿主机端口 (如 8080)" value="${escapeHtml(host)}" min="1" max="65535" style="flex:1;padding:6px 8px;border-radius:5px;border:1px solid rgba(255,255,255,0.2);background:rgba(255,255,255,0.06);color:inherit;">
      <span class="aspire-muted">→</span>
      <input type="number" class="dp-container" placeholder="容器端口 (如 80)" value="${escapeHtml(container)}" min="1" max="65535" style="flex:1;padding:6px 8px;border-radius:5px;border:1px solid rgba(255,255,255,0.2);background:rgba(255,255,255,0.06);color:inherit;">
      <select class="dp-scheme" style="width:92px;padding:6px 8px;border-radius:5px;border:1px solid rgba(255,255,255,0.2);background:rgba(255,255,255,0.06);color:inherit;">
        <option value="http" ${scheme === 'http' ? 'selected' : ''}>http</option>
        <option value="https" ${scheme === 'https' ? 'selected' : ''}>https</option>
        <option value="tcp" ${scheme === 'tcp' ? 'selected' : ''}>tcp</option>
      </select>
      <button type="button" class="aspire-btn aspire-btn-sm aspire-btn-danger btn-del-dp-row">删</button>
    `;
    row.querySelector('.btn-del-dp-row').addEventListener('click', () => row.remove());
    document.getElementById('docker-ports-rows').appendChild(row);
  }
  function addDockerVolRow(host = '', container = '') {
    const row = document.createElement('div');
    row.style.cssText = 'display:flex;gap:8px;align-items:center;';
    row.innerHTML = `
      <input type="text" class="dv-host" placeholder="宿主机 /mnt/... (留空自动归入 APP_DATA_DIR)" value="${escapeHtml(host)}" style="flex:1.4;padding:6px 8px;border-radius:5px;border:1px solid rgba(255,255,255,0.2);background:rgba(255,255,255,0.06);color:inherit;">
      <button type="button" class="aspire-btn aspire-btn-sm aspire-btn-secondary btn-browse-dv-host" title="浏览 Unraid 目录">浏览</button>
      <span class="aspire-muted">→</span>
      <input type="text" class="dv-container" placeholder="容器路径 (如 /data)" value="${escapeHtml(container)}" style="flex:1;padding:6px 8px;border-radius:5px;border:1px solid rgba(255,255,255,0.2);background:rgba(255,255,255,0.06);color:inherit;">
      <button type="button" class="aspire-btn aspire-btn-sm aspire-btn-danger btn-del-dv-row">删</button>
    `;
    row.querySelector('.btn-del-dv-row').addEventListener('click', () => row.remove());
    row.querySelector('.btn-browse-dv-host').addEventListener('click', () => {
      const inp = row.querySelector('.dv-host');
      openDirBrowser(inp.value.trim() || '/mnt/user/appdata', (picked) => { inp.value = picked; });
    });
    document.getElementById('docker-vols-rows').appendChild(row);
  }
  let dockerNetworksLoaded = false;
  async function loadDockerNetworks() {
    if (dockerNetworksLoaded) return;
    try {
      const res = await apiCall('docker_networks');
      const sel = document.getElementById('docker-modal-network-select');
      if (sel && Array.isArray(res.networks)) {
        dockerNetworksLoaded = true;
        sel.innerHTML = '<option value="">-- 追加 Unraid Docker 网络 (--network) --</option>' +
          res.networks.map((n) => `<option value="${escapeHtml(n.name)}">${escapeHtml(n.name)} (${escapeHtml(n.driver)})</option>`).join('');
      }
    } catch {
      // ignore
    }
  }
  document.getElementById('btn-append-docker-net').addEventListener('click', () => {
    const net = document.getElementById('docker-modal-network-select').value;
    if (!net) return;
    const inp = document.getElementById('docker-modal-args');
    const arg = `--network ${net}`;
    const cur = inp.value.trim();
    if (!cur.includes(arg)) inp.value = cur ? `${cur} ${arg}` : arg;
  });
  function openDockerModal(proj) {
    editingDockerProject = proj;
    document.getElementById('docker-modal-title').textContent = `Docker 容器配置 — ${proj.name}`;
    const isImage = proj.project_type === 'docker-image';
    document.getElementById('docker-modal-image-row').style.display = isImage ? 'grid' : 'none';
    document.getElementById('docker-modal-image').value = proj.docker_image || '';
    document.getElementById('docker-modal-tag').value = proj.docker_tag || 'latest';
    document.getElementById('docker-modal-args').value = proj.docker_args || '';
    document.getElementById('docker-modal-health').value = proj.health_check_path || '';
    document.getElementById('docker-modal-icon').value = proj.docker_icon || '';
    document.getElementById('docker-modal-persistent').checked = !!proj.docker_persistent;
    loadDockerNetworks();

    const pRows = document.getElementById('docker-ports-rows');
    pRows.innerHTML = '';
    const ports = Array.isArray(proj.docker_ports) ? proj.docker_ports : [];
    if (ports.length === 0) addDockerPortRow();
    else ports.forEach((p) => addDockerPortRow(p.host || '', p.container || '', p.scheme || 'http'));

    const vRows = document.getElementById('docker-vols-rows');
    vRows.innerHTML = '';
    const vols = Array.isArray(proj.docker_volumes) ? proj.docker_volumes : [];
    if (vols.length === 0) addDockerVolRow();
    else vols.forEach((v) => addDockerVolRow(v.host || '', v.container || ''));

    document.getElementById('aspire-docker-modal').style.display = 'flex';
  }
  function closeDockerModal() {
    document.getElementById('aspire-docker-modal').style.display = 'none';
    editingDockerProject = null;
  }
  document.getElementById('btn-close-docker-modal').addEventListener('click', closeDockerModal);
  document.getElementById('btn-cancel-docker-modal').addEventListener('click', closeDockerModal);
  document.getElementById('btn-add-docker-port').addEventListener('click', () => addDockerPortRow());
  document.getElementById('btn-add-docker-vol').addEventListener('click', () => addDockerVolRow());
  document.querySelectorAll('.btn-docker-arg-chip').forEach((chip) => {
    chip.addEventListener('click', () => {
      const inp = document.getElementById('docker-modal-args');
      const arg = chip.dataset.arg || '';
      if (!arg) return;
      const cur = inp.value.trim();
      if (!cur.includes(arg)) {
        inp.value = cur ? `${cur} ${arg}` : arg;
      }
    });
  });
  document.getElementById('btn-save-docker-config').addEventListener('click', async () => {
    if (!editingDockerProject) return;
    const proj = editingDockerProject;
    const ports = [];
    document.querySelectorAll('#docker-ports-rows > div').forEach((row) => {
      const h = parseInt(row.querySelector('.dp-host').value, 10) || 0;
      const c = parseInt(row.querySelector('.dp-container').value, 10) || 0;
      const s = row.querySelector('.dp-scheme').value || 'http';
      if (c >= 1 && c <= 65535) ports.push({ host: h, container: c, scheme: s });
    });
    const vols = [];
    document.querySelectorAll('#docker-vols-rows > div').forEach((row) => {
      const h = row.querySelector('.dv-host').value.trim();
      const c = row.querySelector('.dv-container').value.trim();
      if (c && c.startsWith('/')) vols.push({ host: h, container: c });
    });
    const payload = {
      id: proj.id,
      docker_ports_json: JSON.stringify(ports),
      docker_volumes_json: JSON.stringify(vols),
      docker_args: document.getElementById('docker-modal-args').value.trim(),
      docker_icon: document.getElementById('docker-modal-icon').value.trim(),
      health_check_path: document.getElementById('docker-modal-health').value.trim(),
      docker_persistent: document.getElementById('docker-modal-persistent').checked,
    };
    if (proj.project_type === 'docker-image') {
      payload.docker_image = document.getElementById('docker-modal-image').value.trim();
      payload.docker_tag = document.getElementById('docker-modal-tag').value.trim() || 'latest';
    }
    const hostPortsToCheck = ports.map((p) => p.host).filter((h) => h > 0);
    if (!(await confirmPortConflicts(proj.id, hostPortsToCheck))) return;
    try {
      await apiCall('update_project', payload);
      closeDockerModal();
      showAlert(`已保存「${proj.name}」的容器配置（点击「同步编排并重载」生效）`, 'success');
      loadProjects();
      loadHubStatus();
    } catch (e) {
      showAlert('保存容器配置失败: ' + e.message, 'error');
    }
  });

  // Project File Editor Modal (Dockerfile / docker-compose.yml)
  let editingFileCtx = null;
  async function openFileEditorModal(proj, kind) {
    try {
      const res = await apiCall('inspect_project_file', { id: proj.id, kind });
      editingFileCtx = { id: proj.id, name: proj.name, kind, proj };
      const labelMap = { compose: 'docker-compose.yml', dotenv: '.env', appsettings: 'appsettings.json', dockerfile: 'Dockerfile' };
      const label = labelMap[kind] || 'Dockerfile';
      document.getElementById('file-editor-title').textContent = `编辑 ${label} — ${proj.name}`;
      document.getElementById('file-editor-path').textContent = res.path || '';
      document.getElementById('file-editor-content').value = res.content || '';
      updateFileEditorStats();
      const valBtn = document.getElementById('btn-validate-compose-file');
      if (valBtn) valBtn.style.display = kind === 'compose' ? 'inline-flex' : 'none';
      const fmtJsonBtn = document.getElementById('btn-format-json-file');
      if (fmtJsonBtn) fmtJsonBtn.style.display = kind === 'appsettings' ? 'inline-flex' : 'none';
      const dfPresetRow = document.getElementById('file-editor-dockerfile-presets');
      if (dfPresetRow) dfPresetRow.style.display = kind === 'dockerfile' ? 'flex' : 'none';
      const csPresetRow = document.getElementById('file-editor-csharp-presets');
      if (csPresetRow) csPresetRow.style.display = 'none';
      const kindSel = document.getElementById('file-editor-kind-select');
      if (kindSel) {
        const kinds = Array.isArray(res.available_kinds) ? res.available_kinds : [];
        if (kinds.length > 1) {
          kindSel.innerHTML = kinds.map((k) => `<option value="${escapeHtml(k.kind)}"${k.kind === kind ? ' selected' : ''}>${escapeHtml(k.label)}</option>`).join('');
          kindSel.style.display = 'inline-block';
        } else {
          kindSel.style.display = 'none';
        }
      }
      document.getElementById('aspire-file-editor-modal').style.display = 'flex';
    } catch (e) {
      showAlert('读取配置文件失败: ' + e.message, 'error');
    }
  }
  function updateFileEditorStats() {
    const ta = document.getElementById('file-editor-content');
    const st = document.getElementById('file-editor-stats');
    if (!ta || !st) return;
    const val = ta.value || '';
    const lines = val === '' ? 0 : val.split('\n').length;
    st.textContent = `共 ${lines} 行 · ${val.length} 字符 · 支持 Ctrl+S 快捷保存`;
  }
  document.getElementById('file-editor-content')?.addEventListener('input', updateFileEditorStats);
  document.getElementById('file-editor-content')?.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
      e.preventDefault();
      document.getElementById('btn-save-file-editor')?.click();
    }
  });

  document.getElementById('file-editor-kind-select')?.addEventListener('change', (e) => {
    if (!editingFileCtx || !editingFileCtx.proj) return;
    openFileEditorModal(editingFileCtx.proj, e.target.value);
  });
  document.getElementById('btn-format-json-file')?.addEventListener('click', () => {
    const ta = document.getElementById('file-editor-content');
    if (!ta) return;
    try {
      const parsed = JSON.parse(ta.value);
      ta.value = JSON.stringify(parsed, null, 2) + '\n';
      showAlert('JSON 语法有效并已格式化', 'success');
    } catch (err) {
      showAlert('JSON 语法错误: ' + err.message, 'error');
    }
  });
  const DOCKERFILE_TEMPLATES = {
    dotnet: `FROM mcr.microsoft.com/dotnet/sdk:10.0 AS build\nWORKDIR /src\nCOPY . .\nRUN dotnet publish -c Release -o /app/publish\n\nFROM mcr.microsoft.com/dotnet/aspnet:10.0 AS final\nWORKDIR /app\nEXPOSE 8080\nENV ASPNETCORE_URLS=http://+:8080\nCOPY --from=build /app/publish .\nENTRYPOINT ["dotnet", "App.dll"]\n`,
    python: `FROM ghcr.io/astral-sh/uv:python3.12-bookworm-slim\nWORKDIR /app\nCOPY pyproject.toml uv.lock* ./\nRUN uv sync --frozen --no-dev || uv sync --no-dev\nCOPY . .\nEXPOSE 8000\nCMD ["uv", "run", "uvicorn", "main:app", "--host", "0.0.0.0", "--port", "8000"]\n`,
    node: `FROM node:22-alpine AS build\nWORKDIR /app\nCOPY package*.json ./\nRUN npm ci\nCOPY . .\nRUN npm run build\n\nFROM node:22-alpine AS final\nWORKDIR /app\nENV NODE_ENV=production\nEXPOSE 3000\nCOPY --from=build /app .\nCMD ["node", "dist/index.js"]\n`,
    go: `FROM golang:1.24-alpine AS build\nWORKDIR /src\nCOPY go.mod go.sum* ./\nRUN go mod download\nCOPY . .\nRUN CGO_ENABLED=0 go build -o /out/app .\n\nFROM alpine:3.21\nWORKDIR /app\nEXPOSE 8080\nCOPY --from=build /out/app ./app\nENTRYPOINT ["./app"]\n`,
  };
  document.querySelectorAll('.btn-df-template').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const tpl = DOCKERFILE_TEMPLATES[btn.dataset.tpl];
      const ta = document.getElementById('file-editor-content');
      if (!tpl || !ta) return;
      if (ta.value.trim() !== '' && !(await showConfirmModal('替换 Dockerfile 内容', '当前编辑器已有内容，确认替换为所选多阶段 Dockerfile 模板吗？', '确认替换'))) return;
      ta.value = tpl;
      showAlert(`已填入 ${btn.textContent} 多阶段 Dockerfile 模板（点击「保存文件」生效）`, 'info');
    });
  });
  const CSHARP_SNIPPETS = {
    container: `\n// 自定义容器资源\nbuilder.AddContainer("my-service", "nginx", "alpine")\n    .WithHttpEndpoint(port: 8088, targetPort: 80, isProxied: false)\n    .WithExternalHttpEndpoints();\n`,
    param: `\n// 机密参数（配合 aspire secret 使用）\nvar apiKey = builder.AddParameter("external-api-key", secret: true);\n`,
    'compose-env': `\n// 添加 Docker Compose 发布环境（需先安装 Aspire.Hosting.Docker 集成）\n// builder.AddDockerComposeEnvironment("compose");\n`,
    exec: `\n// 自定义命令行可执行资源\nbuilder.AddExecutable("my-worker", "python3", "/mnt/user/appdata", "worker.py")\n    .WithHttpHealthCheck("/health");\n`,
  };
  document.querySelectorAll('.btn-cs-snippet').forEach((btn) => {
    btn.addEventListener('click', () => {
      const snip = CSHARP_SNIPPETS[btn.dataset.snip];
      const ta = document.getElementById('file-editor-content');
      if (!snip || !ta) return;
      ta.value = (ta.value ? ta.value.trimEnd() + '\n' : '') + snip;
      ta.scrollTop = ta.scrollHeight;
      showAlert(`已追加 ${btn.textContent} 示例片段（点击「保存文件」并「语法预检」）`, 'info');
    });
  });
  function closeFileEditorModal() {
    document.getElementById('aspire-file-editor-modal').style.display = 'none';
    editingFileCtx = null;
  }
  document.getElementById('btn-close-file-editor').addEventListener('click', closeFileEditorModal);
  document.getElementById('btn-cancel-file-editor').addEventListener('click', closeFileEditorModal);
  const valComposeBtn = document.getElementById('btn-validate-compose-file');
  if (valComposeBtn) {
    valComposeBtn.addEventListener('click', (e) => {
      if (!editingFileCtx || editingFileCtx.kind !== 'compose') return;
      withBusy(e.currentTarget, '校验中...', async () => {
        try {
          const content = document.getElementById('file-editor-content').value;
          const res = await apiCall('validate_compose_yaml', { id: editingFileCtx.id, content });
          showAlert(res.message || 'YAML 语法校验通过！', 'success');
        } catch (err) {
          showAlert('Compose YAML 校验失败: ' + err.message, 'error');
          if (err.log) openLogModal('Docker Compose YAML 校验错误', err.log);
        }
      });
    });
  }
  document.getElementById('btn-save-file-editor').addEventListener('click', async () => {
    if (!editingFileCtx) return;
    const { id, name, kind } = editingFileCtx;
    const content = document.getElementById('file-editor-content').value;
    try {
      if (kind === 'hub-custom') {
        await apiCall('hub_save_custom', { content });
        closeFileEditorModal();
        showAlert('已保存 apphost.custom.cs 并同步到 apphost.cs（点击「同步编排并重载」生效）', 'success');
        loadHubStatus();
        return;
      }
      if (kind === 'hub-aspire-config') {
        await apiCall('hub_aspire_config', { mode: 'save', content });
        closeFileEditorModal();
        showAlert('已保存 Hub aspire.config.json（重载 Hub 后生效）', 'success');
        loadHubStatus();
        return;
      }
      await apiCall('save_project_file', { id, kind, content });
      closeFileEditorModal();
      const hint = kind === 'compose' ? 'Compose 配置（点击「重建更新」生效）' : (kind === 'dotenv' ? '.env 文件（重启 Compose 后生效）' : 'Dockerfile（点击「重建镜像」生效）');
      showAlert(`已保存「${name}」的 ${hint}`, 'success');
    } catch (e) {
      showAlert('保存文件失败: ' + e.message, 'error');
    }
  });

  // Hub Custom Command & Health Check Modal
  let editingHubCmdProject = null;
  function openHubCmdModal(proj) {
    editingHubCmdProject = proj;
    document.getElementById('hub-cmd-modal-title').textContent = `启动命令与健康检查 — ${proj.name}`;
    document.getElementById('hub-cmd-command').value = proj.custom_command || '';
    document.getElementById('hub-cmd-args').value = proj.custom_args || '';
    document.getElementById('hub-cmd-workdir').value = proj.custom_workdir || '';
    document.getElementById('hub-cmd-health').value = proj.health_check_path || '';
    document.getElementById('hub-cmd-terminal').checked = !!proj.enable_terminal;
    document.getElementById('aspire-hub-cmd-modal').style.display = 'flex';
  }
  function closeHubCmdModal() {
    document.getElementById('aspire-hub-cmd-modal').style.display = 'none';
    editingHubCmdProject = null;
  }
  document.getElementById('btn-close-hub-cmd-modal').addEventListener('click', closeHubCmdModal);
  document.getElementById('btn-cancel-hub-cmd').addEventListener('click', closeHubCmdModal);
  document.getElementById('form-hub-cmd').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!editingHubCmdProject) return;
    const proj = editingHubCmdProject;
    try {
      await apiCall('update_project', {
        id: proj.id,
        custom_command: document.getElementById('hub-cmd-command').value.trim(),
        custom_args: document.getElementById('hub-cmd-args').value.trim(),
        custom_workdir: document.getElementById('hub-cmd-workdir').value.trim(),
        health_check_path: document.getElementById('hub-cmd-health').value.trim(),
        enable_terminal: document.getElementById('hub-cmd-terminal').checked,
      });
      closeHubCmdModal();
      showAlert(`已保存「${proj.name}」的启动命令与健康检查（点击「同步编排并重载」生效）`, 'success');
      loadProjects();
      loadHubStatus();
    } catch (err) {
      showAlert('保存失败: ' + err.message, 'error');
    }
  });

  // Directory Path Picker Modal (/mnt/...)
  let dirPickerCallback = null;
  let dirPickerCurrentPath = '/mnt/user';
  let dirPickerParentPath = '/mnt';
  async function loadDirBrowser(targetPath) {
    try {
      const res = await apiCall('browse_dirs', { path: targetPath });
      dirPickerCurrentPath = res.path || '/mnt/user';
      dirPickerParentPath = res.parent || '/mnt';
      document.getElementById('dir-current-path').textContent = dirPickerCurrentPath;
      const listEl = document.getElementById('dir-browser-list');
      const dirs = res.dirs || [];
      if (dirs.length === 0) {
        listEl.innerHTML = '<div class="aspire-empty">该目录下没有子文件夹</div>';
      } else {
        listEl.innerHTML = dirs
          .map((d) => `<button type="button" class="aspire-btn aspire-btn-sm btn-dir-entry" data-path="${escapeHtml(d.path)}" style="justify-content:flex-start;text-align:left;">📁 ${escapeHtml(d.name)}</button>`)
          .join('');
        listEl.querySelectorAll('.btn-dir-entry').forEach((b) => {
          b.addEventListener('click', () => loadDirBrowser(b.dataset.path));
        });
      }
    } catch (e) {
      showAlert('浏览目录失败: ' + e.message, 'error');
    }
  }
  function openDirBrowser(startPath, onSelect) {
    dirPickerCallback = onSelect;
    document.getElementById('aspire-dir-modal').style.display = 'flex';
    loadDirBrowser(startPath || '/mnt/user');
  }
  document.getElementById('btn-close-dir-modal').addEventListener('click', () => {
    document.getElementById('aspire-dir-modal').style.display = 'none';
  });
  document.getElementById('btn-dir-up').addEventListener('click', () => loadDirBrowser(dirPickerParentPath));
  document.getElementById('btn-dir-select-current').addEventListener('click', () => {
    document.getElementById('aspire-dir-modal').style.display = 'none';
    if (dirPickerCallback) dirPickerCallback(dirPickerCurrentPath);
  });
  const browseImportBtn = document.getElementById('btn-browse-import-dir');
  if (browseImportBtn) {
    browseImportBtn.addEventListener('click', () => {
      const inp = document.getElementById('import-local-path');
      openDirBrowser(inp.value.trim() || currentConfig.PROJECTS_DIR || '/mnt/user/appdata', (picked) => {
        inp.value = picked;
      });
    });
  }
  document.getElementById('btn-browse-appdata')?.addEventListener('click', () => {
    const inp = document.getElementById('cfg-appdata');
    openDirBrowser(inp.value.trim() || '/mnt/user/appdata', (picked) => {
      inp.value = picked;
      inp.dispatchEvent(new Event('input', { bubbles: true }));
    });
  });
  document.getElementById('btn-browse-projects')?.addEventListener('click', () => {
    const inp = document.getElementById('cfg-projects');
    openDirBrowser(inp.value.trim() || '/mnt/user/appdata', (picked) => {
      inp.value = picked;
      inp.dispatchEvent(new Event('input', { bubbles: true }));
    });
  });

  // NuGet.Config Editor Modal
  const NUGET_PRESETS = {
    official: `<?xml version="1.0" encoding="utf-8"?>\n<configuration>\n  <packageSources>\n    <clear />\n    <add key="nuget.org" value="https://api.nuget.org/v3/index.json" protocolVersion="3" />\n  </packageSources>\n</configuration>`,
    huawei: `<?xml version="1.0" encoding="utf-8"?>\n<configuration>\n  <packageSources>\n    <clear />\n    <add key="huaweicloud" value="https://repo.huaweicloud.com/repository/nuget/v3/index.json" protocolVersion="3" />\n    <add key="nuget.org" value="https://api.nuget.org/v3/index.json" protocolVersion="3" />\n  </packageSources>\n</configuration>`,
    tencent: `<?xml version="1.0" encoding="utf-8"?>\n<configuration>\n  <packageSources>\n    <clear />\n    <add key="tencent" value="https://mirrors.cloud.tencent.com/nuget/" />\n    <add key="nuget.org" value="https://api.nuget.org/v3/index.json" protocolVersion="3" />\n  </packageSources>\n</configuration>`,
  };
  document.querySelectorAll('.btn-nuget-preset').forEach((btn) => {
    btn.addEventListener('click', () => {
      const tpl = NUGET_PRESETS[btn.dataset.preset];
      if (tpl) document.getElementById('nuget-config-content').value = tpl;
    });
  });
  document.getElementById('btn-edit-nuget').addEventListener('click', async () => {
    try {
      const res = await apiCall('get_nuget_config');
      document.getElementById('nuget-config-path').textContent = res.path || '';
      document.getElementById('nuget-config-content').value = res.content || '';
      document.getElementById('aspire-nuget-modal').style.display = 'flex';
    } catch (e) {
      showAlert('读取 NuGet.Config 失败: ' + e.message, 'error');
    }
  });
  const closeNugetModal = () => { document.getElementById('aspire-nuget-modal').style.display = 'none'; };
  document.getElementById('btn-close-nuget-modal').addEventListener('click', closeNugetModal);
  document.getElementById('btn-cancel-nuget').addEventListener('click', closeNugetModal);
  document.getElementById('btn-save-nuget').addEventListener('click', async () => {
    try {
      const content = document.getElementById('nuget-config-content').value;
      await apiCall('save_nuget_config', { content });
      closeNugetModal();
      showAlert('已保存隔离 NuGet.Config', 'success');
    } catch (e) {
      showAlert('保存 NuGet.Config 失败: ' + e.message, 'error');
    }
  });

  // Compose Single Service Action Modal
  let activeComposeSvc = null;
  function openComposeSvcModal(proj, svcName, svcState) {
    activeComposeSvc = { proj, svcName };
    document.getElementById('compose-svc-modal-title').textContent = `Compose 服务 — ${svcName}`;
    document.getElementById('compose-svc-modal-desc').textContent = `所属项目：${proj.name} · 当前状态：${svcState}`;
    document.getElementById('aspire-compose-svc-modal').style.display = 'flex';
  }
  const closeComposeSvcModal = () => { document.getElementById('aspire-compose-svc-modal').style.display = 'none'; activeComposeSvc = null; };
  document.getElementById('btn-close-compose-svc-modal').addEventListener('click', closeComposeSvcModal);
  document.getElementById('btn-compose-svc-shell')?.addEventListener('click', async () => {
    if (!activeComposeSvc) return;
    const { proj, svcName } = activeComposeSvc;
    const safeId = String(proj.id || '').toLowerCase().replace(/[^a-z0-9_-]+/g, '_');
    const cmd = `cd "${proj.path}" && docker compose -p aspire_${safeId} -f "${proj.compose_file}" exec ${svcName} sh`;
    try {
      await copyText(cmd);
      closeComposeSvcModal();
      showAlert(`已复制进入「${svcName}」终端命令，可在 Unraid WebTerminal 粘贴运行`, 'success');
    } catch {
      showAlert(`终端命令：${cmd}`, 'info');
    }
  });
  document.getElementById('btn-compose-svc-logs').addEventListener('click', async () => {
    if (!activeComposeSvc) return;
    const { proj, svcName } = activeComposeSvc;
    closeComposeSvcModal();
    try {
      const res = await apiCall('compose_service_logs', { id: proj.id, service: svcName, lines: 200 });
      openLogModal(`${proj.name} / ${svcName} 服务日志`, res.log, async () => {
        const r = await apiCall('compose_service_logs', { id: proj.id, service: svcName, lines: 200 });
        return r.log;
      });
    } catch (e) {
      showAlert('读取服务日志失败: ' + e.message, 'error');
    }
  });
  document.getElementById('btn-compose-svc-restart').addEventListener('click', async (e) => {
    if (!activeComposeSvc) return;
    const { proj, svcName } = activeComposeSvc;
    await withBusy(e.currentTarget, '重启中...', async () => {
      try {
        await apiCall('compose_service_restart', { id: proj.id, service: svcName });
        closeComposeSvcModal();
        showAlert(`已重启 Compose 服务「${svcName}」`, 'success');
        loadProjects();
      } catch (err) {
        showAlert('重启服务失败: ' + err.message, 'error');
      }
    });
  });

  // Port Allocation Map Modal
  let cachedPortMapRows = [];
  function renderPortMapRows() {
    const body = document.getElementById('port-map-body');
    const q = (document.getElementById('port-map-search')?.value || '').trim().toLowerCase();
    const onlyListen = !!document.getElementById('chk-port-map-listening')?.checked;
    const onlyConflict = !!document.getElementById('chk-port-map-conflict')?.checked;
    const rows = cachedPortMapRows.filter((r) => {
      if (onlyListen && !r.listening) return false;
      if (onlyConflict && !r.conflict) return false;
      if (!q) return true;
      return `${r.port} ${r.owner || ''} ${r.category || ''} ${r.scheme || ''} ${r.target || ''} ${r.process || ''}`.toLowerCase().includes(q);
    });
    if (rows.length === 0) {
      body.innerHTML = `<div class="aspire-empty">${cachedPortMapRows.length ? '未找到匹配的端口记录。' : '暂无已分配的宿主机端口。'}</div>`;
      return;
    }
    body.innerHTML = rows
      .map(
        (r) => `
          <div class="aspire-sdk-item"${r.conflict ? ' style="border-color:rgba(234,179,8,0.6);background:rgba(234,179,8,0.06);"' : ''}>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <code style="font-size:13px;font-weight:700;">:${r.port}</code>
              <span class="aspire-badge ${r.listening ? 'running' : 'stopped'}">${r.listening ? '监听中' : '未监听'}</span>
              ${r.process ? `<span class="aspire-badge hub" title="宿主机实际监听进程">${escapeHtml(r.process)}</span>` : ''}
              ${r.conflict ? '<span class="aspire-badge starting">端口冲突</span>' : ''}
              <strong>${escapeHtml(r.owner)}</strong>
              <span class="aspire-muted">${escapeHtml(r.category)} · ${escapeHtml(r.scheme)} → ${escapeHtml(r.target)}</span>
            </div>
            <div style="display:flex;gap:6px;align-items:center;">
              <span class="probe-result aspire-muted" style="font-size:11.5px;"></span>
              ${(r.scheme === 'http' || r.scheme === 'https') ? `<button type="button" class="aspire-btn aspire-btn-sm btn-probe-port" data-port="${r.port}" data-scheme="${escapeHtml(r.scheme)}">探活</button>` : ''}
              ${r.url ? `<a href="${escapeHtml(r.url)}" target="_blank" rel="noopener" class="aspire-btn aspire-btn-sm aspire-btn-success">访问 ↗</a>` : ''}
            </div>
          </div>
        `
      )
      .join('');
    body.querySelectorAll('.btn-probe-port').forEach((b) => {
      b.addEventListener('click', () => withBusy(b, '探测中', async () => {
        const outSpan = b.parentElement.querySelector('.probe-result');
        try {
          const pr = await apiCall('probe_http_port', { port: b.dataset.port, scheme: b.dataset.scheme });
          if (outSpan) outSpan.innerHTML = `<span class="aspire-badge running">HTTP ${pr.http_code} · ${pr.latency_ms}ms</span>`;
        } catch (e) {
          if (outSpan) outSpan.innerHTML = `<span class="aspire-badge stopped">无响应</span>`;
        }
      }));
    });
  }
  document.getElementById('port-map-search')?.addEventListener('input', renderPortMapRows);
  document.getElementById('chk-port-map-listening')?.addEventListener('change', renderPortMapRows);
  document.getElementById('chk-port-map-conflict')?.addEventListener('change', renderPortMapRows);
  async function loadPortMap() {
    const body = document.getElementById('port-map-body');
    body.innerHTML = '<div class="aspire-empty">正在扫描端口占用...</div>';
    try {
      const res = await apiCall('port_map');
      cachedPortMapRows = res.ports || [];
      renderPortMapRows();
    } catch (e) {
      body.innerHTML = `<div class="aspire-empty">读取端口总览失败: ${escapeHtml(e.message)}</div>`;
    }
  }
  document.getElementById('btn-export-homepage-yaml').addEventListener('click', async () => {
    try {
      const res = await apiCall('export_service_links');
      openLogModal(`Homepage services.yaml 片段（共 ${res.count} 项服务）`, res.homepage_yaml);
    } catch (e) { showAlert('导出失败: ' + e.message, 'error'); }
  });
  document.getElementById('btn-export-bookmarks-html').addEventListener('click', async () => {
    try {
      const res = await apiCall('export_service_links');
      const blob = new Blob([res.bookmarks_html || ''], { type: 'text/html;charset=utf-8' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = 'aspire-unraid-bookmarks.html';
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      URL.revokeObjectURL(url);
      showAlert(`已导出浏览器书签文件（含 ${res.count} 个服务链接）`, 'success');
    } catch (e) { showAlert('导出书签失败: ' + e.message, 'error'); }
  });
  document.getElementById('btn-port-map').addEventListener('click', () => {
    document.getElementById('aspire-port-map-modal').style.display = 'flex';
    loadPortMap();
  });
  document.getElementById('btn-refresh-port-map').addEventListener('click', loadPortMap);
  document.getElementById('btn-close-port-map-modal').addEventListener('click', () => {
    document.getElementById('aspire-port-map-modal').style.display = 'none';
  });

  // Git Commit History & Rollback Modal
  let cachedGitLogCommits = [];
  let activeGitLogProj = null;
  function renderGitLogCommits() {
    const listEl = document.getElementById('git-log-list');
    const q = (document.getElementById('git-log-search')?.value || '').trim().toLowerCase();
    const filtered = cachedGitLogCommits.filter((c) => !q || `${c.hash || ''} ${c.author || ''} ${c.subject || ''}`.toLowerCase().includes(q));
    if (filtered.length === 0) {
      listEl.innerHTML = `<div class="aspire-empty">${cachedGitLogCommits.length ? '未找到匹配的提交记录。' : '暂无提交历史。'}</div>`;
      return;
    }
    listEl.innerHTML = filtered
      .map(
        (c) => {
          const isHead = cachedGitLogCommits[0] && c.hash === cachedGitLogCommits[0].hash;
          return `
          <div class="aspire-sdk-item">
            <div style="min-width:0;">
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <code>${escapeHtml(c.hash)}</code>
                ${isHead ? '<span class="aspire-badge running">HEAD</span>' : ''}
                <span class="aspire-muted">${escapeHtml(c.ago)} · ${escapeHtml(c.author)}</span>
              </div>
              <div style="font-size:12.5px;margin-top:3px;word-break:break-word;">${escapeHtml(c.subject)}</div>
            </div>
            <div style="display:flex;gap:6px;flex-shrink:0;">
              <button type="button" class="aspire-btn aspire-btn-sm btn-copy-commit" data-hash="${escapeHtml(c.hash)}">复制</button>
              ${!isHead ? `<button type="button" class="aspire-btn aspire-btn-sm aspire-btn-secondary btn-checkout-commit" data-hash="${escapeHtml(c.hash)}">切换至此提交</button>` : ''}
            </div>
          </div>
        `;
        }
      )
      .join('');
    listEl.querySelectorAll('.btn-copy-commit').forEach((b) => {
      b.addEventListener('click', async () => {
        try { await copyText(b.dataset.hash); showAlert(`已复制提交哈希 ${b.dataset.hash}`, 'success'); } catch {}
      });
    });
    listEl.querySelectorAll('.btn-checkout-commit').forEach((b) => {
      b.addEventListener('click', async () => {
        if (!activeGitLogProj) return;
        const hash = b.dataset.hash;
        if (!(await showConfirmModal('切换到历史提交', `确认将「${activeGitLogProj.name}」切换到历史提交 ${hash}（detached HEAD）吗？切换后可点击「重构」生效，随时可通过「分支」切回主分支。`, '确认切换'))) return;
        try {
          await apiCall('checkout_branch', { id: activeGitLogProj.id, branch: hash });
          document.getElementById('aspire-git-log-modal').style.display = 'none';
          showAlert(`已将「${activeGitLogProj.name}」切换到提交 ${hash}`, 'success');
          loadProjects();
        } catch (err) {
          showAlert('切换失败: ' + err.message, 'error');
          if (err.log) openLogModal('Git Checkout 错误', err.log);
        }
      });
    });
  }
  document.getElementById('git-log-search')?.addEventListener('input', renderGitLogCommits);
  async function openGitLogModal(proj) {
    activeGitLogProj = proj;
    document.getElementById('git-log-modal-title').textContent = `Git 提交历史 — ${proj.name}`;
    const searchEl = document.getElementById('git-log-search');
    if (searchEl) searchEl.value = '';
    const listEl = document.getElementById('git-log-list');
    listEl.innerHTML = '<div class="aspire-empty">正在读取提交记录...</div>';
    document.getElementById('aspire-git-log-modal').style.display = 'flex';
    try {
      const res = await apiCall('git_log', { id: proj.id, limit: 40 });
      cachedGitLogCommits = res.commits || [];
      renderGitLogCommits();
    } catch (e) {
      listEl.innerHTML = `<div class="aspire-empty">读取提交历史失败: ${escapeHtml(e.message)}</div>`;
    }
  }
  document.getElementById('btn-close-git-log-modal').addEventListener('click', () => {
    document.getElementById('aspire-git-log-modal').style.display = 'none';
  });

  // Git Worktree Status & Stash Modal
  let activeGitStatusProj = null;
  async function loadGitStatusModal() {
    if (!activeGitStatusProj) return;
    const pre = document.getElementById('git-status-modal-body');
    const popBtn = document.getElementById('btn-git-stash-pop');
    pre.textContent = '正在获取 Git 工作区状态...';
    try {
      const res = await apiCall('git_status_detail', { id: activeGitStatusProj.id });
      pre.textContent = res.detail || '(无输出)';
      if (popBtn) {
        const cnt = res.stash_count || 0;
        popBtn.style.display = cnt > 0 ? 'inline-flex' : 'none';
        popBtn.textContent = `恢复暂存 (stash pop · ${cnt})`;
      }
    } catch (e) {
      pre.textContent = '获取失败: ' + e.message;
    }
  }
  function openGitStatusModal(proj) {
    activeGitStatusProj = proj;
    document.getElementById('git-status-modal-title').textContent = `Git 工作区与暂存 — ${proj.name}`;
    document.getElementById('aspire-git-status-modal').style.display = 'flex';
    loadGitStatusModal();
  }
  document.getElementById('btn-close-git-status-modal').addEventListener('click', () => {
    document.getElementById('aspire-git-status-modal').style.display = 'none';
    activeGitStatusProj = null;
  });
  document.getElementById('btn-refresh-git-status').addEventListener('click', loadGitStatusModal);
  document.getElementById('btn-git-status-pull')?.addEventListener('click', async (e) => {
    if (!activeGitStatusProj) return;
    await withBusy(e.currentTarget, '拉取中...', async () => {
      try {
        const res = await apiCall('pull_project', { id: activeGitStatusProj.id });
        showAlert(`「${activeGitStatusProj.name}」拉取完成 (${res.commit || 'ok'})`, 'success');
        loadGitStatusModal();
        loadProjects();
      } catch (err) {
        showAlert('git pull 失败: ' + err.message, 'error');
      }
    });
  });
  document.getElementById('btn-git-stash-push').addEventListener('click', async (e) => {
    if (!activeGitStatusProj) return;
    await withBusy(e.currentTarget, '暂存中...', async () => {
      try {
        const res = await apiCall('git_stash', { id: activeGitStatusProj.id, mode: 'push' });
        showAlert(`已暂存「${activeGitStatusProj.name}」的本地改动：${(res.log || '').split('\n')[0]}`, 'success');
        loadGitStatusModal();
        loadProjects();
      } catch (err) {
        showAlert('git stash 失败: ' + err.message, 'error');
      }
    });
  });
  document.getElementById('btn-git-stash-pop').addEventListener('click', async (e) => {
    if (!activeGitStatusProj) return;
    await withBusy(e.currentTarget, '恢复中...', async () => {
      try {
        await apiCall('git_stash', { id: activeGitStatusProj.id, mode: 'pop' });
        showAlert(`已恢复「${activeGitStatusProj.name}」的最近一次暂存改动`, 'success');
        loadGitStatusModal();
        loadProjects();
      } catch (err) {
        showAlert('stash pop 失败: ' + err.message, 'error');
        if (err.log) openLogModal('git stash pop 冲突日志', err.log);
      }
    });
  });

  // Aspire 17 Environment-Specific Secrets Modal
  let activeSecretsId = null;
  async function loadAspireSecrets() {
    if (!activeSecretsId) return;
    const envName = document.getElementById('secrets-modal-env').value || 'Development';
    const pre = document.getElementById('secrets-modal-list');
    pre.textContent = '正在读取机密列表...';
    try {
      const res = await apiCall('aspire_secret', { id: activeSecretsId, subcmd: 'list', environment: envName });
      pre.textContent = res.log || '(暂无已配置机密)';
    } catch (e) {
      pre.textContent = '读取失败: ' + e.message;
    }
  }
  function openSecretsModal(id, name) {
    activeSecretsId = id;
    document.getElementById('secrets-modal-title').textContent = `Aspire 17 环境机密 — ${name}`;
    document.getElementById('secret-key-input').value = '';
    document.getElementById('secret-val-input').value = '';
    document.getElementById('aspire-secrets-modal').style.display = 'flex';
    loadAspireSecrets();
  }
  document.getElementById('btn-hub-secrets')?.addEventListener('click', () => openSecretsModal('__HUB__', '统一 Aspire Hub'));
  document.getElementById('btn-close-secrets-modal')?.addEventListener('click', () => {
    document.getElementById('aspire-secrets-modal').style.display = 'none';
    activeSecretsId = null;
  });
  document.getElementById('secrets-modal-env')?.addEventListener('change', loadAspireSecrets);
  document.getElementById('btn-refresh-secrets')?.addEventListener('click', loadAspireSecrets);
  document.getElementById('form-set-secret')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!activeSecretsId) return;
    const envName = document.getElementById('secrets-modal-env').value || 'Development';
    const key = document.getElementById('secret-key-input').value.trim();
    const val = document.getElementById('secret-val-input').value;
    if (!key || !val) {
      showAlert('请输入机密键名与机密值', 'info');
      return;
    }
    try {
      await apiCall('aspire_secret', { id: activeSecretsId, subcmd: 'set', environment: envName, key, value: val });
      document.getElementById('secret-val-input').value = '';
      showAlert(`已安全写入机密 ${key} (${envName})`, 'success');
      loadAspireSecrets();
    } catch (err) {
      showAlert('设置机密失败: ' + err.message, 'error');
    }
  });
  document.getElementById('btn-delete-secret')?.addEventListener('click', async () => {
    if (!activeSecretsId) return;
    const envName = document.getElementById('secrets-modal-env').value || 'Development';
    const key = document.getElementById('secret-key-input').value.trim();
    if (!key) { showAlert('请先在左侧输入要删除的机密键名', 'info'); return; }
    if (!(await showConfirmModal('删除机密', `确认从 ${envName} 环境删除机密键 "${key}" 吗？`, '确认删除'))) return;
    try {
      await apiCall('aspire_secret', { id: activeSecretsId, subcmd: 'delete', environment: envName, key });
      showAlert(`已删除机密 ${key} (${envName})`, 'success');
      loadAspireSecrets();
    } catch (err) {
      showAlert('删除机密失败: ' + err.message, 'error');
    }
  });

  document.getElementById('btn-download-topology-svg')?.addEventListener('click', () => {
    const svg = document.querySelector('#aspire-topology-modal svg');
    if (!svg) {
      showAlert('当前无可导出的拓扑图 SVG', 'info');
      return;
    }
    const clone = svg.cloneNode(true);
    if (!clone.getAttribute('xmlns')) clone.setAttribute('xmlns', 'http://www.w3.org/2000/svg');
    const src = '<?xml version="1.0" encoding="UTF-8"?>\n' + new XMLSerializer().serializeToString(clone);
    const blob = new Blob([src], { type: 'image/svg+xml;charset=utf-8' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `aspire-hub-topology-${new Date().toISOString().slice(0, 10)}.svg`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    showAlert('已导出拓扑图 SVG 文件', 'success');
  });

  document.getElementById('btn-hub-restart-unhealthy')?.addEventListener('click', (e) => {
    withBusy(e.currentTarget, '检查重启中...', async () => {
      try {
        const res = await apiCall('hub_restart_unhealthy');
        const okList = Array.isArray(res.restarted) ? res.restarted : [];
        const failList = Array.isArray(res.failed) ? res.failed : [];
        if (okList.length === 0 && failList.length === 0) {
          showAlert(`已检查 ${res.total_checked || 0} 个 Hub 资源，当前无异常或已退出资源`, 'info');
        } else {
          let msg = `已重启 ${okList.length} 个异常资源${okList.length ? ' (' + okList.join(', ') + ')' : ''}`;
          if (failList.length) msg += `；失败: ${failList.join(', ')}`;
          showAlert(msg, failList.length ? 'error' : 'success');
          loadProjects();
        }
      } catch (err) {
        showAlert('重启异常资源失败: ' + err.message, 'error');
      }
    });
  });

  document.getElementById('btn-toggle-secret-val')?.addEventListener('click', () => {
    const inp = document.getElementById('secret-val-input');
    if (inp) inp.type = inp.type === 'password' ? 'text' : 'password';
  });
  document.getElementById('btn-gen-secret-val')?.addEventListener('click', () => {
    const inp = document.getElementById('secret-val-input');
    if (!inp) return;
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789-_';
    const arr = new Uint8Array(24);
    (window.crypto || window.msCrypto).getRandomValues(arr);
    inp.value = Array.from(arr, (b) => chars[b % chars.length]).join('');
    inp.type = 'text';
    showAlert('已生成 24 位高强度随机机密值', 'info');
  });

  document.getElementById('btn-hub-validate')?.addEventListener('click', (e) => {
    withBusy(e.currentTarget, '预检中...', async () => {
      try {
        const res = await apiCall('hub_validate');
        showAlert('Hub apphost.cs 编译语法预检通过！', 'success');
        if (res.log) openLogModal('Hub apphost.cs 编译预检通过', res.log);
      } catch (err) {
        showAlert('语法预检失败: ' + err.message, 'error');
        if (err.data && err.data.log) openLogModal('Hub apphost.cs 编译错误详情', err.data.log);
      }
    });
  });

  document.getElementById('btn-hub-publish')?.addEventListener('click', (e) => {
    withBusy(e.currentTarget, '发布中...', async () => {
      try {
        const res = await apiCall('hub_publish');
        const header = `输出目录: ${res.output_dir || ''}\n生成产物:\n${res.files || '(无新增文件)'}\n\n=== aspire publish 日志 ===\n`;
        openLogModal('Aspire 17 发布产物导出 (aspire publish)', header + (res.log || ''));
        showAlert('aspire publish 产物导出完成', 'success');
      } catch (err) {
        showAlert('发布导出失败: ' + err.message, 'error');
        if (err.data && err.data.log) {
          openLogModal('aspire publish 错误日志', err.data.log);
        }
      }
    });
  });

  document.getElementById('btn-aspire-ps')?.addEventListener('click', (e) => {
    withBusy(e.currentTarget, '查询中...', async () => {
      try {
        const res = await apiCall('aspire_ps');
        openLogModal('宿主机运行中的全部 Aspire AppHost (aspire ps)', res.log || '');
      } catch (err) { showAlert('执行 aspire ps 失败: ' + err.message, 'error'); }
    });
  });

  // Aspire 17 Official API Docs Search Modal & Template Sources
  document.getElementById('btn-aspire-docs')?.addEventListener('click', () => {
    document.getElementById('aspire-docs-modal').style.display = 'flex';
    document.getElementById('aspire-docs-query')?.focus();
  });
  document.getElementById('btn-close-docs-modal')?.addEventListener('click', () => {
    document.getElementById('aspire-docs-modal').style.display = 'none';
  });
  document.getElementById('form-aspire-docs-search')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const query = document.getElementById('aspire-docs-query').value.trim();
    const language = document.getElementById('aspire-docs-lang').value || 'csharp';
    const pre = document.getElementById('aspire-docs-result');
    const btn = document.getElementById('btn-submit-docs-search');
    if (!query) return;
    await withBusy(btn, '搜索中...', async () => {
      pre.textContent = '正在查询 Aspire 17 API 参考...';
      try {
        const res = await apiCall('aspire_docs_search', { query, language });
        pre.textContent = res.log || '(无结果)';
      } catch (err) { pre.textContent = '搜索失败: ' + err.message; }
    });
  });
  document.getElementById('btn-aspire-tpl-sources')?.addEventListener('click', (e) => {
    withBusy(e.currentTarget, '读取中...', async () => {
      try {
        const res = await apiCall('aspire_template_sources');
        openLogModal('Aspire 17 已注册模板源 (aspire template source list)', res.log || '');
      } catch (err) { showAlert('读取模板源失败: ' + err.message, 'error'); }
    });
  });

  // Aspire 17 Add Integration Modal (aspire add)
  let activeAspireAddProj = null;
  function openAspireAddModal(proj) {
    activeAspireAddProj = proj;
    document.getElementById('aspire-add-modal-title').textContent = `添加 Aspire 17 托管集成 — ${proj.name}`;
    document.getElementById('aspire-add-pkg').value = '';
    document.getElementById('aspire-add-modal').style.display = 'flex';
  }
  const closeAspireAddModal = () => { document.getElementById('aspire-add-modal').style.display = 'none'; activeAspireAddProj = null; };
  document.getElementById('btn-close-aspire-add-modal')?.addEventListener('click', closeAspireAddModal);
  document.getElementById('btn-cancel-aspire-add')?.addEventListener('click', closeAspireAddModal);
  document.querySelectorAll('.btn-aspire-add-chip').forEach((chip) => {
    chip.addEventListener('click', () => {
      const inp = document.getElementById('aspire-add-pkg');
      if (inp) inp.value = chip.dataset.pkg || '';
    });
  });
  document.getElementById('form-aspire-add')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!activeAspireAddProj) return;
    const proj = activeAspireAddProj;
    const pkg = document.getElementById('aspire-add-pkg').value.trim();
    if (!pkg) return;
    closeAspireAddModal();
    try {
      showAlert(`正在后台为「${proj.name}」安装集成 ${pkg}...`, 'info');
      await runAsyncTask('aspire_add', { id: proj.id, package: pkg }, `aspire add ${pkg} — ${proj.name}`, () => {
        showAlert(`已为「${proj.name}」成功添加集成 ${pkg}`, 'success');
      });
    } catch (err) {
      showAlert('aspire add 失败: ' + err.message, 'error');
    }
  });

  // Aspire 17 Global CLI Config Modal (aspire config list / set)
  async function loadCliConfigModal() {
    const pre = document.getElementById('cli-config-list-body');
    pre.textContent = '正在读取 aspire config list...';
    try {
      const res = await apiCall('aspire_config_list');
      pre.textContent = res.log || '(无自定义配置)';
    } catch (e) { pre.textContent = '读取失败: ' + e.message; }
  }
  document.getElementById('btn-aspire-config')?.addEventListener('click', () => {
    document.getElementById('aspire-cli-config-modal').style.display = 'flex';
    loadCliConfigModal();
  });
  document.getElementById('btn-refresh-cli-config')?.addEventListener('click', loadCliConfigModal);
  document.getElementById('btn-close-cli-config-modal')?.addEventListener('click', () => {
    document.getElementById('aspire-cli-config-modal').style.display = 'none';
  });
  document.querySelectorAll('.btn-cli-cfg-chip').forEach((chip) => {
    chip.addEventListener('click', () => {
      document.getElementById('cli-config-key').value = chip.dataset.k || '';
    });
  });
  document.getElementById('form-cli-config-set')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const key = document.getElementById('cli-config-key').value.trim();
    const value = document.getElementById('cli-config-val').value.trim();
    if (!key) return;
    try {
      await apiCall('aspire_config_set', { key, value });
      showAlert(value ? `已设置全局 CLI 配置 ${key} = ${value}` : `已删除全局 CLI 配置 ${key}`, 'success');
      document.getElementById('cli-config-val').value = '';
      loadCliConfigModal();
    } catch (err) { showAlert('更新配置失败: ' + err.message, 'error'); }
  });

  document.getElementById('btn-hub-aspire-config')?.addEventListener('click', async () => {
    try {
      const res = await apiCall('hub_aspire_config', { mode: 'get' });
      editingFileCtx = { id: 'hub', name: 'Unified Hub', kind: 'hub-aspire-config' };
      document.getElementById('file-editor-title').textContent = '编辑 Hub aspire.config.json';
      document.getElementById('file-editor-path').textContent = res.path || '';
      document.getElementById('file-editor-content').value = res.content || '';
      updateFileEditorStats();
      const valBtn = document.getElementById('btn-validate-compose-file');
      if (valBtn) valBtn.style.display = 'none';
      const fmtBtn = document.getElementById('btn-format-json-file');
      if (fmtBtn) fmtBtn.style.display = 'none';
      const kindSel = document.getElementById('file-editor-kind-select');
      if (kindSel) kindSel.style.display = 'none';
      const dfRow = document.getElementById('file-editor-dockerfile-presets');
      if (dfRow) dfRow.style.display = 'none';
      const csRow = document.getElementById('file-editor-csharp-presets');
      if (csRow) csRow.style.display = 'flex';
      document.getElementById('aspire-file-editor-modal').style.display = 'flex';
    } catch (e) { showAlert('读取 aspire.config.json 失败: ' + e.message, 'error'); }
  });

  // Local Docker Image Manager Modal
  let cachedLocalImagesList = [];
  function parseHumanBytes(s) {
    const m = String(s || '').trim().match(/^([\d.]+)\s*(TB|GB|MB|KB|kB|B)?$/i);
    if (!m) return 0;
    const n = parseFloat(m[1]) || 0;
    const u = (m[2] || 'B').toUpperCase();
    const mult = { B: 1, KB: 1024, MB: 1048576, GB: 1073741824, TB: 1099511627776 };
    return n * (mult[u] || 1);
  }
  function renderImagesModalList() {
    const q = (document.getElementById('images-modal-search')?.value || '').trim().toLowerCase();
    const sortBy = document.getElementById('images-modal-sort')?.value || 'size';
    const listEl = document.getElementById('images-modal-list');
    const summaryEl = document.getElementById('images-modal-summary');
    const danglingCount = cachedLocalImagesList.filter((x) => String(x.ref || '').includes('<none>')).length;
    const filtered = cachedLocalImagesList
      .filter((x) => !q || x.ref.toLowerCase().includes(q))
      .slice()
      .sort((a, b) => sortBy === 'name'
        ? String(a.ref || '').localeCompare(String(b.ref || ''))
        : parseHumanBytes(b.size) - parseHumanBytes(a.size));
    if (summaryEl) {
      summaryEl.textContent = `共 ${cachedLocalImagesList.length} 个本地镜像（当前显示 ${filtered.length} 个${danglingCount ? ` · 含 ${danglingCount} 个悬空镜像` : ''}）`;
    }
    if (filtered.length === 0) {
      listEl.innerHTML = '<div class="aspire-empty">未找到匹配的本地 Docker 镜像。</div>';
      return;
    }
    listEl.innerHTML = filtered
      .map(
        (img) => `
        <div class="aspire-sdk-item">
          <div>
            <code>${escapeHtml(img.ref)}</code>
            <span class="aspire-badge stopped" style="margin-left:6px;">${escapeHtml(img.size)}</span>
          </div>
          <div style="display:flex;gap:6px;">
            ${!String(img.ref || '').includes('<none>') ? `<button type="button" class="aspire-btn aspire-btn-sm aspire-btn-secondary btn-pull-local" data-ref="${escapeHtml(img.ref)}">拉取更新</button>` : ''}
            <button type="button" class="aspire-btn aspire-btn-sm aspire-btn-danger btn-rmi-local" data-ref="${escapeHtml(img.ref)}">删除</button>
          </div>
        </div>
      `
      )
      .join('');
    listEl.querySelectorAll('.btn-pull-local').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const ref = btn.dataset.ref;
        await withBusy(btn, '拉取中...', async () => {
          try {
            const res = await apiCall('docker_pull_image', { image: ref });
            showAlert(`镜像 ${ref} 已更新至最新版本`, 'success');
            if (res.log) openLogModal(`docker pull ${ref}`, res.log);
            loadImagesModal();
          } catch (e) {
            showAlert(e.message, 'error');
            if (e.log) openLogModal(`docker pull ${ref} 错误`, e.log);
          }
        });
      });
    });
    listEl.querySelectorAll('.btn-rmi-local').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const ref = btn.dataset.ref;
        if (!(await showConfirmModal('安全删除 Docker 镜像', `确认执行 docker rmi ${ref} 吗？（若仍被容器使用，Docker 将自动拒绝删除以保护运行环境）`, '确认删除'))) return;
        await withBusy(btn, '删除中', async () => {
          try {
            await apiCall('docker_rmi', { image: ref });
            showAlert(`已删除镜像 ${ref}`, 'success');
            loadImagesModal();
            loadToolchain();
          } catch (e) {
            showAlert(e.message, 'error');
            if (e.log) openLogModal('docker rmi 输出', e.log);
          }
        });
      });
    });
  }
  async function loadImagesModal() {
    const listEl = document.getElementById('images-modal-list');
    listEl.innerHTML = '<div class="aspire-empty">正在读取本地镜像...</div>';
    try {
      const res = await apiCall('list_local_images');
      cachedLocalImagesList = res.images || [];
      renderImagesModalList();
    } catch (e) {
      listEl.innerHTML = `<div class="aspire-empty">读取失败: ${escapeHtml(e.message)}</div>`;
    }
  }
  document.getElementById('btn-manage-images').addEventListener('click', () => {
    document.getElementById('aspire-images-modal').style.display = 'flex';
    loadImagesModal();
  });
  document.getElementById('btn-refresh-images-modal').addEventListener('click', loadImagesModal);
  document.getElementById('btn-prune-dangling-images')?.addEventListener('click', async (e) => {
    if (!(await showConfirmModal('清理悬空镜像', '确认清理所有无标签 (<none>) 的悬空 Docker 镜像与无效构建缓存吗？（不会删除正在使用的镜像）', '确认清理'))) return;
    await withBusy(e.currentTarget, '清理中...', async () => {
      try {
        const res = await apiCall('docker_prune');
        showAlert('悬空镜像与缓存清理完成', 'success');
        if (res.log) openLogModal('Docker 清理输出', res.log);
        loadImagesModal();
      } catch (err) {
        showAlert('清理失败: ' + err.message, 'error');
      }
    });
  });
  document.getElementById('btn-close-images-modal').addEventListener('click', () => {
    document.getElementById('aspire-images-modal').style.display = 'none';
  });
  document.getElementById('images-modal-search').addEventListener('input', renderImagesModalList);
  document.getElementById('images-modal-sort')?.addEventListener('change', renderImagesModalList);

  // Managed Docker Containers Overview Modal
  let cachedManagedContainers = [];
  function renderManagedContainers() {
    const body = document.getElementById('containers-overview-body');
    const q = (document.getElementById('containers-modal-search')?.value || '').trim().toLowerCase();
    const onlyRun = !!document.getElementById('chk-containers-running-only')?.checked;
    const list = cachedManagedContainers.filter((c) => {
      if (onlyRun && c.state !== 'running') return false;
      if (!q) return true;
      return `${c.name || ''} ${c.image || ''} ${c.status || ''} ${c.ports || ''}`.toLowerCase().includes(q);
    });
    if (list.length === 0) {
      body.innerHTML = `<div class="aspire-empty">${cachedManagedContainers.length ? '未找到匹配的受管容器。' : '当前没有运行中或已停止的插件托管容器。'}</div>`;
      return;
    }
    body.innerHTML = list
      .map(
        (c) => `
          <div class="aspire-sdk-item">
            <div style="min-width:0;">
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <strong>${escapeHtml(c.name)}</strong>
                <span class="aspire-badge ${c.state === 'running' ? 'running' : 'stopped'}">${escapeHtml(c.state)}</span>
                <code style="font-size:11.5px;">${escapeHtml(c.image)}</code>
              </div>
              <div class="aspire-muted" style="margin-top:3px;">${escapeHtml(c.status)}${c.ports ? ' · ' + escapeHtml(c.ports) : ''}</div>
            </div>
            <div style="display:flex;gap:6px;flex-shrink:0;">
              <button type="button" class="aspire-btn aspire-btn-sm btn-mc-logs" data-name="${escapeHtml(c.name)}">日志</button>
              <button type="button" class="aspire-btn aspire-btn-sm btn-mc-inspect" data-name="${escapeHtml(c.name)}">详情</button>
              <button type="button" class="aspire-btn aspire-btn-sm btn-mc-restart" data-name="${escapeHtml(c.name)}">重启</button>
              ${c.state !== 'running' ? `<button type="button" class="aspire-btn aspire-btn-sm aspire-btn-danger btn-mc-remove" data-name="${escapeHtml(c.name)}">删除</button>` : ''}
            </div>
          </div>
        `
      )
      .join('');
    body.querySelectorAll('.btn-mc-logs').forEach((b) => {
      b.addEventListener('click', async () => {
        const cname = b.dataset.name;
        const lines = parseInt(document.getElementById('modal-log-lines')?.value || '200', 10) || 200;
        try {
          const r = await apiCall('managed_container_logs', { container: cname, lines });
          openLogModal(`容器日志 — ${cname}`, r.log || '', async (n = 200) => {
            const rr = await apiCall('managed_container_logs', { container: cname, lines: n });
            return rr.log;
          });
        } catch (e) { showAlert(e.message, 'error'); }
      });
    });
    body.querySelectorAll('.btn-mc-inspect').forEach((b) => {
      b.addEventListener('click', async () => {
        try {
          const r = await apiCall('container_inspect', { container: b.dataset.name });
          openLogModal(`容器详情 — ${b.dataset.name}`, r.detail || '');
        } catch (e) { showAlert(e.message, 'error'); }
      });
    });
    body.querySelectorAll('.btn-mc-restart').forEach((b) => {
      b.addEventListener('click', () => withBusy(b, '重启中', async () => {
        try {
          await apiCall('managed_container_action', { container: b.dataset.name, command: 'restart' });
          showAlert(`已重启容器 ${b.dataset.name}`, 'success');
          loadManagedContainers();
        } catch (e) { showAlert(e.message, 'error'); }
      }));
    });
    body.querySelectorAll('.btn-mc-remove').forEach((b) => {
      b.addEventListener('click', async () => {
        if (!(await showConfirmModal('删除已退出容器', `确认删除已停止的容器 ${b.dataset.name} 吗？（持久化数据卷不受影响）`, '确认删除'))) return;
        try {
          await apiCall('managed_container_action', { container: b.dataset.name, command: 'remove' });
          showAlert(`已移除容器 ${b.dataset.name}`, 'success');
          loadManagedContainers();
        } catch (e) { showAlert(e.message, 'error'); }
      });
    });
  }
  async function loadManagedContainers() {
    const body = document.getElementById('containers-overview-body');
    const pruneBtn = document.getElementById('btn-prune-exited-containers');
    body.innerHTML = '<div class="aspire-empty">正在查询受管 Docker 容器...</div>';
    try {
      const res = await apiCall('managed_containers');
      const list = res.containers || [];
      cachedManagedContainers = list;
      const exited = list.filter((c) => c.state !== 'running');
      if (pruneBtn) pruneBtn.style.display = exited.length > 0 ? 'inline-flex' : 'none';
      renderManagedContainers();
    } catch (e) {
      body.innerHTML = `<div class="aspire-empty">查询失败: ${escapeHtml(e.message)}</div>`;
    }
  }
  document.getElementById('containers-modal-search')?.addEventListener('input', renderManagedContainers);
  document.getElementById('chk-containers-running-only')?.addEventListener('change', renderManagedContainers);
  document.getElementById('btn-containers-overview').addEventListener('click', () => {
    document.getElementById('aspire-containers-modal').style.display = 'flex';
    loadManagedContainers();
  });
  document.getElementById('btn-refresh-containers').addEventListener('click', loadManagedContainers);
  document.getElementById('btn-close-containers-modal').addEventListener('click', () => {
    document.getElementById('aspire-containers-modal').style.display = 'none';
  });
  document.getElementById('btn-prune-exited-containers').addEventListener('click', async (e) => {
    const exited = cachedManagedContainers.filter((c) => c.state !== 'running');
    if (exited.length === 0) return;
    if (!(await showConfirmModal('清理已退出容器', `确认删除全部 ${exited.length} 个已停止的插件托管容器吗？（数据卷保留）`, '确认清理'))) return;
    await withBusy(e.currentTarget, '清理中...', async () => {
      for (const c of exited) {
        try { await apiCall('managed_container_action', { container: c.name, command: 'remove' }); } catch {}
      }
      showAlert(`已清理 ${exited.length} 个已退出容器`, 'success');
      loadManagedContainers();
    });
  });

  // Per-project Data Backup Modal (APP_DATA_DIR -> .tar.gz)
  let activeBackupProj = null;
  async function loadProjectBackups() {
    if (!activeBackupProj) return;
    const listEl = document.getElementById('backup-modal-list');
    listEl.innerHTML = '<div class="aspire-empty">正在读取备份列表...</div>';
    try {
      const res = await apiCall('list_project_backups', { id: activeBackupProj.id });
      document.getElementById('backup-modal-dir').textContent = '备份位置: ' + (res.backup_dir || '');
      const items = res.backups || [];
      const sumEl = document.getElementById('backup-modal-summary');
      if (sumEl) {
        const totalBytes = items.reduce((acc, b) => acc + parseHumanBytes(b.size), 0);
        const totalStr = totalBytes >= 1073741824
          ? `${(totalBytes / 1073741824).toFixed(2)} GB`
          : (totalBytes >= 1048576 ? `${(totalBytes / 1048576).toFixed(1)} MB` : `${Math.round(totalBytes / 1024)} KB`);
        sumEl.textContent = items.length ? `共 ${items.length} 份历史快照 · 合计占用约 ${totalStr}` : '';
      }
      if (items.length === 0) {
        listEl.innerHTML = '<div class="aspire-empty">暂无该项目的历史数据备份。点击右上角「立即打包备份」创建快照。</div>';
        return;
      }
      listEl.innerHTML = items
        .map(
          (b) => `
          <div class="aspire-sdk-item">
            <div>
              <code>${escapeHtml(b.file)}</code>
              <span class="aspire-muted"> · ${escapeHtml(b.size)} · ${escapeHtml(b.mtime)}</span>
            </div>
            <div style="display:flex;gap:6px;">
              <button type="button" class="aspire-btn aspire-btn-sm aspire-btn-secondary btn-restore-backup" data-file="${escapeHtml(b.file)}">恢复</button>
              <a href="${API_URL}?action=download_project_backup&file=${encodeURIComponent(b.file)}&csrf_token=${encodeURIComponent(csrfToken)}" class="aspire-btn aspire-btn-sm aspire-btn-success">下载</a>
              <button type="button" class="aspire-btn aspire-btn-sm aspire-btn-danger btn-del-backup" data-file="${escapeHtml(b.file)}">删除</button>
            </div>
          </div>
        `
        )
        .join('');
      listEl.querySelectorAll('.btn-restore-backup').forEach((btn) => {
        btn.addEventListener('click', async () => {
          const f = btn.dataset.file;
          if (!(await showConfirmModal('恢复数据快照', `确认将「${activeBackupProj.name}」的 APP_DATA_DIR 恢复到快照 ${f} 吗？\n\n恢复前将自动先保存一份 pre-restore 安全快照以防误操作（建议先停止该服务后再恢复）。`, '确认恢复'))) return;
          await withBusy(btn, '恢复中...', async () => {
            try {
              const res = await apiCall('restore_project_data', { id: activeBackupProj.id, file: f });
              showAlert(`已恢复快照 ${res.restored}${res.pre_backup ? `（已自动生成保护快照 ${res.pre_backup}）` : ''}`, 'success');
              loadProjectBackups();
            } catch (e) {
              showAlert('恢复失败: ' + e.message, 'error');
            }
          });
        });
      });
      listEl.querySelectorAll('.btn-del-backup').forEach((btn) => {
        btn.addEventListener('click', async () => {
          const f = btn.dataset.file;
          if (!(await showConfirmModal('删除数据备份', `确认删除备份文件 ${f} 吗？`, '确认删除'))) return;
          try {
            await apiCall('delete_project_backup', { file: f });
            showAlert(`已删除备份 ${f}`, 'success');
            loadProjectBackups();
          } catch (e) {
            showAlert('删除备份失败: ' + e.message, 'error');
          }
        });
      });
    } catch (e) {
      listEl.innerHTML = `<div class="aspire-empty">加载备份失败: ${escapeHtml(e.message)}</div>`;
    }
  }
  function openBackupModal(proj) {
    activeBackupProj = proj;
    document.getElementById('backup-modal-title').textContent = `数据备份 — ${proj.name}`;
    document.getElementById('aspire-backup-modal').style.display = 'flex';
    loadProjectBackups();
  }
  document.getElementById('btn-close-backup-modal').addEventListener('click', () => {
    document.getElementById('aspire-backup-modal').style.display = 'none';
    activeBackupProj = null;
  });
  document.getElementById('btn-create-data-backup').addEventListener('click', (e) => {
    if (!activeBackupProj) return;
    const labelEl = document.getElementById('backup-label-input');
    const label = (labelEl ? labelEl.value : '').trim();
    withBusy(e.currentTarget, '打包中...', async () => {
      try {
        const res = await apiCall('backup_project_data', { id: activeBackupProj.id, label });
        if (labelEl) labelEl.value = '';
        showAlert(`数据备份成功：${res.file} (${res.size})`, 'success');
        loadProjectBackups();
      } catch (err) {
        showAlert('数据备份失败: ' + err.message, 'error');
      }
    });
  });

  // Reverse Proxy Config Snippet Generator (Nginx / Caddy)
  function renderProxySnippet() {
    const domain = (document.getElementById('proxy-snippet-domain').value || 'app.example.com').trim();
    const upstream = (document.getElementById('proxy-snippet-upstream').value || 'http://127.0.0.1:8080').trim();
    const text =
`# ==================== Caddyfile ====================
${domain} {
    reverse_proxy ${upstream}
}

# ==================== Nginx (含 WebSocket / SSE / Blazor SignalR) ====================
server {
    listen 80;
    server_name ${domain};

    location / {
        proxy_pass ${upstream};
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_buffering off;
        proxy_read_timeout 3600s;
    }
}

# ==================== Traefik Dynamic Provider (YAML) ====================
http:
  routers:
    ${domain.replace(/[^a-zA-Z0-9-]+/g, '-')}:
      rule: "Host(\`${domain}\`)"
      service: "${domain.replace(/[^a-zA-Z0-9-]+/g, '-')}-svc"
  services:
    ${domain.replace(/[^a-zA-Z0-9-]+/g, '-')}-svc:
      loadBalancer:
        servers:
          - url: "${upstream}"`;
    document.getElementById('proxy-snippet-body').textContent = text;
  }
  function openProxySnippetModal(projName, upstreamUrl) {
    const safeSub = String(projName || 'app').toLowerCase().replace(/[^a-z0-9-]+/g, '-').replace(/^-|-$/g, '') || 'app';
    document.getElementById('proxy-snippet-title').textContent = `反向代理配置 — ${projName}`;
    document.getElementById('proxy-snippet-domain').value = `${safeSub}.example.com`;
    document.getElementById('proxy-snippet-upstream').value = upstreamUrl;
    renderProxySnippet();
    document.getElementById('aspire-proxy-snippet-modal').style.display = 'flex';
  }
  document.getElementById('proxy-snippet-domain').addEventListener('input', renderProxySnippet);
  document.getElementById('btn-close-proxy-snippet').addEventListener('click', () => {
    document.getElementById('aspire-proxy-snippet-modal').style.display = 'none';
  });
  document.getElementById('btn-download-proxy-snippet')?.addEventListener('click', () => {
    const content = document.getElementById('proxy-snippet-body')?.textContent || '';
    const domain = (document.getElementById('proxy-snippet-domain')?.value || 'reverse-proxy').trim().replace(/[^a-zA-Z0-9._-]+/g, '_');
    const blob = new Blob([content], { type: 'text/plain;charset=utf-8' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `${domain}-reverse-proxy.txt`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    showAlert('已下载反向代理配置文件', 'success');
  });
  document.getElementById('btn-copy-proxy-snippet').addEventListener('click', async () => {
    try {
      await copyText(document.getElementById('proxy-snippet-body').textContent || '');
      showAlert('反向代理配置片段已复制到剪贴板', 'success');
    } catch {
      showAlert('请手动复制配置片段', 'info');
    }
  });

  // Watchdog path copy button
  const copyWatchdogBtn = document.getElementById('btn-copy-watchdog');
  if (copyWatchdogBtn) {
    copyWatchdogBtn.addEventListener('click', async () => {
      const val = '/usr/local/emhttp/plugins/aspire-unraid/scripts/health_watchdog.sh';
      try {
        await copyText(val);
        showAlert('巡检脚本路径已复制到剪贴板', 'success');
      } catch {
        showAlert('请手动复制路径', 'info');
      }
    });
  }
  const runWatchdogBtn = document.getElementById('btn-run-watchdog');
  if (runWatchdogBtn) {
    runWatchdogBtn.addEventListener('click', (e) => {
      withBusy(e.currentTarget, '巡检中...', async () => {
        try {
          const res = await apiCall('run_watchdog', { check_only: false });
          openLogModal('定时巡检执行结果 (health_watchdog.sh)', res.log);
          loadHubStatus();
          loadProjects();
        } catch (err) {
          showAlert('执行巡检失败: ' + err.message, 'error');
        }
      });
    });
  }
  const watchdogLogsBtn = document.getElementById('btn-watchdog-logs');
  if (watchdogLogsBtn) {
    watchdogLogsBtn.addEventListener('click', async () => {
      try {
        const res = await apiCall('watchdog_logs', { lines: 150 });
        openLogModal('巡检自愈历史日志 (watchdog.log)', res.log, async (n = 150) => {
          const r = await apiCall('watchdog_logs', { lines: n });
          return r.log;
        });
      } catch (err) {
        showAlert('读取巡检日志失败: ' + err.message, 'error');
      }
    });
  }
  document.getElementById('btn-autostart-logs')?.addEventListener('click', async () => {
    try {
      const res = await apiCall('autostart_logs', { lines: 150 });
      openLogModal('Unraid 阵列开机自启日志 (autostart.log)', res.log, async (n = 150) => {
        const r = await apiCall('autostart_logs', { lines: n });
        return r.log;
      });
    } catch (err) {
      showAlert('读取开机自启日志失败: ' + err.message, 'error');
    }
  });
  document.getElementById('btn-reset-settings-defaults')?.addEventListener('click', async () => {
    if (!(await showConfirmModal('恢复推荐默认设置', '将仪表盘端口基数 (18888)、绑定地址 (0.0.0.0)、遥测关闭、NO_PROXY 等参数恢复为推荐默认值（不会修改持久化目录路径与固定密钥）。确认恢复吗？', '恢复默认'))) return;
    const setVal = (id, v) => { const el = document.getElementById(id); if (el) el.value = v; };
    const setChk = (id, v) => { const el = document.getElementById(id); if (el) el.checked = v; };
    setVal('cfg-port-base', '18888');
    setVal('cfg-bind-host', '0.0.0.0');
    setVal('cfg-auth-mode', 'BrowserToken');
    setVal('cfg-no-proxy', 'localhost,127.0.0.1,::1,192.168.0.0/16,10.0.0.0/8,172.16.0.0/12,.local');
    setChk('cfg-unsecured', true);
    setChk('cfg-telemetry-optout', true);
    setChk('cfg-autostart', true);
    setChk('cfg-autostart-hub', true);
    showAlert('已填入推荐默认参数，请点击「保存配置到 U 盘」使其持久化生效', 'info');
  });

  document.getElementById('btn-inspect-effective-env')?.addEventListener('click', (e) => {
    withBusy(e.currentTarget, '读取中...', async () => {
      try {
        const res = await apiCall('inspect_effective_env');
        openLogModal('实际生效运行环境变量 (scripts/env.sh · 已脱敏)', res.output || '');
      } catch (err) {
        showAlert('读取生效环境变量失败: ' + err.message, 'error');
      }
    });
  });
  document.getElementById('btn-dotnet-info')?.addEventListener('click', (e) => {
    withBusy(e.currentTarget, '查询中...', async () => {
      try {
        const res = await apiCall('dotnet_info');
        openLogModal('.NET SDK & Runtime 详情 (dotnet --info)', res.output || '');
      } catch (err) {
        showAlert('执行 dotnet --info 失败: ' + err.message, 'error');
      }
    });
  });

  // Clickable KPI Strip Quick Navigation
  document.getElementById('kpi-card-hub')?.addEventListener('click', () => {
    document.querySelector('.aspire-tab[data-tab="projects"]')?.click();
  });
  document.getElementById('kpi-card-projects')?.addEventListener('click', () => {
    document.getElementById('btn-port-map')?.click();
  });
  document.getElementById('kpi-card-toolchain')?.addEventListener('click', () => {
    document.querySelector('.aspire-tab[data-tab="toolchain"]')?.click();
  });
  async function openStorageBreakdownModal() {
    const modal = document.getElementById('aspire-storage-modal');
    const summaryEl = document.getElementById('storage-modal-summary');
    const catEl = document.getElementById('storage-modal-categories');
    const topEl = document.getElementById('storage-modal-top');
    modal.style.display = 'flex';
    summaryEl.textContent = '正在扫描持久化目录占用，请稍候...';
    catEl.innerHTML = '';
    topEl.innerHTML = '';
    try {
      const res = await apiCall('storage_breakdown');
      summaryEl.innerHTML = `持久化根目录 <code>${escapeHtml(res.appdata_dir || '')}</code> · 合计占用 <strong>${escapeHtml(res.total_human || '0 KB')}</strong>`;
      const cats = res.categories || [];
      catEl.innerHTML = cats.map((c) => `
        <div style="border:1px solid rgba(128,128,128,0.22);border-radius:6px;padding:8px 10px;">
          <div style="display:flex;justify-content:space-between;align-items:center;font-size:12.5px;margin-bottom:5px;">
            <span><strong>${escapeHtml(c.label)}</strong> <span class="aspire-muted">(${escapeHtml(c.path)})</span></span>
            <span><strong>${escapeHtml(c.human)}</strong> <span class="aspire-muted">${c.pct}%</span></span>
          </div>
          <div style="height:6px;border-radius:999px;background:rgba(128,128,128,0.18);overflow:hidden;">
            <div style="height:100%;width:${Math.min(100, Math.max(c.kb > 0 ? 2 : 0, Number(c.pct) || 0))}%;background:#ff8c2f;border-radius:999px;"></div>
          </div>
        </div>
      `).join('');
      const tops = res.top_dirs || [];
      topEl.innerHTML = tops.length
        ? tops.map((d) => `<div class="aspire-sdk-item"><span><code>${escapeHtml(d.name)}</code> <span class="aspire-muted">${escapeHtml(d.path)}</span></span><strong>${escapeHtml(d.human)}</strong></div>`).join('')
        : '<div class="aspire-empty">暂无项目源码或业务数据占用</div>';
    } catch (err) {
      summaryEl.textContent = '扫描失败: ' + err.message;
    }
  }
  document.getElementById('kpi-card-storage')?.addEventListener('click', openStorageBreakdownModal);
  document.getElementById('btn-storage-breakdown')?.addEventListener('click', openStorageBreakdownModal);
  document.getElementById('btn-refresh-storage-modal')?.addEventListener('click', openStorageBreakdownModal);
  document.getElementById('btn-close-storage-modal')?.addEventListener('click', () => {
    document.getElementById('aspire-storage-modal').style.display = 'none';
  });
  document.getElementById('btn-storage-clean-logs')?.addEventListener('click', async (e) => {
    if (!(await showConfirmModal('清理历史日志', '确认清理插件 logs 目录下的历史日志文件吗？', '确认清理'))) return;
    await withBusy(e.currentTarget, '清理中...', async () => {
      try {
        await apiCall('clean_logs');
        showAlert('历史日志清理完成', 'success');
        openStorageBreakdownModal();
      } catch (err) { showAlert('清理失败: ' + err.message, 'error'); }
    });
  });
  document.getElementById('btn-storage-clean-nuget')?.addEventListener('click', async (e) => {
    if (!(await showConfirmModal('清理 NuGet 缓存', '确认清理插件隔离的 NuGet 包缓存目录吗？（下次构建时会自动重新下载所需包）', '确认清理'))) return;
    await withBusy(e.currentTarget, '清理中...', async () => {
      try {
        await apiCall('clean_nuget');
        showAlert('NuGet 缓存清理完成', 'success');
        openStorageBreakdownModal();
      } catch (err) { showAlert('清理失败: ' + err.message, 'error'); }
    });
  });
  document.getElementById('btn-storage-clean-docker')?.addEventListener('click', async (e) => {
    if (!(await showConfirmModal('清理 Docker 悬空镜像', '确认清理无标签的悬空 Docker 镜像与无效构建缓存吗？', '确认清理'))) return;
    await withBusy(e.currentTarget, '清理中...', async () => {
      try {
        await apiCall('docker_prune');
        showAlert('Docker 悬空镜像与缓存清理完成', 'success');
        openStorageBreakdownModal();
      } catch (err) { showAlert('清理失败: ' + err.message, 'error'); }
    });
  });

  // Project Rename, Notes & Tags Modal
  let editingNotesProject = null;
  function openNotesModal(proj) {
    editingNotesProject = proj;
    document.getElementById('notes-modal-title').textContent = `属性 / 备注与标签 — ${proj.name}`;
    document.getElementById('notes-modal-name').value = proj.name || '';
    document.getElementById('notes-modal-text').value = proj.notes || '';
    document.getElementById('notes-modal-tags').value = Array.isArray(proj.tags) ? proj.tags.join(', ') : '';
    document.getElementById('aspire-notes-modal').style.display = 'flex';
  }
  document.querySelectorAll('.btn-tag-chip').forEach((chip) => {
    chip.addEventListener('click', () => {
      const inp = document.getElementById('notes-modal-tags');
      const tag = chip.dataset.tag || '';
      if (!tag || !inp) return;
      const cur = inp.value.split(/[,，;；]+/).map((s) => s.trim()).filter(Boolean);
      if (!cur.includes(tag)) {
        cur.push(tag);
        inp.value = cur.join(', ');
      }
    });
  });
  const closeNotesModal = () => { document.getElementById('aspire-notes-modal').style.display = 'none'; editingNotesProject = null; };
  document.getElementById('btn-close-notes-modal').addEventListener('click', closeNotesModal);
  document.getElementById('btn-cancel-notes').addEventListener('click', closeNotesModal);
  document.getElementById('form-project-notes').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!editingNotesProject) return;
    const proj = editingNotesProject;
    const name = document.getElementById('notes-modal-name').value.trim();
    const notes = document.getElementById('notes-modal-text').value.trim();
    const tags = document.getElementById('notes-modal-tags').value.trim();
    try {
      await apiCall('update_project', { id: proj.id, name, notes, tags });
      closeNotesModal();
      showAlert(`已更新「${name || proj.name}」的名称、备注与标签`, 'success');
      loadProjects();
      loadHubStatus();
    } catch (err) {
      showAlert('保存失败: ' + err.message, 'error');
    }
  });

  // Hub Dependency Topology SVG Modal
  function openTopologyModal() {
    const hubProjs = cachedProjects.filter((p) => (p.mode || 'standalone') === 'hub');
    const wrap = document.getElementById('topology-svg-wrap');
    if (hubProjs.length === 0) {
      wrap.innerHTML = '<div class="aspire-empty">当前统一 Hub 中暂无项目。</div>';
      document.getElementById('aspire-topology-modal').style.display = 'flex';
      return;
    }
    const byId = new Map(hubProjs.map((p) => [p.id, p]));
    const depth = new Map();
    const getDepth = (id, visiting = new Set()) => {
      if (depth.has(id)) return depth.get(id);
      if (visiting.has(id)) return 0;
      visiting.add(id);
      const p = byId.get(id);
      const refs = (p && Array.isArray(p.hub_references) ? p.hub_references : []).filter((r) => byId.has(r));
      const d = refs.length === 0 ? 0 : 1 + Math.max(...refs.map((r) => getDepth(r, new Set(visiting))));
      depth.set(id, d);
      return d;
    };
    hubProjs.forEach((p) => getDepth(p.id));
    const maxD = Math.max(0, ...Array.from(depth.values()));
    // Place dependents on left (col 0) -> dependencies on right (col maxD)
    const cols = Array.from({ length: maxD + 1 }, () => []);
    hubProjs.forEach((p) => cols[maxD - (depth.get(p.id) || 0)].push(p));

    const nodeW = 178, nodeH = 62, gapX = 72, gapY = 24, pad = 24;
    const maxRows = Math.max(1, ...cols.map((c) => c.length));
    const svgW = Math.max(540, pad * 2 + cols.length * nodeW + Math.max(0, cols.length - 1) * gapX);
    const svgH = Math.max(220, pad * 2 + maxRows * nodeH + Math.max(0, maxRows - 1) * gapY);
    const pos = new Map();
    cols.forEach((col, ci) => {
      const colH = col.length * nodeH + Math.max(0, col.length - 1) * gapY;
      const startY = (svgH - colH) / 2;
      col.forEach((p, ri) => {
        pos.set(p.id, { x: pad + ci * (nodeW + gapX), y: startY + ri * (nodeH + gapY) });
      });
    });

    const edges = [];
    hubProjs.forEach((p) => {
      const src = pos.get(p.id);
      const refs = (Array.isArray(p.hub_references) ? p.hub_references : []).filter((r) => pos.has(r));
      refs.forEach((rid) => {
        const dst = pos.get(rid);
        const x1 = src.x + nodeW, y1 = src.y + nodeH / 2;
        const x2 = dst.x, y2 = dst.y + nodeH / 2;
        const mx = (x1 + x2) / 2;
        const dash = p.hub_wait_for === false ? 'stroke-dasharray="5,4"' : '';
        const stroke = p.hub_wait_for === false ? '#94a3b8' : '#ff8c2f';
        edges.push(`<path d="M${x1},${y1} C${mx},${y1} ${mx},${y2} ${x2},${y2}" fill="none" stroke="${stroke}" stroke-width="2" ${dash} marker-end="url(#topo-arrow)"/>`);
      });
    });

    const nodes = hubProjs.map((p) => {
      const pt = pos.get(p.id);
      const isDocker = p.project_type === 'docker-image' || p.project_type === 'docker-dockerfile';
      const isRun = p.hub_state === 'Running';
      const dotColor = isRun ? '#22c55e' : (p.hub_state === 'Starting' ? '#eab308' : '#64748b');
      const borderColor = isDocker ? '#38bdf8' : '#a78bfa';
      const sub = (p.project_type_label || p.project_type || '').slice(0, 22);
      return `
        <g transform="translate(${pt.x},${pt.y})">
          <rect width="${nodeW}" height="${nodeH}" rx="8" fill="rgba(30,41,59,0.88)" stroke="${borderColor}" stroke-width="1.5"/>
          <circle cx="14" cy="22" r="5" fill="${dotColor}"/>
          <text x="26" y="26" fill="#f8fafc" font-size="13" font-weight="600">${escapeHtml(p.name.slice(0, 18))}</text>
          <text x="14" y="46" fill="#94a3b8" font-size="11">${escapeHtml(sub)}</text>
        </g>
      `;
    });

    wrap.innerHTML = `
      <svg width="${svgW}" height="${svgH}" viewBox="0 0 ${svgW} ${svgH}" xmlns="http://www.w3.org/2000/svg">
        <defs>
          <marker id="topo-arrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse">
            <path d="M 0 0 L 10 5 L 0 10 z" fill="#ff8c2f"/>
          </marker>
        </defs>
        ${edges.join('')}
        ${nodes.join('')}
      </svg>
    `;
    document.getElementById('aspire-topology-modal').style.display = 'flex';
  }
  document.getElementById('btn-hub-topology').addEventListener('click', openTopologyModal);
  document.getElementById('btn-hub-mermaid').addEventListener('click', (e) => {
    withBusy(e.currentTarget, '导出中...', async () => {
      try {
        const res = await apiCall('hub_mermaid');
        openLogModal('Aspire 17 官方 Mermaid 资源拓扑图 (aspire describe --format mermaid)', res.mermaid || '');
      } catch (err) {
        showAlert('导出 Mermaid 失败: ' + err.message, 'error');
        if (err.log) openLogModal('aspire describe --format mermaid 错误', err.log);
      }
    });
  });
  document.getElementById('btn-close-topology-modal').addEventListener('click', () => {
    document.getElementById('aspire-topology-modal').style.display = 'none';
  });

  // Bulk Actions: Check all Git repos, batch pull-rebuild outdated, & Stop all standalone projects
  let outdatedGitProjectIds = [];
  document.getElementById('btn-check-all-git').addEventListener('click', async (e) => {
    const gitProjs = cachedProjects.filter((p) => !!p.git_branch);
    if (gitProjs.length === 0) {
      showAlert('当前没有可检查更新的 Git 项目', 'info');
      return;
    }
    await withBusy(e.currentTarget, '批量检查中...', async () => {
      let outdated = [];
      outdatedGitProjectIds = [];
      let failed = 0;
      for (const p of gitProjs) {
        try {
          const res = await apiCall('git_check_updates', { id: p.id });
          const item = document.querySelector(`.aspire-project-item[data-id="${CSS.escape(p.id)}"]`);
          const bEl = item ? item.querySelector('.git-update-badge') : null;
          if (res.behind > 0) {
            outdated.push(`${p.name} (+${res.behind})`);
            outdatedGitProjectIds.push(p.id);
            if (bEl) bEl.innerHTML = `<span class="aspire-badge starting">远端有 ${res.behind} 个新提交</span>`;
          } else if (bEl) {
            bEl.innerHTML = `<span class="aspire-badge running">已是最新</span>`;
          }
        } catch {
          failed++;
        }
      }
      const pullAllBtn = document.getElementById('btn-pull-all-outdated');
      if (pullAllBtn) {
        if (outdatedGitProjectIds.length > 0) {
          pullAllBtn.textContent = `一键拉取重建 (${outdatedGitProjectIds.length})`;
          pullAllBtn.style.display = 'inline-flex';
        } else {
          pullAllBtn.style.display = 'none';
        }
      }
      if (outdated.length > 0) {
        showAlert(`检查完成：${outdated.length} 个项目有远端更新：${outdated.join('、')}`, 'info');
      } else {
        showAlert(`检查完成：全部 ${gitProjs.length - failed} 个 Git 项目均为最新${failed ? `（${failed} 个检查失败）` : ''}`, 'success');
      }
    });
  });

  document.getElementById('btn-pull-all-outdated').addEventListener('click', async (e) => {
    if (outdatedGitProjectIds.length === 0) return;
    const ids = outdatedGitProjectIds.slice();
    if (!(await showConfirmModal('批量拉取并重建', `确认依次对 ${ids.length} 个有远端更新的 Git 项目执行 pull & rebuild 吗？`, '开始批量更新'))) return;
    await withBusy(e.currentTarget, '批量更新中...', async () => {
      const logs = [];
      let okCnt = 0;
      for (const pid of ids) {
        const p = cachedProjects.find((x) => x.id === pid);
        const name = p ? p.name : pid;
        try {
          const r = await apiCall('pull_and_rebuild', { id: pid });
          okCnt++;
          logs.push(`[✓] ${name}: 更新至 ${r.branch} @ ${r.commit}`);
        } catch (err) {
          logs.push(`[✗] ${name}: 失败 - ${err.message}`);
        }
      }
      outdatedGitProjectIds = [];
      document.getElementById('btn-pull-all-outdated').style.display = 'none';
      showAlert(`批量更新完成：成功 ${okCnt} / ${ids.length}`, okCnt === ids.length ? 'success' : 'info');
      openLogModal('批量拉取与重建结果汇总', logs.join('\n'));
      loadProjects();
    });
  });

  document.getElementById('btn-start-autostart-standalone').addEventListener('click', async (e) => {
    if (!(await showConfirmModal('启动全部自启项目', '确认一键启动所有已标记「阵列自启」且当前未运行的二类独立项目吗？', '全部启动'))) return;
    await withBusy(e.currentTarget, '启动中...', async () => {
      try {
        const res = await apiCall('start_autostart_standalone', { only_autostart: true });
        const failed = Array.isArray(res.failed) ? res.failed : [];
        let msg = `已启动 ${res.started || 0} 个自启独立项目`;
        if (res.skipped) msg += `（跳过 ${res.skipped} 个已运行）`;
        if (failed.length) msg += `；失败: ${failed.join(', ')}`;
        showAlert(msg, failed.length ? 'error' : 'success');
        loadProjects();
      } catch (err) {
        showAlert('批量启动失败: ' + err.message, 'error');
      }
    });
  });

  document.getElementById('btn-stop-all-standalone').addEventListener('click', async (e) => {
    if (!(await showConfirmModal('停止全部独立项目', '确认停止所有正在运行的二类独立 Aspire 解决方案与 Docker Compose 栈吗？（不会影响一类统一 Hub）', '全部停止'))) return;
    await withBusy(e.currentTarget, '停止中...', async () => {
      try {
        const res = await apiCall('stop_all_standalone');
        showAlert(`已向 ${res.stopped || 0} 个独立项目发送停止指令`, 'success');
        loadProjects();
      } catch (err) {
        showAlert('批量停止失败: ' + err.message, 'error');
      }
    });
  });

  // Hub Cross-Service References Modal (WithReference)
  let editingRefsProject = null;
  function openRefsModal(proj) {
    editingRefsProject = proj;
    document.getElementById('refs-modal-title').textContent = `Hub 服务依赖 — ${proj.name}`;
    document.getElementById('refs-wait-for').checked = proj.hub_wait_for !== false;
    const others = cachedProjects.filter((p) => (p.mode || 'standalone') === 'hub' && p.id !== proj.id);
    const selected = new Set(Array.isArray(proj.hub_references) ? proj.hub_references : []);
    const box = document.getElementById('refs-checkbox-list');
    if (others.length === 0) {
      box.innerHTML = '<div class="aspire-empty">Hub 中暂无其他可依赖的服务。</div>';
    } else {
      box.innerHTML = others
        .map(
          (o) => `
          <label style="display:flex;align-items:center;gap:8px;padding:6px 8px;border:1px solid rgba(128,128,128,0.22);border-radius:6px;cursor:pointer;">
            <input type="checkbox" class="hub-ref-chk" value="${escapeHtml(o.id)}" ${selected.has(o.id) ? 'checked' : ''}>
            <strong>${escapeHtml(o.name)}</strong>
            <span class="aspire-badge ${o.project_type === 'docker-image' || o.project_type === 'docker-dockerfile' ? 'docker' : 'stopped'}">${escapeHtml(o.project_type_label || o.project_type)}</span>
          </label>
        `
        )
        .join('');
    }
    document.getElementById('aspire-refs-modal').style.display = 'flex';
  }
  function closeRefsModal() {
    document.getElementById('aspire-refs-modal').style.display = 'none';
    editingRefsProject = null;
  }
  document.getElementById('btn-close-refs-modal').addEventListener('click', closeRefsModal);
  document.getElementById('btn-cancel-refs').addEventListener('click', closeRefsModal);
  document.getElementById('btn-save-refs').addEventListener('click', async () => {
    if (!editingRefsProject) return;
    const proj = editingRefsProject;
    const ids = Array.from(document.querySelectorAll('.hub-ref-chk:checked')).map((el) => el.value);
    const waitFor = document.getElementById('refs-wait-for').checked;
    try {
      await apiCall('update_project', { id: proj.id, hub_references_json: JSON.stringify(ids), hub_wait_for: waitFor });
      closeRefsModal();
      showAlert(`已更新「${proj.name}」的 Hub 服务依赖（共 ${ids.length} 项${waitFor ? '，启用 WaitFor' : ''}，点击「同步编排并重载」生效）`, 'success');
      loadProjects();
      loadHubStatus();
    } catch (e) {
      showAlert('保存依赖失败: ' + e.message, 'error');
    }
  });

  // Visual Studio-style Git Clone auto-path derivation
  const cloneUrlInput = document.getElementById('clone-url');
  const clonePathInput = document.getElementById('clone-path');
  document.getElementById('btn-paste-clone-url')?.addEventListener('click', async () => {
    try {
      if (!navigator.clipboard || !navigator.clipboard.readText) {
        showAlert('当前非 HTTPS 上下文，请直接在输入框按 Ctrl+V 粘贴', 'info');
        cloneUrlInput?.focus();
        return;
      }
      const txt = (await navigator.clipboard.readText()).trim();
      if (!txt) { showAlert('剪贴板为空', 'info'); return; }
      clonePathManuallyEdited = false;
      cloneUrlInput.value = txt;
      cloneUrlInput.dispatchEvent(new Event('input'));
      showAlert('已粘贴仓库 URL 并自动推导本地路径', 'success');
    } catch {
      showAlert('读取剪贴板被浏览器拦截，请直接按 Ctrl+V 粘贴', 'info');
      cloneUrlInput?.focus();
    }
  });
  clonePathInput.addEventListener('input', () => {
    clonePathManuallyEdited = clonePathInput.value.trim() !== '';
  });
  cloneUrlInput.addEventListener('input', () => {
    if (clonePathManuallyEdited) return;
    const raw = cloneUrlInput.value.trim().replace(/\/+$/, '');
    const match = raw.match(/([^/:]+?)(\.git)?$/i);
    const baseDir = (currentConfig.PROJECTS_DIR || '/mnt/user/appdata/aspire-unraid/projects').replace(/\/+$/, '');
    if (match && match[1]) {
      const safeName = match[1].replace(/[^a-zA-Z0-9._-]/g, '_');
      clonePathInput.value = baseDir + '/' + safeName;
    } else {
      clonePathInput.value = '';
    }
  });

  // Load Config
  async function loadConfig() {
    const res = await apiCall('get_config');
    currentConfig = res.config || {};
    document.getElementById('cfg-appdata').value = currentConfig.APPDATA_DIR || '';
    document.getElementById('cfg-projects').value = currentConfig.PROJECTS_DIR || '';
    document.getElementById('cfg-token').value = currentConfig.DEFAULT_DASHBOARD_TOKEN || '';
    document.getElementById('cfg-bind-host').value = currentConfig.DASHBOARD_BIND_HOST || '0.0.0.0';
    document.getElementById('cfg-port-base').value = currentConfig.DEFAULT_DASHBOARD_PORT_BASE || '18888';
    document.getElementById('cfg-auth-mode').value = currentConfig.DASHBOARD_AUTH_MODE || 'BrowserToken';
    document.getElementById('cfg-app-name').value = currentConfig.DASHBOARD_APP_NAME || 'Unraid Aspire Hub';
    document.getElementById('cfg-container-runtime').value = currentConfig.ASPIRE_CONTAINER_RUNTIME || 'docker';
    document.getElementById('cfg-locale').value = currentConfig.ASPIRE_LOCALE_OVERRIDE || '';
    document.getElementById('cfg-max-logs').value = currentConfig.TELEMETRY_MAX_LOG_COUNT || '10000';
    document.getElementById('cfg-max-traces').value = currentConfig.TELEMETRY_MAX_TRACE_COUNT || '10000';
    document.getElementById('cfg-max-metrics').value = currentConfig.TELEMETRY_MAX_METRICS_COUNT || '50000';
    document.getElementById('cfg-unsecured').checked = currentConfig.ALLOW_UNSECURED_TRANSPORT === 'true';
    document.getElementById('cfg-telemetry-optout').checked = (currentConfig.ASPIRE_TELEMETRY_OPTOUT || 'true') === 'true';
    document.getElementById('cfg-apphost-v2').checked = currentConfig.ASPIRE_APPHOST_SERVER_V2 === 'true';
    document.getElementById('cfg-autostart').checked = currentConfig.AUTO_START_PROJECTS === 'true';
    document.getElementById('cfg-autostart-hub').checked = (currentConfig.AUTO_START_HUB || 'true') === 'true';
    document.getElementById('cfg-unraid-notify').checked = currentConfig.UNRAID_NOTIFY_ENABLED === 'true';
    document.getElementById('cfg-proxy-enabled').checked = currentConfig.PROXY_ENABLED === 'true';
    document.getElementById('cfg-http-proxy').value = currentConfig.HTTP_PROXY_URL || '';
    document.getElementById('cfg-https-proxy').value = currentConfig.HTTPS_PROXY_URL || '';
    document.getElementById('cfg-no-proxy').value = currentConfig.NO_PROXY_LIST || 'localhost,127.0.0.1,::1,192.168.0.0/16,10.0.0.0/8,172.16.0.0/12,.local';
    document.getElementById('cfg-watchdog-cron').checked = currentConfig.WATCHDOG_CRON_ENABLED === 'true';
    document.getElementById('cfg-watchdog-schedule').value = currentConfig.WATCHDOG_CRON_SCHEDULE || '*/5 * * * *';
    document.getElementById('cfg-auto-backup').checked = currentConfig.AUTO_BACKUP_ENABLED === 'true';
    document.getElementById('cfg-auto-backup-schedule').value = currentConfig.AUTO_BACKUP_SCHEDULE || '0 3 * * *';
    document.getElementById('cfg-auto-backup-keep').value = currentConfig.AUTO_BACKUP_KEEP || '5';
    document.getElementById('new-parent-dir').value = currentConfig.PROJECTS_DIR || '';
  }

  // Load Toolchain Status
  async function loadToolchain() {
    try {
      const res = await apiCall('toolchain_status');
      document.getElementById('tc-dotnetup-status').textContent = res.dotnetup.installed
        ? '已安装: ' + (res.dotnetup.version || 'ready')
        : '未安装';
      const sdk10Note = res.dotnet.has_sdk10 ? '（已检测到 .NET 10+ SDK）' : '（提示：新版 Aspire 需先安装 .NET 10.0 SDK）';
      document.getElementById('tc-aspire-status').textContent = (res.aspire.installed
        ? '已安装: ' + (res.aspire.version || 'ready')
        : '未安装') + ' ' + sdk10Note;
      document.getElementById('tc-git-status').textContent = res.git.installed
        ? '已安装: ' + (res.git.version || 'ready')
        : '未安装';
      const icuText = res.host && res.host.has_libicu ? 'libicu: 完整支持' : 'libicu: 缺失（已自动启用 Invariant 模式）';
      const composeText = res.docker.compose_installed ? ` · Compose: ${res.docker.compose_version || '可用'}` : ' · Compose: 未安装';
      const dockerText = res.docker.installed
        ? (res.docker.running ? `Docker 运行中 (${res.docker.version})${composeText}` : `Docker 已安装但服务未启动 (${res.docker.version})`)
        : 'Docker 未检测到（容器项目需要开启 Unraid Docker 服务）';
      document.getElementById('tc-docker-status').textContent = dockerText + ' · ' + icuText;
      const diskEl = document.getElementById('tc-docker-disk');
      const cacheEl = document.getElementById('tc-cache-disk');
      const pruneBtn = document.getElementById('btn-docker-prune');
      if (diskEl) diskEl.textContent = res.docker.disk_usage ? ('Docker 空间: ' + res.docker.disk_usage) : '';
      if (cacheEl && res.host) {
        const parts = [];
        if (res.host.logs_size) parts.push(`日志目录: ${res.host.logs_size}`);
        if (res.host.nuget_size) parts.push(`NuGet 缓存: ${res.host.nuget_size}`);
        cacheEl.textContent = parts.join(' · ');
      }
      if (pruneBtn) pruneBtn.style.display = res.docker.running ? 'inline-flex' : 'none';
      document.getElementById('tc-dotnet-root').textContent = 'DOTNET_ROOT: ' + (res.paths.dotnet_root || '');

      const readyStrip = document.getElementById('tc-readiness-strip');
      if (readyStrip) {
        const steps = [
          { ok: !!res.dotnetup.installed, label: '1. dotnetup' },
          { ok: !!res.dotnet.has_sdk10, label: '2. .NET 10+ SDK' },
          { ok: !!res.aspire.installed, label: '3. Aspire 17 CLI' },
          { ok: !!res.docker.running, label: '4. Docker 服务' },
          { ok: !!res.git.installed, label: '5. Git' },
        ];
        const doneCnt = steps.filter((s) => s.ok).length;
        readyStrip.innerHTML =
          `<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;"><strong style="font-size:13px;">环境就绪度 (${doneCnt}/${steps.length})：</strong>` +
          steps.map((s) => `<span class="aspire-badge ${s.ok ? 'running' : 'stopped'}">${s.ok ? '✓ ' : '○ '}${s.label}</span>`).join('') +
          `</div><span class="aspire-muted">${doneCnt === steps.length ? '全部核心组件已就绪，可直接部署 Aspire 与 Docker 项目！' : '推荐按 1 → 2 → 3 顺序完成安装。'}</span>`;
      }

      const diskBadge = document.getElementById('header-disk-badge');
      const kpiStorage = document.getElementById('kpi-storage');
      const kpiToolchain = document.getElementById('kpi-toolchain');
      if (kpiToolchain) {
        const dVer = res.dotnet.version || '未装';
        const aVer = (res.aspire.version || '未装').replace(/\+.*$/, '');
        kpiToolchain.textContent = `.NET ${dVer} · Aspire ${aVer}`;
      }
      if (diskBadge && res.host) {
        if (res.host.appdata_writable) {
          diskBadge.className = 'aspire-badge running';
          diskBadge.textContent = `持久化目录可写 · 可用 ${res.host.disk_avail || '?'} (${res.host.disk_use_pct || '?'})`;
          if (kpiStorage) kpiStorage.textContent = `可用 ${res.host.disk_avail || '?'} (${res.host.disk_use_pct || '?'})`;
        } else {
          diskBadge.className = 'aspire-badge starting';
          diskBadge.textContent = `存储警告：${res.paths.appdata} 不可写或空间不足`;
          if (kpiStorage) kpiStorage.textContent = '目录不可写 / 空间不足';
        }
      }

      const sdkContainer = document.getElementById('installed-sdks-list');
      const lines = (res.dotnet.sdks || '').split('\n').map((s) => s.trim()).filter(Boolean);
      if (lines.length === 0) {
        sdkContainer.innerHTML = '<div class="aspire-empty">尚未安装 .NET SDK。请先安装 dotnetup，再点击上方通道安装 SDK。</div>';
      } else {
        sdkContainer.innerHTML = lines
          .map((line) => {
            const ver = line.split(/\s+/)[0];
            return `
              <div class="aspire-sdk-item">
                <div><code>${escapeHtml(line)}</code></div>
                <button type="button" class="aspire-btn aspire-btn-sm aspire-btn-danger btn-uninstall-sdk" data-version="${escapeHtml(ver)}">卸载</button>
              </div>
            `;
          })
          .join('');
        sdkContainer.querySelectorAll('.btn-uninstall-sdk').forEach((btn) => {
          btn.addEventListener('click', async () => {
            const ver = btn.dataset.version;
            if (!(await showConfirmModal('卸载 .NET SDK', `确认通过 dotnetup 卸载 .NET SDK ${ver} 吗？`, '确认卸载'))) return;
            try {
              showAlert('正在卸载 SDK ' + ver + '...', 'info');
              await apiCall('uninstall_sdk', { version: ver });
              showAlert('已卸载 SDK ' + ver, 'success');
              loadToolchain();
            } catch (e) {
              showAlert(e.message, 'error');
            }
          });
        });
      }
    } catch (e) {
      showAlert('获取工具链状态失败: ' + e.message, 'error');
    }
  }

  // Unified Aspire Hub Status & Actions
  async function loadHubStatus() {
    try {
      const res = await apiCall('hub_status');
      const badge = document.getElementById('hub-badge');
      const pendingBadge = document.getElementById('hub-pending-badge');
      const meta = document.getElementById('hub-meta');
      const btnDash = document.getElementById('btn-hub-dashboard');
      const btnCopyHubUrl = document.getElementById('btn-copy-hub-url');
      const btnStart = document.getElementById('btn-hub-start');
      const btnStop = document.getElementById('btn-hub-stop');
      const btnRestart = document.getElementById('btn-hub-restart');

      const kpiHub = document.getElementById('kpi-hub');
      if (res.running) {
        badge.className = 'aspire-badge ' + (res.dashboard_ready ? 'running' : 'starting');
        badge.textContent = res.dashboard_ready ? 'Hub 运行中 · 仪表盘就绪' : 'Hub 启动中...';
        if (kpiHub) kpiHub.textContent = res.dashboard_ready ? `运行中 (:${res.dashboard_port})` : '启动中...';
        pendingBadge.style.display = res.reload_pending ? 'inline-block' : 'none';
        btnRestart.className = res.reload_pending ? 'aspire-btn aspire-btn-primary' : 'aspire-btn aspire-btn-secondary';
        btnDash.href = res.dashboard_login_url;
        btnDash.style.display = 'inline-flex';
        if (btnCopyHubUrl) { btnCopyHubUrl.dataset.url = res.dashboard_login_url; btnCopyHubUrl.style.display = 'inline-flex'; }
        btnStart.style.display = 'none';
        btnStop.style.display = 'inline-flex';
      } else {
        badge.className = 'aspire-badge stopped';
        badge.textContent = 'Hub 已停止';
        if (kpiHub) kpiHub.textContent = '已停止';
        pendingBadge.style.display = 'none';
        btnRestart.className = 'aspire-btn aspire-btn-secondary';
        btnDash.style.display = 'none';
        if (btnCopyHubUrl) btnCopyHubUrl.style.display = 'none';
        btnStart.style.display = 'inline-flex';
        btnStop.style.display = 'none';
      }
      meta.textContent = `已接入 ${res.project_count} 个项目 · 固定端口 ${res.dashboard_port} · 目录 ${res.hub_dir}` + (res.running ? ` · PID ${res.pid}${res.uptime ? ' · 运行时长 ' + res.uptime : ''}` : '');
    } catch (e) {
      document.getElementById('hub-meta').textContent = '获取 Hub 状态失败: ' + e.message;
    }
  }

  document.getElementById('btn-copy-hub-url')?.addEventListener('click', async (e) => {
    const u = e.currentTarget.dataset.url || '';
    if (!u) return;
    try {
      await copyText(u);
      showAlert('已复制统一 Aspire 仪表盘免密直达链接', 'success');
    } catch { showAlert('复制失败，请手动复制', 'info'); }
  });

  document.getElementById('btn-hub-start').addEventListener('click', (e) => {
    withBusy(e.currentTarget, '启动中...', async () => {
      try {
        showAlert('正在同步 apphost.cs 并启动统一 Aspire Hub...', 'info');
        await apiCall('hub_start');
        showAlert('统一 Aspire Hub 已启动，等待仪表盘就绪...', 'success');
        loadHubStatus();
        setTimeout(loadHubStatus, 4000);
      } catch (err) {
        showAlert('启动 Hub 失败: ' + err.message, 'error');
        if (err.log) openLogModal('Hub 启动失败日志', err.log);
      }
    });
  });

  document.getElementById('btn-hub-stop').addEventListener('click', (e) => {
    withBusy(e.currentTarget, '停止中...', async () => {
      try {
        showAlert('正在停止统一 Aspire Hub...', 'info');
        await apiCall('hub_stop');
        showAlert('统一 Aspire Hub 已停止', 'success');
        loadHubStatus();
        loadProjects();
      } catch (err) {
        showAlert('停止 Hub 失败: ' + err.message, 'error');
      }
    });
  });

  document.getElementById('btn-hub-restart').addEventListener('click', (e) => {
    withBusy(e.currentTarget, '重载中...', async () => {
      try {
        showAlert('正在重新生成 apphost.cs 并重载统一 Hub...', 'info');
        await apiCall('hub_restart');
        showAlert('统一 Aspire Hub 已重载', 'success');
        loadHubStatus();
        loadProjects();
        setTimeout(() => { loadHubStatus(); loadProjects(); }, 4000);
      } catch (err) {
        showAlert('重载 Hub 失败: ' + err.message, 'error');
        if (err.log) openLogModal('Hub 重载日志', err.log);
      }
    });
  });

  document.getElementById('btn-reset-project-filters')?.addEventListener('click', () => {
    activeProjectFilter = 'all';
    activeTagFilter = '';
    const s = document.getElementById('projects-search');
    if (s) s.value = '';
    document.querySelectorAll('#projects-filter-pills button[data-filter]').forEach((b) => {
      b.classList.toggle('active', b.dataset.filter === 'all');
    });
    renderProjects(cachedProjects);
  });

  document.getElementById('btn-hub-inspect').addEventListener('click', async () => {
    try {
      const res = await apiCall('hub_inspect');
      const combined = `// === ${res.apphost_path} ===\n${res.apphost_cs}\n\n// === apphost.run.json ===\n${res.apphost_run_json}`;
      openLogModal('统一 Hub 编排文件预览 (apphost.cs & apphost.run.json)', combined);
    } catch (e) {
      showAlert('读取 Hub 编排文件失败: ' + e.message, 'error');
    }
  });

  document.getElementById('btn-hub-custom').addEventListener('click', async () => {
    try {
      const res = await apiCall('hub_inspect');
      editingFileCtx = { id: 'hub', name: 'Unified Hub', kind: 'hub-custom' };
      document.getElementById('file-editor-title').textContent = '编辑自定义 C# 片段 (apphost.custom.cs)';
      document.getElementById('file-editor-path').textContent = '将在每次同步 apphost.cs 时自动内联到 builder.Build().Run(); 之前（不会被覆盖）';
      document.getElementById('file-editor-content').value = res.apphost_custom_cs || '';
      updateFileEditorStats();
      const valBtn = document.getElementById('btn-validate-compose-file');
      if (valBtn) valBtn.style.display = 'none';
      const fmtBtn = document.getElementById('btn-format-json-file');
      if (fmtBtn) fmtBtn.style.display = 'none';
      const kindSel = document.getElementById('file-editor-kind-select');
      if (kindSel) kindSel.style.display = 'none';
      const dfRow = document.getElementById('file-editor-dockerfile-presets');
      if (dfRow) dfRow.style.display = 'none';
      const csRow = document.getElementById('file-editor-csharp-presets');
      if (csRow) csRow.style.display = 'flex';
      document.getElementById('aspire-file-editor-modal').style.display = 'flex';
    } catch (e) {
      showAlert('读取自定义片段失败: ' + e.message, 'error');
    }
  });

  document.getElementById('btn-hub-logs').addEventListener('click', async () => {
    try {
      const lines = parseInt(document.getElementById('modal-log-lines')?.value || '200', 10) || 200;
      const res = await apiCall('hub_logs', { lines });
      openLogModal('统一 Aspire Hub 运行日志', res.log, async (n = 200) => {
        const r = await apiCall('hub_logs', { lines: n });
        return r.log;
      });
    } catch (e) {
      showAlert('读取 Hub 日志失败: ' + e.message, 'error');
    }
  });

  // Toggle Advanced Options fields based on selected template's category (hub / docker-image / docker-compose / standalone)
  let localImagesLoaded = false;
  const newTemplateSelect = document.getElementById('new-template');
  function syncNewTemplateMode() {
    const opt = newTemplateSelect.options[newTemplateSelect.selectedIndex];
    const mode = opt ? (opt.dataset.mode || 'hub') : 'hub';
    const isDockerImg = mode === 'docker-image';
    const isCompose = mode === 'docker-compose';
    const isStandalone = mode === 'standalone';
    document.getElementById('new-docker-image-wrap').style.display = isDockerImg ? 'block' : 'none';
    document.getElementById('new-compose-yaml-wrap').style.display = isCompose ? 'block' : 'none';
    document.getElementById('new-docker-advanced-wrap').style.display = isDockerImg ? 'block' : 'none';
    document.getElementById('new-code-advanced-wrap').style.display = (isDockerImg || isCompose) ? 'none' : 'block';
    document.getElementById('new-fixed-token-wrap').style.display = isStandalone ? 'block' : 'none';
    const tplRepoWrap = document.getElementById('new-template-repo-wrap');
    if (tplRepoWrap) tplRepoWrap.style.display = isStandalone ? 'grid' : 'none';
    document.getElementById('new-explicit-start-wrap').style.display = (isStandalone || isCompose) ? 'none' : 'block';
    const nameInput = document.getElementById('new-name');
    const nameLabel = document.getElementById('new-name-label');
    const imgInput = document.getElementById('new-docker-image');
    const compInput = document.getElementById('new-compose-yaml');
    nameInput.required = !isDockerImg;
    imgInput.required = isDockerImg;
    compInput.required = isCompose;
    nameLabel.textContent = isDockerImg ? '显示名称 (可选，留空自动取镜像名)' : '项目名称 *';
    nameInput.placeholder = isDockerImg ? '留空自动从镜像名推导，如 redis' : (isCompose ? '例如 my-compose-stack' : 'MyResearchApi');
    if (isDockerImg && !localImagesLoaded) {
      loadLocalDockerImages();
    }
  }
  async function loadLocalDockerImages() {
    try {
      const res = await apiCall('list_local_images');
      const imgs = res.images || [];
      localImagesLoaded = true;
      const sel = document.getElementById('local-docker-image-select');
      if (!sel) return;
      sel.innerHTML =
        '<option value="">-- 选择 Unraid 本地镜像自动填入 (' + imgs.length + ' 个可用) --</option>' +
        imgs.map((x) => `<option value="${escapeHtml(x.ref)}">${escapeHtml(x.ref)} (${escapeHtml(x.size)})</option>`).join('');
    } catch {
      // ignore
    }
  }
  document.getElementById('btn-refresh-local-images').addEventListener('click', loadLocalDockerImages);
  function deriveNameFromImageRef(ref) {
    const noTag = String(ref || '').split('@')[0].split(':')[0];
    const base = noTag.split('/').pop() || '';
    return base.replace(/[^a-zA-Z0-9._-]+/g, '-').replace(/^-+|-+$/g, '');
  }
  document.getElementById('local-docker-image-select').addEventListener('change', (e) => {
    const ref = e.target.value;
    if (!ref) return;
    document.getElementById('new-docker-image').value = ref;
    document.getElementById('new-docker-preset-env').value = '';
    const nameEl = document.getElementById('new-name');
    if (nameEl && !nameEl.value.trim()) {
      nameEl.value = deriveNameFromImageRef(ref);
    }
  });
  document.getElementById('new-docker-image')?.addEventListener('blur', (e) => {
    const ref = (e.target.value || '').trim();
    const nameEl = document.getElementById('new-name');
    if (ref && nameEl && !nameEl.value.trim()) {
      nameEl.value = deriveNameFromImageRef(ref);
    }
  });

  // One-click Docker Compose YAML starter presets
  const COMPOSE_PRESETS = {
    'web-redis': {
      name: 'web-redis-stack',
      yaml: `services:\n  web:\n    image: nginx:alpine\n    ports:\n      - "8080:80"\n    volumes:\n      - \${APP_DATA_DIR}/html:/usr/share/nginx/html\n    depends_on:\n      - redis\n    restart: unless-stopped\n\n  redis:\n    image: redis:7-alpine\n    volumes:\n      - \${APP_DATA_DIR}/redis:/data\n    restart: unless-stopped`,
    },
    'web-pg': {
      name: 'pg18-pgadmin-stack',
      yaml: `services:\n  postgres:\n    image: postgres:18.6\n    environment:\n      POSTGRES_USER: postgres\n      POSTGRES_PASSWORD: aspire-unraid\n    ports:\n      - "5432:5432"\n    volumes:\n      - \${APP_DATA_DIR}/pgdata:/var/lib/postgresql/data\n    restart: unless-stopped\n\n  pgadmin:\n    image: dpage/pgadmin4:9.19\n    environment:\n      PGADMIN_DEFAULT_EMAIL: admin@local.dev\n      PGADMIN_DEFAULT_PASSWORD: aspire-unraid\n    ports:\n      - "5050:80"\n    volumes:\n      - \${APP_DATA_DIR}/pgadmin:/var/lib/pgadmin\n    depends_on:\n      - postgres\n    restart: unless-stopped`,
    },
    'redis-insight': {
      name: 'redis8-insight-stack',
      yaml: `services:\n  redis:\n    image: redis:8.10\n    ports:\n      - "6379:6379"\n    volumes:\n      - \${APP_DATA_DIR}/redis:/data\n    restart: unless-stopped\n\n  redisinsight:\n    image: redis/redisinsight:3.8\n    ports:\n      - "5540:5540"\n    volumes:\n      - \${APP_DATA_DIR}/redisinsight:/data\n    depends_on:\n      - redis\n    restart: unless-stopped`,
    },
    'nginx-static': {
      name: 'nginx-site',
      yaml: `services:\n  nginx:\n    image: nginx:alpine\n    ports:\n      - "8085:80"\n    volumes:\n      - \${APP_DATA_DIR}/html:/usr/share/nginx/html:ro\n    restart: unless-stopped`,
    },
    'ollama-webui': {
      name: 'ollama-webui-stack',
      yaml: `services:\n  ollama:\n    image: ollama/ollama:latest\n    ports:\n      - "11434:11434"\n    volumes:\n      - \${APP_DATA_DIR}/ollama:/root/.ollama\n    restart: unless-stopped\n\n  open-webui:\n    image: ghcr.io/open-webui/open-webui:main\n    ports:\n      - "3000:8080"\n    environment:\n      OLLAMA_BASE_URL: http://ollama:11434\n    volumes:\n      - \${APP_DATA_DIR}/openwebui:/app/backend/data\n    depends_on:\n      - ollama\n    restart: unless-stopped`,
    },
    'minio-redis': {
      name: 'minio-redis-stack',
      yaml: `services:\n  minio:\n    image: minio/minio:latest\n    command: server /data --console-address ":9001"\n    ports:\n      - "9000:9000"\n      - "9001:9001"\n    environment:\n      MINIO_ROOT_USER: admin\n      MINIO_ROOT_PASSWORD: aspire-unraid-minio\n    volumes:\n      - \${APP_DATA_DIR}/minio:/data\n    restart: unless-stopped\n\n  redis:\n    image: redis:7-alpine\n    ports:\n      - "6379:6379"\n    volumes:\n      - \${APP_DATA_DIR}/redis:/data\n    restart: unless-stopped`,
    },
  };
  document.querySelectorAll('.btn-compose-preset').forEach((btn) => {
    btn.addEventListener('click', () => {
      const p = COMPOSE_PRESETS[btn.dataset.preset];
      if (!p) return;
      document.getElementById('new-compose-yaml').value = p.yaml;
      const nameEl = document.getElementById('new-name');
      if (!nameEl.value.trim()) nameEl.value = p.name;
      showAlert(`已填入「${btn.textContent}」Compose 模板，可按需修改端口后直接创建。`, 'info');
    });
  });
  newTemplateSelect.addEventListener('change', syncNewTemplateMode);
  syncNewTemplateMode();

  // One-click popular Docker image presets
  const DOCKER_PRESETS = {
    redis: { name: 'redis', image: 'redis:8.10', ports: '6379:6379/tcp', volumes: '/data', persistent: true, env: {} },
    postgres: { name: 'postgres', image: 'postgres:18.6', ports: '5432:5432/tcp', volumes: '/var/lib/postgresql/data', persistent: true, env: { POSTGRES_PASSWORD: 'aspire-unraid', POSTGRES_USER: 'postgres' } },
    mysql: { name: 'mysql', image: 'mysql:8.4', ports: '3306:3306/tcp', volumes: '/var/lib/mysql', persistent: true, env: { MYSQL_ROOT_PASSWORD: 'aspire-unraid' } },
    mongodb: { name: 'mongodb', image: 'mongo:9.0', ports: '27017:27017/tcp', volumes: '/data/db', persistent: true, env: { MONGO_INITDB_ROOT_USERNAME: 'root', MONGO_INITDB_ROOT_PASSWORD: 'aspire-unraid' } },
    minio: { name: 'minio', image: 'minio/minio:latest', ports: '9000:9000/http, 9001:9001/http', volumes: '/data', persistent: true, env: { MINIO_ROOT_USER: 'admin', MINIO_ROOT_PASSWORD: 'aspire-unraid-minio' } },
    qdrant: { name: 'qdrant', image: 'qdrant/qdrant:v1.20.0', ports: '6333:6333/http, 6334:6334/tcp', volumes: '/qdrant/storage', persistent: true, env: {} },
    ollama: { name: 'ollama', image: 'ollama/ollama:latest', ports: '11434:11434/http', volumes: '/root/.ollama', persistent: true, env: {} },
    rabbitmq: { name: 'rabbitmq', image: 'rabbitmq:4.4-management-alpine', ports: '5672:5672/tcp, 15672:15672/http', volumes: '/var/lib/rabbitmq', persistent: true, env: { RABBITMQ_DEFAULT_USER: 'admin', RABBITMQ_DEFAULT_PASS: 'aspire-unraid' } },
    seq: { name: 'seq', image: 'datalust/seq:latest', ports: '5341:80/http', volumes: '/data', persistent: true, env: { ACCEPT_EULA: 'Y' } },
    nginx: { name: 'nginx', image: 'nginx:alpine', ports: '8080:80/http', volumes: '/usr/share/nginx/html', persistent: false, env: {} },
    adminer: { name: 'adminer', image: 'adminer:latest', ports: '8088:8080/http', volumes: '', persistent: false, env: {} },
    openwebui: { name: 'open-webui', image: 'ghcr.io/open-webui/open-webui:main', ports: '3000:8080/http', volumes: '/app/backend/data', persistent: true, env: {} },
  };
  document.querySelectorAll('.btn-docker-preset').forEach((btn) => {
    btn.addEventListener('click', () => {
      const p = DOCKER_PRESETS[btn.dataset.preset];
      if (!p) return;
      const form = document.getElementById('form-new');
      document.getElementById('new-docker-image').value = p.image;
      document.getElementById('new-name').value = p.name;
      form.querySelector('input[name="ports"]').value = p.ports;
      form.querySelector('input[name="volumes"]').value = p.volumes;
      form.querySelector('input[name="docker_persistent"]').checked = !!p.persistent;
      document.getElementById('new-docker-preset-env').value = Object.keys(p.env).length ? JSON.stringify(p.env) : '';
      showAlert(`已填入「${btn.textContent}」预设配置${Object.keys(p.env).length ? '（含默认环境变量）' : ''}，直接点击「创建项目」即可。`, 'info');
    });
  });
  document.getElementById('new-docker-image').addEventListener('input', () => {
    document.getElementById('new-docker-preset-env').value = '';
  });

  // Live search, type filter pills, sorting, compact view & dynamic custom tag filter
  let activeProjectFilter = 'all';
  let activeTagFilter = '';
  let activeSortMode = localStorage.getItem('aspire_sort_mode') || 'default';
  let compactView = localStorage.getItem('aspire_compact_view') === '1';
  const searchInput = document.getElementById('projects-search');
  const sortSelect = document.getElementById('projects-sort');
  const compactBtn = document.getElementById('btn-toggle-compact');
  function applyCompactView() {
    if (appEl) appEl.classList.toggle('aspire-compact', compactView);
    if (compactBtn) compactBtn.textContent = compactView ? '详细视图' : '紧凑视图';
  }
  applyCompactView();
  if (sortSelect) {
    sortSelect.value = activeSortMode;
    sortSelect.addEventListener('change', () => {
      activeSortMode = sortSelect.value || 'default';
      localStorage.setItem('aspire_sort_mode', activeSortMode);
      renderProjects(cachedProjects);
    });
  }
  if (compactBtn) {
    compactBtn.addEventListener('click', () => {
      compactView = !compactView;
      localStorage.setItem('aspire_compact_view', compactView ? '1' : '0');
      applyCompactView();
    });
  }
  if (searchInput) {
    searchInput.addEventListener('input', () => renderProjects(cachedProjects));
  }
  document.querySelectorAll('#projects-filter-pills button').forEach((btn) => {
    btn.addEventListener('click', () => {
      document.querySelectorAll('#projects-filter-pills button').forEach((b) => b.classList.remove('active'));
      btn.classList.add('active');
      activeProjectFilter = btn.dataset.filter || 'all';
      renderProjects(cachedProjects);
    });
  });

  // Load Projects List (fast initial load without blocking on docker stats, then async stats patch)
  async function loadDockerStatsAsync() {
    const hasDocker = cachedProjects.some((p) => ['docker-dockerfile', 'docker-image', 'docker-compose'].includes(p.project_type || ''));
    if (!hasDocker) return;
    try {
      const res = await apiCall('docker_stats');
      const map = res.stats || {};
      cachedProjects.forEach((p) => {
        if (map[p.id]) p.docker_stat = map[p.id];
      });
      document.querySelectorAll('.aspire-project-item[data-id]').forEach((item) => {
        const st = map[item.dataset.id];
        const el = item.querySelector('.project-docker-stat');
        if (el && st) {
          el.textContent = '资源: ' + st;
          el.style.display = 'inline';
        }
      });
    } catch {
      // ignore background stats failure
    }
  }

  async function loadDiskUsageAsync() {
    if (cachedProjects.length === 0) return;
    try {
      const res = await apiCall('project_disk_usage');
      const map = res.sizes || {};
      document.querySelectorAll('.aspire-project-item[data-id]').forEach((item) => {
        const sz = map[item.dataset.id];
        const el = item.querySelector('.project-data-size');
        if (el && sz) {
          el.textContent = ` · 数据占用: ${sz}`;
          el.style.display = 'inline';
        }
      });
    } catch {}
  }

  async function loadProjects() {
    try {
      const res = await apiCall('list_projects', { skip_stats: true });
      cachedProjects = res.projects || [];
      renderProjects(cachedProjects);
      loadDockerStatsAsync();
      loadDiskUsageAsync();
    } catch (e) {
      showAlert('加载项目列表失败: ' + e.message, 'error');
    }
  }

  function updateBatchBar() {
    const bar = document.getElementById('batch-action-bar');
    const cnt = document.getElementById('batch-selected-count');
    if (cnt) cnt.textContent = String(selectedProjectIds.size);
    if (bar) bar.style.display = selectedProjectIds.size > 0 ? 'flex' : 'none';
  }

  async function batchProjectAction(command) {
    const ids = Array.from(selectedProjectIds);
    if (ids.length === 0) return;
    const label = command === 'start' ? '批量启动' : '批量停止';
    if (!(await showConfirmModal(label, `确认对已选择的 ${ids.length} 个项目执行「${label}」吗？`, `确认${label}`))) return;
    try {
      showAlert(`正在${label} ${ids.length} 个项目...`, 'info');
      const res = await apiCall('batch_project_action', { ids: ids.join(','), command });
      const failed = (res.results || []).filter((r) => !r.ok);
      if (failed.length === 0) {
        showAlert(`${label}完成：${res.succeeded}/${res.total} 个成功`, 'success');
        selectedProjectIds.clear();
      } else {
        showAlert(`${label}完成：成功 ${res.succeeded}/${res.total}，失败：${failed.map((f) => f.name).join('、')}`, 'error');
        failed.forEach((f) => selectedProjectIds.delete(f.id));
      }
      updateBatchBar();
      loadProjects();
      loadHubStatus();
    } catch (e) {
      showAlert(`${label}失败: ` + e.message, 'error');
    }
  }

  function renderProjects(allList) {
    // Drop selections for projects that no longer exist
    const validIds = new Set(allList.map((p) => p.id));
    for (const sid of Array.from(selectedProjectIds)) {
      if (!validIds.has(sid)) selectedProjectIds.delete(sid);
    }
    // Update live counts on filter pills
    const pillLabels = { all: '全部', dotnet: '.NET', docker: 'Docker', git: 'Git', pinned: '已置顶', running: '运行中', stopped: '已停/异常' };
    const pillCounts = { all: allList.length, dotnet: 0, docker: 0, git: 0, pinned: 0, running: 0, stopped: 0 };
    allList.forEach((p) => {
      const pt = p.project_type || '';
      if (pt.startsWith('dotnet-') || pt.startsWith('aspire-')) pillCounts.dotnet++;
      if (['docker-dockerfile', 'docker-image', 'docker-compose'].includes(pt)) pillCounts.docker++;
      if (p.git_branch || p.repo_url) pillCounts.git++;
      if (p.pinned) pillCounts.pinned++;
      const isRun = (p.mode || 'standalone') === 'hub' ? p.hub_state === 'Running' : !!p.running;
      const isUnhealthy = (p.hub_health || '').toLowerCase() === 'unhealthy';
      if (isRun) pillCounts.running++;
      if (!isRun || isUnhealthy) pillCounts.stopped++;
    });
    document.querySelectorAll('#projects-filter-pills button[data-filter]').forEach((btn) => {
      const f = btn.dataset.filter;
      if (pillLabels[f]) {
        btn.textContent = `${pillLabels[f]} (${pillCounts[f] || 0})`;
      }
    });

    // Render dynamic custom tag filter bar
    const tagBar = document.getElementById('projects-tag-bar');
    if (tagBar) {
      const tagSet = new Set();
      allList.forEach((p) => (p.tags || []).forEach((t) => tagSet.add(t)));
      const tagsArr = Array.from(tagSet);
      if (activeTagFilter && !tagSet.has(activeTagFilter)) activeTagFilter = '';
      if (tagsArr.length === 0) {
        tagBar.style.display = 'none';
        tagBar.innerHTML = '';
      } else {
        tagBar.style.display = 'flex';
        tagBar.innerHTML =
          `<span class="aspire-muted">标签筛选：</span>` +
          `<button type="button" class="aspire-btn aspire-btn-sm ${activeTagFilter === '' ? 'aspire-btn-primary' : ''} btn-tag-filter" data-tag="">全部</button>` +
          tagsArr.map((t) => `<button type="button" class="aspire-btn aspire-btn-sm ${activeTagFilter === t ? 'aspire-btn-primary' : ''} btn-tag-filter" data-tag="${escapeHtml(t)}">#${escapeHtml(t)}</button>`).join('');
        tagBar.querySelectorAll('.btn-tag-filter').forEach((b) => {
          b.addEventListener('click', () => {
            activeTagFilter = b.dataset.tag || '';
            renderProjects(cachedProjects);
          });
        });
      }
    }

    const q = (document.getElementById('projects-search')?.value || '').trim().toLowerCase();
    const resetFilterBtn = document.getElementById('btn-reset-project-filters');
    if (resetFilterBtn) {
      resetFilterBtn.style.display = (activeProjectFilter !== 'all' || activeTagFilter !== '' || q !== '') ? 'inline-flex' : 'none';
    }
    const list = allList.filter((p) => {
      if (activeTagFilter && !(p.tags || []).includes(activeTagFilter)) return false;
      if (activeProjectFilter === 'docker') {
        if (!['docker-dockerfile', 'docker-image', 'docker-compose'].includes(p.project_type || '')) return false;
      } else if (activeProjectFilter === 'dotnet') {
        const pt = p.project_type || '';
        if (!pt.startsWith('dotnet-') && !pt.startsWith('aspire-')) return false;
      } else if (activeProjectFilter === 'git') {
        if (!p.git_branch && !p.repo_url) return false;
      } else if (activeProjectFilter === 'pinned') {
        if (!p.pinned) return false;
      } else if (activeProjectFilter === 'running') {
        const isRun = (p.mode || 'standalone') === 'hub' ? p.hub_state === 'Running' : !!p.running;
        if (!isRun) return false;
      } else if (activeProjectFilter === 'stopped') {
        const isRun = (p.mode || 'standalone') === 'hub' ? p.hub_state === 'Running' : !!p.running;
        const isUnhealthy = (p.hub_health || '').toLowerCase() === 'unhealthy';
        if (isRun && !isUnhealthy) return false;
      }
      if (!q) return true;
      const portTokens = [
        p.dashboard_port,
        ...(p.docker_ports || []).flatMap((dp) => [dp.host, dp.container]),
        ...(p.hub_urls || []),
        ...(p.compose_urls || []),
      ].join(' ');
      return [p.name, p.notes, (p.tags || []).join(' '), portTokens, p.project_type, p.project_type_label, p.git_branch, p.path, p.docker_image, p.docker_tag].some((v) =>
        String(v || '').toLowerCase().includes(q)
      );
    });

    visibleProjectIds = list.map((p) => p.id);

    const allHub = allList.filter((p) => (p.mode || 'standalone') === 'hub');
    const allStandalone = allList.filter((p) => (p.mode || 'standalone') !== 'hub');
    const hubRunCount = allHub.filter((p) => p.hub_state === 'Running').length;
    const standaloneRunCount = allStandalone.filter((p) => !!p.running).length;
    const unhealthyCount = allHub.filter((p) => (p.hub_health || '').toLowerCase() === 'unhealthy').length;
    const kpiProj = document.getElementById('kpi-projects');
    if (kpiProj) {
      kpiProj.textContent = `一类 ${hubRunCount}/${allHub.length} · 二类 ${standaloneRunCount}/${allStandalone.length}` + (unhealthyCount > 0 ? ` · ⚠ ${unhealthyCount} 异常` : '');
    }

    const sortProjects = (arr) =>
      arr.slice().sort((a, b) => {
        const pinDiff = (b.pinned ? 1 : 0) - (a.pinned ? 1 : 0);
        if (pinDiff !== 0) return pinDiff;
        if (activeSortMode === 'name') {
          return String(a.name || '').localeCompare(String(b.name || ''));
        }
        if (activeSortMode === 'running') {
          const ar = (a.mode || 'standalone') === 'hub' ? (a.hub_state === 'Running' ? 1 : 0) : (a.running ? 1 : 0);
          const br = (b.mode || 'standalone') === 'hub' ? (b.hub_state === 'Running' ? 1 : 0) : (b.running ? 1 : 0);
          return br - ar || String(a.name || '').localeCompare(String(b.name || ''));
        }
        if (activeSortMode === 'newest') {
          return String(b.created_at || '').localeCompare(String(a.created_at || ''));
        }
        return 0;
      });
    const hubList = sortProjects(list.filter((p) => (p.mode || 'standalone') === 'hub'));
    const standaloneList = sortProjects(list.filter((p) => (p.mode || 'standalone') !== 'hub'));
    const runningStandalone = standaloneList.filter((p) => p.running).length;

    const isFiltered = !!(q || activeTagFilter || activeProjectFilter !== 'all');
    document.getElementById('hub-projects-summary').textContent = isFiltered
      ? `匹配 ${hubList.length} / 共 ${allHub.length} 个`
      : `共 ${hubList.length} 个项目`;
    document.getElementById('standalone-projects-summary').textContent = isFiltered
      ? `匹配 ${standaloneList.length} / 共 ${allStandalone.length} 个 · 运行中 ${runningStandalone} 个`
      : `共 ${standaloneList.length} 个聚合项目 · 运行中 ${runningStandalone} 个`;

    const hubContainer = document.getElementById('hub-projects-list');
    const standaloneContainer = document.getElementById('standalone-projects-list');

    // Render Category 1: Unified Hub small projects
    if (hubList.length === 0) {
      hubContainer.innerHTML = (q || activeTagFilter || activeProjectFilter !== 'all')
        ? `<div class="aspire-empty"><div>未匹配到符合当前筛选条件的 Hub 项目。</div><div style="margin-top:10px;"><button type="button" class="aspire-btn aspire-btn-sm btn-empty-reset-filter">重置筛选条件</button></div></div>`
        : `<div class="aspire-empty"><div>暂无接入 Hub 的独立小项目或容器。</div><div style="margin-top:10px;display:flex;gap:8px;justify-content:center;flex-wrap:wrap;"><button type="button" class="aspire-btn aspire-btn-primary aspire-btn-sm btn-empty-go-create">新建 / 克隆项目</button><button type="button" class="aspire-btn aspire-btn-secondary aspire-btn-sm btn-empty-scan">扫描已有目录</button></div></div>`;
      hubContainer.querySelector('.btn-empty-reset-filter')?.addEventListener('click', () => {
        if (searchInput) searchInput.value = '';
        activeTagFilter = '';
        activeProjectFilter = 'all';
        document.querySelectorAll('#projects-filter-pills button').forEach((b) => b.classList.toggle('active', b.dataset.filter === 'all'));
        renderProjects(cachedProjects);
      });
      hubContainer.querySelector('.btn-empty-go-create')?.addEventListener('click', () => document.querySelector('.aspire-tab[data-tab="create"]')?.click());
      hubContainer.querySelector('.btn-empty-scan')?.addEventListener('click', () => document.getElementById('btn-scan-projects-dir')?.click());
    } else {
      hubContainer.innerHTML = hubList
        .map((p) => {
          const isDockerImg = p.project_type === 'docker-image';
          const isDockerfile = p.project_type === 'docker-dockerfile';
          const isDockerHub = isDockerImg || isDockerfile;
          const dirtyBadge = p.git_dirty > 0 ? ` · <button type="button" class="btn-git-status" style="background:none;border:none;padding:0;color:#eab308;cursor:pointer;text-decoration:underline;" title="点击查看未提交改动或一键 git stash">${p.git_dirty} 处未提交</button>` : '';
          const gitInfo = p.git_branch ? `Git: ${escapeHtml(p.git_branch)}${p.git_commit ? ' @ ' + escapeHtml(p.git_commit) : ''}${dirtyBadge}` : (isDockerImg ? '容器镜像托管' : '无 Git 信息');
          const envCount = Object.keys(p.env_vars || {}).length;
          const entryFile = isDockerImg
            ? `${p.docker_image || ''}:${p.docker_tag || 'latest'}`
            : (isDockerfile ? (p.dockerfile || (p.path + '/Dockerfile')) : (p.csproj || p.path));
          const state = p.hub_state || '';
          const isResRunning = state === 'Running';
          const stateBadgeClass = isResRunning ? 'running' : (state === 'Starting' ? 'starting' : 'stopped');
          const stateLabel = state || (p.hub_running ? '待重载同步' : 'Hub 未运行');
          const healthBadge = p.hub_health
            ? `<span class="aspire-badge ${p.hub_health === 'Healthy' ? 'running' : (p.hub_health === 'Unhealthy' ? 'unhealthy' : 'starting')}">${escapeHtml(p.hub_health)}</span>`
            : '';
          const exitCodeBadge = (p.hub_exit_code !== null && p.hub_exit_code !== undefined && Number(p.hub_exit_code) !== 0)
            ? `<span class="aspire-badge unhealthy">Exit ${escapeHtml(p.hub_exit_code)}</span>`
            : '';
          const urlLinks = (p.hub_urls || [])
            .map((u) => `<a href="${escapeHtml(u)}" target="_blank" rel="noopener" class="aspire-btn aspire-btn-success aspire-btn-sm">${escapeHtml(u.replace(/^https?:\/\//, ''))} ↗</a>`)
            .join(' ');
          const portsSummary = (p.docker_ports || []).map((dp) => `${dp.host || '自动'}→${dp.container}/${dp.scheme || 'http'}`).join(', ');
          const volsCount = (p.docker_volumes || []).length;
          const buildBtnLabel = isDockerImg ? '拉取镜像' : (isDockerfile ? '重建镜像' : '重构');
          const canSwitchToDocker = !isDockerHub && !!p.dockerfile;
          const canSwitchToNative = isDockerfile && (!!p.native_project_type || !!p.csproj);
          const canSwitchToCompose = !!p.compose_file;
          const refNames = (p.hub_references || [])
            .map((rid) => allHub.find((x) => x.id === rid)?.name)
            .filter(Boolean);
          return `
            <div class="aspire-project-item${p.pinned ? ' pinned' : ''}" data-id="${escapeHtml(p.id)}">
              <div class="aspire-project-meta">
                <div class="aspire-project-title">
                  <input type="checkbox" class="chk-select-project" title="选择用于批量启动/停止" aria-label="选择项目 ${escapeHtml(p.name)}" style="margin-right:2px;" ${selectedProjectIds.has(p.id) ? 'checked' : ''}>
                  <button type="button" class="aspire-btn aspire-btn-sm btn-pin" title="${p.pinned ? '取消置顶' : '置顶该项目'}" style="padding:1px 6px;min-width:auto;color:${p.pinned ? '#fbbf24' : 'inherit'};">${p.pinned ? '★' : '☆'}</button>
                  <strong>${escapeHtml(p.name)}</strong>
                  ${p.project_type_label ? `<span class="aspire-badge ${isDockerHub ? 'docker' : 'stopped'}">${escapeHtml(p.project_type_label)}</span>` : ''}
                  <span class="aspire-badge ${stateBadgeClass}">${escapeHtml(stateLabel)}</span>
                  ${healthBadge}${exitCodeBadge}
                  <span class="aspire-badge hub">${p.explicit_start ? '按需启动' : '随 Hub 自启'}</span>
                  ${(p.tags || []).map((t) => `<span class="aspire-badge tag">#${escapeHtml(t)}</span>`).join('')}
                  ${isDockerHub && p.docker_persistent ? `<span class="aspire-badge running">常驻容器</span>` : ''}
                  <span class="aspire-muted project-docker-stat" style="${p.docker_stat ? '' : 'display:none;'}">${p.docker_stat ? '资源: ' + escapeHtml(p.docker_stat) : ''}</span>
                  ${p.hub_pid ? `<span class="aspire-muted">PID: ${p.hub_pid}</span>` : ''}
                </div>
                <div class="aspire-project-details">
                  ${p.path ? `<div>源码目录: <code>${escapeHtml(p.path)}</code></div>` : ''}
                  ${p.notes ? `<div style="color:#fbbf24;">备注: ${escapeHtml(p.notes)}</div>` : ''}
                  <div>数据目录 (<code>APP_DATA_DIR</code>): <code>${escapeHtml(p.data_dir || '')}</code><span class="aspire-muted project-data-size" style="display:none;"></span></div>
                  <div>${isDockerImg ? 'Docker 镜像' : (isDockerfile ? 'Dockerfile' : '入口项目')}: <code>${escapeHtml(entryFile)}</code>${isDockerHub && portsSummary ? ` · 端口: <code>${escapeHtml(portsSummary)}</code>` : ''}${isDockerHub && volsCount > 0 ? ` · 挂载卷: <b>${volsCount}</b>` : ''}${p.custom_command ? ` · 自定义命令: <code>${escapeHtml(p.custom_command)}</code>` : ''}${p.health_check_path ? ` · 健康检查: <code>${escapeHtml(p.health_check_path)}</code>` : ''}</div>
                  <div>${gitInfo} <span class="git-update-badge"></span> ${p.sdk_version ? '· SDK: ' + escapeHtml(p.sdk_version) : ''} ${envCount > 0 ? `· 环境变量: <b>${envCount}</b>` : ''} ${refNames.length > 0 ? `· 依赖: <code>${escapeHtml(refNames.join(', '))}</code>` : ''}</div>
                  ${urlLinks ? `<div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap;align-items:center;"><span>局域网访问:</span> ${urlLinks} <button type="button" class="aspire-btn aspire-btn-sm btn-proxy-snippet" data-upstream="${escapeHtml(p.hub_urls[0])}" title="生成 Nginx / Caddy 反向代理配置">反代配置</button></div>` : ''}
                </div>
              </div>
              <div class="aspire-project-actions-col">
                <div class="aspire-project-actions">
                  ${
                    p.hub_running && p.hub_resource_name && state
                      ? (isResRunning
                          ? `<button type="button" class="aspire-btn aspire-btn-danger btn-res-stop">停止</button>
                             <button type="button" class="aspire-btn btn-res-restart">重启</button>`
                          : `<button type="button" class="aspire-btn aspire-btn-primary btn-res-start">启动</button>`)
                        + `<button type="button" class="aspire-btn btn-res-logs">运行日志</button>`
                      : ''
                  }
                  <button type="button" class="aspire-btn btn-build">${buildBtnLabel}</button>
                  ${p.git_branch ? `<button type="button" class="aspire-btn btn-pull-rebuild">拉取并更新</button>` : ''}
                </div>
                <div class="aspire-project-actions">
                  ${isDockerHub ? `<button type="button" class="aspire-btn aspire-btn-sm btn-docker-cfg">容器配置</button>` : `<button type="button" class="aspire-btn aspire-btn-sm btn-hub-cmd">启动/健康</button>`}
                  ${allHub.length > 1 ? `<button type="button" class="aspire-btn aspire-btn-sm btn-hub-refs">依赖${refNames.length > 0 ? ` (${refNames.length})` : ''}</button>` : ''}
                  <button type="button" class="aspire-btn aspire-btn-sm btn-env">环境变量${envCount > 0 ? ` (${envCount})` : ''}</button>
                  ${p.git_branch ? `<button type="button" class="aspire-btn aspire-btn-sm btn-branch">分支</button>` : ''}
                  <details class="aspire-more-menu">
                    <summary>更多 ▾</summary>
                    <div class="aspire-more-panel">
                      ${isDockerImg ? `<button type="button" class="aspire-btn aspire-btn-sm btn-image-meta">镜像详情</button>` : ''}
                      ${isDockerHub && p.hub_resource_name ? `<button type="button" class="aspire-btn aspire-btn-sm btn-container-inspect">容器状态</button><button type="button" class="aspire-btn aspire-btn-sm btn-docker-shell">复制终端命令</button>` : ''}
                      ${isDockerfile && p.dockerfile ? `<button type="button" class="aspire-btn aspire-btn-sm btn-inspect-file" data-kind="dockerfile">编辑 Dockerfile</button>` : ''}
                      ${!isDockerHub && !p.dockerfile && p.path ? `<button type="button" class="aspire-btn aspire-btn-sm btn-gen-dockerfile">生成 Dockerfile</button>` : ''}
                      ${!isDockerHub && p.path ? `<button type="button" class="aspire-btn aspire-btn-sm btn-aspire-init">转为 Aspire 17</button>` : ''}
                      ${canSwitchToDocker ? `<button type="button" class="aspire-btn aspire-btn-sm btn-switch-rt" data-rt="docker">改用 Dockerfile</button>` : ''}
                      ${canSwitchToNative ? `<button type="button" class="aspire-btn aspire-btn-sm btn-switch-rt" data-rt="native">改用原生运行</button>` : ''}
                      ${canSwitchToCompose ? `<button type="button" class="aspire-btn aspire-btn-sm btn-switch-rt" data-rt="compose">改用 Compose</button>` : ''}
                      ${p.git_branch ? `<button type="button" class="aspire-btn aspire-btn-sm btn-git-log">Git 提交历史</button><button type="button" class="aspire-btn aspire-btn-sm btn-git-check">检查远端更新</button>` : ''}
                      <button type="button" class="aspire-btn aspire-btn-sm btn-toggle-explicit">${p.explicit_start ? '改为随 Hub 自启' : '设为按需启动'}</button>
                      ${!isDockerHub ? `<button type="button" class="aspire-btn aspire-btn-sm btn-toggle-proxy">${p.disable_proxy ? '切换为代理模式' : '切换为直绑模式'}</button>` : ''}
                      ${p.path ? `<button type="button" class="aspire-btn aspire-btn-sm btn-redetect">重新探测目录</button>` : ''}
                      ${p.path && (p.project_type || '').startsWith('dotnet-') ? `<button type="button" class="aspire-btn aspire-btn-sm btn-clean-build">清理 bin/obj 缓存</button>` : ''}
                      <button type="button" class="aspire-btn aspire-btn-sm btn-duplicate">克隆实例配置</button>
                      <button type="button" class="aspire-btn aspire-btn-sm btn-data-backup">数据目录备份</button>
                      ${p.path && ((p.project_type || '').startsWith('dotnet-') || (p.project_type || '').startsWith('aspire-')) ? `<button type="button" class="aspire-btn aspire-btn-sm btn-edit-appsettings">编辑 appsettings.json</button>` : ''}
                      <button type="button" class="aspire-btn aspire-btn-sm btn-copy-cli-cmd">复制终端调试命令</button>
                      <button type="button" class="aspire-btn aspire-btn-sm btn-export-proj-json">导出配置 (JSON)</button>
                      <button type="button" class="aspire-btn aspire-btn-sm btn-notes">属性 / 标签 / 备注</button>
                      <button type="button" class="aspire-btn aspire-btn-sm aspire-btn-danger btn-delete">移除项目</button>
                    </div>
                  </details>
                </div>
              </div>
            </div>
          `;
        })
        .join('');
    }

    // Render Category 2: Standalone self-contained AppHost solutions & Docker Compose stacks
    if (standaloneList.length === 0) {
      standaloneContainer.innerHTML = (q || activeTagFilter || activeProjectFilter !== 'all')
        ? '<div class="aspire-empty">未匹配到符合当前筛选条件的独立聚合项目。</div>'
        : `<div class="aspire-empty"><div>暂无独立聚合项目（自带 AppHost 的 Aspire 解决方案或 Docker Compose 栈）。</div><div style="margin-top:10px;"><button type="button" class="aspire-btn aspire-btn-secondary aspire-btn-sm btn-empty-go-create">前往新建 / 粘贴 Compose YAML</button></div></div>`;
      standaloneContainer.querySelector('.btn-empty-go-create')?.addEventListener('click', () => document.querySelector('.aspire-tab[data-tab="create"]')?.click());
    } else {
      standaloneContainer.innerHTML = standaloneList
        .map((p) => {
          const isCompose = p.project_type === 'docker-compose';
          const badgeClass = p.running ? (p.dashboard_ready ? 'running' : 'starting') : 'stopped';
          const badgeText = isCompose
            ? (p.running ? `运行中 (${p.compose_running_count || 0}/${p.compose_total_count || 0} 服务)` : '已停止')
            : (p.running ? (p.dashboard_ready ? '运行中 · 仪表盘就绪' : '启动中...') : '已停止');
          const dirtyBadge = p.git_dirty > 0 ? ` · <button type="button" class="btn-git-status" style="background:none;border:none;padding:0;color:#eab308;cursor:pointer;text-decoration:underline;" title="点击查看未提交改动或一键 git stash">${p.git_dirty} 处未提交</button>` : '';
          const gitInfo = p.git_branch ? `Git: ${escapeHtml(p.git_branch)}${p.git_commit ? ' @ ' + escapeHtml(p.git_commit) : ''}${dirtyBadge}` : '无 Git 信息';
          const envCount = Object.keys(p.env_vars || {}).length;
          const tokenBadge = p.fixed_token ? '独立固定密钥' : '全局固定密钥';
          const composeUrls = isCompose
            ? (p.compose_urls || [])
                .map((u) => `<a href="${escapeHtml(u)}" target="_blank" rel="noopener" class="aspire-btn aspire-btn-success aspire-btn-sm">${escapeHtml(u.replace(/^https?:\/\//, ''))} ↗</a>`)
                .join(' ')
            : '';
          const composeSvcBadges = isCompose && Array.isArray(p.compose_services) && p.compose_services.length
            ? p.compose_services
                .map((sv) => `<button type="button" class="aspire-badge ${sv.state === 'running' ? 'running' : 'stopped'} btn-compose-svc" data-svc="${escapeHtml(sv.name)}" data-state="${escapeHtml(sv.state)}" style="border:none;cursor:pointer;" title="点击查看日志或单独重启该服务">${escapeHtml(sv.name)}: ${escapeHtml(sv.state)}</button>`)
                .join(' ')
            : '';
          return `
            <div class="aspire-project-item${p.pinned ? ' pinned' : ''}" data-id="${escapeHtml(p.id)}">
              <div class="aspire-project-meta">
                <div class="aspire-project-title">
                  <input type="checkbox" class="chk-select-project" title="选择用于批量启动/停止" aria-label="选择项目 ${escapeHtml(p.name)}" style="margin-right:2px;" ${selectedProjectIds.has(p.id) ? 'checked' : ''}>
                  <button type="button" class="aspire-btn aspire-btn-sm btn-pin" title="${p.pinned ? '取消置顶' : '置顶该项目'}" style="padding:1px 6px;min-width:auto;color:${p.pinned ? '#fbbf24' : 'inherit'};">${p.pinned ? '★' : '☆'}</button>
                  <strong>${escapeHtml(p.name)}</strong>
                  ${p.project_type_label ? `<span class="aspire-badge ${isCompose ? 'docker' : 'stopped'}">${escapeHtml(p.project_type_label)}</span>` : ''}
                  <span class="aspire-badge ${badgeClass}">${badgeText}</span>
                  ${(p.tags || []).map((t) => `<span class="aspire-badge tag">#${escapeHtml(t)}</span>`).join('')}
                  <span class="aspire-muted project-docker-stat" style="${p.docker_stat ? '' : 'display:none;'}">${p.docker_stat ? '资源: ' + escapeHtml(p.docker_stat) : ''}</span>
                  ${!isCompose && p.running ? `<span class="aspire-muted">PID: ${p.pid}${p.uptime ? ' · 运行 ' + escapeHtml(p.uptime) : ''}</span>` : ''}
                </div>
                <div class="aspire-project-details">
                  <div>源码目录: <code>${escapeHtml(p.path)}</code></div>
                  ${p.notes ? `<div style="color:#fbbf24;">备注: ${escapeHtml(p.notes)}</div>` : ''}
                  <div>数据目录 (<code>APP_DATA_DIR</code>): <code>${escapeHtml(p.data_dir || '')}</code><span class="aspire-muted project-data-size" style="display:none;"></span></div>
                  ${
                    isCompose
                      ? `<div>Compose 文件: <code>${escapeHtml(p.compose_file || 'docker-compose.yml')}</code></div>`
                      : `<div>AppHost: <code>${escapeHtml(p.apphost || '(自动探测)')}</code> · 端口: <code>${p.dashboard_port}</code> · 密钥: <code>${tokenBadge}</code></div>`
                  }
                  <div>${gitInfo} <span class="git-update-badge"></span> ${p.sdk_version ? '· SDK: ' + escapeHtml(p.sdk_version) : ''} ${envCount > 0 ? `· 环境变量: <b>${envCount}</b>` : ''}</div>
                  ${composeSvcBadges ? `<div style="margin-top:5px;display:flex;gap:5px;flex-wrap:wrap;align-items:center;"><span>容器服务:</span> ${composeSvcBadges}</div>` : ''}
                  ${composeUrls ? `<div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap;align-items:center;"><span>局域网访问:</span> ${composeUrls} <button type="button" class="aspire-btn aspire-btn-sm btn-proxy-snippet" data-upstream="${escapeHtml(p.compose_urls[0])}" title="生成 Nginx / Caddy 反向代理配置">反代配置</button></div>` : ''}
                </div>
              </div>
              <div class="aspire-project-actions-col">
                <div class="aspire-project-actions">
                  ${
                    p.running
                      ? `${!isCompose ? `<a href="${escapeHtml(p.dashboard_login_url)}" target="_blank" rel="noopener" class="aspire-btn aspire-btn-success">打开独立仪表盘 ↗</a><button type="button" class="aspire-btn aspire-btn-secondary btn-copy-dash-url" data-url="${escapeHtml(p.dashboard_login_url)}" title="复制携带固定密钥的独立仪表盘直达链接">复制链接</button>` : ''}
                         <button type="button" class="aspire-btn aspire-btn-danger btn-stop">停止</button>`
                      : `<button type="button" class="aspire-btn aspire-btn-primary btn-start">启动</button>`
                  }
                  <button type="button" class="aspire-btn btn-build">${isCompose ? '重建更新' : '重构'}</button>
                  ${p.git_branch ? `<button type="button" class="aspire-btn btn-pull-rebuild">拉取并更新</button>` : ''}
                  <button type="button" class="aspire-btn btn-logs">日志</button>
                </div>
                <div class="aspire-project-actions">
                  ${isCompose && p.compose_file ? `<button type="button" class="aspire-btn aspire-btn-sm btn-inspect-file" data-kind="compose">编辑 Compose</button><button type="button" class="aspire-btn aspire-btn-sm btn-inspect-file" data-kind="dotenv">编辑 .env</button>` : ''}
                  ${!isCompose ? `<button type="button" class="aspire-btn aspire-btn-sm btn-edit-key">端口/密钥</button>` : ''}
                  <button type="button" class="aspire-btn aspire-btn-sm btn-env">环境变量${envCount > 0 ? ` (${envCount})` : ''}</button>
                  <button type="button" class="aspire-btn aspire-btn-sm btn-toggle-autostart">${p.auto_start ? '自启: 开' : '自启: 关'}</button>
                  <details class="aspire-more-menu">
                    <summary>更多 ▾</summary>
                    <div class="aspire-more-panel">
                      ${isCompose && p.compose_file ? `<button type="button" class="aspire-btn aspire-btn-sm btn-compose-pull">预拉最新镜像</button><button type="button" class="aspire-btn aspire-btn-sm btn-compose-validate-quick">校验 YAML 语法</button><button type="button" class="aspire-btn aspire-btn-sm btn-compose-shell">复制 Compose 命令</button>` : ''}
                      ${isCompose && p.dockerfile ? `<button type="button" class="aspire-btn aspire-btn-sm btn-switch-rt" data-rt="docker">改用 Dockerfile</button>` : ''}
                      ${!isCompose ? `<button type="button" class="aspire-btn aspire-btn-sm btn-aspire-secrets">Aspire 17 机密</button><button type="button" class="aspire-btn aspire-btn-sm btn-aspire-add">添加托管集成</button><button type="button" class="aspire-btn aspire-btn-sm btn-aspire-update">升级 Aspire 包</button><button type="button" class="aspire-btn aspire-btn-sm btn-aspire-publish">发布部署工件</button>` : ''}
                      ${p.git_branch ? `<button type="button" class="aspire-btn aspire-btn-sm btn-branch">切换 Git 分支</button><button type="button" class="aspire-btn aspire-btn-sm btn-git-log">Git 提交历史</button><button type="button" class="aspire-btn aspire-btn-sm btn-git-check">检查远端更新</button>` : ''}
                      ${p.path ? `<button type="button" class="aspire-btn aspire-btn-sm btn-redetect">重新探测目录</button>` : ''}
                      ${p.path && !isCompose ? `<button type="button" class="aspire-btn aspire-btn-sm btn-clean-build">清理 bin/obj 缓存</button>` : ''}
                      <button type="button" class="aspire-btn aspire-btn-sm btn-data-backup">数据目录备份</button>
                      ${p.path && ((p.project_type || '').startsWith('dotnet-') || (p.project_type || '').startsWith('aspire-')) ? `<button type="button" class="aspire-btn aspire-btn-sm btn-edit-appsettings">编辑 appsettings.json</button>` : ''}
                      <button type="button" class="aspire-btn aspire-btn-sm btn-copy-cli-cmd">复制终端调试命令</button>
                      <button type="button" class="aspire-btn aspire-btn-sm btn-export-proj-json">导出配置 (JSON)</button>
                      <button type="button" class="aspire-btn aspire-btn-sm btn-notes">属性 / 标签 / 备注</button>
                      <button type="button" class="aspire-btn aspire-btn-sm aspire-btn-danger btn-delete">移除项目</button>
                    </div>
                  </details>
                </div>
              </div>
            </div>
          `;
        })
        .join('');
    }

    // Bind actions across both containers
    [hubContainer, standaloneContainer].forEach((container) => {
      container.querySelectorAll('.aspire-project-item').forEach((item) => {
        const id = item.dataset.id;
        const proj = allList.find((x) => x.id === id);

        const bind = (sel, fn) => {
          const el = item.querySelector(sel);
          if (el) el.addEventListener('click', (ev) => {
            const menu = el.closest('.aspire-more-menu');
            if (menu) menu.open = false;
            fn(ev, el);
          });
        };

        const selectChk = item.querySelector('.chk-select-project');
        if (selectChk) {
          selectChk.addEventListener('change', () => {
            if (selectChk.checked) selectedProjectIds.add(id);
            else selectedProjectIds.delete(id);
            updateBatchBar();
          });
        }

        const runResCmd = (cmd, label, btn) =>
          withBusy(btn, label + '中...', async () => {
            try {
              showAlert(`正在对「${proj.name}」执行 ${label}...`, 'info');
              await apiCall('hub_resource_action', { resource: proj.hub_resource_name, command: cmd });
              showAlert(`「${proj.name}」${label}指令已发送`, 'success');
              loadProjects();
              setTimeout(loadProjects, 2000);
            } catch (e) {
              showAlert(`${label}失败: ` + e.message, 'error');
              if (e.log) openLogModal(`${proj.name} ${label}日志`, e.log);
            }
          });

        bind('.btn-res-start', (_, btn) => runResCmd('start', '启动', btn));
        bind('.btn-res-stop', (_, btn) => runResCmd('stop', '停止', btn));
        bind('.btn-res-restart', (_, btn) => runResCmd('restart', '重启', btn));

        bind('.btn-res-logs', async () => {
          try {
            const lines = parseInt(document.getElementById('modal-log-lines')?.value || '200', 10) || 200;
            const res = await apiCall('hub_resource_logs', { resource: proj.hub_resource_name, lines });
            openLogModal(`${proj.name} Aspire 运行日志`, res.log, async (n = 200) => {
              const r = await apiCall('hub_resource_logs', { resource: proj.hub_resource_name, lines: n });
              return r.log;
            });
          } catch (e) {
            showAlert('读取运行日志失败: ' + e.message, 'error');
          }
        });

        bind('.btn-pull-rebuild', (_, btn) =>
          withBusy(btn, '更新中...', async () => {
            try {
              showAlert(`正在拉取「${proj.name}」最新代码并重构重启...`, 'info');
              const res = await apiCall('pull_and_rebuild', { id });
              showAlert(`「${proj.name}」已更新至 ${res.branch} @ ${res.commit} 并${res.restarted ? '重新启动' : '构建完成'}！`, 'success');
              openLogModal(`${proj.name} 拉取并更新日志`, res.log);
              loadProjects();
            } catch (e) {
              showAlert('拉取并更新失败: ' + e.message, 'error');
              openLogModal(`${proj.name} 拉取并更新错误`, e.log || e.message);
              loadProjects();
            }
          })
        );

        bind('.btn-compose-validate-quick', async (btn) => {
          await withBusy(btn, '校验中...', async () => {
            try {
              const f = await apiCall('inspect_project_file', { id: proj.id, kind: 'compose' });
              const v = await apiCall('validate_compose_yaml', { id: proj.id, content: f.content || '' });
              showAlert(`「${proj.name}」docker-compose.yml 语法校验通过！`, 'success');
              if (v.log) openLogModal(`Compose YAML 校验通过 — ${proj.name}`, v.log);
            } catch (err) {
              showAlert('YAML 校验未通过: ' + err.message, 'error');
              if (err.data && err.data.log) openLogModal(`Compose YAML 错误 — ${proj.name}`, err.data.log);
            }
          });
        });
        bind('.btn-env', () => openEnvModal(proj));
        bind('.btn-copy-dash-url', async (btn) => {
          const u = btn.dataset.url || proj.dashboard_login_url || '';
          if (!u) return;
          try {
            await copyText(u);
            showAlert(`已复制 ${proj.name} 仪表盘直达链接`, 'success');
          } catch {
            showAlert('复制失败，请右键「打开独立仪表盘」复制链接', 'error');
          }
        });
        bind('.btn-edit-appsettings', () => openFileEditorModal(proj, 'appsettings'));
        bind('.btn-copy-cli-cmd', async () => {
          const envLoad = 'source /usr/local/emhttp/plugins/aspire-unraid/scripts/env.sh';
          let cmd = '';
          if ((proj.project_type || '') === 'docker-compose') {
            const cf = proj.compose_file ? ` -f "${proj.compose_file}"` : '';
            cmd = `cd "${proj.path || ''}" && docker compose${cf} ps && docker compose${cf} logs -f --tail=100`;
          } else if ((proj.mode || 'standalone') === 'hub') {
            const rName = proj.hub_resource || proj.name || '';
            cmd = proj.path
              ? `cd "${proj.path}" && ${envLoad} && aspire logs "${rName}" --tail 100 --follow`
              : `${envLoad} && aspire logs "${rName}" --tail 100 --follow`;
          } else {
            cmd = `cd "${proj.path || ''}" && ${envLoad} && aspire run`;
          }
          try {
            await copyText(cmd);
            showAlert('已复制 Unraid SSH 终端调试命令', 'success');
          } catch {
            openLogModal(`终端调试命令 — ${proj.name}`, cmd);
          }
        });
        bind('.btn-data-backup', () => openBackupModal(proj));
        bind('.btn-export-proj-json', () => {
          const clean = Object.assign({}, proj);
          delete clean.running; delete clean.pid; delete clean.hub_running; delete clean.hub_state;
          delete clean.hub_health; delete clean.hub_pid; delete clean.hub_urls; delete clean.docker_stat;
          delete clean.dashboard_ready; delete clean.effective_token; delete clean.dashboard_url; delete clean.dashboard_login_url;
          if (clean.fixed_token) clean.fixed_token = '***REDACTED***';
          if (clean.env_vars && typeof clean.env_vars === 'object') {
            const redEnv = {};
            Object.keys(clean.env_vars).forEach((k) => { redEnv[k] = '***REDACTED***'; });
            clean.env_vars = redEnv;
          }
          const payload = { ok: true, redacted: true, exported_at: new Date().toISOString(), projects: [clean] };
          const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json;charset=utf-8' });
          const url = URL.createObjectURL(blob);
          const a = document.createElement('a');
          a.href = url;
          a.download = `aspire-project-${String(proj.name || 'app').replace(/[^a-zA-Z0-9._-]+/g, '_')}.json`;
          document.body.appendChild(a);
          a.click();
          document.body.removeChild(a);
          URL.revokeObjectURL(url);
          showAlert(`已导出「${proj.name}」的脱敏项目配置 JSON（可在任意 Unraid 通过「导入恢复备份」还原）`, 'success');
        });
        bind('.btn-proxy-snippet', (_, btn) => openProxySnippetModal(proj.name, btn.dataset.upstream || proj.dashboard_url || ''));
        bind('.btn-pin', async () => {
          const nextPin = !proj.pinned;
          try {
            await apiCall('update_project', { id, pinned: nextPin });
            showAlert(`已${nextPin ? '置顶' : '取消置顶'}「${proj.name}」`, 'success');
            loadProjects();
          } catch (e) {
            showAlert('更新置顶状态失败: ' + e.message, 'error');
          }
        });
        bind('.btn-gen-dockerfile', (_, btn) =>
          withBusy(btn, '生成中...', async () => {
            try {
              const res = await apiCall('generate_dockerfile', { id });
              showAlert(`已为「${proj.name}」生成 Dockerfile（可立即编辑或点「改用 Dockerfile」容器化运行）`, 'success');
              await loadProjects();
              openFileEditorModal(Object.assign({}, proj, { dockerfile: res.path }), 'dockerfile');
            } catch (e) {
              showAlert('生成 Dockerfile 失败: ' + e.message, 'error');
            }
          })
        );
        bind('.btn-aspire-init', async (_, btn) => {
          const defaultLang = proj.project_type === 'go' ? 'go' : (proj.project_type === 'node' ? 'typescript' : (proj.project_type === 'python' ? 'python' : 'csharp'));
          if (!(await showConfirmModal('初始化为独立 Aspire 17 解决方案', `确认在「${proj.name}」目录中运行 aspire init --language ${defaultLang} 吗？初始化完成后将自动重新探测并转为二类独立 Aspire 项目。`, '确认初始化'))) return;
          await withBusy(btn, '初始化中...', async () => {
            try {
              await runAsyncTask('aspire_init', { id, language: defaultLang }, `aspire init (${defaultLang}) — ${proj.name}`, async () => {
                await apiCall('redetect_project', { id });
                showAlert(`「${proj.name}」已初始化为 Aspire 17 解决方案！`, 'success');
                loadProjects();
                loadHubStatus();
              });
            } catch (e) {
              showAlert('aspire init 失败: ' + e.message, 'error');
            }
          });
        });
        bind('.btn-notes', () => openNotesModal(proj));
        bind('.btn-branch', () => openBranchModal(proj));
        bind('.btn-git-log', () => openGitLogModal(proj));
        bind('.btn-git-status', () => openGitStatusModal(proj));
        bind('.btn-image-meta', async () => {
          try {
            const res = await apiCall('image_meta', { id });
            openLogModal(`Docker 镜像元数据 — ${proj.docker_image}:${proj.docker_tag || 'latest'}`, res.meta || '');
          } catch (e) {
            showAlert('获取镜像详情失败: ' + e.message, 'error');
          }
        });
        bind('.btn-container-inspect', async () => {
          try {
            const res = await apiCall('container_inspect', { resource: proj.hub_resource_name });
            openLogModal(`Docker 运行容器状态 — aspire-hub-${proj.hub_resource_name}`, res.detail || '');
          } catch (e) {
            showAlert('获取容器状态失败: ' + e.message, 'error');
          }
        });
        bind('.btn-duplicate', async (_, btn) => {
          if (!(await showConfirmModal('克隆 Hub 实例配置', `确认基于「${proj.name}」复制一个新实例吗？插件将自动分配不冲突的宿主机端口与独立 APP_DATA_DIR 数据目录。`, '确认克隆'))) return;
          await withBusy(btn, '克隆中...', async () => {
            try {
              const res = await apiCall('duplicate_project', { id });
              showAlert(`已克隆实例「${res.project.name}」（点击「同步编排并重载」生效）`, 'success');
              loadProjects();
              loadHubStatus();
            } catch (e) {
              showAlert('克隆实例失败: ' + e.message, 'error');
            }
          });
        });
        bind('.btn-docker-cfg', () => openDockerModal(proj));
        bind('.btn-hub-cmd', () => openHubCmdModal(proj));
        bind('.btn-git-check', (_, btn) =>
          withBusy(btn, '检查中', async () => {
            try {
              const res = await apiCall('git_check_updates', { id });
              const bEl = item.querySelector('.git-update-badge');
              if (res.behind > 0) {
                if (bEl) bEl.innerHTML = `<span class="aspire-badge starting">远端有 ${res.behind} 个新提交</span>`;
                showAlert(`「${proj.name}」远端 (${res.upstream}) 有 ${res.behind} 个新提交可拉取`, 'info');
              } else {
                if (bEl) bEl.innerHTML = `<span class="aspire-badge running">已是最新</span>`;
                showAlert(`「${proj.name}」已是最新提交`, 'success');
              }
            } catch (e) {
              showAlert('检查远端更新失败: ' + e.message, 'error');
            }
          })
        );
        item.querySelectorAll('.btn-compose-svc').forEach((svcBtn) => {
          svcBtn.addEventListener('click', () => {
            openComposeSvcModal(proj, svcBtn.dataset.svc, svcBtn.dataset.state || '');
          });
        });
        bind('.btn-docker-shell', async () => {
          const cmd = `docker exec -it aspire-hub-${proj.hub_resource_name} sh`;
          try {
            await copyText(cmd);
            showAlert(`已复制进入容器命令：${cmd}（可在 Unraid WebTerminal 粘贴运行）`, 'success');
          } catch {
            showAlert(`容器终端命令：${cmd}`, 'info');
          }
        });
        bind('.btn-compose-pull', (_, btn) =>
          withBusy(btn, '拉取中...', async () => {
            try {
              showAlert(`正在不中断服务预拉取「${proj.name}」最新镜像...`, 'info');
              const res = await apiCall('compose_pull', { id });
              showAlert(`「${proj.name}」镜像预拉取完成，按需点「重建更新」应用新镜像`, 'success');
              if (res.log) openLogModal(`${proj.name} docker compose pull 输出`, res.log);
            } catch (e) {
              showAlert('预拉取镜像失败: ' + e.message, 'error');
              if (e.log) openLogModal(`${proj.name} pull 错误`, e.log);
            }
          })
        );
        bind('.btn-compose-shell', async () => {
          const safeId = String(proj.id || '').toLowerCase().replace(/[^a-z0-9_-]+/g, '_');
          const cmd = `cd "${proj.path}" && docker compose -p aspire_${safeId} -f "${proj.compose_file}" ps`;
          try {
            await copyText(cmd);
            showAlert(`已复制 Compose 管理命令（可在 Unraid WebTerminal 粘贴运行）`, 'success');
          } catch {
            showAlert(`Compose 命令：${cmd}`, 'info');
          }
        });
        bind('.btn-hub-refs', () => openRefsModal(proj));
        bind('.btn-redetect', (_, btn) =>
          withBusy(btn, '检测中...', async () => {
            try {
              const res = await apiCall('redetect_project', { id });
              const np = res.project || {};
              showAlert(`已重新检测「${proj.name}」：识别为【${np.project_type_label || np.project_type}】`, 'success');
              loadProjects();
              loadHubStatus();
            } catch (e) {
              showAlert('重新检测失败: ' + e.message, 'error');
            }
          })
        );
        bind('.btn-clean-build', async (_, btn) => {
          if (!(await showConfirmModal('清理构建产物', `确认清理「${proj.name}」源码目录中的 bin/ 和 obj/ 缓存目录吗？（源码与持久化数据目录不受影响）`, '确认清理'))) return;
          await withBusy(btn, '清理中...', async () => {
            try {
              const res = await apiCall('clean_project_build', { id });
              showAlert(`已清理「${proj.name}」的 ${res.removed || 0} 个 bin/obj 构建目录`, 'success');
            } catch (e) {
              showAlert('清理失败: ' + e.message, 'error');
            }
          });
        });
        item.querySelectorAll('.btn-inspect-file').forEach((inspBtn) => {
          inspBtn.addEventListener('click', () => {
            openFileEditorModal(proj, inspBtn.dataset.kind || 'dockerfile');
          });
        });
        item.querySelectorAll('.btn-switch-rt').forEach((rtBtn) => {
          rtBtn.addEventListener('click', async () => {
            const targetRt = rtBtn.dataset.rt;
            const rtLabel = targetRt === 'docker' ? 'Docker (Dockerfile)' : (targetRt === 'compose' ? 'Docker Compose' : '原生运行');
            try {
              await apiCall('update_project', { id, switch_runtime: targetRt });
              showAlert(`已将「${proj.name}」切换为【${rtLabel}】（Hub 项目请点「同步编排并重载」生效）`, 'success');
              loadProjects();
              loadHubStatus();
            } catch (e) {
              showAlert('切换运行方式失败: ' + e.message, 'error');
            }
          });
        });

        bind('.btn-toggle-autostart', async () => {
          const nextAuto = !proj.auto_start;
          try {
            await apiCall('update_project', { id, auto_start: nextAuto });
            showAlert(`已${nextAuto ? '开启' : '关闭'}「${proj.name}」的阵列启动自启`, 'success');
            loadProjects();
          } catch (e) {
            showAlert('更新自启状态失败: ' + e.message, 'error');
          }
        });

        bind('.btn-toggle-proxy', async () => {
          const nextDisable = !proj.disable_proxy;
          try {
            await apiCall('update_project', { id, disable_proxy: nextDisable });
            showAlert(`已将「${proj.name}」设为${nextDisable ? '直绑端口（禁用 DCP 代理）' : 'Aspire 代理端口'}，点击「同步编排并重载」生效`, 'success');
            loadProjects();
            loadHubStatus();
          } catch (e) {
            showAlert('更新失败: ' + e.message, 'error');
          }
        });

        bind('.btn-toggle-explicit', async () => {
          const nextExplicit = !proj.explicit_start;
          try {
            await apiCall('update_project', { id, explicit_start: nextExplicit });
            showAlert(`已将 "${proj.name}" 设为${nextExplicit ? '按需手动启动' : '随 Hub 自动启动'}，点击「同步编排并重载」生效`, 'success');
            loadProjects();
            loadHubStatus();
          } catch (e) {
            showAlert('更新失败: ' + e.message, 'error');
          }
        });

        bind('.btn-start', (_, btn) =>
          withBusy(btn, '启动中...', async () => {
            try {
              const isCompose = proj.project_type === 'docker-compose';
              showAlert(isCompose ? `正在执行 docker compose up 启动 ${proj.name}...` : `正在启动 ${proj.name} (端口 ${proj.dashboard_port})...`, 'info');
              await apiCall('start_project', { id });
              showAlert(isCompose ? `${proj.name} Compose 服务已启动` : `${proj.name} 已启动，正在等待 Aspire 仪表盘就绪...`, 'success');
              loadProjects();
              setTimeout(loadProjects, 3500);
            } catch (e) {
              showAlert('启动失败: ' + e.message, 'error');
              if (e.log) openLogModal(proj.name + ' 启动失败日志', e.log);
            }
          })
        );

        bind('.btn-stop', (_, btn) =>
          withBusy(btn, '停止中...', async () => {
            try {
              showAlert(`正在停止 ${proj.name}...`, 'info');
              await apiCall('stop_project', { id });
              showAlert(`${proj.name} 已停止`, 'success');
              loadProjects();
            } catch (e) {
              showAlert('停止失败: ' + e.message, 'error');
            }
          })
        );

        bind('.btn-build', (_, btn) =>
          withBusy(btn, proj.project_type === 'docker-image' ? '拉取中...' : '构建中...', async () => {
            try {
              const isImg = proj.project_type === 'docker-image';
              const isCompose = proj.project_type === 'docker-compose';
              showAlert(
                isImg ? `正在后台拉取 ${proj.name} 最新镜像...` : (isCompose ? `正在后台重建 ${proj.name} Compose 服务...` : `正在后台构建 ${proj.name}...`),
                'info'
              );
              await runAsyncTask('build_project', { id }, `${proj.name} ${isImg ? '镜像拉取' : '构建'}`, (res) => {
                showAlert(`${proj.name} ${isImg ? '镜像拉取' : '构建'}成功${res.restarted ? '，并已重新启动！' : ''}`, 'success');
                loadProjects();
              });
            } catch (e) {
              showAlert('操作失败: ' + e.message, 'error');
              loadProjects();
            }
          })
        );

        bind('.btn-logs', async () => {
          try {
            const lines = parseInt(document.getElementById('modal-log-lines')?.value || '200', 10) || 200;
            const res = await apiCall('project_logs', { id, lines });
            openLogModal(proj.name + ' 运行日志', res.log, async (n = 200) => {
              const r = await apiCall('project_logs', { id, lines: n });
              return r.log;
            });
          } catch (e) {
            showAlert('读取日志失败: ' + e.message, 'error');
          }
        });

        bind('.btn-edit-key', () => openKeyModal(proj));
        bind('.btn-aspire-secrets', () => openSecretsModal(id, proj.name));
        bind('.btn-aspire-add', () => openAspireAddModal(proj));
        bind('.btn-aspire-publish', (_, btn) =>
          withBusy(btn, '发布中...', async () => {
            try {
              showAlert(`正在后台运行 aspire publish 导出「${proj.name}」部署工件...`, 'info');
              await runAsyncTask('aspire_publish', { id }, `导出部署工件 (aspire publish) — ${proj.name}`, (res) => {
                showAlert(`「${proj.name}」部署工件已导出至 ${res.output_dir || 'APPDATA_DIR/publish/'}`, 'success');
              });
            } catch (e) {
              showAlert('aspire publish 失败: ' + e.message, 'error');
            }
          })
        );
        bind('.btn-aspire-update', (_, btn) =>
          withBusy(btn, '升级中...', async () => {
            try {
              showAlert(`正在后台运行 aspire update 升级「${proj.name}」的 Aspire 包...`, 'info');
              await runAsyncTask('aspire_update_project', { id }, `升级 Aspire 包 — ${proj.name}`, () => {
                showAlert(`「${proj.name}」Aspire 包升级完成！`, 'success');
                loadProjects();
              });
            } catch (e) {
              showAlert('升级 Aspire 包失败: ' + e.message, 'error');
            }
          })
        );
        bind('.btn-delete', () => openDeleteModal(proj));
      });
    });
    updateBatchBar();
  }

  document.getElementById('btn-batch-start')?.addEventListener('click', () => batchProjectAction('start'));
  document.getElementById('btn-batch-stop')?.addEventListener('click', () => batchProjectAction('stop'));
  document.getElementById('btn-batch-clear')?.addEventListener('click', () => {
    selectedProjectIds.clear();
    renderProjects(cachedProjects);
  });
  document.getElementById('btn-batch-select-visible')?.addEventListener('click', () => {
    visibleProjectIds.forEach((id) => selectedProjectIds.add(id));
    renderProjects(cachedProjects);
  });

  // Form: Git Clone (VS-style)
  document.getElementById('form-clone').addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const payload = Object.fromEntries(fd.entries());
    try {
      showAlert('正在执行 git clone 并自动检测项目类型...', 'info');
      const res = await apiCall('clone_project', payload);
      const p = res.project;
      const cat = p.mode === 'hub' ? '一类 · 统一 Hub 聚合托管' : '二类 · 独立聚合项目';
      const reloadHint = res.reload_pending ? '（其他 Hub 项目未中断，请按需点击「同步编排并重载」刷新仪表盘）' : '';
      showAlert(`克隆成功！「${p.name}」自动识别为【${p.project_type_label || p.project_type}】，已归入【${cat}】${reloadHint}`, 'success');
      e.target.reset();
      clonePathManuallyEdited = false;
      loadProjects();
      loadHubStatus();
      document.querySelector('.aspire-tab[data-tab="projects"]').click();
    } catch (err) {
      showAlert('克隆失败: ' + err.message, 'error');
      if (err.log) openLogModal('Git Clone 日志', err.log);
    }
  });

  // Form: New Project (Minimal default + Advanced Options)
  document.getElementById('form-new').addEventListener('submit', async (e) => {
    e.preventDefault();
    const submitBtn = document.getElementById('btn-new-submit');
    const fd = new FormData(e.target);
    const payload = Object.fromEntries(fd.entries());
    payload.init_git = e.target.querySelector('input[name="init_git"]').checked;
    payload.explicit_start = e.target.querySelector('input[name="explicit_start"]').checked;
    payload.docker_persistent = e.target.querySelector('input[name="docker_persistent"]').checked;
    payload.auto_inspect = e.target.querySelector('input[name="auto_inspect"]').checked;
    const selectedOpt = newTemplateSelect.options[newTemplateSelect.selectedIndex];
    const mode = selectedOpt ? (selectedOpt.dataset.mode || 'hub') : 'hub';

    await withBusy(submitBtn, mode === 'docker-image' ? '探测并创建中...' : '创建中...', async () => {
      try {
        if (mode === 'docker-image') {
          showAlert(`正在添加 Docker 镜像 "${payload.image}"（如本地不存在将自动拉取并探测端口与卷）...`, 'info');
          const res = await apiCall('new_docker_image', payload);
          const p = res.project;
          const pCount = (p.docker_ports || []).length;
          const vCount = (p.docker_volumes || []).length;
          const warn = res.inspect_warning ? `（自动探测提示: ${res.inspect_warning}）` : '';
          showAlert(`Docker 镜像 "${p.name}" 已加入「一类 · 统一 Hub」（已自动配置 ${pCount} 个端口、${vCount} 个数据卷）${warn}，点击「同步编排并重载」生效。`, 'success');
        } else if (mode === 'docker-compose') {
          showAlert(`正在创建 Docker Compose 项目 "${payload.name}"...`, 'info');
          const res = await apiCall('new_compose_project', payload);
          showAlert(`Docker Compose 项目 "${res.project.name}" 创建成功！已加入「二类 · 独立聚合项目」，可直接点击「启动」。`, 'success');
        } else {
          const isHub = mode !== 'standalone';
          const action = isHub ? 'new_dotnet_project' : 'new_project';
          showAlert(`正在创建项目 "${payload.name}"...`, 'info');
          const res = await apiCall(action, payload);
          showAlert(`项目 "${res.project.name}" 创建成功！${isHub ? '已加入「一类 · 统一 Hub」，点击「同步编排并重载」即可生效。' : '已加入「二类 · 独立聚合项目」。'}`, 'success');
        }
        e.target.reset();
        syncNewTemplateMode();
        document.getElementById('new-parent-dir').value = currentConfig.PROJECTS_DIR || '';
        loadProjects();
        loadHubStatus();
        document.querySelector('.aspire-tab[data-tab="projects"]').click();
      } catch (err) {
        showAlert('创建失败: ' + err.message, 'error');
        if (err.log) openLogModal('创建项目日志', err.log);
      }
    });
  });

  // Button: Auto-scan PROJECTS_DIR for unregistered directories
  document.getElementById('btn-scan-projects-dir').addEventListener('click', (e) => {
    withBusy(e.currentTarget, '扫描中...', async () => {
      try {
        const res = await apiCall('scan_projects_dir');
        if (!res.count) {
          showAlert('PROJECTS_DIR 下没有发现未登记的新项目目录', 'info');
          return;
        }
        const names = (res.imported || []).map((x) => `${x.name} (${x.type})`).join('、');
        showAlert(`自动发现并导入了 ${res.count} 个项目：${names}`, 'success');
        loadProjects();
        loadHubStatus();
        document.querySelector('.aspire-tab[data-tab="projects"]').click();
      } catch (err) {
        showAlert('扫描导入失败: ' + err.message, 'error');
      }
    });
  });

  // Form: Import Local Directory
  document.getElementById('form-import').addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    try {
      const res = await apiCall('import_project', Object.fromEntries(fd.entries()));
      const p = res.project;
      const cat = p.mode === 'hub' ? '一类 · 统一 Hub 聚合托管' : '二类 · 独立聚合项目';
      showAlert(`导入成功！「${p.name}」自动识别为【${p.project_type_label || p.project_type}】，已归入【${cat}】`, 'success');
      e.target.reset();
      loadProjects();
      loadHubStatus();
      document.querySelector('.aspire-tab[data-tab="projects"]').click();
    } catch (err) {
      showAlert('导入失败: ' + err.message, 'error');
    }
  });

  // Toolchain Buttons (Async background tasks with live log streaming)
  document.getElementById('btn-install-dotnetup').addEventListener('click', async () => {
    try {
      showAlert('正在后台安装 dotnetup 到 Unraid 持久化目录...', 'info');
      await runAsyncTask('install_dotnetup', {}, '安装 dotnetup', (res) => {
        showAlert('dotnetup 安装成功: ' + (res.version || ''), 'success');
        loadToolchain();
      });
    } catch (e) {
      showAlert('dotnetup 安装失败: ' + e.message, 'error');
    }
  });

  document.getElementById('btn-install-aspire').addEventListener('click', async () => {
    try {
      showAlert('正在后台安装 Aspire CLI...', 'info');
      await runAsyncTask('install_aspire', {}, '安装 Aspire CLI', (res) => {
        showAlert('Aspire CLI 安装成功: ' + (res.version || ''), 'success');
        loadToolchain();
      });
    } catch (e) {
      showAlert('Aspire CLI 安装失败: ' + e.message, 'error');
    }
  });

  document.getElementById('btn-aspire-update-self').addEventListener('click', async () => {
    try {
      showAlert('正在后台执行 aspire update --self 升级 Aspire CLI...', 'info');
      await runAsyncTask('aspire_update_self', {}, '更新 Aspire CLI (update --self)', (res) => {
        showAlert('Aspire CLI 已更新: ' + (res.version || ''), 'success');
        loadToolchain();
      });
    } catch (e) {
      showAlert('更新 Aspire CLI 失败: ' + e.message, 'error');
    }
  });

  document.getElementById('btn-aspire-doctor').addEventListener('click', (e) => {
    withBusy(e.currentTarget, '诊断中...', async () => {
      try {
        const res = await apiCall('aspire_doctor');
        openLogModal('Aspire 17 官方环境诊断 (aspire doctor)', res.log || '');
      } catch (err) {
        showAlert('执行 aspire doctor 失败: ' + err.message, 'error');
      }
    });
  });

  document.getElementById('btn-clean-logs').addEventListener('click', async (e) => {
    if (!(await showConfirmModal('清理插件日志', '将清空 APPDATA_DIR/logs/ 下的历史日志并截断当前日志文件，不影响运行中的服务。确认继续吗？', '确认清理'))) return;
    await withBusy(e.currentTarget, '清理中...', async () => {
      try {
        const res = await apiCall('clean_logs');
        showAlert(`日志已清理（移除旧轮转 ${res.removed || 0} 份，截断 ${res.truncated || 0} 个日志，当前占用 ${res.logs_size || '0'}）`, 'success');
        loadToolchain();
      } catch (err) {
        showAlert('清理日志失败: ' + err.message, 'error');
      }
    });
  });

  document.getElementById('btn-clean-nuget').addEventListener('click', async (e) => {
    if (!(await showConfirmModal('清理 NuGet 缓存', '将清空持久化目录中的 NuGet 包缓存（下次构建时会自动重新恢复所需包）。确认继续吗？', '确认清理'))) return;
    await withBusy(e.currentTarget, '清理中...', async () => {
      try {
        const res = await apiCall('clean_nuget');
        showAlert(`NuGet 缓存已清理（当前占用 ${res.nuget_size || '0'}）`, 'success');
        if (res.log) openLogModal('NuGet 缓存清理输出', res.log);
        loadToolchain();
      } catch (err) {
        showAlert('清理 NuGet 缓存失败: ' + err.message, 'error');
      }
    });
  });

  document.getElementById('btn-install-git').addEventListener('click', async () => {
    try {
      showAlert('正在检测/安装 Git...', 'info');
      const res = await apiCall('install_git');
      showAlert('Git 已就绪: ' + (res.version || ''), 'success');
      loadToolchain();
    } catch (e) {
      showAlert('Git 安装失败: ' + e.message, 'error');
      if (e.log) openLogModal('Git 安装日志', e.log);
    }
  });

  document.getElementById('btn-docker-prune').addEventListener('click', async (e) => {
    if (!(await showConfirmModal('清理 Docker 悬空镜像与缓存', '将安全执行 docker image prune -f 与 docker builder prune -f，仅清理未使用的悬空层与构建缓存（不会删除任何容器或数据卷）。确认继续吗？', '开始清理'))) return;
    await withBusy(e.currentTarget, '清理中...', async () => {
      try {
        showAlert('正在清理 Docker 悬空镜像与 BuildKit 缓存...', 'info');
        const res = await apiCall('docker_prune');
        showAlert('Docker 缓存清理完成！', 'success');
        openLogModal('Docker 空间清理输出', res.log);
        loadToolchain();
      } catch (err) {
        showAlert('清理失败: ' + err.message, 'error');
      }
    });
  });

  async function installSdk(channel) {
    try {
      showAlert(`正在后台通过 dotnetup 安装 .NET SDK (${channel})...`, 'info');
      await runAsyncTask('install_sdk', { channel }, `安装 .NET SDK (${channel})`, () => {
        showAlert(`.NET SDK (${channel}) 安装完成`, 'success');
        loadToolchain();
      });
    } catch (e) {
      showAlert('SDK 安装失败: ' + e.message, 'error');
    }
  }

  document.querySelectorAll('.btn-quick-sdk').forEach((btn) => {
    btn.addEventListener('click', () => installSdk(btn.dataset.channel));
  });

  document.getElementById('form-install-sdk').addEventListener('submit', (e) => {
    e.preventDefault();
    const ch = document.getElementById('sdk-channel-input').value.trim();
    if (ch) installSdk(ch);
  });

  // Settings & Fixed Key Form
  async function loadGitConfig() {
    try {
      const res = await apiCall('get_git_config');
      document.getElementById('git-cfg-path').textContent = res.config_file || '';
      document.getElementById('git-user-name').value = res.user_name || '';
      document.getElementById('git-user-email').value = res.user_email || '';
      document.getElementById('git-default-branch').value = res.default_branch || 'main';
      document.getElementById('git-pull-rebase').value = res.pull_rebase || 'false';
      document.getElementById('git-autocrlf').value = res.autocrlf || 'input';
      document.getElementById('git-http-proxy').value = res.http_proxy || '';
      document.getElementById('git-https-proxy').value = res.https_proxy || '';
      document.getElementById('git-ssl-verify').checked = res.ssl_verify !== 'false';
      document.getElementById('git-safe-dir').checked = res.safe_directory_all !== false;
      document.getElementById('git-store-creds').checked = !!res.store_credentials;
      document.getElementById('git-creds-count').textContent = String(res.saved_credentials_count || 0);
      document.getElementById('git-ssh-pubkey').value = res.ssh_public_key || '';
      document.getElementById('btn-gen-ssh').textContent = res.ssh_exists ? '重新生成 SSH 密钥' : '生成 SSH 密钥';
      document.getElementById('btn-gen-ssh').dataset.exists = res.ssh_exists ? '1' : '0';
    } catch (e) {
      showAlert('加载 Git 配置失败: ' + e.message, 'error');
    }
  }

  document.getElementById('form-git-config').addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = {
      user_name: document.getElementById('git-user-name').value.trim(),
      user_email: document.getElementById('git-user-email').value.trim(),
      default_branch: document.getElementById('git-default-branch').value.trim() || 'main',
      pull_rebase: document.getElementById('git-pull-rebase').value,
      autocrlf: document.getElementById('git-autocrlf').value,
      http_proxy: document.getElementById('git-http-proxy').value.trim(),
      https_proxy: document.getElementById('git-https-proxy').value.trim(),
      ssl_verify: document.getElementById('git-ssl-verify').checked,
      safe_directory_all: document.getElementById('git-safe-dir').checked,
      store_credentials: document.getElementById('git-store-creds').checked,
    };
    try {
      await apiCall('save_git_config', payload);
      showAlert('Git 配置已保存到插件隔离目录', 'success');
      loadGitConfig();
    } catch (err) {
      showAlert('保存 Git 配置失败: ' + err.message, 'error');
    }
  });

  document.getElementById('btn-gen-ssh').addEventListener('click', async () => {
    const exists = document.getElementById('btn-gen-ssh').dataset.exists === '1';
    if (exists && !(await showConfirmModal('重新生成 SSH 密钥', '已存在插件专用 SSH 密钥，覆盖后旧公钥将立即失效。确认重新生成吗？', '确认覆盖'))) return;
    const comment = document.getElementById('git-ssh-comment').value.trim() || 'aspire-unraid';
    try {
      const res = await apiCall('generate_ssh_key', { comment, overwrite: exists });
      document.getElementById('git-ssh-pubkey').value = res.ssh_public_key || '';
      document.getElementById('btn-gen-ssh').textContent = '重新生成 SSH 密钥';
      document.getElementById('btn-gen-ssh').dataset.exists = '1';
      showAlert('ed25519 SSH 密钥已生成，请复制公钥添加到你的 Git 托管平台', 'success');
    } catch (err) {
      showAlert('生成 SSH 密钥失败: ' + err.message, 'error');
    }
  });

  document.getElementById('btn-copy-ssh').addEventListener('click', async () => {
    const val = document.getElementById('git-ssh-pubkey').value.trim();
    if (!val) {
      showAlert('尚未生成 SSH 公钥', 'info');
      return;
    }
    try {
      await copyText(val);
      showAlert('SSH 公钥已复制到剪贴板', 'success');
    } catch {
      showAlert('请手动复制文本框中的公钥', 'info');
    }
  });

  document.getElementById('btn-test-ssh')?.addEventListener('click', (e) => {
    const outEl = document.getElementById('ssh-test-result');
    withBusy(e.currentTarget, '测试中...', async () => {
      try {
        const res = await apiCall('test_ssh_connection', { host: 'github.com' });
        const msg = (res.output || '').trim() || `exit ${res.exit_code}`;
        if (outEl) {
          outEl.innerHTML = res.authenticated
            ? `<span style="color:#22c55e;font-weight:600;">✓ SSH 认证成功：</span>${escapeHtml(msg)}`
            : `<span style="color:#f87171;font-weight:600;">✗ SSH 未通过认证：</span>${escapeHtml(msg)}`;
        }
        showAlert(res.authenticated ? 'GitHub SSH 连通性与认证测试通过！' : 'GitHub SSH 认证未通过，请确认公钥已添加到 GitHub 账号', res.authenticated ? 'success' : 'error');
      } catch (err) {
        if (outEl) outEl.textContent = '测试失败: ' + err.message;
        showAlert('SSH 测试失败: ' + err.message, 'error');
      }
    });
  });

  document.getElementById('btn-clear-git-creds').addEventListener('click', async () => {
    if (!(await showConfirmModal('清空 Git 凭据', '确定清空插件隔离目录中保存的所有 HTTPS 凭据吗？', '确认清空'))) return;
    try {
      await apiCall('clear_git_credentials');
      showAlert('已清空保存的 Git 凭据', 'success');
      loadGitConfig();
      loadSavedCreds();
    } catch (err) {
      showAlert('清空失败: ' + err.message, 'error');
    }
  });

  // Preset HTTPS Credentials Manager
  async function loadSavedCreds() {
    try {
      const res = await apiCall('list_git_creds');
      const list = res.credentials || [];
      const container = document.getElementById('saved-creds-list');
      if (list.length === 0) {
        container.innerHTML = '<div class="aspire-empty">暂无预设凭据。添加后可直接免密克隆对应平台的私人仓库。</div>';
        return;
      }
      container.innerHTML = list
        .map(
          (c) => `
          <div class="aspire-sdk-item">
            <div><code>${escapeHtml(c.scheme)}://${escapeHtml(c.username)}:***@${escapeHtml(c.host)}</code></div>
            <button type="button" class="aspire-btn aspire-btn-sm aspire-btn-danger btn-del-cred" data-host="${escapeHtml(c.host)}">删除</button>
          </div>
        `
        )
        .join('');
      container.querySelectorAll('.btn-del-cred').forEach((btn) => {
        btn.addEventListener('click', async () => {
          const h = btn.dataset.host;
          if (!(await showConfirmModal('删除平台凭据', `确定删除 ${h} 的已保存 HTTPS 凭据吗？`, '确认删除'))) return;
          try {
            await apiCall('delete_git_cred', { host: h });
            showAlert(`已删除 ${h} 的凭据`, 'success');
            loadSavedCreds();
            loadGitConfig();
          } catch (e) {
            showAlert('删除失败: ' + e.message, 'error');
          }
        });
      });
    } catch (e) {
      // ignore if not ready
    }
  }

  document.getElementById('form-add-cred').addEventListener('submit', async (e) => {
    e.preventDefault();
    const host = document.getElementById('cred-host').value.trim();
    const username = document.getElementById('cred-user').value.trim() || 'oauth2';
    const token = document.getElementById('cred-token').value.trim();
    try {
      await apiCall('add_git_cred', { host, username, token, scheme: 'https' });
      showAlert(`已保存 ${host} 的 HTTPS 凭据（已自动启用隔离凭据存储）`, 'success');
      document.getElementById('cred-token').value = '';
      loadSavedCreds();
      loadGitConfig();
    } catch (err) {
      showAlert('保存凭据失败: ' + err.message, 'error');
    }
  });

  // GitHub CLI (gh) Device OAuth & Repo Picker
  let ghPollTimer = null;
  async function loadGhRepos() {
    try {
      const res = await apiCall('gh_repos');
      const repos = res.repos || [];
      const sel = document.getElementById('gh-repo-select');
      sel.innerHTML =
        '<option value="">-- 选择 GitHub 仓库自动填入 URL --</option>' +
        repos
          .map((r) => {
            const label = `${r.isPrivate ? '[私人] ' : '[公开] '}${r.nameWithOwner}`;
            return `<option value="${escapeHtml(r.url)}.git">${escapeHtml(label)}</option>`;
          })
          .join('');
    } catch (e) {
      // ignore
    }
  }

  async function loadGhStatus() {
    try {
      const res = await apiCall('gh_status');
      const badge = document.getElementById('gh-auth-badge');
      const desc = document.getElementById('gh-auth-desc');
      const btnLogin = document.getElementById('btn-gh-login');
      const btnLogout = document.getElementById('btn-gh-logout');
      const pickerWrap = document.getElementById('gh-repo-picker-wrap');

      if (!res.installed) {
        badge.className = 'aspire-badge stopped';
        badge.textContent = '未安装 gh';
        desc.textContent = '点击「安装 / 更新 gh」下载官方静态 GitHub CLI 到插件持久化目录。';
        btnLogin.style.display = 'none';
        btnLogout.style.display = 'none';
        pickerWrap.style.display = 'none';
      } else if (res.logged_in) {
        badge.className = 'aspire-badge running';
        badge.textContent = `已登录 @${res.user || 'GitHub'}`;
        desc.textContent = `${res.version} · 已自动配置 Git 凭据助手，可直接免密克隆你的私人仓库。`;
        btnLogin.style.display = 'none';
        btnLogout.style.display = 'inline-flex';
        pickerWrap.style.display = 'block';
        loadGhRepos();
      } else {
        badge.className = 'aspire-badge starting';
        badge.textContent = '未登录';
        desc.textContent = `${res.version} · 点击「GitHub 设备码登录」在浏览器完成 OAuth 授权。`;
        btnLogin.style.display = 'inline-flex';
        btnLogout.style.display = 'none';
        pickerWrap.style.display = 'none';
      }
    } catch (e) {
      // ignore
    }
  }

  document.getElementById('btn-gh-install').addEventListener('click', async () => {
    try {
      showAlert('正在下载并安装官方 GitHub CLI (gh)...', 'info');
      const res = await apiCall('gh_install');
      showAlert('GitHub CLI 安装成功: ' + (res.version || ''), 'success');
      loadGhStatus();
    } catch (e) {
      showAlert('安装 gh 失败: ' + e.message, 'error');
      if (e.log) openLogModal('gh 安装日志', e.log);
    }
  });

  function stopGhPoll() {
    if (ghPollTimer) {
      clearInterval(ghPollTimer);
      ghPollTimer = null;
    }
    document.getElementById('aspire-gh-modal').style.display = 'none';
  }

  document.getElementById('btn-close-gh-modal').addEventListener('click', stopGhPoll);
  document.getElementById('btn-copy-gh-code').addEventListener('click', async () => {
    const code = document.getElementById('gh-device-code').textContent.trim();
    try {
      await copyText(code);
      document.getElementById('btn-copy-gh-code').textContent = '已复制 ✓';
      setTimeout(() => {
        document.getElementById('btn-copy-gh-code').textContent = '复制';
      }, 2000);
      showAlert('设备码已复制到剪贴板: ' + code, 'success');
    } catch {
      showAlert('请手动复制设备码: ' + code, 'info');
    }
  });

  document.getElementById('btn-gh-login').addEventListener('click', async () => {
    try {
      showAlert('正在向 GitHub 请求一次性设备码...', 'info');
      const res = await apiCall('gh_login_start');
      document.getElementById('gh-device-code').textContent = res.code;
      document.getElementById('gh-device-url').href = res.url || 'https://github.com/login/device';
      document.getElementById('gh-device-status').textContent = '等待浏览器完成授权...';
      document.getElementById('aspire-gh-modal').style.display = 'flex';

      if (ghPollTimer) clearInterval(ghPollTimer);
      ghPollTimer = setInterval(async () => {
        try {
          const poll = await apiCall('gh_login_poll');
          if (poll.logged_in) {
            stopGhPoll();
            showAlert(`GitHub 授权成功！已登录 @${poll.user || 'GitHub'} 并自动配置 Git 凭据`, 'success');
            loadGhStatus();
          } else if (!poll.pending) {
            document.getElementById('gh-device-status').textContent = '授权已超时或取消，请关闭后重试。';
            clearInterval(ghPollTimer);
            ghPollTimer = null;
          }
        } catch {
          // keep polling
        }
      }, 3000);
    } catch (e) {
      showAlert('发起 GitHub 登录失败: ' + e.message, 'error');
      if (e.log) openLogModal('GitHub 登录日志', e.log);
    }
  });

  document.getElementById('btn-gh-logout').addEventListener('click', async () => {
    if (!(await showConfirmModal('退出 GitHub 登录', '确认退出当前 GitHub CLI 授权并移除 Git 凭据助手吗？', '确认退出'))) return;
    try {
      await apiCall('gh_logout');
      showAlert('已退出 GitHub 授权', 'success');
      loadGhStatus();
    } catch (e) {
      showAlert('退出失败: ' + e.message, 'error');
    }
  });

  document.getElementById('btn-refresh-gh-repos').addEventListener('click', loadGhRepos);
  document.getElementById('gh-repo-select').addEventListener('change', (e) => {
    const url = e.target.value;
    if (!url) return;
    clonePathManuallyEdited = false;
    cloneUrlInput.value = url;
    cloneUrlInput.dispatchEvent(new Event('input'));
  });

  document.getElementById('btn-toggle-token').addEventListener('click', () => {
    const inp = document.getElementById('cfg-token');
    inp.type = inp.type === 'password' ? 'text' : 'password';
  });

  document.getElementById('btn-copy-token').addEventListener('click', async () => {
    const val = document.getElementById('cfg-token').value;
    try {
      await copyText(val);
      showAlert('固定密钥已复制到剪贴板', 'success');
    } catch {
      showAlert('请手动复制密钥', 'info');
    }
  });

  document.getElementById('btn-gen-token').addEventListener('click', async () => {
    const res = await apiCall('generate_token');
    document.getElementById('cfg-token').value = res.token;
    showAlert('已生成新的随机固定密钥，请点击「保存配置到 U 盘」生效', 'info');
  });

  document.getElementById('form-settings').addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = {
      APPDATA_DIR: document.getElementById('cfg-appdata').value.trim(),
      PROJECTS_DIR: document.getElementById('cfg-projects').value.trim(),
      DEFAULT_DASHBOARD_TOKEN: document.getElementById('cfg-token').value.trim(),
      DASHBOARD_BIND_HOST: document.getElementById('cfg-bind-host').value.trim(),
      DEFAULT_DASHBOARD_PORT_BASE: document.getElementById('cfg-port-base').value.trim(),
      DASHBOARD_AUTH_MODE: document.getElementById('cfg-auth-mode').value,
      DASHBOARD_APP_NAME: document.getElementById('cfg-app-name').value.trim(),
      ASPIRE_CONTAINER_RUNTIME: document.getElementById('cfg-container-runtime').value,
      ASPIRE_LOCALE_OVERRIDE: document.getElementById('cfg-locale').value,
      TELEMETRY_MAX_LOG_COUNT: document.getElementById('cfg-max-logs').value.trim(),
      TELEMETRY_MAX_TRACE_COUNT: document.getElementById('cfg-max-traces').value.trim(),
      TELEMETRY_MAX_METRICS_COUNT: document.getElementById('cfg-max-metrics').value.trim(),
      ALLOW_UNSECURED_TRANSPORT: document.getElementById('cfg-unsecured').checked,
      ASPIRE_TELEMETRY_OPTOUT: document.getElementById('cfg-telemetry-optout').checked,
      ASPIRE_APPHOST_SERVER_V2: document.getElementById('cfg-apphost-v2').checked,
      AUTO_START_PROJECTS: document.getElementById('cfg-autostart').checked,
      AUTO_START_HUB: document.getElementById('cfg-autostart-hub').checked,
      UNRAID_NOTIFY_ENABLED: document.getElementById('cfg-unraid-notify').checked,
      PROXY_ENABLED: document.getElementById('cfg-proxy-enabled').checked,
      HTTP_PROXY_URL: document.getElementById('cfg-http-proxy').value.trim(),
      HTTPS_PROXY_URL: document.getElementById('cfg-https-proxy').value.trim(),
      NO_PROXY_LIST: document.getElementById('cfg-no-proxy').value.trim(),
      WATCHDOG_CRON_ENABLED: document.getElementById('cfg-watchdog-cron').checked,
      WATCHDOG_CRON_SCHEDULE: document.getElementById('cfg-watchdog-schedule').value.trim(),
      AUTO_BACKUP_ENABLED: document.getElementById('cfg-auto-backup').checked,
      AUTO_BACKUP_SCHEDULE: document.getElementById('cfg-auto-backup-schedule').value.trim(),
      AUTO_BACKUP_KEEP: document.getElementById('cfg-auto-backup-keep').value.trim(),
    };
    try {
      await apiCall('save_config', payload);
      showAlert('全局配置已保存并同步到 Hub apphost.run.json（重启 Hub/项目后生效）', 'success');
      await loadConfig();
      loadToolchain();
      loadHubStatus();
      loadProjects();
    } catch (err) {
      showAlert('保存失败: ' + err.message, 'error');
    }
  });

  document.getElementById('btn-backup-all-now')?.addEventListener('click', (e) => {
    withBusy(e.currentTarget, '备份中...', async () => {
      try {
        showAlert('正在为全部项目创建 APP_DATA_DIR 自动快照...', 'info');
        const res = await apiCall('backup_all_projects');
        const summary = `完成：成功 ${res.backed_up || 0} 个，跳过 ${res.skipped || 0} 个，失败 ${res.failed || 0} 个，清理旧快照 ${res.pruned || 0} 个（每项目保留 ${res.keep || '?'} 份）。`;
        showAlert(summary, (res.failed || 0) > 0 ? 'error' : 'success');
        openLogModal('全部项目自动备份结果', summary + '\n\n' + (res.log || ''));
      } catch (err) {
        showAlert('批量备份失败: ' + err.message, 'error');
        if (err.log) openLogModal('批量备份错误', err.log);
      }
    });
  });

  document.getElementById('btn-export-backup').addEventListener('click', async () => {
    try {
      const redact = !!document.getElementById('chk-export-redact')?.checked;
      const res = await apiCall('export_backup', { redact });
      const blob = new Blob([JSON.stringify(res, null, 2)], { type: 'application/json;charset=utf-8' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      const dateStr = new Date().toISOString().slice(0, 10);
      a.href = url;
      a.download = `aspire-unraid-backup-${dateStr}${redact ? '-redacted' : ''}.json`;
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      URL.revokeObjectURL(url);
      showAlert(`已导出${redact ? '脱敏' : ''}备份文件（含 ${(res.projects || []).length} 个项目配置）`, 'success');
    } catch (e) {
      showAlert('导出备份失败: ' + e.message, 'error');
    }
  });

  document.getElementById('btn-import-backup').addEventListener('click', () => {
    document.getElementById('input-import-backup').click();
  });
  document.getElementById('input-import-backup').addEventListener('change', async (e) => {
    const file = e.target.files && e.target.files[0];
    e.target.value = '';
    if (!file) return;
    try {
      const text = await file.text();
      JSON.parse(text); // Validate JSON before confirming
      if (!(await showConfirmModal('导入恢复备份', `确认从 "${file.name}" 恢复配置并合并项目清单吗？（已有同 ID 项目将被更新，其余项目保留）`, '确认导入'))) return;
      const res = await apiCall('import_backup', { backup_json: text, overwrite: false });
      showAlert(`恢复完成！新增 ${res.added} 个项目、更新 ${res.updated} 个项目${res.restored_config ? '，全局配置已恢复' : ''}。`, 'success');
      await loadConfig();
      loadHubStatus();
      loadProjects();
    } catch (err) {
      showAlert('导入备份失败: ' + err.message, 'error');
    }
  });

  document.getElementById('btn-test-proxy').addEventListener('click', async () => {
    const enabled = document.getElementById('cfg-proxy-enabled').checked;
    const proxyUrl = enabled
      ? (document.getElementById('cfg-https-proxy').value.trim() || document.getElementById('cfg-http-proxy').value.trim())
      : '';
    const outEl = document.getElementById('proxy-test-result');
    outEl.textContent = '正在测试连通性...';
    try {
      const res = await apiCall('test_proxy', { proxy_url: proxyUrl });
      const parts = Object.entries(res.results || {}).map(([k, v]) => `${k}: ${v}`);
      outEl.textContent = parts.join(' | ');
    } catch (e) {
      outEl.textContent = '测试出错: ' + e.message;
    }
  });

  const copyPlgBtn = document.getElementById('btn-copy-plg-url');
  if (copyPlgBtn) {
    copyPlgBtn.addEventListener('click', async () => {
      const val = document.getElementById('about-plg-url').value.trim();
      try {
        await copyText(val);
        showAlert('插件 .plg 安装地址已复制到剪贴板', 'success');
      } catch {
        showAlert('请手动复制 .plg 地址', 'info');
      }
    });
  }

  // Global Command Palette (Ctrl+K)
  let cmdPaletteItems = [];
  let cmdPaletteIndex = 0;

  function buildCommandPaletteItems() {
    const switchTab = (name) => () => document.querySelector(`.aspire-tab[data-tab="${name}"]`)?.click();
    const clickId = (id) => () => document.getElementById(id)?.click();
    const items = [
      { cat: '标签页', label: '项目管理 & 仪表盘', keywords: 'projects dashboard hub', run: switchTab('projects') },
      { cat: '标签页', label: '新建 / Git 克隆 / 导入项目', keywords: 'create clone git docker import', run: switchTab('create') },
      { cat: '标签页', label: '工具链 & .NET 版本管理', keywords: 'toolchain sdk dotnet aspire', run: switchTab('toolchain') },
      { cat: '标签页', label: 'Git & SSH 凭据管理', keywords: 'git ssh github oauth', run: switchTab('git') },
      { cat: '标签页', label: '目录与全局设置', keywords: 'settings config proxy backup', run: switchTab('settings') },
      { cat: '标签页', label: '关于与诊断', keywords: 'about doctor update version', run: switchTab('about') },
      { cat: 'Hub', label: '同步编排并重载统一 Hub', keywords: 'hub restart reload sync', run: clickId('btn-hub-restart') },
      { cat: 'Hub', label: '重启 Hub 异常/不健康子资源', keywords: 'hub restart unhealthy failed exited', run: clickId('btn-hub-restart-unhealthy') },
      { cat: 'Hub', label: '查看统一 Hub 运行日志', keywords: 'hub logs', run: clickId('btn-hub-logs') },
      { cat: 'Hub', label: '查看 Hub 依赖拓扑与 Mermaid 图', keywords: 'topology mermaid graph', run: clickId('btn-hub-topology') },
      { cat: 'Hub', label: '预检 Hub apphost.cs 编译语法 (不中断服务)', keywords: 'hub validate build syntax cs', run: clickId('btn-hub-validate') },
      { cat: 'Hub', label: '执行 Aspire 17 发布导出 (aspire publish)', keywords: 'publish export compose k8s', run: clickId('btn-hub-publish') },
      { cat: 'Hub', label: '编辑 Hub aspire.config.json', keywords: 'aspire config json', run: clickId('btn-hub-aspire-config') },
      { cat: 'Hub', label: '管理 Hub 机密 (aspire secret)', keywords: 'secret env', run: clickId('btn-hub-secrets') },
      { cat: '工具', label: '宿主机端口总览与 HTTP 探活', keywords: 'port map probe', run: clickId('btn-port-map') },
      { cat: '工具', label: 'Docker 托管容器总览', keywords: 'docker containers', run: clickId('btn-containers-overview') },
      { cat: '工具', label: '本地 Docker 镜像管理（拉取/删除/清理）', keywords: 'docker images pull rmi prune', run: clickId('btn-manage-images') },
      { cat: '工具', label: '查看全部运行中的 AppHost (aspire ps)', keywords: 'aspire ps apphost', run: clickId('btn-aspire-ps') },
      { cat: '工具', label: '查看 .NET SDK 与运行时详情 (dotnet --info)', keywords: 'dotnet info sdk runtime', run: clickId('btn-dotnet-info') },
      { cat: '工具', label: '检视实际生效运行环境变量 (scripts/env.sh)', keywords: 'env effective proxy path', run: clickId('btn-inspect-effective-env') },
      { cat: '工具', label: '持久化目录磁盘空间分布分析', keywords: 'storage disk space du', run: () => openStorageBreakdownModal() },
      { cat: '工具', label: '运行一键环境诊断 (Doctor)', keywords: 'doctor diagnostics health', run: clickId('btn-run-diagnostics') },
      { cat: '工具', label: '搜索 Aspire 17 官方 API 文档', keywords: 'docs api search', run: clickId('btn-aspire-docs') },
      { cat: '工具', label: '测试 GitHub SSH 密钥连通性', keywords: 'ssh git github test key', run: () => { switchTab('git')(); clickId('btn-test-ssh')(); } },
      { cat: '工具', label: '查看 Unraid 阵列开机自启日志', keywords: 'autostart boot array log', run: clickId('btn-autostart-logs') },
      { cat: '工具', label: '查看定时巡检自愈日志 (watchdog.log)', keywords: 'watchdog health cron log', run: clickId('btn-watchdog-logs') },
      { cat: '工具', label: '一键启动全部自启独立项目', keywords: 'autostart standalone start batch', run: clickId('btn-start-autostart-standalone') },
      { cat: '工具', label: '刷新全部运行与工具链状态', keywords: 'refresh reload status', run: clickId('btn-refresh-all') },
      { cat: '工具', label: '查看本次会话操作记录', keywords: 'activity log history', run: clickId('btn-activity-log') },
      { cat: '工具', label: '清空本次会话操作记录', keywords: 'clear activity log history', run: () => { activityHistory.length = 0; try { sessionStorage.removeItem('aspire_activity_history'); } catch {} updateActivityBtnBadge(); showAlert('已清空会话操作记录', 'info'); } },
      { cat: '工具', label: '查看宿主机资源使用趋势 (CPU/内存/磁盘)', keywords: 'resource history cpu memory disk sparkline trend', run: clickId('btn-resource-history') },
      { cat: '工具', label: '立即自动备份全部项目数据目录', keywords: 'backup all auto snapshot', run: () => { switchTab('settings')(); clickId('btn-backup-all-now')(); } },
      { cat: '工具', label: '切换界面语言 中文 / English', keywords: 'language i18n english chinese', run: clickId('btn-lang-toggle') },
      { cat: '工具', label: '查看环境诊断状态 (Doctor 顶栏徽章)', keywords: 'doctor diagnostics badge status', run: clickId('header-doctor-badge') },
    ];
    (cachedProjects || []).forEach((p) => {
      items.push({
        cat: (p.mode || 'standalone') === 'hub' ? '一类 Hub' : '二类独立',
        label: `定位项目：${p.name}`,
        keywords: `${p.name} ${p.project_type || ''} ${(p.tags || []).join(' ')} ${p.dashboard_port || ''}`,
        run: () => {
          switchTab('projects')();
          const s = document.getElementById('projects-search');
          if (s) {
            s.value = p.name;
            s.dispatchEvent(new Event('input'));
            s.focus();
          }
        },
      });
    });
    return items;
  }

  function renderCommandPaletteList(query) {
    const q = (query || '').trim().toLowerCase();
    const all = buildCommandPaletteItems();
    cmdPaletteItems = q
      ? all.filter((it) => `${it.cat} ${it.label} ${it.keywords}`.toLowerCase().includes(q))
      : all;
    cmdPaletteIndex = 0;
    const listEl = document.getElementById('cmd-palette-list');
    if (!cmdPaletteItems.length) {
      listEl.innerHTML = '<div class="aspire-empty">未找到匹配的命令或项目</div>';
      return;
    }
    listEl.innerHTML = cmdPaletteItems.map((it, idx) => `
      <div class="aspire-cmd-item${idx === 0 ? ' active' : ''}" data-cmd-idx="${idx}">
        <span>${escapeHtml(it.label)}</span>
        <span class="aspire-cmd-cat">${escapeHtml(it.cat)}</span>
      </div>
    `).join('');
    listEl.querySelectorAll('.aspire-cmd-item').forEach((row) => {
      row.addEventListener('click', () => {
        const idx = parseInt(row.dataset.cmdIdx, 10);
        executeCommandPaletteItem(idx);
      });
    });
  }

  function executeCommandPaletteItem(idx) {
    const item = cmdPaletteItems[idx];
    const modal = document.getElementById('aspire-cmd-palette-modal');
    if (modal) modal.style.display = 'none';
    if (item && typeof item.run === 'function') item.run();
  }

  function openCommandPalette() {
    const modal = document.getElementById('aspire-cmd-palette-modal');
    const inp = document.getElementById('cmd-palette-input');
    if (!modal || !inp) return;
    modal.style.display = 'flex';
    inp.value = '';
    renderCommandPaletteList('');
    inp.focus();
  }

  document.getElementById('btn-cmd-palette')?.addEventListener('click', openCommandPalette);
  document.getElementById('btn-close-cmd-palette')?.addEventListener('click', () => {
    document.getElementById('aspire-cmd-palette-modal').style.display = 'none';
  });
  document.getElementById('cmd-palette-input')?.addEventListener('input', (e) => {
    renderCommandPaletteList(e.target.value);
  });
  document.getElementById('cmd-palette-input')?.addEventListener('keydown', (e) => {
    if (!cmdPaletteItems.length) return;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      cmdPaletteIndex = (cmdPaletteIndex + (e.key === 'ArrowDown' ? 1 : -1) + cmdPaletteItems.length) % cmdPaletteItems.length;
      const rows = document.querySelectorAll('#cmd-palette-list .aspire-cmd-item');
      rows.forEach((r, i) => r.classList.toggle('active', i === cmdPaletteIndex));
      rows[cmdPaletteIndex]?.scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'Enter') {
      e.preventDefault();
      executeCommandPaletteItem(cmdPaletteIndex);
    }
  });

  document.getElementById('btn-copy-plg-cli')?.addEventListener('click', async () => {
    const url = (document.getElementById('about-plg-url')?.value || '').trim();
    if (!url) return;
    const cmd = `plugin install "${url}?t=$(date +%s)"`;
    try {
      await copyText(cmd);
      showAlert('已复制 Unraid 终端安装/升级命令', 'success');
    } catch {
      openLogModal('Unraid 终端安装/升级命令', cmd);
    }
  });

  document.getElementById('btn-shortcuts-help')?.addEventListener('click', () => {
    document.getElementById('aspire-shortcuts-modal').style.display = 'flex';
  });
  document.getElementById('btn-close-shortcuts-modal')?.addEventListener('click', () => {
    document.getElementById('aspire-shortcuts-modal').style.display = 'none';
  });

  const actLogBtn = document.getElementById('btn-activity-log');
  if (actLogBtn) {
    actLogBtn.addEventListener('click', () => {
      openLogModal('本次会话操作与提示记录（最近 40 条）', activityHistory.length ? activityHistory.join('\n') : '(暂无操作记录)');
    });
  }

  const diagBtn = document.getElementById('btn-run-diagnostics');
  if (diagBtn) {
    diagBtn.addEventListener('click', (e) => {
      withBusy(e.currentTarget, '诊断中...', async () => {
        try {
          const res = await apiCall('run_diagnostics');
          const icon = { ok: '[✓ OK]', warn: '[⚠ WARN]', error: '[✗ ERR]' };
          const lines = [
            `Aspire & .NET Unraid 插件环境诊断报告`,
            `时间: ${res.timestamp} · 主机: ${res.host} · PHP ${res.php_version}`,
            '------------------------------------------------------------',
            ...(res.checks || []).map((c) => `${icon[c.level] || '[?]'} ${c.name}: ${c.detail}`),
          ];
          openLogModal('一键环境诊断报告 (Doctor)', lines.join('\n'));
        } catch (err) {
          showAlert('执行环境诊断失败: ' + err.message, 'error');
        }
      });
    });
  }

  const dlDiagBtn = document.getElementById('btn-download-diag-bundle');
  if (dlDiagBtn) {
    dlDiagBtn.addEventListener('click', (e) => {
      withBusy(e.currentTarget, '打包中...', async () => {
        try {
          const res = await apiCall('download_diagnostics_bundle');
          const blob = new Blob([res.content || ''], { type: 'text/plain;charset=utf-8' });
          const url = URL.createObjectURL(blob);
          const a = document.createElement('a');
          a.href = url;
          a.download = res.filename || 'aspire-unraid-diagnostics.txt';
          document.body.appendChild(a);
          a.click();
          document.body.removeChild(a);
          URL.revokeObjectURL(url);
          showAlert(`已生成并下载脱敏诊断包 (${res.filename})`, 'success');
        } catch (err) {
          showAlert('生成诊断包失败: ' + err.message, 'error');
        }
      });
    });
  }

  // Dirty-form unsaved indicator helper for Settings & Git Config forms
  function wireDirtyForm(formId) {
    const form = document.getElementById(formId);
    if (!form) return;
    const submitBtn = form.querySelector('button[type="submit"]');
    if (!submitBtn) return;
    const baseText = submitBtn.textContent.trim();
    const markDirty = () => { submitBtn.textContent = baseText + ' • 未保存'; };
    const clearDirty = () => { submitBtn.textContent = baseText; };
    form.addEventListener('input', markDirty);
    form.addEventListener('change', markDirty);
    form.addEventListener('submit', () => setTimeout(clearDirty, 400));
  }
  wireDirtyForm('form-settings');
  wireDirtyForm('form-git-config');

  const copyMdSummaryBtn = document.getElementById('btn-copy-md-summary');
  if (copyMdSummaryBtn) {
    copyMdSummaryBtn.addEventListener('click', async () => {
      const hubVal = document.getElementById('kpi-hub')?.textContent || '--';
      const projVal = document.getElementById('kpi-projects')?.textContent || '--';
      const tcVal = document.getElementById('kpi-toolchain')?.textContent || '--';
      const stVal = document.getElementById('kpi-storage')?.textContent || '--';
      const md = [
        '| 项目 | 状态 |',
        '| --- | --- |',
        `| 统一 Hub | ${hubVal} |`,
        `| 托管项目 | ${projVal} |`,
        `| 工具链 | ${tcVal} |`,
        `| 持久化存储 | ${stVal} |`,
      ].join('\n');
      try {
        await copyText(md);
        showAlert('已复制 Markdown 环境摘要表格到剪贴板', 'success');
      } catch {
        openLogModal('Markdown 环境摘要', md);
      }
    });
  }

  document.getElementById('btn-refresh-all').addEventListener('click', () => {
    loadConfig();
    loadToolchain();
    loadGitConfig();
    loadSavedCreds();
    loadGhStatus();
    loadHubStatus();
    loadProjects();
  });

  // Initial load + configurable visibility-aware periodic status refresh
  let mainRefreshTimer = null;
  const autoRefreshSel = document.getElementById('auto-refresh-interval');
  function applyAutoRefreshInterval(ms) {
    if (mainRefreshTimer) {
      clearInterval(mainRefreshTimer);
      mainRefreshTimer = null;
    }
    if (ms > 0) {
      mainRefreshTimer = setInterval(() => {
        if (document.hidden) return;
        loadHubStatus();
        loadProjects();
      }, ms);
    }
  }
  const savedInterval = parseInt(localStorage.getItem('aspire_auto_refresh_ms') ?? '15000', 10);
  const effInterval = [0, 15000, 30000, 60000].includes(savedInterval) ? savedInterval : 15000;
  if (autoRefreshSel) {
    autoRefreshSel.value = String(effInterval);
    autoRefreshSel.addEventListener('change', () => {
      const v = parseInt(autoRefreshSel.value, 10) || 0;
      localStorage.setItem('aspire_auto_refresh_ms', String(v));
      applyAutoRefreshInterval(v);
    });
  }
  // Expose a small public surface for modular feature files (assets/js/*.js)
  window.AspireApp = {
    apiCall,
    showAlert,
    escapeHtml,
    copyText,
    openLogModal,
    loadProjects,
    loadConfig,
    loadHubStatus,
    loadToolchain,
    getProjects: () => cachedProjects,
    getConfig: () => currentConfig,
    getCsrfToken: () => csrfToken,
  };

  loadConfig().then(() => {
    loadToolchain();
    loadGitConfig();
    loadSavedCreds();
    loadGhStatus();
    loadHubStatus();
    loadProjects();
  });
  applyAutoRefreshInterval(effInterval);
})();
