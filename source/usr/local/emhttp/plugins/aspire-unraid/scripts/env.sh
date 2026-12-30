#!/bin/bash
# ==============================================================================
# Aspire Unraid Plugin - Central Environment Loader
# Ensures all heavy toolchains, SDKs, caches, and projects live on Unraid's
# persistent appdata share (/mnt/user/appdata/aspire-unraid) rather than
# RAM-based rootfs (/root) or the USB flash drive (/boot).
# ==============================================================================

PLUGIN_NAME="aspire-unraid"
BOOT_CFG_DIR="/boot/config/plugins/${PLUGIN_NAME}"
BOOT_CFG_FILE="${BOOT_CFG_DIR}/${PLUGIN_NAME}.cfg"
PROJECTS_DB="${BOOT_CFG_DIR}/projects.json"
RUN_DIR="/var/run/${PLUGIN_NAME}"

# Default Unraid-compliant configuration values
APPDATA_DIR="/mnt/user/appdata/${PLUGIN_NAME}"
PROJECTS_DIR="/mnt/user/appdata/${PLUGIN_NAME}/projects"
DEFAULT_DASHBOARD_TOKEN="aspire-unraid"
DEFAULT_DASHBOARD_PORT_BASE="18888"
ALLOW_UNSECURED_TRANSPORT="true"
DASHBOARD_BIND_HOST="0.0.0.0"
DASHBOARD_AUTH_MODE="BrowserToken"
DASHBOARD_APP_NAME="Unraid Aspire Hub"
ASPIRE_CONTAINER_RUNTIME="docker"
TELEMETRY_MAX_LOG_COUNT="10000"
TELEMETRY_MAX_TRACE_COUNT="10000"
TELEMETRY_MAX_METRICS_COUNT="50000"
ASPIRE_TELEMETRY_OPTOUT="true"
ASPIRE_LOCALE_OVERRIDE=""
AUTO_START_PROJECTS="false"
AUTO_START_HUB="true"
UNRAID_NOTIFY_ENABLED="false"
PROXY_ENABLED="false"
HTTP_PROXY_URL=""
HTTPS_PROXY_URL=""
NO_PROXY_LIST="localhost,127.0.0.1,::1,192.168.0.0/16,10.0.0.0/8,172.16.0.0/12,.local"
WATCHDOG_CRON_ENABLED="false"
WATCHDOG_CRON_SCHEDULE="*/5 * * * *"
AUTO_BACKUP_ENABLED="false"
AUTO_BACKUP_SCHEDULE="0 3 * * *"
AUTO_BACKUP_KEEP="5"

# Load user configuration from USB flash drive (key="value" format)
if [ -f "${BOOT_CFG_FILE}" ]; then
    # shellcheck disable=SC1090
    source "${BOOT_CFG_FILE}"
fi

# Derived persistent directories on Unraid array/cache
TOOLCHAIN_DIR="${APPDATA_DIR}/toolchain"
DOTNETUP_DATA_DIR="${TOOLCHAIN_DIR}/xdg_data"
DOTNETUP_BIN_DIR="${TOOLCHAIN_DIR}/dotnetup_bin"
DOTNET_INSTALL_DIR="${DOTNETUP_DATA_DIR}/dotnetup/dotnet"
ASPIRE_HOME_DIR="${TOOLCHAIN_DIR}/aspire"
NUGET_CACHE_DIR="${TOOLCHAIN_DIR}/nuget/packages"
DOTNET_CLI_HOME_DIR="${TOOLCHAIN_DIR}/dotnet_home"
NUGET_CONFIG_FILE="${DOTNET_CLI_HOME_DIR}/.nuget/NuGet/NuGet.Config"
LOGS_DIR="${APPDATA_DIR}/logs"
DATA_DIR="${APPDATA_DIR}/data"
HUB_DIR="${APPDATA_DIR}/hub"
GIT_CONFIG_DIR="${TOOLCHAIN_DIR}/git"
GIT_SSH_DIR="${GIT_CONFIG_DIR}/ssh"
GIT_CREDENTIALS_FILE="${GIT_CONFIG_DIR}/credentials"
GH_DIR="${TOOLCHAIN_DIR}/gh"
GH_BIN_DIR="${GH_DIR}/bin"
GH_CONFIG_DIR="${GH_DIR}/config"
PACKAGES_CACHE_DIR="${TOOLCHAIN_DIR}/packages"

# Export environment variables so dotnetup, dotnet, aspire, git, gh, and nuget respect Unraid storage
export XDG_DATA_HOME="${DOTNETUP_DATA_DIR}"
export XDG_CONFIG_HOME="${TOOLCHAIN_DIR}/xdg_config"
export XDG_CACHE_HOME="${TOOLCHAIN_DIR}/xdg_cache"
export DOTNETUP_HOME="${DOTNETUP_BIN_DIR}"
export DOTNET_ROOT="${DOTNET_INSTALL_DIR}"
export DOTNET_CLI_HOME="${DOTNET_CLI_HOME_DIR}"
export NUGET_PACKAGES="${NUGET_CACHE_DIR}"
export ASPIRE_CLI_HOME="${ASPIRE_HOME_DIR}"
export GIT_CONFIG_GLOBAL="${GIT_CONFIG_DIR}/gitconfig"
export GH_CONFIG_DIR="${GH_CONFIG_DIR}"
export DOTNET_CLI_TELEMETRY_OPTOUT="1"
export ASPIRE_CLI_TELEMETRY_OPTOUT="$( [ "${ASPIRE_TELEMETRY_OPTOUT}" = "true" ] && echo "1" || echo "0" )"
export DASHBOARD_TELEMETRY_OPTOUT="${ASPIRE_TELEMETRY_OPTOUT:-true}"
export ASPIRE_CONTAINER_RUNTIME="${ASPIRE_CONTAINER_RUNTIME:-docker}"
export DASHBOARD__APPLICATIONNAME="${DASHBOARD_APP_NAME:-Unraid Aspire Hub}"
export DASHBOARD__TELEMETRYLIMITS__MAXLOGCOUNT="${TELEMETRY_MAX_LOG_COUNT:-10000}"
export DASHBOARD__TELEMETRYLIMITS__MAXTRACECOUNT="${TELEMETRY_MAX_TRACE_COUNT:-10000}"
export DASHBOARD__TELEMETRYLIMITS__MAXMETRICSCOUNT="${TELEMETRY_MAX_METRICS_COUNT:-50000}"
if [ "${DASHBOARD_AUTH_MODE}" = "Unsecured" ]; then
    export DOTNET_DASHBOARD_UNSECURED_ALLOW_ANONYMOUS="true"
