#!/bin/bash
# ==============================================================================
# Aspire Unraid Plugin - Isolated Git Configuration & SSH Key Manager
# All settings are persisted in ${GIT_CONFIG_GLOBAL} and ${GIT_SSH_DIR}
# without modifying host /root/.gitconfig or /root/.ssh.
# ==============================================================================
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=env.sh
source "${SCRIPT_DIR}/env.sh"

ACTION="${1:-get}"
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

git_get() {
    local key="$1"
    if command -v git >/dev/null 2>&1 && [ -f "${GIT_CONFIG_GLOBAL}" ]; then
        git config --file "${GIT_CONFIG_GLOBAL}" --get "${key}" 2>/dev/null || true
    fi
}

git_set_or_unset() {
    local key="$1"
    local val="$2"
    if [ -n "${val}" ]; then
        git config --file "${GIT_CONFIG_GLOBAL}" "${key}" "${val}"
    else
        git config --file "${GIT_CONFIG_GLOBAL}" --unset-all "${key}" 2>/dev/null || true
    fi
}

cmd_get() {
    ensure_directories
    local git_installed="false"
    command -v git >/dev/null 2>&1 && git_installed="true"

    local user_name user_email default_branch pull_rebase autocrlf http_proxy https_proxy ssl_verify safe_dir cred_helper
    user_name="$(git_get user.name)"
    user_email="$(git_get user.email)"
    default_branch="$(git_get init.defaultBranch)"
    [ -z "${default_branch}" ] && default_branch="main"
    pull_rebase="$(git_get pull.rebase)"
    [ -z "${pull_rebase}" ] && pull_rebase="false"
    autocrlf="$(git_get core.autocrlf)"
    [ -z "${autocrlf}" ] && autocrlf="input"
    http_proxy="$(git_get http.proxy)"
    https_proxy="$(git_get https.proxy)"
    ssl_verify="$(git_get http.sslVerify)"
    [ -z "${ssl_verify}" ] && ssl_verify="true"
    safe_dir="$(git_get safe.directory)"
    cred_helper="$(git_get credential.helper)"

    local store_creds="false"
    if [[ "${cred_helper}" == store* ]]; then
        store_creds="true"
    fi

    local ssh_exists="false"
    local ssh_pub=""
    if [ -f "${GIT_SSH_DIR}/id_ed25519.pub" ]; then
        ssh_exists="true"
        ssh_pub="$(cat "${GIT_SSH_DIR}/id_ed25519.pub" 2>/dev/null || true)"
    fi

    local cred_count=0
    if [ -f "${GIT_CREDENTIALS_FILE}" ]; then
        cred_count="$(grep -c '://' "${GIT_CREDENTIALS_FILE}" 2>/dev/null || echo 0)"
    fi

    cat <<EOF
{
  "ok": true,
  "git_installed": ${git_installed},
  "config_file": "$(json_escape "${GIT_CONFIG_GLOBAL}")",
  "user_name": "$(json_escape "${user_name}")",
  "user_email": "$(json_escape "${user_email}")",
  "default_branch": "$(json_escape "${default_branch}")",
  "pull_rebase": "$(json_escape "${pull_rebase}")",
  "autocrlf": "$(json_escape "${autocrlf}")",
  "http_proxy": "$(json_escape "${http_proxy}")",
  "https_proxy": "$(json_escape "${https_proxy}")",
  "ssl_verify": "$(json_escape "${ssl_verify}")",
  "safe_directory_all": $([ "${safe_dir}" = "*" ] && echo "true" || echo "false"),
  "store_credentials": ${store_creds},
  "saved_credentials_count": ${cred_count},
  "ssh_exists": ${ssh_exists},
  "ssh_public_key": "$(json_escape "${ssh_pub}")"
}
EOF
}

