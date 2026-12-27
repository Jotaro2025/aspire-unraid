#!/bin/bash
# ==============================================================================
# Aspire Unraid Plugin - Unified Aspire Hub AppHost Manager
# Runs a single persistent Aspire AppHost (apphost.cs) that orchestrates
# multiple projects under ONE fixed Dashboard port and ONE fixed browser token.
# ==============================================================================
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=env.sh
source "${SCRIPT_DIR}/env.sh"

ACTION="${1:-status}"
shift || true

json_escape() {
    local s="${1:-}"
    s="${s//\\/\\\\}"
    s="${s//\"/\\\"}"
    s="${s//$'\n'/\\n}"
    s="${s//$'\r'/}"
    s="${s//$'\t'/\\t}"
    printf '%s' "$s"
}

HUB_PID_FILE="${RUN_DIR}/hub.pid"
HUB_LOG_FILE="${LOGS_DIR}/hub.log"
HUB_APPHOST="${HUB_DIR}/apphost.cs"

cmd_status() {
    local running="false"
    local pid=0
    local uptime=""
    local apphost_exists="false"

    if [ -f "${HUB_APPHOST}" ]; then
        apphost_exists="true"
    fi

    if [ -f "${HUB_PID_FILE}" ]; then
        local p
        p="$(cat "${HUB_PID_FILE}" 2>/dev/null || true)"
        if [ -n "${p}" ] && kill -0 "${p}" 2>/dev/null; then
            running="true"
            pid="${p}"
            uptime="$(ps -o etime= -p "${p}" 2>/dev/null | xargs || true)"
        else
            rm -f "${HUB_PID_FILE}"
        fi
    fi

    echo "{\"ok\":true,\"running\":${running},\"pid\":${pid},\"uptime\":\"$(json_escape "${uptime}")\",\"hub_dir\":\"$(json_escape "${HUB_DIR}")\",\"apphost_exists\":${apphost_exists}}"
}

cmd_start() {
    local dashboard_port="${1:-${DEFAULT_DASHBOARD_PORT_BASE}}"
    local fixed_token="${2:-${DEFAULT_DASHBOARD_TOKEN}}"
    local bind_host="${3:-${DASHBOARD_BIND_HOST}}"
    local allow_unsecured="${4:-${ALLOW_UNSECURED_TRANSPORT}}"

    ensure_directories

    if ! command -v dotnet >/dev/null 2>&1; then
        echo '{"ok":false,"error":"未检测到 .NET SDK，请先在「环境与 .NET 版本」中安装 .NET 10.0+ SDK。"}'
        exit 1
    fi
    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"未检测到 Aspire CLI，请先在「环境与 .NET 版本」中安装 Aspire CLI。"}'
        exit 1
    fi
    if [ ! -f "${HUB_APPHOST}" ]; then
        echo '{"ok":false,"error":"Hub apphost.cs 尚未生成，请先同步编排清单。"}'
        exit 1
    fi

    if [ -f "${HUB_PID_FILE}" ]; then
        local existing_pid
        existing_pid="$(cat "${HUB_PID_FILE}" 2>/dev/null || true)"
        if [ -n "${existing_pid}" ] && kill -0 "${existing_pid}" 2>/dev/null; then
            echo "{\"ok\":true,\"already_running\":true,\"pid\":${existing_pid},\"port\":${dashboard_port}}"
            exit 0
        fi
        rm -f "${HUB_PID_FILE}"
    fi

    local otlp_port=$((dashboard_port + 1000))
    local resource_port=$((dashboard_port + 2000))

    export ASPNETCORE_URLS="http://${bind_host}:${dashboard_port}"
    export DOTNET_DASHBOARD_OTLP_ENDPOINT_URL="http://localhost:${otlp_port}"
    export DOTNET_RESOURCE_SERVICE_ENDPOINT_URL="http://localhost:${resource_port}"
    export ASPIRE_ALLOW_UNSECURED_TRANSPORT="${allow_unsecured}"
    export ASPNETCORE_ENVIRONMENT="Development"
    export DOTNET_ENVIRONMENT="Development"
    if [ -n "${fixed_token}" ]; then
        export DOTNET_DASHBOARD_FRONTEND_BROWSERTOKEN="${fixed_token}"
    fi

    rotate_log_if_large "${HUB_LOG_FILE}"
    {
        echo "============================================================"
        echo "[$(date -Iseconds)] Starting Unified Aspire Hub AppHost"
        echo "Hub Dir:   ${HUB_DIR}"
        echo "AppHost:   ${HUB_APPHOST}"
        echo "Dashboard: http://${bind_host}:${dashboard_port}"
        echo "============================================================"
    } > "${HUB_LOG_FILE}"

    # Pre-build any Hub .csproj targets inside env.sh (with DOTNET_ROOT, NUGET_PACKAGES & proxy)
    # so Aspire DCP never hits missing bin/ outputs on freshly cloned projects.
    while IFS= read -r csproj_path; do
        [ -z "${csproj_path}" ] && continue
        if [ -f "${csproj_path}" ]; then
            local proj_dir
            proj_dir="$(dirname "${csproj_path}")"
            if [ ! -d "${proj_dir}/bin" ] || [ -z "$(find "${proj_dir}/bin" -maxdepth 3 -type f -name '*.dll' 2>/dev/null | head -n 1)" ]; then
                echo "[$(date -Iseconds)] Pre-building ${csproj_path}..." >> "${HUB_LOG_FILE}"
                dotnet build "${csproj_path}" >> "${HUB_LOG_FILE}" 2>&1 || true
            fi
        fi
    done < <(grep -oE 'AddDotnetProject\("[^"]+",\s*"[^"]+\.csproj"' "${HUB_APPHOST}" 2>/dev/null | sed -E 's/.*"([^"]+\.csproj)"$/\1/' || true)

    # Start in its own process group (setsid) so stop can cleanly kill the entire tree

    (
        cd "${HUB_DIR}" || exit 1
        exec setsid aspire run --apphost "${HUB_APPHOST}" --non-interactive >> "${HUB_LOG_FILE}" 2>&1
    ) </dev/null >/dev/null 2>&1 &

    local child_pid=$!
    echo "${child_pid}" > "${HUB_PID_FILE}"

    sleep 1
    if kill -0 "${child_pid}" 2>/dev/null; then
        echo "{\"ok\":true,\"pid\":${child_pid},\"port\":${dashboard_port}}"
    else
        rm -f "${HUB_PID_FILE}"
        echo "{\"ok\":false,\"error\":\"Unified Hub exited immediately after start\",\"log\":\"$(json_escape "$(tail -n 60 "${HUB_LOG_FILE}")")\"}"
        exit 1
    fi
}

