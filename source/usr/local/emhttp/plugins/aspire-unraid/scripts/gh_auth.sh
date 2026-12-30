#!/bin/bash
# ==============================================================================
# Aspire Unraid Plugin - Isolated GitHub CLI (gh) Manager & Device OAuth Flow
# Installs official static linux_amd64 gh binary into persistent appdata and
# stores OAuth tokens in ${GH_CONFIG_DIR} without touching host /root/.config.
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

GH_LOGIN_LOG="${RUN_DIR}/gh-login.log"
GH_LOGIN_PID="${RUN_DIR}/gh-login.pid"

# Inherit proxy configured in isolated Git settings so gh and curl work behind proxy
if command -v git >/dev/null 2>&1 && [ -f "${GIT_CONFIG_GLOBAL}" ]; then
    _git_http_proxy="$(git config --file "${GIT_CONFIG_GLOBAL}" --get http.proxy 2>/dev/null || true)"
    _git_https_proxy="$(git config --file "${GIT_CONFIG_GLOBAL}" --get https.proxy 2>/dev/null || true)"
    [ -n "${_git_http_proxy}" ] && export HTTP_PROXY="${_git_http_proxy}" http_proxy="${_git_http_proxy}"
    [ -n "${_git_https_proxy}" ] && export HTTPS_PROXY="${_git_https_proxy}" https_proxy="${_git_https_proxy}"
    [ -z "${HTTPS_PROXY:-}" ] && [ -n "${HTTP_PROXY:-}" ] && export HTTPS_PROXY="${HTTP_PROXY}" https_proxy="${HTTP_PROXY}"
fi

cmd_status() {
    local installed="false"
    local version=""
    local logged_in="false"
    local user=""

    if command -v gh >/dev/null 2>&1; then
        installed="true"
        version="$(gh --version 2>/dev/null | head -n 1 || true)"
        if gh auth status --hostname github.com >/dev/null 2>&1; then
            logged_in="true"
            user="$(gh api user --jq '.login' 2>/dev/null || gh auth status --hostname github.com 2>&1 | grep -oE 'account [^ ]+' | awk '{print $2}' | head -n 1 || true)"
        fi
    fi

    echo "{\"ok\":true,\"installed\":${installed},\"version\":\"$(json_escape "${version}")\",\"logged_in\":${logged_in},\"user\":\"$(json_escape "${user}")\"}"
}