cmd_set() {
    ensure_directories
    if ! command -v git >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Git is not installed yet. Please install Git in the Toolchain tab first."}'
        exit 1
    fi

    local user_name="${1:-}"
    local user_email="${2:-}"
    local default_branch="${3:-main}"
    local pull_rebase="${4:-false}"
    local autocrlf="${5:-input}"
    local http_proxy="${6:-}"
    local https_proxy="${7:-}"
    local ssl_verify="${8:-true}"
    local safe_dir_all="${9:-true}"
    local store_creds="${10:-false}"

    git_set_or_unset "user.name" "${user_name}"
    git_set_or_unset "user.email" "${user_email}"
    git_set_or_unset "init.defaultBranch" "${default_branch}"
    git_set_or_unset "pull.rebase" "${pull_rebase}"
    git_set_or_unset "core.autocrlf" "${autocrlf}"
    git_set_or_unset "http.proxy" "${http_proxy}"
    git_set_or_unset "https.proxy" "${https_proxy}"
    git_set_or_unset "http.sslVerify" "${ssl_verify}"

    if [ "${safe_dir_all}" = "true" ]; then
        git_set_or_unset "safe.directory" "*"
    else
        git_set_or_unset "safe.directory" ""
    fi

    if [ "${store_creds}" = "true" ]; then
        touch "${GIT_CREDENTIALS_FILE}"
        chmod 600 "${GIT_CREDENTIALS_FILE}"
        git_set_or_unset "credential.helper" "store --file=${GIT_CREDENTIALS_FILE}"
    else
        git_set_or_unset "credential.helper" ""
    fi

    cmd_get
}

cmd_gen_ssh() {
    ensure_directories
    local comment="${1:-aspire-unraid}"
    local overwrite="${2:-false}"

    if ! command -v ssh-keygen >/dev/null 2>&1; then
        echo '{"ok":false,"error":"ssh-keygen is not available on this host."}'
        exit 1
    fi

    local key_path="${GIT_SSH_DIR}/id_ed25519"
    if [ -f "${key_path}" ] && [ "${overwrite}" != "true" ]; then
        echo '{"ok":false,"error":"SSH key already exists. Enable overwrite to regenerate."}'
        exit 1
    fi

    rm -f "${key_path}" "${key_path}.pub"
    if ssh-keygen -t ed25519 -N "" -C "${comment}" -f "${key_path}" >/dev/null 2>&1; then
        chmod 600 "${key_path}"
        chmod 644 "${key_path}.pub"
        local pub
        pub="$(cat "${key_path}.pub")"
        echo "{\"ok\":true,\"ssh_public_key\":\"$(json_escape "${pub}")\"}"
    else
        echo '{"ok":false,"error":"Failed to generate ed25519 SSH key."}'
        exit 1
    fi
}

cmd_clear_creds() {
    ensure_directories
    rm -f "${GIT_CREDENTIALS_FILE}"
    echo '{"ok":true,"message":"Saved Git credentials cleared."}'
}