strip_ansi() {
    sed -E 's/\x1B\[[0-9;]*[a-zA-Z]//g'
}

cmd_stop() {
    if command -v aspire >/dev/null 2>&1 && [ -f "${HUB_APPHOST}" ]; then
        aspire stop --apphost "${HUB_APPHOST}" --non-interactive --nologo >/dev/null 2>&1 || true
    fi

    if [ ! -f "${HUB_PID_FILE}" ]; then
        echo '{"ok":true,"stopped":true,"message":"Hub is not running"}'
        exit 0
    fi

    local pid
    pid="$(cat "${HUB_PID_FILE}" 2>/dev/null || true)"
    if [ -n "${pid}" ] && kill -0 "${pid}" 2>/dev/null; then
        kill -TERM -"${pid}" 2>/dev/null || kill -TERM "${pid}" 2>/dev/null || true
        for _ in 1 2 3 4 5 6 7 8 9 10; do
            if ! kill -0 "${pid}" 2>/dev/null; then
                break
            fi
            sleep 0.5
        done
        if kill -0 "${pid}" 2>/dev/null; then
            kill -KILL -"${pid}" 2>/dev/null || kill -KILL "${pid}" 2>/dev/null || true
        fi
    fi

    rm -f "${HUB_PID_FILE}"
    echo '{"ok":true,"stopped":true}'
}

cmd_logs() {
    local lines="${1:-150}"
    if [ -f "${HUB_LOG_FILE}" ]; then
        local content
        content="$(tail -n "${lines}" "${HUB_LOG_FILE}" 2>/dev/null | strip_ansi || true)"
        echo "{\"ok\":true,\"log\":\"$(json_escape "${content}")\"}"
    else
        echo '{"ok":true,"log":"(Hub 暂无日志)"}'
    fi
}

cmd_describe() {
    if ! command -v aspire >/dev/null 2>&1 || [ ! -f "${HUB_APPHOST}" ]; then
        echo '{"ok":true,"resources":[]}'
        exit 0
    fi
    local out
    if out="$(aspire describe --apphost "${HUB_APPHOST}" --format json --non-interactive --nologo 2>/dev/null)"; then
        if [ -n "${out}" ]; then
            printf '%s\n' "${out}"
            exit 0
        fi
    fi
    echo '{"ok":true,"resources":[]}'
}

cmd_describe_mermaid() {
    if ! command -v aspire >/dev/null 2>&1 || [ ! -f "${HUB_APPHOST}" ]; then
        echo '{"ok":false,"error":"Aspire CLI 或 Hub apphost.cs 不可用。"}'
        exit 1
    fi
    local out
    if out="$(aspire describe --apphost "${HUB_APPHOST}" --format mermaid --non-interactive --nologo 2>&1 | strip_ansi)"; then
        echo "{\"ok\":true,\"mermaid\":\"$(json_escape "${out}")\"}"
    else
        echo "{\"ok\":false,\"error\":\"导出 Mermaid 图失败（请确认统一 Hub 正在运行且 Aspire CLI >= 17.0）\",\"log\":\"$(json_escape "${out}")\"}"
        exit 1
    fi
}

