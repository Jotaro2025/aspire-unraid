#!/bin/bash
# ==============================================================================
# Aspire Unraid Plugin - Project Lifecycle Manager
# Supports: new (aspire new), clone (VS-style Git clone + AppHost detection),
# pull, build, start (detached with fixed Dashboard token), stop, status, logs.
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

detect_apphost() {
    local dir="$1"
    local found=""
    # 1. Look for *AppHost*.csproj (standard Aspire AppHost convention)
    found="$(find "${dir}" -maxdepth 4 -type f -name '*AppHost*.csproj' 2>/dev/null | head -n 1 || true)"
    # 2. Look for any .csproj referencing Aspire.AppHost.Sdk or Aspire.Hosting.AppHost
    if [ -z "${found}" ]; then
        found="$(grep -rlE --include='*.csproj' 'Aspire\.AppHost\.Sdk|Aspire\.Hosting\.AppHost' "${dir}" 2>/dev/null | head -n 1 || true)"
    fi
    # 3. Look for Aspire single-file apphost (C# / TS / Python / Go)
    if [ -z "${found}" ]; then
        found="$(find "${dir}" -maxdepth 3 -type f \( -name 'apphost.cs' -o -name 'apphost.ts' -o -name 'apphost.py' -o -name 'apphost.go' \) 2>/dev/null | head -n 1 || true)"
    fi
    printf '%s' "${found}"
}

detect_dotnet_project() {
    local dir="$1"
    local found=""
    # 1. Prefer ASP.NET Core Web / Blazor / WebAPI projects
    found="$(grep -rl --include='*.csproj' 'Microsoft\.NET\.Sdk\.Web' "${dir}" 2>/dev/null | grep -viE 'Test|AppHost|ServiceDefaults' | head -n 1 || true)"
    # 2. Next prefer Worker Service projects
    if [ -z "${found}" ]; then
        found="$(grep -rl --include='*.csproj' 'Microsoft\.NET\.Sdk\.Worker' "${dir}" 2>/dev/null | grep -viE 'Test|AppHost|ServiceDefaults' | head -n 1 || true)"
    fi
    # 3. Next prefer executable console apps (<OutputType>Exe</OutputType>)
    if [ -z "${found}" ]; then
        found="$(grep -rl --include='*.csproj' '<OutputType>Exe</OutputType>' "${dir}" 2>/dev/null | grep -viE 'Test|AppHost|ServiceDefaults' | head -n 1 || true)"
    fi
    # 4. Fallback to any non-test, non-AppHost .csproj
    if [ -z "${found}" ]; then
        found="$(find "${dir}" -maxdepth 3 -type f -name '*.csproj' ! -iname '*test*' ! -iname '*servicedefaults*' ! -iname '*apphost*' 2>/dev/null | head -n 1 || true)"
    fi
    printf '%s' "${found}"
}

# Sets global vars: DETECTED_MODE, DETECTED_TYPE, DETECTED_TYPE_LABEL, DETECTED_APPHOST, DETECTED_CSPROJ
detect_project_profile() {
    local dir="$1"
    DETECTED_APPHOST="$(detect_apphost "${dir}")"
    DETECTED_CSPROJ="$(detect_dotnet_project "${dir}")"
    DETECTED_MODE="hub"
    DETECTED_TYPE="unknown"
    DETECTED_TYPE_LABEL="通用项目"

    if [ -n "${DETECTED_APPHOST}" ]; then
        DETECTED_MODE="standalone"
        case "${DETECTED_APPHOST}" in
            *.csproj|*.cs)
                DETECTED_TYPE="aspire-csharp"
                DETECTED_TYPE_LABEL="C# Aspire 聚合解决方案"
                ;;
            *)
                DETECTED_TYPE="aspire-polyglot"
                DETECTED_TYPE_LABEL="多语言 Aspire 聚合项目"
                ;;
        esac
        return
    fi

    if [ -n "${DETECTED_CSPROJ}" ]; then
        if grep -q 'Microsoft\.NET\.Sdk\.Web' "${DETECTED_CSPROJ}" 2>/dev/null; then
            DETECTED_TYPE="dotnet-web"
            DETECTED_TYPE_LABEL=".NET Web / API / Blazor"
        elif grep -q 'Microsoft\.NET\.Sdk\.Worker' "${DETECTED_CSPROJ}" 2>/dev/null; then
            DETECTED_TYPE="dotnet-worker"
            DETECTED_TYPE_LABEL=".NET Worker 后台服务"
        elif grep -q '<OutputType>Exe</OutputType>' "${DETECTED_CSPROJ}" 2>/dev/null; then
            DETECTED_TYPE="dotnet-console"
            DETECTED_TYPE_LABEL=".NET 控制台应用"
        else
            DETECTED_TYPE="dotnet-lib"
            DETECTED_TYPE_LABEL=".NET 项目"
        fi
        return
    fi

    if [ -f "${dir}/package.json" ]; then
        DETECTED_TYPE="node"
        DETECTED_TYPE_LABEL="Node.js / TypeScript"
    elif [ -f "${dir}/pyproject.toml" ] || [ -f "${dir}/requirements.txt" ] || [ -f "${dir}/main.py" ]; then
        DETECTED_TYPE="python"
        DETECTED_TYPE_LABEL="Python 应用"
    elif [ -f "${dir}/go.mod" ]; then
        DETECTED_TYPE="go"
        DETECTED_TYPE_LABEL="Go 应用"
    fi
}