cmd_list_creds() {
    ensure_directories
    if [ ! -f "${GIT_CREDENTIALS_FILE}" ]; then
        echo '{"ok":true,"credentials":[]}'
        exit 0
    fi
    local items=""
    local first=1
    while IFS= read -r line; do
        [ -z "${line}" ] && continue
        # Format: https://user:token@host
        if [[ "${line}" =~ ^(https?)://([^:]+):([^@]+)@([^/]+) ]]; then
            local scheme="${BASH_REMATCH[1]}"
            local user="${BASH_REMATCH[2]}"
            local host="${BASH_REMATCH[4]}"
            [ "${first}" -eq 0 ] && items="${items},"
            first=0
            items="${items}{\"scheme\":\"$(json_escape "${scheme}")\",\"username\":\"$(json_escape "${user}")\",\"host\":\"$(json_escape "${host}")\"}"
        fi
    done < "${GIT_CREDENTIALS_FILE}"
    echo "{\"ok\":true,\"credentials\":[${items}]}"
}

cmd_add_cred() {
    ensure_directories
    local host="${1:-}"
    local user="${2:-oauth2}"
    local token="${3:-}"
    local scheme="${4:-https}"

    # Strip protocol/path if user pasted a full URL
    host="${host#https://}"
    host="${host#http://}"
    host="${host%%/*}"

    if [ -z "${host}" ] || [ -z "${token}" ]; then
        echo '{"ok":false,"error":"Host 和 Personal Access Token 不能为空。"}'
        exit 1
    fi
    if [[ ! "${host}" =~ ^[a-zA-Z0-9._:-]+$ ]]; then
        echo '{"ok":false,"error":"Host 格式不合法。"}'
        exit 1
    fi
    if [[ "${scheme}" != "https" && "${scheme}" != "http" ]]; then
        scheme="https"
    fi
    [ -z "${user}" ] && user="oauth2"

    touch "${GIT_CREDENTIALS_FILE}"
    chmod 600 "${GIT_CREDENTIALS_FILE}"

    # Remove existing entry for same host (escape regex metacharacters), then append new one
    local host_re
    host_re="$(printf '%s' "${host}" | sed -E 's/[][(){}.^$*+?|\\]/\\&/g')"
    local tmp_file="${GIT_CREDENTIALS_FILE}.tmp"
    grep -vE "^https?://[^@]+@${host_re}(/|$)" "${GIT_CREDENTIALS_FILE}" > "${tmp_file}" 2>/dev/null || true
    printf '%s://%s:%s@%s\n' "${scheme}" "${user}" "${token}" "${host}" >> "${tmp_file}"
    mv "${tmp_file}" "${GIT_CREDENTIALS_FILE}"
    chmod 600 "${GIT_CREDENTIALS_FILE}"

    # Ensure credential.helper uses this isolated credentials file
    if command -v git >/dev/null 2>&1; then
        git config --file "${GIT_CONFIG_GLOBAL}" credential.helper "store --file=${GIT_CREDENTIALS_FILE}"
    fi

    cmd_list_creds
}

cmd_del_cred() {
    ensure_directories
    local host="${1:-}"
    if [ -z "${host}" ] || [ ! -f "${GIT_CREDENTIALS_FILE}" ]; then
        cmd_list_creds
        exit 0
    fi
    local host_re
    host_re="$(printf '%s' "${host}" | sed -E 's/[][(){}.^$*+?|\\]/\\&/g')"
    local tmp_file="${GIT_CREDENTIALS_FILE}.tmp"
    grep -vE "^https?://[^@]+@${host_re}(/|$)" "${GIT_CREDENTIALS_FILE}" > "${tmp_file}" 2>/dev/null || true
    mv "${tmp_file}" "${GIT_CREDENTIALS_FILE}"
    chmod 600 "${GIT_CREDENTIALS_FILE}"
    cmd_list_creds
}

cmd_test_ssh() {
    ensure_directories
    local host="${1:-github.com}"
    if [[ ! "${host}" =~ ^[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"Host 格式不合法。"}'
        exit 1
    fi
    local key_path="${GIT_SSH_DIR}/id_ed25519"
    if [ ! -f "${key_path}" ]; then
        echo '{"ok":false,"error":"尚未生成插件专用 SSH 密钥，请先点击「生成 SSH 密钥」。"}'
        exit 1
    fi
    if ! command -v ssh >/dev/null 2>&1; then
        echo '{"ok":false,"error":"宿主机未安装 ssh 客户端。"}'
        exit 1
    fi
    local out rc=0
    out="$(ssh -T -i "${key_path}" -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new -o UserKnownHostsFile="${GIT_SSH_DIR}/known_hosts" -o BatchMode=yes -o ConnectTimeout=8 "git@${host}" 2>&1)" || rc=$?
    local auth="false"
    if [ "${rc}" -eq 0 ] || printf '%s' "${out}" | grep -qiE "successfully authenticated|welcome to gitlab|hi [a-zA-Z0-9_-]+!"; then
        auth="true"
    fi
    echo "{\"ok\":true,\"host\":\"$(json_escape "${host}")\",\"authenticated\":${auth},\"exit_code\":${rc},\"output\":\"$(json_escape "${out}")\"}"
}

case "${ACTION}" in
    get)         cmd_get ;;
    set)         cmd_set "$@" ;;
    gen-ssh)     cmd_gen_ssh "$@" ;;
    test-ssh)    cmd_test_ssh "$@" ;;
    clear-creds) cmd_clear_creds ;;
    list-creds)  cmd_list_creds ;;
    add-cred)    cmd_add_cred "$@" ;;
    del-cred)    cmd_del_cred "$@" ;;
    *)
        echo "{\"ok\":false,\"error\":\"Unknown git_config action: $(json_escape "${ACTION}")\"}"
        exit 1
        ;;
esac