fi
if [ -n "${ASPIRE_LOCALE_OVERRIDE}" ]; then
    export ASPIRE_LOCALE_OVERRIDE="${ASPIRE_LOCALE_OVERRIDE}"
fi
if [ "${PROXY_ENABLED}" = "true" ]; then
    _eff_http="${HTTP_PROXY_URL}"
    _eff_https="${HTTPS_PROXY_URL:-${HTTP_PROXY_URL}}"
    [ -n "${_eff_http}" ] && export HTTP_PROXY="${_eff_http}" http_proxy="${_eff_http}"
    [ -n "${_eff_https}" ] && export HTTPS_PROXY="${_eff_https}" https_proxy="${_eff_https}"
    [ -n "${NO_PROXY_LIST}" ] && export NO_PROXY="${NO_PROXY_LIST}" no_proxy="${NO_PROXY_LIST}"
fi
export DOTNET_NOLOGO="1"

# Use plugin-isolated SSH key if generated via WebGUI
if [ -f "${GIT_SSH_DIR}/id_ed25519" ]; then
    export GIT_SSH_COMMAND="ssh -i ${GIT_SSH_DIR}/id_ed25519 -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new -o UserKnownHostsFile=${GIT_SSH_DIR}/known_hosts"
fi

# Fallback to globalization invariant mode if host Slackware/Unraid lacks libicu
if ! ldconfig -p 2>/dev/null | grep -q 'libicuuc\.so'; then
    export DOTNET_SYSTEM_GLOBALIZATION_INVARIANT="1"
fi

# Prepend plugin-managed toolchains to PATH
export PATH="${DOTNETUP_BIN_DIR}:${DOTNET_INSTALL_DIR}:${ASPIRE_HOME_DIR}/bin:${GH_BIN_DIR}:${DOTNET_CLI_HOME_DIR}/.dotnet/tools:${PATH}"

# Aspire 17.0: Enable Bash shell completions automatically for interactive Unraid SSH/WebTerminal sessions
if [[ $- == *i* ]] && [ -n "${BASH_VERSION:-}" ] && command -v aspire >/dev/null 2>&1; then
    _aspire_comp_cache="${XDG_CACHE_HOME}/aspire-completion.bash"
    if [ ! -s "${_aspire_comp_cache}" ] && [ -d "${XDG_CACHE_HOME}" ]; then
        aspire completions script bash > "${_aspire_comp_cache}" 2>/dev/null || rm -f "${_aspire_comp_cache}"
    fi
    # shellcheck disable=SC1090
    [ -s "${_aspire_comp_cache}" ] && source "${_aspire_comp_cache}" 2>/dev/null || true
fi

ensure_directories() {
    mkdir -p "${BOOT_CFG_DIR}" "${RUN_DIR}" 2>/dev/null || true
    # Only create appdata directories when the target parent (/mnt/...) is mounted
    if [ -d "/mnt/user" ] || [ -d "$(dirname "${APPDATA_DIR}")" ]; then
        mkdir -p \
            "${APPDATA_DIR}" \
            "${PROJECTS_DIR}" \
            "${TOOLCHAIN_DIR}" \
            "${DOTNETUP_DATA_DIR}" \
            "${DOTNETUP_BIN_DIR}" \
            "${DOTNET_INSTALL_DIR}" \
            "${ASPIRE_HOME_DIR}/bin" \
            "${NUGET_CACHE_DIR}" \
            "${DOTNET_CLI_HOME_DIR}" \
            "${XDG_CONFIG_HOME}" \
            "${XDG_CACHE_HOME}" \
            "${LOGS_DIR}" \
            "${DATA_DIR}" \
            "${HUB_DIR}" \
            "${GIT_CONFIG_DIR}" \
            "${GIT_SSH_DIR}" \
            "${GH_BIN_DIR}" \
            "${GH_CONFIG_DIR}" \
            "${PACKAGES_CACHE_DIR}" 2>/dev/null || return 1
        chmod 700 "${GIT_CONFIG_DIR}" "${GIT_SSH_DIR}" "${GH_CONFIG_DIR}" 2>/dev/null || true
        touch "${GIT_CONFIG_GLOBAL}" 2>/dev/null || true
    fi
    return 0
}

is_array_started() {
    [ -d "/mnt/user" ] && mountpoint -q /mnt/user 2>/dev/null || [ -d "/mnt/user/appdata" ]
}

rotate_log_if_large() {
    local f="$1"
    local max_bytes="${2:-10485760}"
    if [ -f "${f}" ]; then
        local sz
        sz="$(wc -c < "${f}" 2>/dev/null || echo 0)"
        if [ "${sz:-0}" -gt "${max_bytes}" ]; then
            mv -f "${f}" "${f}.1" 2>/dev/null || : > "${f}"
        fi
    fi
}
