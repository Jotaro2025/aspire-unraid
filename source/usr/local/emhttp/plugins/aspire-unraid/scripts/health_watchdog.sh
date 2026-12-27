#!/bin/bash
# ==============================================================================
# Aspire Unraid Plugin - Optional Health Watchdog (for Unraid User Scripts / cron)
# Checks whether the Unified Aspire Hub is alive; if AUTO_START_PROJECTS=true
# and AUTO_START_HUB=true and Hub unexpectedly exited, restarts it and notifies.
# Usage:
#   health_watchdog.sh               # Auto-heal Hub if down + notify
#   health_watchdog.sh --check-only  # Only report status & notify if down
# ==============================================================================
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=env.sh
source "${SCRIPT_DIR}/env.sh"

CHECK_ONLY="false"
[ "${1:-}" = "--check-only" ] && CHECK_ONLY="true"

notify_unraid() {
    local subject="$1"
    local desc="$2"
    local imp="${3:-warning}"
    if [ "${UNRAID_NOTIFY_ENABLED:-false}" = "true" ] && [ -x /usr/local/emhttp/webGui/scripts/notify ]; then
        /usr/local/emhttp/webGui/scripts/notify -e "Aspire & .NET Manager" -s "${subject}" -d "${desc}" -i "${imp}" >/dev/null 2>&1 || true
    fi
}

if ! is_array_started; then
    echo "[watchdog] Array not started; skipping."
    exit 0
fi

HUB_PID_FILE="${RUN_DIR}/hub.pid"
HUB_APPHOST="${HUB_DIR}/apphost.cs"

if [ ! -f "${HUB_APPHOST}" ]; then
    echo "[watchdog] Hub apphost.cs not configured; skipping."
    exit 0
fi

if [ -f "${HUB_PID_FILE}" ]; then
    p="$(cat "${HUB_PID_FILE}" 2>/dev/null || true)"
    if [ -n "${p}" ] && kill -0 "${p}" 2>/dev/null; then
        echo "[watchdog] Unified Aspire Hub is healthy (PID ${p})."
        exit 0
    fi
fi

echo "[watchdog] Unified Aspire Hub is NOT running."
if [ "${CHECK_ONLY}" = "true" ]; then
    notify_unraid "统一 Aspire Hub 未运行" "巡检检测到 Hub 进程已退出，请登录 WebGUI 检查日志。" "warning"
    exit 1
fi

if [ "${AUTO_START_PROJECTS:-false}" = "true" ] && [ "${AUTO_START_HUB:-true}" = "true" ]; then
    echo "[watchdog] Attempting automatic recovery of Unified Aspire Hub..."
    out="$("${SCRIPT_DIR}/hub.sh" start "${DEFAULT_DASHBOARD_PORT_BASE}" "${DEFAULT_DASHBOARD_TOKEN}" "${DASHBOARD_BIND_HOST}" "${ALLOW_UNSECURED_TRANSPORT}" 2>&1 || true)"
    if printf '%s' "${out}" | grep -q '"ok":true'; then
        echo "[watchdog] Hub restarted successfully."
        notify_unraid "统一 Aspire Hub 已自动恢复" "巡检检测到 Hub 异常退出，已自动重新拉起（端口 ${DEFAULT_DASHBOARD_PORT_BASE}）。" "normal"
        exit 0
    else
        echo "[watchdog] Hub auto-recovery failed: ${out}"
        notify_unraid "统一 Aspire Hub 自动恢复失败" "尝试拉起失败，请登录 WebGUI 查看 Hub 日志。" "alert"
        exit 1
    fi
else
    echo "[watchdog] Auto-start is disabled; no restart performed."
    exit 0
fi
