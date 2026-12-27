#!/bin/bash
# ==============================================================================
# Aspire Unraid Plugin - Health Watchdog (for Unraid User Scripts / cron)
# Checks Unified Aspire Hub AND all standalone/Compose projects flagged with
# auto_start=true. Logs to ${LOGS_DIR}/watchdog.log and sends Unraid notifications.
# Usage:
#   health_watchdog.sh               # Auto-heal downed services + notify
#   health_watchdog.sh --check-only  # Only report status & notify if down
# ==============================================================================
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=env.sh
source "${SCRIPT_DIR}/env.sh"

CHECK_ONLY="false"
[ "${1:-}" = "--check-only" ] && CHECK_ONLY="true"

ensure_directories
WATCHDOG_LOG="${LOGS_DIR}/watchdog.log"
rotate_log_if_large "${WATCHDOG_LOG}" 2097152

log_wd() {
    local line="[$(date -Iseconds)] $1"
    echo "${line}"
    echo "${line}" >> "${WATCHDOG_LOG}" 2>/dev/null || true
}

notify_unraid() {
    local subject="$1"
    local desc="$2"
    local imp="${3:-warning}"
    if [ "${UNRAID_NOTIFY_ENABLED:-false}" = "true" ] && [ -x /usr/local/emhttp/webGui/scripts/notify ]; then
        /usr/local/emhttp/webGui/scripts/notify -e "Aspire & .NET Manager" -s "${subject}" -d "${desc}" -i "${imp}" >/dev/null 2>&1 || true
    fi
}

if ! is_array_started; then
    log_wd "[watchdog] Array not started; skipping."
    exit 0
fi

HUB_PID_FILE="${RUN_DIR}/hub.pid"
HUB_APPHOST="${HUB_DIR}/apphost.cs"
ISSUES=0

# 1. Check Unified Aspire Hub
if [ -f "${HUB_APPHOST}" ]; then
    hub_alive="false"
    if [ -f "${HUB_PID_FILE}" ]; then
        p="$(cat "${HUB_PID_FILE}" 2>/dev/null || true)"
        if [ -n "${p}" ] && kill -0 "${p}" 2>/dev/null; then
            hub_alive="true"
            log_wd "[watchdog] Unified Aspire Hub is healthy (PID ${p})."
        fi
    fi

    if [ "${hub_alive}" = "false" ]; then
        ISSUES=$((ISSUES + 1))
        log_wd "[watchdog] Unified Aspire Hub is NOT running."
        if [ "${CHECK_ONLY}" = "true" ]; then
            notify_unraid "统一 Aspire Hub 未运行" "巡检检测到 Hub 进程已退出，请登录 WebGUI 检查日志。" "warning"
        elif [ "${AUTO_START_PROJECTS:-false}" = "true" ] && [ "${AUTO_START_HUB:-true}" = "true" ]; then
            log_wd "[watchdog] Attempting automatic recovery of Unified Aspire Hub..."
            out="$("${SCRIPT_DIR}/hub.sh" start "${DEFAULT_DASHBOARD_PORT_BASE}" "${DEFAULT_DASHBOARD_TOKEN}" "${DASHBOARD_BIND_HOST}" "${ALLOW_UNSECURED_TRANSPORT}" 2>&1 || true)"
            if printf '%s' "${out}" | grep -q '"ok":true'; then
                log_wd "[watchdog] Hub restarted successfully."
                notify_unraid "统一 Aspire Hub 已自动恢复" "巡检检测到 Hub 异常退出，已自动重新拉起（端口 ${DEFAULT_DASHBOARD_PORT_BASE}）。" "normal"
            else
                log_wd "[watchdog] Hub auto-recovery failed: ${out}"
                notify_unraid "统一 Aspire Hub 自动恢复失败" "尝试拉起失败，请登录 WebGUI 查看 Hub 日志。" "alert"
            fi
        else
            log_wd "[watchdog] Hub auto-start disabled; skipping restart."
        fi
    fi
fi

# 2. Check standalone & Docker Compose projects marked with auto_start=true
if [ -f "${PROJECTS_DB}" ] && command -v php >/dev/null 2>&1; then
    php_out="$(CHECK_ONLY="${CHECK_ONLY}" php -r '
        require_once "/usr/local/emhttp/plugins/aspire-unraid/include/config.php";
        $cfg = aspire_load_config();
        $projects = aspire_load_projects();
        $checkOnly = getenv("CHECK_ONLY") === "true";
        $autoGlobal = ($cfg["AUTO_START_PROJECTS"] ?? "false") === "true";
        foreach ($projects as $p) {
            if (($p["mode"] ?? "standalone") === "hub" || empty($p["auto_start"])) continue;
            $id = $p["id"];
            $name = $p["name"] ?? $id;
            $pt = $p["project_type"] ?? "";
            if ($pt === "docker-compose") {
                $st = aspire_run_script("project.sh", ["compose-status", $id, $p["path"] ?? "", $p["compose_file"] ?? ""]);
                if (!empty($st["running"])) {
                    echo "[watchdog] Compose \"{$name}\" is healthy.\n";
                    continue;
                }
                echo "[watchdog] Compose \"{$name}\" is DOWN.\n";
                if (!$checkOnly && $autoGlobal) {
                    $r = aspire_run_script("project.sh", ["compose-start", $id, $p["path"] ?? "", $p["compose_file"] ?? "", aspire_project_data_dir($p, $cfg), "false"]);
                    $ok = !empty($r["ok"]);
                    echo "[watchdog] Compose \"{$name}\" auto-heal: " . ($ok ? "OK" : "FAILED") . "\n";
                    aspire_send_unraid_notify($cfg, $ok ? "Compose 服务已自动恢复: {$name}" : "Compose 服务恢复失败: {$name}", $ok ? "巡检已重新拉起 {$name}" : "请登录 WebGUI 查看日志", $ok ? "normal" : "alert");
                }
            } else {
                $st = aspire_run_script("project.sh", ["status", $id, $p["path"] ?? ""]);
                if (!empty($st["running"])) {
                    echo "[watchdog] Standalone \"{$name}\" is healthy (PID {$st["pid"]}).\n";
                    continue;
                }
                echo "[watchdog] Standalone \"{$name}\" is DOWN.\n";
                if (!$checkOnly && $autoGlobal) {
                    $tok = !empty($p["fixed_token"]) ? $p["fixed_token"] : $cfg["DEFAULT_DASHBOARD_TOKEN"];
                    $port = (string)($p["dashboard_port"] ?? ((int)$cfg["DEFAULT_DASHBOARD_PORT_BASE"] + 1));
                    $r = aspire_run_script("project.sh", ["start", $id, $p["path"], $p["apphost"] ?? "", $port, $tok, $cfg["DASHBOARD_BIND_HOST"], $cfg["ALLOW_UNSECURED_TRANSPORT"], aspire_project_data_dir($p, $cfg)]);
                    $ok = !empty($r["ok"]);
                    echo "[watchdog] Standalone \"{$name}\" auto-heal: " . ($ok ? "OK" : "FAILED") . "\n";
                    aspire_send_unraid_notify($cfg, $ok ? "独立项目已自动恢复: {$name}" : "独立项目恢复失败: {$name}", $ok ? "巡检已重新拉起 {$name}" : "请登录 WebGUI 查看日志", $ok ? "normal" : "alert");
                }
            }
        }
    ' 2>&1 || true)"
    if [ -n "${php_out}" ]; then
        while IFS= read -r l; do
            [ -n "${l}" ] && log_wd "${l}"
        done <<< "${php_out}"
    fi
fi

log_wd "[watchdog] Check completed."
exit 0
