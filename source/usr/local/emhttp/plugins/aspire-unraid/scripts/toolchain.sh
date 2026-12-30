#!/bin/bash
# ==============================================================================
# Aspire Unraid Plugin - Toolchain Manager (dotnetup, Aspire CLI, Git)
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

check_array() {
    if ! is_array_started; then
        echo '{"ok":false,"error":"Unraid array (/mnt/user) is not mounted yet. Start the array before installing toolchains."}'
        exit 1
    fi
    ensure_directories
}

cmd_status() {
    local dotnetup_installed="false"
    local dotnetup_version=""
    local dotnet_version=""
    local sdks_raw=""
    local aspire_installed="false"
    local aspire_version=""
    local git_installed="false"
    local git_version=""
    local docker_installed="false"
    local docker_running="false"
    local docker_version=""
    local docker_disk=""
    local compose_installed="false"
    local compose_version=""

    if command -v dotnetup >/dev/null 2>&1; then
        dotnetup_installed="true"
        dotnetup_version="$(dotnetup --version 2>/dev/null | head -n 1 || true)"
    fi

    if command -v dotnet >/dev/null 2>&1; then
        dotnet_version="$(dotnet --version 2>/dev/null | head -n 1 || true)"
        sdks_raw="$(dotnet --list-sdks 2>/dev/null || true)"
    fi

    if command -v aspire >/dev/null 2>&1; then
        aspire_installed="true"
        aspire_version="$(aspire --version 2>/dev/null | head -n 1 || true)"
    fi

    if command -v git >/dev/null 2>&1; then
        git_installed="true"
        git_version="$(git --version 2>/dev/null | head -n 1 || true)"
    fi

    if command -v docker >/dev/null 2>&1; then
        docker_installed="true"
        docker_version="$(docker --version 2>/dev/null | head -n 1 || true)"
        if docker info >/dev/null 2>&1; then
            docker_running="true"
            docker_disk="$(docker system df --format '{{.Type}}: {{.Size}} (可回收 {{.Reclaimable}})' 2>/dev/null | awk '{printf "%s%s", (NR>1 ? " · " : ""), $0}' || true)"
        fi
        if docker compose version >/dev/null 2>&1; then
            compose_installed="true"
            compose_version="$(docker compose version --short 2>/dev/null || docker compose version 2>/dev/null | head -n 1 || true)"
        elif command -v docker-compose >/dev/null 2>&1; then
            compose_installed="true"
            compose_version="$(docker-compose --version 2>/dev/null | head -n 1 || true)"
        fi
    fi

    local array_ready="false"
    is_array_started && array_ready="true"

    local has_sdk10="false"
    if printf '%s\n' "${sdks_raw}" | grep -qE '^(1[0-9]|[2-9][0-9])\.'; then
        has_sdk10="true"
    fi

    local has_libicu="false"
    if ldconfig -p 2>/dev/null | grep -q 'libicuuc\.so'; then
        has_libicu="true"
    fi

    local appdata_writable="false"
    local disk_avail=""
    local disk_use_pct=""
    local logs_size=""
    local nuget_size=""
    if [ -d "${APPDATA_DIR}" ] && [ -w "${APPDATA_DIR}" ]; then
        appdata_writable="true"
        disk_avail="$(df -h "${APPDATA_DIR}" 2>/dev/null | awk 'NR==2{print $4}' || true)"
        disk_use_pct="$(df -h "${APPDATA_DIR}" 2>/dev/null | awk 'NR==2{print $5}' || true)"
        [ -d "${LOGS_DIR}" ] && logs_size="$(du -sh "${LOGS_DIR}" 2>/dev/null | awk '{print $1}' || true)"
        [ -d "${NUGET_CACHE_DIR}" ] && nuget_size="$(du -sh "${NUGET_CACHE_DIR}" 2>/dev/null | awk '{print $1}' || true)"
    elif [ -d "$(dirname "${APPDATA_DIR}")" ]; then
        disk_avail="$(df -h "$(dirname "${APPDATA_DIR}")" 2>/dev/null | awk 'NR==2{print $4}' || true)"
        disk_use_pct="$(df -h "$(dirname "${APPDATA_DIR}")" 2>/dev/null | awk 'NR==2{print $5}' || true)"
    fi

    cat <<EOF
{
  "ok": true,
  "array_ready": ${array_ready},
  "host": {
    "has_libicu": ${has_libicu},
    "appdata_writable": ${appdata_writable},
    "disk_avail": "$(json_escape "${disk_avail}")",
    "disk_use_pct": "$(json_escape "${disk_use_pct}")",
    "logs_size": "$(json_escape "${logs_size}")",
    "nuget_size": "$(json_escape "${nuget_size}")"
  },
  "paths": {
    "appdata": "$(json_escape "${APPDATA_DIR}")",
    "projects": "$(json_escape "${PROJECTS_DIR}")",
    "dotnet_root": "$(json_escape "${DOTNET_INSTALL_DIR}")",
    "aspire_home": "$(json_escape "${ASPIRE_HOME_DIR}")",
    "nuget_cache": "$(json_escape "${NUGET_CACHE_DIR}")"
  },
  "dotnetup": {
    "installed": ${dotnetup_installed},
    "version": "$(json_escape "${dotnetup_version}")"
  },
  "dotnet": {
    "version": "$(json_escape "${dotnet_version}")",
    "has_sdk10": ${has_sdk10},
    "sdks": "$(json_escape "${sdks_raw}")"
  },
  "aspire": {
    "installed": ${aspire_installed},
    "version": "$(json_escape "${aspire_version}")"
  },
  "git": {
    "installed": ${git_installed},
    "version": "$(json_escape "${git_version}")"
  },
  "docker": {
    "installed": ${docker_installed},
    "running": ${docker_running},
    "version": "$(json_escape "${docker_version}")",
    "disk_usage": "$(json_escape "${docker_disk}")",
    "compose_installed": ${compose_installed},
    "compose_version": "$(json_escape "${compose_version}")"
  }
}
EOF
}