detect_sdk_version() {
    local dir="$1"
    if [ -f "${dir}/global.json" ]; then
        grep -oE '"version"[[:space:]]*:[[:space:]]*"[^"]+"' "${dir}/global.json" | head -n 1 | sed -E 's/.*"([^"]+)"$/\1/'
    fi
}

write_default_gitignore() {
    local dir="$1"
    if [ ! -f "${dir}/.gitignore" ]; then
        cat > "${dir}/.gitignore" <<'EOF'
# .NET build outputs & IDE artifacts
bin/
obj/
.vs/
*.user
*.suo
*.cache

# Runtime data & logs (store persistent data in APP_DATA_DIR instead)
data/
logs/
*.db
*.sqlite
*.sqlite3
*.log
EOF
    fi
}

cmd_new() {
    local name="${1:-}"
    local template="${2:-aspire-starter}"
    local target_dir="${3:-}"
    local sdk_version="${4:-}"
    local init_git="${5:-true}"

    ensure_directories

    if ! command -v dotnet >/dev/null 2>&1; then
        echo '{"ok":false,"error":"未检测到 .NET SDK。请先在「环境与 .NET 版本」中通过 dotnetup 安装 .NET 10.0+ SDK。"}'
        exit 1
    fi

    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Aspire CLI is not installed. Please install Aspire CLI in Toolchain tab first."}'
        exit 1
    fi

    if [ -z "${name}" ] || [[ ! "${name}" =~ ^[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"Invalid project name."}'
        exit 1
    fi

    if [ -z "${target_dir}" ]; then
        target_dir="${PROJECTS_DIR}/${name}"
    fi

    if [ -e "${target_dir}" ] && [ -n "$(ls -A "${target_dir}" 2>/dev/null)" ]; then
        echo "{\"ok\":false,\"error\":\"Target directory already exists and is not empty: $(json_escape "${target_dir}")\"}"
        exit 1
    fi

    mkdir -p "${target_dir}"
    local log_file="${LOGS_DIR}/new-${name}.log"

    if [ -n "${sdk_version}" ] && [[ "${sdk_version}" =~ ^[0-9]+\.[0-9]+\.[0-9]+[a-zA-Z0-9._-]*$ ]]; then
        cat > "${target_dir}/global.json" <<EOF
{
  "sdk": {
    "version": "${sdk_version}",
    "rollForward": "latestFeature"
  }
}
EOF
    fi

    if aspire new "${template}" --name "${name}" --output "${target_dir}" --non-interactive > "${log_file}" 2>&1; then
        if [ "${init_git}" = "true" ] && command -v git >/dev/null 2>&1 && [ ! -d "${target_dir}/.git" ]; then
            write_default_gitignore "${target_dir}"
            (cd "${target_dir}" && (git init -b main >/dev/null 2>&1 || git init >/dev/null 2>&1)) || true
        fi
        local apphost
        apphost="$(detect_apphost "${target_dir}")"
        echo "{\"ok\":true,\"path\":\"$(json_escape "${target_dir}")\",\"apphost\":\"$(json_escape "${apphost}")\",\"log\":\"$(json_escape "$(tail -n 40 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"aspire new failed\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_new_dotnet() {
    local name="${1:-}"
    local template="${2:-webapi}"
    local target_dir="${3:-}"
    local sdk_version="${4:-}"
    local init_git="${5:-true}"

    ensure_directories

    if ! command -v dotnet >/dev/null 2>&1; then
        echo '{"ok":false,"error":"未检测到 .NET SDK，请先在「环境与 .NET 版本」中安装 .NET 10.0+ SDK。"}'
        exit 1
    fi

    if [ -z "${name}" ] || [[ ! "${name}" =~ ^[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"Invalid project name."}'
        exit 1
    fi

    if [ -z "${target_dir}" ]; then
        target_dir="${PROJECTS_DIR}/${name}"
    fi

    if [ -e "${target_dir}" ] && [ -n "$(ls -A "${target_dir}" 2>/dev/null)" ]; then
        echo "{\"ok\":false,\"error\":\"Target directory already exists and is not empty: $(json_escape "${target_dir}")\"}"
        exit 1
    fi

    mkdir -p "${target_dir}"
    local log_file="${LOGS_DIR}/new-dotnet-${name}.log"

    if [ -n "${sdk_version}" ] && [[ "${sdk_version}" =~ ^[0-9]+\.[0-9]+\.[0-9]+[a-zA-Z0-9._-]*$ ]]; then
        cat > "${target_dir}/global.json" <<EOF
{
  "sdk": {
    "version": "${sdk_version}",
    "rollForward": "latestFeature"
  }
}
EOF
    fi

    if dotnet new "${template}" --name "${name}" --output "${target_dir}" > "${log_file}" 2>&1; then
        if [ "${init_git}" = "true" ] && command -v git >/dev/null 2>&1 && [ ! -d "${target_dir}/.git" ]; then
            write_default_gitignore "${target_dir}"
            (cd "${target_dir}" && (git init -b main >/dev/null 2>&1 || git init >/dev/null 2>&1)) || true
        fi
        local csproj
        csproj="$(detect_dotnet_project "${target_dir}")"
        echo "{\"ok\":true,\"path\":\"$(json_escape "${target_dir}")\",\"csproj\":\"$(json_escape "${csproj}")\",\"log\":\"$(json_escape "$(tail -n 40 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"dotnet new failed\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_clone() {
    # Visual Studio-style Git Clone:
    # - Accepts repo URL, target local directory, optional branch, optional HTTPS token/username
    # - Clones repository, auto-detects Aspire AppHost & global.json
    local repo_url="${1:-}"
    local target_dir="${2:-}"
    local branch="${3:-}"
    local git_user="${4:-}"
    local git_token="${5:-}"

    ensure_directories

    if ! command -v git >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Git is not installed. Please install Git in the Toolchain tab first."}'
        exit 1
    fi

    if [ -z "${repo_url}" ]; then
        echo '{"ok":false,"error":"Repository URL is required."}'
        exit 1
    fi

    # Derive repository folder name like Visual Studio does
    local repo_name
    repo_name="$(basename "${repo_url}" .git)"
    repo_name="${repo_name//[^a-zA-Z0-9._-]/_}"

    if [ -z "${target_dir}" ]; then
        target_dir="${PROJECTS_DIR}/${repo_name}"
    fi

    if [ -e "${target_dir}" ] && [ -n "$(ls -A "${target_dir}" 2>/dev/null)" ]; then
        echo "{\"ok\":false,\"error\":\"Local path already exists and is not empty: $(json_escape "${target_dir}")\"}"
        exit 1
    fi

    mkdir -p "$(dirname "${target_dir}")"
    local log_file="${LOGS_DIR}/clone-${repo_name}.log"

    # Prepare authenticated URL if HTTPS PAT provided (never log the token!)
    local clone_url="${repo_url}"
    if [ -n "${git_token}" ] && [[ "${repo_url}" == https://* ]]; then
        local auth_prefix="${git_token}"
        if [ -n "${git_user}" ]; then
            auth_prefix="${git_user}:${git_token}"
        fi
        clone_url="https://${auth_prefix}@${repo_url#https://}"
    fi

    local clone_args=("clone" "--progress")
    if [ -n "${branch}" ]; then
        clone_args+=("--branch" "${branch}")
    fi
    clone_args+=("${clone_url}" "${target_dir}")

    if GIT_TERMINAL_PROMPT=0 git "${clone_args[@]}" > "${log_file}" 2>&1; then
        # Scrub token from remote URL in .git/config if token was injected, or keep clean remote
        if [ -n "${git_token}" ] && [[ "${repo_url}" == https://* ]]; then
            git -C "${target_dir}" remote set-url origin "${repo_url}" >/dev/null 2>&1 || true
        fi
        detect_project_profile "${target_dir}"
        local detected_sdk current_branch
        detected_sdk="$(detect_sdk_version "${target_dir}")"
        current_branch="$(git -C "${target_dir}" rev-parse --abbrev-ref HEAD 2>/dev/null || true)"
        echo "{\"ok\":true,\"name\":\"$(json_escape "${repo_name}")\",\"path\":\"$(json_escape "${target_dir}")\",\"mode\":\"$(json_escape "${DETECTED_MODE}")\",\"project_type\":\"$(json_escape "${DETECTED_TYPE}")\",\"project_type_label\":\"$(json_escape "${DETECTED_TYPE_LABEL}")\",\"apphost\":\"$(json_escape "${DETECTED_APPHOST}")\",\"csproj\":\"$(json_escape "${DETECTED_CSPROJ}")\",\"sdk\":\"$(json_escape "${detected_sdk}")\",\"branch\":\"$(json_escape "${current_branch}")\",\"log\":\"$(json_escape "$(tail -n 40 "${log_file}")")\"}"
    else
        # Sanitize potential token from error log
        local safe_log
        safe_log="$(tail -n 60 "${log_file}")"
        if [ -n "${git_token}" ]; then
            safe_log="${safe_log//${git_token}/***}"
        fi
        echo "{\"ok\":false,\"error\":\"Git clone failed\",\"log\":\"$(json_escape "${safe_log}")\"}"
        exit 1
    fi
}

cmd_pull() {
    local target_dir="${1:-}"
    if [ ! -d "${target_dir}/.git" ]; then
        echo '{"ok":false,"error":"Not a Git repository."}'
        exit 1
    fi
    local out
    if out="$(GIT_TERMINAL_PROMPT=0 git -C "${target_dir}" pull --ff-only 2>&1)"; then
        local branch commit
        branch="$(git -C "${target_dir}" rev-parse --abbrev-ref HEAD 2>/dev/null || true)"
        commit="$(git -C "${target_dir}" rev-parse --short HEAD 2>/dev/null || true)"
        echo "{\"ok\":true,\"branch\":\"$(json_escape "${branch}")\",\"commit\":\"$(json_escape "${commit}")\",\"log\":\"$(json_escape "${out}")\"}"
    else
        echo "{\"ok\":false,\"error\":\"Git pull failed\",\"log\":\"$(json_escape "${out}")\"}"
        exit 1
    fi
}

cmd_build() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local build_entry="${3:-}"
    local hub_resource="${4:-}"

    ensure_directories
    if ! command -v dotnet >/dev/null 2>&1; then
        echo '{"ok":false,"error":"未检测到 .NET SDK，无法执行构建。请先通过 dotnetup 安装 .NET SDK。"}'
        exit 1
    fi

    local log_file="${LOGS_DIR}/build-${project_id}.log"
    local build_target="${build_entry:-${target_dir}}"

    if [ ! -e "${build_target}" ]; then
        echo '{"ok":false,"error":"Project or AppHost path does not exist."}'
        exit 1
    fi

    local hub_pid_file="${RUN_DIR}/hub.pid"
    local hub_apphost="${HUB_DIR}/apphost.cs"
    local was_hub_running="false"
    if [ -n "${hub_resource}" ] && [ -f "${hub_pid_file}" ] && [ -f "${hub_apphost}" ] && command -v aspire >/dev/null 2>&1; then
        local hpid
        hpid="$(cat "${hub_pid_file}" 2>/dev/null || true)"
        if [ -n "${hpid}" ] && kill -0 "${hpid}" 2>/dev/null; then
            was_hub_running="true"
        fi
    fi

    {
        echo "[$(date -Iseconds)] Starting rebuild for ${project_id}..."
        if [ "${was_hub_running}" = "true" ]; then
            echo "[$(date -Iseconds)] Step 1/3: Stopping Aspire resource '${hub_resource}' (other Hub projects unaffected)..."
            aspire resource "${hub_resource}" stop --apphost "${hub_apphost}" --non-interactive --nologo || true
            sleep 1
        fi

        echo "[$(date -Iseconds)] Step 2/3: Running dotnet build ${build_target}..."
    } > "${log_file}"

    if (cd "${target_dir}" && dotnet build "${build_target}") >> "${log_file}" 2>&1; then
        local restarted="false"
        if [ "${was_hub_running}" = "true" ]; then
            echo "[$(date -Iseconds)] Step 3/3: Build succeeded! Starting Aspire resource '${hub_resource}'..." >> "${log_file}"
            if aspire resource "${hub_resource}" start --apphost "${hub_apphost}" --non-interactive --nologo >> "${log_file}" 2>&1; then
                restarted="true"
            fi
        fi
        echo "{\"ok\":true,\"restarted\":${restarted},\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
    else
        echo "[$(date -Iseconds)] Build failed. Resource left stopped." >> "${log_file}"
        echo "{\"ok\":false,\"error\":\"dotnet build failed\",\"log\":\"$(json_escape "$(tail -n 80 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_start() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local apphost="${3:-}"
    local dashboard_port="${4:-18888}"
    local fixed_token="${5:-}"
    local bind_host="${6:-${DASHBOARD_BIND_HOST}}"
    local allow_unsecured="${7:-${ALLOW_UNSECURED_TRANSPORT}}"
    local proj_data_dir="${8:-${DATA_DIR}/${project_id}}"

    ensure_directories
    mkdir -p "${proj_data_dir}" 2>/dev/null || true

    local pid_file="${RUN_DIR}/${project_id}.pid"
    local log_file="${LOGS_DIR}/run-${project_id}.log"

    # Check if already running
    if [ -f "${pid_file}" ]; then
        local existing_pid
        existing_pid="$(cat "${pid_file}" 2>/dev/null || true)"
        if [ -n "${existing_pid}" ] && kill -0 "${existing_pid}" 2>/dev/null; then
            echo "{\"ok\":true,\"already_running\":true,\"pid\":${existing_pid}}"
            exit 0
        fi
        rm -f "${pid_file}"
    fi

    if [ ! -d "${target_dir}" ]; then
        echo '{"ok":false,"error":"Project directory does not exist."}'
        exit 1
    fi

    # Compute OTLP & Resource Service ports offset from dashboard_port to prevent collisions
    local otlp_port=$((dashboard_port + 1000))
    local resource_port=$((dashboard_port + 2000))

    # Build launch environment with Fixed Aspire Dashboard Token
    export ASPNETCORE_URLS="http://${bind_host}:${dashboard_port}"
    export DOTNET_DASHBOARD_OTLP_ENDPOINT_URL="http://localhost:${otlp_port}"
    export DOTNET_RESOURCE_SERVICE_ENDPOINT_URL="http://localhost:${resource_port}"
    export ASPIRE_ALLOW_UNSECURED_TRANSPORT="${allow_unsecured}"
    export ASPNETCORE_ENVIRONMENT="Development"
    export DOTNET_ENVIRONMENT="Development"
    export APP_DATA_DIR="${proj_data_dir}"
    export ASPIRE_UNRAID_DATA_DIR="${proj_data_dir}"

    if [ -n "${fixed_token}" ]; then
        export DOTNET_DASHBOARD_FRONTEND_BROWSERTOKEN="${fixed_token}"
    fi

    # Load per-project custom environment variables if saved
    local proj_env_file="${BOOT_CFG_DIR}/env_${project_id}.env"
    if [ -f "${proj_env_file}" ]; then
        set -a
        # shellcheck disable=SC1090
        source "${proj_env_file}"
        set +a
    fi

    # Prefer `aspire run` if Aspire CLI is available, otherwise `dotnet run --project <apphost>`
    local run_cmd=()
    if command -v aspire >/dev/null 2>&1; then
        if [ -n "${apphost}" ] && [ -f "${apphost}" ]; then
            run_cmd=(aspire run --apphost "${apphost}" --non-interactive)
        else
            run_cmd=(aspire run --non-interactive)
        fi
    elif command -v dotnet >/dev/null 2>&1 && [ -n "${apphost}" ]; then
        run_cmd=(dotnet run --project "${apphost}")
    else
        echo '{"ok":false,"error":"Neither aspire CLI nor dotnet SDK is available."}'
        exit 1
    fi

    {
        echo "============================================================"
        echo "[$(date -Iseconds)] Starting project ${project_id}"
        echo "Directory: ${target_dir}"
        echo "AppHost:   ${apphost}"
        echo "Dashboard: http://${bind_host}:${dashboard_port}"
        echo "Command:   ${run_cmd[*]}"
        echo "============================================================"
    } > "${log_file}"

    # Start in its own process group (setsid) so stop can cleanly kill the entire tree
    (
        cd "${target_dir}" || exit 1
        exec setsid "${run_cmd[@]}" >> "${log_file}" 2>&1
    ) </dev/null >/dev/null 2>&1 &

    local child_pid=$!
    echo "${child_pid}" > "${pid_file}"

    # Brief wait to verify it didn't immediately crash
    sleep 1
    if kill -0 "${child_pid}" 2>/dev/null; then
        echo "{\"ok\":true,\"pid\":${child_pid},\"port\":${dashboard_port}}"
    else
        rm -f "${pid_file}"
        echo "{\"ok\":false,\"error\":\"Process exited immediately after start\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_stop() {
    local project_id="${1:-}"
    local pid_file="${RUN_DIR}/${project_id}.pid"

    if [ ! -f "${pid_file}" ]; then
        echo '{"ok":true,"stopped":true,"message":"Not running"}'
        exit 0
    fi

    local pid
    pid="$(cat "${pid_file}" 2>/dev/null || true)"
    if [ -n "${pid}" ] && kill -0 "${pid}" 2>/dev/null; then
        # Send SIGTERM to entire process group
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

    rm -f "${pid_file}"
    echo '{"ok":true,"stopped":true}'
}

cmd_stop_all() {
    if [ -d "${RUN_DIR}" ]; then
        for pid_file in "${RUN_DIR}"/*.pid; do
            [ -e "${pid_file}" ] || continue
            local proj_id
            proj_id="$(basename "${pid_file}" .pid)"
            cmd_stop "${proj_id}" >/dev/null 2>&1 || true
        done
    fi
    echo '{"ok":true,"message":"All projects stopped"}'
}

cmd_status() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local pid_file="${RUN_DIR}/${project_id}.pid"
    local running="false"
    local pid=0
    local git_branch=""
    local git_commit=""
    local git_dirty=0

    if [ -f "${pid_file}" ]; then
        local p
        p="$(cat "${pid_file}" 2>/dev/null || true)"
        if [ -n "${p}" ] && kill -0 "${p}" 2>/dev/null; then
            running="true"
            pid="${p}"
        else
            rm -f "${pid_file}"
        fi
    fi

    if [ -n "${target_dir}" ] && [ -d "${target_dir}/.git" ] && command -v git >/dev/null 2>&1; then
        git_branch="$(git -C "${target_dir}" rev-parse --abbrev-ref HEAD 2>/dev/null || true)"
        git_commit="$(git -C "${target_dir}" rev-parse --short HEAD 2>/dev/null || true)"
        git_dirty="$(git -C "${target_dir}" status --porcelain 2>/dev/null | wc -l | tr -d ' ' || echo 0)"
    fi

    echo "{\"ok\":true,\"running\":${running},\"pid\":${pid},\"branch\":\"$(json_escape "${git_branch}")\",\"commit\":\"$(json_escape "${git_commit}")\",\"dirty\":${git_dirty:-0}}"
}

cmd_logs() {
    local project_id="${1:-}"
    local lines="${2:-120}"
    local log_file="${LOGS_DIR}/run-${project_id}.log"

    if [ ! -f "${log_file}" ]; then
        log_file="${LOGS_DIR}/build-${project_id}.log"
    fi

    if [ -f "${log_file}" ]; then
        local content
        content="$(tail -n "${lines}" "${log_file}" 2>/dev/null || true)"
        echo "{\"ok\":true,\"log\":\"$(json_escape "${content}")\"}"
    else
        echo '{"ok":true,"log":"(No logs yet)"}'
    fi
}

cmd_detect() {
    local target_dir="${1:-}"
    if [ ! -d "${target_dir}" ]; then
        echo '{"ok":false,"error":"Directory does not exist."}'
        exit 1
    fi
    detect_project_profile "${target_dir}"
    local detected_sdk branch
    detected_sdk="$(detect_sdk_version "${target_dir}")"
    branch=""
    if [ -d "${target_dir}/.git" ] && command -v git >/dev/null 2>&1; then
        branch="$(git -C "${target_dir}" rev-parse --abbrev-ref HEAD 2>/dev/null || true)"
    fi
    echo "{\"ok\":true,\"mode\":\"$(json_escape "${DETECTED_MODE}")\",\"project_type\":\"$(json_escape "${DETECTED_TYPE}")\",\"project_type_label\":\"$(json_escape "${DETECTED_TYPE_LABEL}")\",\"apphost\":\"$(json_escape "${DETECTED_APPHOST}")\",\"csproj\":\"$(json_escape "${DETECTED_CSPROJ}")\",\"sdk\":\"$(json_escape "${detected_sdk}")\",\"branch\":\"$(json_escape "${branch}")\"}"
}

cmd_branches() {
    local target_dir="${1:-}"
    if [ ! -d "${target_dir}/.git" ]; then
        echo '{"ok":false,"error":"Not a Git repository."}'
        exit 1
    fi
    local current branches
    current="$(git -C "${target_dir}" rev-parse --abbrev-ref HEAD 2>/dev/null || true)"
    branches="$(git -C "${target_dir}" branch --format='%(refname:short)' 2>/dev/null || true)"
    echo "{\"ok\":true,\"current\":\"$(json_escape "${current}")\",\"branches\":\"$(json_escape "${branches}")\"}"
}

cmd_checkout() {
    local target_dir="${1:-}"
    local branch="${2:-}"
    if [ ! -d "${target_dir}/.git" ]; then
        echo '{"ok":false,"error":"Not a Git repository."}'
        exit 1
    fi
    if [ -z "${branch}" ] || [[ ! "${branch}" =~ ^[a-zA-Z0-9._/-]+$ ]]; then
        echo '{"ok":false,"error":"Invalid branch name."}'
        exit 1
    fi
    local out
    if out="$(GIT_TERMINAL_PROMPT=0 git -C "${target_dir}" checkout "${branch}" 2>&1)"; then
        local commit
        commit="$(git -C "${target_dir}" rev-parse --short HEAD 2>/dev/null || true)"
        echo "{\"ok\":true,\"branch\":\"$(json_escape "${branch}")\",\"commit\":\"$(json_escape "${commit}")\",\"log\":\"$(json_escape "${out}")\"}"
    else
        echo "{\"ok\":false,\"error\":\"Git checkout failed\",\"log\":\"$(json_escape "${out}")\"}"
        exit 1
    fi
}

case "${ACTION}" in
    new)        cmd_new "$@" ;;
    new-dotnet) cmd_new_dotnet "$@" ;;
    clone)      cmd_clone "$@" ;;
    pull)       cmd_pull "$@" ;;
    branches)   cmd_branches "$@" ;;
    checkout)   cmd_checkout "$@" ;;
    build)    cmd_build "$@" ;;
    start)    cmd_start "$@" ;;
    stop)     cmd_stop "$@" ;;
    stop-all) cmd_stop_all ;;
    status)   cmd_status "$@" ;;
    logs)     cmd_logs "$@" ;;
    detect)   cmd_detect "$@" ;;
    *)
        echo "{\"ok\":false,\"error\":\"Unknown project action: $(json_escape "${ACTION}")\"}"
        exit 1
        ;;
esac
