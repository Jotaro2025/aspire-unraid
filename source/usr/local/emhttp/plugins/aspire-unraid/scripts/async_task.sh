#!/bin/bash
# ==============================================================================
# Aspire Unraid Plugin - Background Async Task Runner
# Runs long-running scripts (SDK install, Docker build/pull, Git clone) in the
# background so Unraid Nginx never hits 504 timeout, and allows live log polling.
# ==============================================================================
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=env.sh
source "${SCRIPT_DIR}/env.sh"

ACTION="${1:-}"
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

cmd_start() {
    local task_id="${1:-}"
    local live_log="${2:-}"
    local target_script="${3:-}"
    shift 3 || true

    if [[ ! "${task_id}" =~ ^[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"Invalid task_id"}'
        exit 1
    fi
    if [[ ! "${target_script}" =~ ^[a-zA-Z0-9_-]+\.sh$ ]] || [ ! -f "${SCRIPT_DIR}/${target_script}" ]; then
        echo '{"ok":false,"error":"Invalid target script"}'
        exit 1
    fi

    ensure_directories
    # Auto-prune stale completed task artifacts older than 60 minutes in RAM tmpfs (/var/run)
    find "${RUN_DIR}" -maxdepth 1 -type f -name 'task_*' -mmin +60 -delete 2>/dev/null || true
    local log_file="${RUN_DIR}/task_${task_id}.log"
    local out_file="${RUN_DIR}/task_${task_id}.out"
    local done_file="${RUN_DIR}/task_${task_id}.done"
    local pid_file="${RUN_DIR}/task_${task_id}.pid"
    local meta_file="${RUN_DIR}/task_${task_id}.live"

    rm -f "${log_file}" "${out_file}" "${done_file}" "${pid_file}" "${meta_file}"
    [ -n "${live_log}" ] && printf '%s\n' "${live_log}" > "${meta_file}"
    printf '[%s] Starting async task %s (%s %s)...\n' "$(date -Iseconds)" "${task_id}" "${target_script}" "${1:-}" > "${log_file}"

    (
        /bin/bash "${SCRIPT_DIR}/${target_script}" "$@" > "${out_file}" 2>> "${log_file}"
        ec=$?
        printf '%d\n' "${ec}" > "${done_file}"
    ) </dev/null >/dev/null 2>&1 &

    local cpid=$!
    echo "${cpid}" > "${pid_file}"
    echo "{\"ok\":true,\"task_id\":\"$(json_escape "${task_id}")\",\"pid\":${cpid}}"
}

cmd_poll() {
    local task_id="${1:-}"
    local lines="${2:-150}"
    if [[ ! "${task_id}" =~ ^[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"Invalid task_id"}'
        exit 1
    fi

    local log_file="${RUN_DIR}/task_${task_id}.log"
    local out_file="${RUN_DIR}/task_${task_id}.out"
    local done_file="${RUN_DIR}/task_${task_id}.done"
    local pid_file="${RUN_DIR}/task_${task_id}.pid"

    local done_flag="false"
    local exit_code=0
    if [ -f "${done_file}" ]; then
        done_flag="true"
        exit_code="$(cat "${done_file}" 2>/dev/null || echo 1)"
    elif [ -f "${pid_file}" ]; then
        local p
        p="$(cat "${pid_file}" 2>/dev/null || true)"
        if [ -n "${p}" ] && ! kill -0 "${p}" 2>/dev/null; then
            done_flag="true"
            exit_code=1
        fi
    fi

    local log_tail=""
    local meta_file="${RUN_DIR}/task_${task_id}.live"
    local live_path=""
    [ -f "${meta_file}" ] && live_path="$(cat "${meta_file}" 2>/dev/null || true)"
    if [ -n "${live_path}" ] && [ -f "${live_path}" ]; then
        log_tail="$(tail -n "${lines}" "${live_path}" 2>/dev/null || true)"
    elif [ -f "${log_file}" ]; then
        log_tail="$(tail -n "${lines}" "${log_file}" 2>/dev/null || true)"
    fi

    local result_json="null"
    if [ "${done_flag}" = "true" ] && [ -f "${out_file}" ]; then
        local raw_out
        raw_out="$(cat "${out_file}" 2>/dev/null || true)"
        if [[ "${raw_out}" == \{* ]]; then
            result_json="${raw_out}"
        else
            log_tail="${log_tail}"$'\n'"${raw_out}"
        fi
    fi

    printf '{"ok":true,"done":%s,"exit_code":%d,"log":"%s","result":%s}\n' \
        "${done_flag}" "${exit_code:-0}" "$(json_escape "${log_tail}")" "${result_json}"
}

case "${ACTION}" in
    start) cmd_start "$@" ;;
    poll)  cmd_poll "$@" ;;
    *)
        echo "{\"ok\":false,\"error\":\"Unknown async_task action: $(json_escape "${ACTION}")\"}"
        exit 1
        ;;
esac