cmd_install() {
    ensure_directories
    local log_file="${LOGS_DIR}/install-gh.log"
    (
        echo "[$(date -Iseconds)] Resolving latest GitHub CLI (gh) release for linux_amd64..."
        local tag
        tag="$(curl -fsSL https://api.github.com/repos/cli/cli/releases/latest | grep -oE '"tag_name"[[:space:]]*:[[:space:]]*"v[^"]+"' | head -n 1 | sed -E 's/.*"v([^"]+)"/\1/' || true)"
        if [ -z "${tag}" ]; then
            echo "Failed to resolve latest gh version from GitHub API."
            exit 1
        fi
        local url="https://github.com/cli/cli/releases/download/v${tag}/gh_${tag}_linux_amd64.tar.gz"
        local sums_url="https://github.com/cli/cli/releases/download/v${tag}/gh_${tag}_checksums.txt"
        local tmp_dir="${TOOLCHAIN_DIR}/gh_tmp"
        rm -rf "${tmp_dir}"
        mkdir -p "${tmp_dir}" "${GH_BIN_DIR}"
        echo "Downloading ${url}..."
        curl -fsSL "${url}" -o "${tmp_dir}/gh.tar.gz"
        echo "Downloading checksum manifest ${sums_url}..."
        if ! curl -fsSL "${sums_url}" -o "${tmp_dir}/checksums.txt"; then
            echo "Integrity check failed: unable to fetch checksums.txt; aborting gh installation."
            exit 1
        fi
        local expected actual
        expected="$(awk -v f="gh_${tag}_linux_amd64.tar.gz" '$2 == f || $2 == ("*" f) { print $1; exit }' "${tmp_dir}/checksums.txt" || true)"
        actual="$(sha256sum "${tmp_dir}/gh.tar.gz" | awk '{print $1}')"
        if [ -z "${expected}" ] || [ "${expected}" != "${actual}" ]; then
            echo "Integrity check FAILED for gh_${tag}_linux_amd64.tar.gz (expected=${expected:-missing}, actual=${actual})"
            rm -rf "${tmp_dir}"
            exit 1
        fi
        echo "SHA256 verified: ${actual}"
        tar -xzf "${tmp_dir}/gh.tar.gz" -C "${tmp_dir}"
        cp -f "${tmp_dir}/gh_${tag}_linux_amd64/bin/gh" "${GH_BIN_DIR}/gh"
        chmod +x "${GH_BIN_DIR}/gh"
        rm -rf "${tmp_dir}"
        echo "[$(date -Iseconds)] gh v${tag} installed to ${GH_BIN_DIR}/gh"
    ) > "${log_file}" 2>&1 || true

    if command -v gh >/dev/null 2>&1; then
        local ver
        ver="$(gh --version 2>/dev/null | head -n 1 || true)"
        echo "{\"ok\":true,\"version\":\"$(json_escape "${ver}")\",\"log\":\"$(json_escape "$(tail -n 30 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"GitHub CLI 安装失败\",\"log\":\"$(json_escape "$(tail -n 50 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_login_start() {
    ensure_directories
    if ! command -v gh >/dev/null 2>&1; then
        echo '{"ok":false,"error":"尚未安装 GitHub CLI (gh)，请先点击「安装 gh」。"}'
        exit 1
    fi

    # Terminate any previous pending login process
    if [ -f "${GH_LOGIN_PID}" ]; then
        local old_pid
        old_pid="$(cat "${GH_LOGIN_PID}" 2>/dev/null || true)"
        if [ -n "${old_pid}" ] && kill -0 "${old_pid}" 2>/dev/null; then
            kill -TERM "${old_pid}" 2>/dev/null || true
        fi
        rm -f "${GH_LOGIN_PID}"
    fi

    rm -f "${GH_LOGIN_LOG}"
    touch "${GH_LOGIN_LOG}"

    # Start gh device OAuth login non-interactively in background (BROWSER=true prevents xdg-open error)
    (
        printf '\n' | BROWSER=true GH_PROMPT_DISABLED=0 gh auth login --hostname github.com --git-protocol https --web --scopes "repo,read:org" > "${GH_LOGIN_LOG}" 2>&1
        if gh auth status --hostname github.com >/dev/null 2>&1; then
            # Wire gh git-credential helper into isolated GIT_CONFIG_GLOBAL
            gh auth setup-git --hostname github.com >> "${GH_LOGIN_LOG}" 2>&1 || true
        fi
    ) </dev/null >/dev/null 2>&1 &

    local pid=$!
    echo "${pid}" > "${GH_LOGIN_PID}"

    # Wait up to 8s for gh to print the 8-char device code (XXXX-XXXX)
    local code=""
    for _ in $(seq 1 16); do
        code="$(grep -oE '[A-Z0-9]{4}-[A-Z0-9]{4}' "${GH_LOGIN_LOG}" 2>/dev/null | head -n 1 || true)"
        if [ -n "${code}" ]; then
            break
        fi
        sleep 0.5
    done

    if [ -n "${code}" ]; then
        echo "{\"ok\":true,\"code\":\"$(json_escape "${code}")\",\"url\":\"https://github.com/login/device\"}"
    else
        echo "{\"ok\":false,\"error\":\"未能获取 GitHub 设备码，请检查 Unraid 网络是否可访问 github.com\",\"log\":\"$(json_escape "$(cat "${GH_LOGIN_LOG}" 2>/dev/null || true)")\"}"
        exit 1
    fi
}

cmd_login_poll() {
    if ! command -v gh >/dev/null 2>&1; then
        echo '{"ok":false,"error":"gh not installed"}'
        exit 1
    fi
    if gh auth status --hostname github.com >/dev/null 2>&1; then
        # Ensure isolated git config uses gh credential helper
        gh auth setup-git --hostname github.com >/dev/null 2>&1 || true
        local user
        user="$(gh api user --jq '.login' 2>/dev/null || true)"
        echo "{\"ok\":true,\"logged_in\":true,\"user\":\"$(json_escape "${user}")\"}"
        exit 0
    fi
    local running="false"
    if [ -f "${GH_LOGIN_PID}" ]; then
        local pid
        pid="$(cat "${GH_LOGIN_PID}" 2>/dev/null || true)"
        if [ -n "${pid}" ] && kill -0 "${pid}" 2>/dev/null; then
            running="true"
        fi
    fi
    echo "{\"ok\":true,\"logged_in\":false,\"pending\":${running}}"
}

cmd_logout() {
    if command -v gh >/dev/null 2>&1; then
        printf 'y\n' | gh auth logout --hostname github.com >/dev/null 2>&1 || true
    fi
    rm -f "${GH_CONFIG_DIR}/hosts.yml" "${GH_LOGIN_LOG}" "${GH_LOGIN_PID}"
    if command -v git >/dev/null 2>&1 && [ -f "${GIT_CONFIG_GLOBAL}" ]; then
        git config --file "${GIT_CONFIG_GLOBAL}" --unset-all credential.https://github.com.helper 2>/dev/null || true
    fi
    echo '{"ok":true,"logged_out":true}'
}

cmd_repos() {
    if ! command -v gh >/dev/null 2>&1; then
        echo '{"ok":false,"error":"gh not installed"}'
        exit 1
    fi
    if ! gh auth status --hostname github.com >/dev/null 2>&1; then
        echo '{"ok":false,"error":"尚未登录 GitHub"}'
        exit 1
    fi
    local json_out
    if json_out="$(gh repo list --limit 100 --json nameWithOwner,url,isPrivate,description 2>/dev/null)"; then
        echo "{\"ok\":true,\"repos\":${json_out:-[]}}"
    else
        echo '{"ok":false,"error":"获取 GitHub 仓库列表失败"}'
        exit 1
    fi
}

case "${ACTION}" in
    status)      cmd_status ;;
    install)     cmd_install ;;
    login-start) cmd_login_start ;;
    login-poll)  cmd_login_poll ;;
    logout)      cmd_logout ;;
    repos)       cmd_repos ;;
    *)
        echo "{\"ok\":false,\"error\":\"Unknown gh_auth action: $(json_escape "${ACTION}")\"}"
        exit 1
        ;;
esac