cmd_resource() {
    local res_name="${1:-}"
    local res_cmd="${2:-}"
    if [ -z "${res_name}" ] || [[ ! "${res_cmd}" =~ ^(start|stop|restart)$ ]]; then
        echo '{"ok":false,"error":"Invalid resource name or command (must be start/stop/restart)."}'
        exit 1
    fi
    if ! command -v aspire >/dev/null 2>&1 || [ ! -f "${HUB_APPHOST}" ]; then
        echo '{"ok":false,"error":"Aspire CLI or Hub apphost.cs is not available."}'
        exit 1
    fi
    local out
    if out="$(aspire resource "${res_name}" "${res_cmd}" --apphost "${HUB_APPHOST}" --non-interactive --nologo 2>&1 | strip_ansi)"; then
        echo "{\"ok\":true,\"resource\":\"$(json_escape "${res_name}")\",\"command\":\"$(json_escape "${res_cmd}")\",\"log\":\"$(json_escape "${out}")\"}"
    else
        echo "{\"ok\":false,\"error\":\"Resource command '${res_cmd}' failed\",\"log\":\"$(json_escape "${out}")\"}"
        exit 1
    fi
}

cmd_resource_logs() {
    local res_name="${1:-}"
    local lines="${2:-150}"
    if [ -z "${res_name}" ]; then
        echo '{"ok":false,"error":"Resource name is required."}'
        exit 1
    fi
    if ! command -v aspire >/dev/null 2>&1 || [ ! -f "${HUB_APPHOST}" ]; then
        echo '{"ok":false,"error":"Aspire CLI or Hub apphost.cs is not available."}'
        exit 1
    fi
    local out
    out="$(aspire logs "${res_name}" --apphost "${HUB_APPHOST}" --tail "${lines}" --timestamps --non-interactive --nologo 2>&1 | strip_ansi || true)"
    echo "{\"ok\":true,\"log\":\"$(json_escape "${out:-'(暂无运行日志)'}")\"}"
}

cmd_publish() {
    if ! command -v aspire >/dev/null 2>&1 || [ ! -f "${HUB_APPHOST}" ]; then
        echo '{"ok":false,"error":"Aspire CLI 或 Hub apphost.cs 不可用。"}'
        exit 1
    fi
    local out_dir="${APPDATA_DIR}/hub/publish-output"
    mkdir -p "${out_dir}"
    local out
    if out="$(aspire publish --apphost "${HUB_APPHOST}" --output-path "${out_dir}" --non-interactive --nologo 2>&1 | strip_ansi)"; then
        local files
        files="$(find "${out_dir}" -maxdepth 3 -type f 2>/dev/null | sort | head -n 50 || true)"
        echo "{\"ok\":true,\"output_dir\":\"$(json_escape "${out_dir}")\",\"files\":\"$(json_escape "${files}")\",\"log\":\"$(json_escape "${out}")\"}"
    else
        echo "{\"ok\":false,\"error\":\"aspire publish 执行失败（请确认已在 apphost.cs 或自定义 C# 中添加发布器集成，如 Aspire.Hosting.Docker / Kubernetes）\",\"output_dir\":\"$(json_escape "${out_dir}")\",\"log\":\"$(json_escape "${out}")\"}"
        exit 1
    fi
}

cmd_validate() {
    if ! command -v dotnet >/dev/null 2>&1 || [ ! -f "${HUB_APPHOST}" ]; then
        echo '{"ok":false,"error":"dotnet SDK 或 Hub apphost.cs 不可用。"}'
        exit 1
    fi
    local out
    if out="$(dotnet build "${HUB_APPHOST}" --nologo 2>&1 | strip_ansi)"; then
        echo "{\"ok\":true,\"log\":\"$(json_escape "${out}")\"}"
    else
        echo "{\"ok\":false,\"error\":\"Hub apphost.cs 编译语法检查未通过，请检查自定义 C# 片段或依赖配置\",\"log\":\"$(json_escape "${out}")\"}"
        exit 1
    fi
}

case "${ACTION}" in
    status)        cmd_status ;;
    start)         cmd_start "$@" ;;
    stop)          cmd_stop ;;
    logs)          cmd_logs "$@" ;;
    describe)      cmd_describe ;;
    mermaid)       cmd_describe_mermaid ;;
    publish)       cmd_publish ;;
    validate)      cmd_validate ;;
    resource)      cmd_resource "$@" ;;
    resource-logs) cmd_resource_logs "$@" ;;
    *)
        echo "{\"ok\":false,\"error\":\"Unknown hub action: $(json_escape "${ACTION}")\"}"
        exit 1
        ;;
esac