cmd_install_dotnetup() {
    check_array
    local log_file="${LOGS_DIR}/install-dotnetup.log"
    {
        echo "[$(date -Iseconds)] Installing dotnetup into ${DOTNETUP_BIN_DIR} (XDG_DATA_HOME=${XDG_DATA_HOME})..."
        # Use temporary HOME wrapper so official installer places ~/.dotnetup inside persistent appdata
        local fake_home="${TOOLCHAIN_DIR}/fake_home"
        mkdir -p "${fake_home}"
        ln -sfn "${DOTNETUP_BIN_DIR}" "${fake_home}/.dotnetup"
        # Download installer to a file first (never pipe straight into bash), record SHA256, and
        # allow pinning via ASPIRE_DOTNETUP_SCRIPT_SHA256 for stricter supply-chain verification.
        local installer="${TOOLCHAIN_DIR}/get-dotnetup.sh"
        curl -fsSL https://aka.ms/dotnetup/get-dotnetup.sh -o "${installer}"
        if [ ! -s "${installer}" ] || ! head -n 1 "${installer}" | grep -q '^#!'; then
            echo "Downloaded dotnetup installer is empty or not a shell script; aborting."
            exit 1
        fi
        local script_sha
        script_sha="$(sha256sum "${installer}" | awk '{print $1}')"
        echo "[$(date -Iseconds)] dotnetup installer sha256=${script_sha}"
        if [ -n "${ASPIRE_DOTNETUP_SCRIPT_SHA256:-}" ] && [ "${ASPIRE_DOTNETUP_SCRIPT_SHA256}" != "${script_sha}" ]; then
            echo "dotnetup installer checksum mismatch (expected ${ASPIRE_DOTNETUP_SCRIPT_SHA256}, got ${script_sha}); aborting."
            exit 1
        fi
        HOME="${fake_home}" XDG_DATA_HOME="${DOTNETUP_DATA_DIR}" bash "${installer}"

        # Symlink binary into DOTNETUP_BIN_DIR if nested in bin/
        if [ -x "${DOTNETUP_BIN_DIR}/bin/dotnetup" ] && [ ! -e "${DOTNETUP_BIN_DIR}/dotnetup" ]; then
            ln -sfn "${DOTNETUP_BIN_DIR}/bin/dotnetup" "${DOTNETUP_BIN_DIR}/dotnetup"
        fi
        echo "[$(date -Iseconds)] dotnetup installation completed."
    } > "${log_file}" 2>&1

    if command -v dotnetup >/dev/null 2>&1 || [ -x "${DOTNETUP_BIN_DIR}/dotnetup" ]; then
        local ver
        ver="$("${DOTNETUP_BIN_DIR}/dotnetup" --version 2>/dev/null | head -n 1 || dotnetup --version 2>/dev/null | head -n 1 || true)"
        echo "{\"ok\":true,\"version\":\"$(json_escape "${ver}")\",\"log\":\"$(json_escape "$(tail -n 40 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"dotnetup installation failed\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_dotnetup_install_sdk() {
    check_array
    local channel="${1:-latest}"
    # Validate channel/version string to prevent injection
    if [[ ! "${channel}" =~ ^[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"Invalid SDK version or channel name."}'
        exit 1
    fi

    if ! command -v dotnetup >/dev/null 2>&1; then
        echo '{"ok":false,"error":"dotnetup is not installed. Please install dotnetup first."}'
        exit 1
    fi

    local log_file="${LOGS_DIR}/dotnetup-sdk-${channel}.log"
    if dotnetup install "${channel}" --install-path "${DOTNET_INSTALL_DIR}" --no-progress --interactive false > "${log_file}" 2>&1; then
        local sdks
        sdks="$(dotnet --list-sdks 2>/dev/null || true)"
        echo "{\"ok\":true,\"channel\":\"$(json_escape "${channel}")\",\"sdks\":\"$(json_escape "${sdks}")\",\"log\":\"$(json_escape "$(tail -n 40 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"Failed to install .NET SDK '${channel}'\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_dotnetup_uninstall_sdk() {
    check_array
    local version="${1:-}"
    if [[ ! "${version}" =~ ^[0-9]+\.[0-9]+\.[0-9]+[a-zA-Z0-9._-]*$ ]]; then
        echo '{"ok":false,"error":"Invalid SDK version format."}'
        exit 1
    fi

    local sdk_dir="${DOTNET_INSTALL_DIR}/sdk/${version}"
    if command -v dotnetup >/dev/null 2>&1 && dotnetup uninstall "${version}" --non-interactive --install-path "${DOTNET_INSTALL_DIR}" >/dev/null 2>&1; then
        echo "{\"ok\":true,\"removed\":\"$(json_escape "${version}")\"}"
    elif [ -d "${sdk_dir}" ]; then
        rm -rf "${sdk_dir}"
        echo "{\"ok\":true,\"removed\":\"$(json_escape "${version}")\"}"
    else
        echo "{\"ok\":false,\"error\":\"SDK version '${version}' not found.\"}"
        exit 1
    fi
}

cmd_install_aspire() {
    check_array
    if ! command -v dotnet >/dev/null 2>&1; then
        echo '{"ok":false,"error":"未检测到 .NET SDK。最新版 Aspire CLI 基于 .NET（推荐 .NET 10.0 SDK），请先通过 dotnetup 安装 .NET SDK 后再安装 Aspire CLI。"}'
        exit 1
    fi
    local log_file="${LOGS_DIR}/install-aspire.log"
    {
        echo "[$(date -Iseconds)] Installing Aspire CLI into ${ASPIRE_HOME_DIR}/bin..."
        local fake_home="${TOOLCHAIN_DIR}/fake_home"
        mkdir -p "${fake_home}"
        ln -sfn "${ASPIRE_HOME_DIR}" "${fake_home}/.aspire"
        # Download installer to a file first (never pipe straight into bash), record SHA256, and
        # allow pinning via ASPIRE_INSTALL_SCRIPT_SHA256 for stricter supply-chain verification.
        local installer="${TOOLCHAIN_DIR}/aspire-install.sh"
        local installed_native="false"
        if curl -fsSL https://aspire.dev/install.sh -o "${installer}" \
            && [ -s "${installer}" ] && head -n 1 "${installer}" | grep -q '^#!'; then
            local script_sha
            script_sha="$(sha256sum "${installer}" | awk '{print $1}')"
            echo "[$(date -Iseconds)] Aspire CLI installer sha256=${script_sha}"
            if [ -n "${ASPIRE_INSTALL_SCRIPT_SHA256:-}" ] && [ "${ASPIRE_INSTALL_SCRIPT_SHA256}" != "${script_sha}" ]; then
                echo "Aspire CLI installer checksum mismatch (expected ${ASPIRE_INSTALL_SCRIPT_SHA256}, got ${script_sha}); aborting."
                exit 1
            fi
            if HOME="${fake_home}" bash "${installer}"; then
                installed_native="true"
                echo "[$(date -Iseconds)] Native Aspire CLI installed."
            fi
        else
            echo "[$(date -Iseconds)] Failed to download Aspire CLI installer script."
        fi
        if [ "${installed_native}" != "true" ] && command -v dotnet >/dev/null 2>&1; then
            echo "[$(date -Iseconds)] Falling back to dotnet global tool install..."
            dotnet tool update -g Aspire.Cli --prerelease || dotnet tool install -g Aspire.Cli --prerelease
        elif [ "${installed_native}" != "true" ]; then
            echo "[$(date -Iseconds)] Failed: neither native installer nor dotnet tool succeeded."
            exit 1
        fi
    } > "${log_file}" 2>&1

    if command -v aspire >/dev/null 2>&1; then
        local ver
        ver="$(aspire --version 2>/dev/null | head -n 1 || true)"
        echo "{\"ok\":true,\"version\":\"$(json_escape "${ver}")\",\"log\":\"$(json_escape "$(tail -n 40 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"Aspire CLI installation failed\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_install_git() {
    check_array
    if command -v git >/dev/null 2>&1; then
        local ver
        ver="$(git --version 2>/dev/null | head -n 1 || true)"
        echo "{\"ok\":true,\"already_installed\":true,\"version\":\"$(json_escape "${ver}")\"}"
        exit 0
    fi

    local log_file="${LOGS_DIR}/install-git.log"
    local pkg_url="${1:-https://mirrors.slackware.com/slackware/slackware64-current/slackware64/d/}"
    {
        echo "[$(date -Iseconds)] Attempting to locate Slackware64 git package..."
        local pkg_name
        pkg_name="$(curl -fsSL "${pkg_url}" | grep -oE 'git-[0-9][^"]+\.txz' | sort -V | tail -n 1 || true)"
        if [ -z "${pkg_name}" ]; then
            echo "Could not auto-resolve Slackware git package from ${pkg_url}."
            exit 1
        fi
        local pkg_dest="${PACKAGES_CACHE_DIR}/${pkg_name}"
        echo "Downloading ${pkg_url}${pkg_name} -> ${pkg_dest}"
        curl -fsSL "${pkg_url}${pkg_name}" -o "${pkg_dest}"
        # Verify archive integrity before installing, record SHA256 for auditability, and allow pinning.
        if ! tar -tJf "${pkg_dest}" >/dev/null 2>&1; then
            echo "Downloaded package failed archive integrity check (tar -tJf): ${pkg_name}"
            rm -f "${pkg_dest}"
            exit 1
        fi
        local pkg_sha
        pkg_sha="$(sha256sum "${pkg_dest}" | awk '{print $1}')"
        echo "[$(date -Iseconds)] ${pkg_name} sha256=${pkg_sha}"
        if [ -n "${ASPIRE_GIT_PKG_SHA256:-}" ] && [ "${ASPIRE_GIT_PKG_SHA256}" != "${pkg_sha}" ]; then
            echo "Git package checksum mismatch (expected ${ASPIRE_GIT_PKG_SHA256}, got ${pkg_sha}); aborting."
            rm -f "${pkg_dest}"
            exit 1
        fi
        upgradepkg --install-new "${pkg_dest}"
    } > "${log_file}" 2>&1

    if command -v git >/dev/null 2>&1; then
        local ver
        ver="$(git --version 2>/dev/null | head -n 1 || true)"
        echo "{\"ok\":true,\"version\":\"$(json_escape "${ver}")\",\"log\":\"$(json_escape "$(tail -n 40 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"Failed to install git automatically. You can install git via Unraid Community Applications / Slackware package.\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_docker_prune() {
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Unraid Docker 服务未运行或不可用。"}'
        exit 1
    fi
    local out1 out2
    out1="$(docker image prune -f 2>&1 || true)"
    out2="$(docker builder prune -f 2>&1 || true)"
    local combined
    combined="$(printf '=== docker image prune -f ===\n%s\n\n=== docker builder prune -f ===\n%s\n' "${out1}" "${out2}")"
    echo "{\"ok\":true,\"log\":\"$(json_escape "${combined}")\"}"
}

cmd_aspire_docs_search() {
    local query="${1:-}"
    local lang="${2:-csharp}"
    if [ -z "${query}" ]; then
        echo '{"ok":false,"error":"请输入搜索关键字。"}'
        exit 1
    fi
    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Aspire CLI 未安装。"}'
        exit 1
    fi
    if [[ ! "${lang}" =~ ^(csharp|go|typescript|python)$ ]]; then
        lang="csharp"
    fi
    local out
    out="$(aspire docs api search "${query}" --language "${lang}" --non-interactive --nologo 2>&1 | sed -E 's/\x1B\[[0-9;]*[a-zA-Z]//g' || true)"
    echo "{\"ok\":true,\"log\":\"$(json_escape "${out:-'(未找到匹配的 Aspire API)'}")\"}"
}

cmd_aspire_template_sources() {
    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Aspire CLI 未安装。"}'
        exit 1
    fi
    local out
    out="$(aspire template source list --non-interactive --nologo 2>&1 | sed -E 's/\x1B\[[0-9;]*[a-zA-Z]//g' || true)"
    echo "{\"ok\":true,\"log\":\"$(json_escape "${out:-'(当前无自定义模板源)'}")\"}"
}

cmd_aspire_ps() {
    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Aspire CLI 未安装。"}'
        exit 1
    fi
    local out
    out="$(aspire ps --non-interactive --nologo 2>&1 | sed -E 's/\x1B\[[0-9;]*[a-zA-Z]//g' || true)"
    echo "{\"ok\":true,\"log\":\"$(json_escape "${out:-'(当前无运行中的 Aspire AppHost)'}")\"}"
}

cmd_aspire_config_list() {
    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Aspire CLI 未安装。"}'
        exit 1
    fi
    local out
    out="$(aspire config list --non-interactive --nologo 2>&1 | sed -E 's/\x1B\[[0-9;]*[a-zA-Z]//g' || true)"
    echo "{\"ok\":true,\"log\":\"$(json_escape "${out:-'(无自定义 Aspire CLI 配置)'}")\"}"
}

cmd_aspire_config_set() {
    local key="${1:-}"
    local val="${2:-}"
    if [[ ! "${key}" =~ ^[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"Invalid config key."}'
        exit 1
    fi
    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Aspire CLI 未安装。"}'
        exit 1
    fi
    local out
    if [ -z "${val}" ]; then
        out="$(aspire config delete "${key}" -g --non-interactive --nologo 2>&1 | sed -E 's/\x1B\[[0-9;]*[a-zA-Z]//g' || true)"
    else
        out="$(aspire config set "${key}" "${val}" -g --non-interactive --nologo 2>&1 | sed -E 's/\x1B\[[0-9;]*[a-zA-Z]//g' || true)"
    fi
    echo "{\"ok\":true,\"log\":\"$(json_escape "${out}")\"}"
}

cmd_aspire_doctor() {
    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Aspire CLI 未安装。"}'
        exit 1
    fi
    local out
    out="$(aspire doctor --non-interactive --nologo 2>&1 | sed -E 's/\x1B\[[0-9;]*[a-zA-Z]//g' || true)"
    echo "{\"ok\":true,\"log\":\"$(json_escape "${out:-'(无输出)'}")\"}"
}

cmd_aspire_update_self() {
    check_array
    if ! command -v aspire >/dev/null 2>&1; then
        cmd_install_aspire
        return
    fi
    local log_file="${LOGS_DIR}/update-aspire-self.log"
    if aspire update --self --non-interactive --nologo > "${log_file}" 2>&1; then
        rm -f "${XDG_CACHE_HOME}/aspire-completion.bash" 2>/dev/null || true
        local ver
        ver="$(aspire --version 2>/dev/null | head -n 1 || true)"
        echo "{\"ok\":true,\"version\":\"$(json_escape "${ver}")\",\"log\":\"$(json_escape "$(tail -n 40 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"aspire update --self 失败\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_aspire_version() {
    local ver=""
    if command -v aspire >/dev/null 2>&1; then
        ver="$(aspire --version 2>/dev/null | head -n 1 || true)"
    fi
    echo "{\"ok\":true,\"version\":\"$(json_escape "${ver}")\"}"
}

cmd_clean_logs() {
    ensure_directories
    local removed=0
    local truncated=0
    if [ -d "${LOGS_DIR}" ]; then
        for f in "${LOGS_DIR}"/*.log.1; do
            [ -e "${f}" ] || continue
            rm -f "${f}" 2>/dev/null && removed=$((removed + 1))
        done
        for f in "${LOGS_DIR}"/*.log; do
            [ -e "${f}" ] || continue
            : > "${f}" 2>/dev/null && truncated=$((truncated + 1))
        done
    fi
    # Also prune stale task artifacts and stats caches in /var/run tmpfs
    if [ -d "${RUN_DIR}" ]; then
        find "${RUN_DIR}" -maxdepth 1 -type f \( -name 'task_*.done' -o -name 'task_*.out' -o -name 'task_*.log' -o -name 'task_*.live' -o -name '*.cache.json' \) -mmin +5 -delete 2>/dev/null || true
    fi
    local new_size
    new_size="$(du -sh "${LOGS_DIR}" 2>/dev/null | awk '{print $1}' || echo '0')"
    echo "{\"ok\":true,\"removed\":${removed},\"truncated\":${truncated},\"logs_size\":\"$(json_escape "${new_size}")\"}"
}

cmd_clean_nuget() {
    check_array
    local out=""
    if command -v dotnet >/dev/null 2>&1; then
        out="$(dotnet nuget locals all --clear 2>&1 || true)"
    elif [ -d "${NUGET_CACHE_DIR}" ]; then
        rm -rf "${NUGET_CACHE_DIR:?}"/* 2>/dev/null || true
        out="Cleared ${NUGET_CACHE_DIR}"
    fi
    local new_size
    new_size="$(du -sh "${NUGET_CACHE_DIR}" 2>/dev/null | awk '{print $1}' || echo '0')"
    echo "{\"ok\":true,\"nuget_size\":\"$(json_escape "${new_size}")\",\"log\":\"$(json_escape "${out}")\"}"
}

cmd_docker_networks() {
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":true,"networks":""}'
        exit 0
    fi
    local raw
    raw="$(docker network ls --format '{{.Name}}|{{.Driver}}' 2>/dev/null || true)"
    echo "{\"ok\":true,\"networks\":\"$(json_escape "${raw}")\"}"
}

case "${ACTION}" in
    status)
        cmd_status
        ;;
    aspire-version)
        cmd_aspire_version
        ;;
    aspire-doctor)
        cmd_aspire_doctor
        ;;
    aspire-ps)
        cmd_aspire_ps
        ;;
    aspire-config-list)
        cmd_aspire_config_list
        ;;
    aspire-config-set)
        cmd_aspire_config_set "$@"
        ;;
    aspire-docs-search)
        cmd_aspire_docs_search "$@"
        ;;
    aspire-template-sources)
        cmd_aspire_template_sources
        ;;
    aspire-update-self)
        cmd_aspire_update_self
        ;;
    clean-logs)
        cmd_clean_logs
        ;;
    clean-nuget)
        cmd_clean_nuget
        ;;
    docker-networks)
        cmd_docker_networks
        ;;
    docker-prune)
        cmd_docker_prune
        ;;
    install-dotnetup)
        cmd_install_dotnetup
        ;;
    install-sdk)
        cmd_dotnetup_install_sdk "$@"
        ;;
    uninstall-sdk)
        cmd_dotnetup_uninstall_sdk "$@"
        ;;
    install-aspire)
        cmd_install_aspire
        ;;
    install-git)
        cmd_install_git "$@"
        ;;
    *)
        echo "{\"ok\":false,\"error\":\"Unknown toolchain action: $(json_escape "${ACTION}")\"}"
        exit 1
        ;;
esac
