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

detect_dockerfile() {
    local dir="$1"
    local candidate
    for candidate in "Dockerfile" "dockerfile" "Containerfile"; do
        if [ -f "${dir}/${candidate}" ]; then
            printf '%s' "${dir}/${candidate}"
            return
        fi
    done
    find "${dir}" -maxdepth 2 -type f \( -name 'Dockerfile' -o -name 'dockerfile' \) 2>/dev/null | head -n 1 || true
}

detect_compose_file() {
    local dir="$1"
    local candidate
    for candidate in "compose.yaml" "compose.yml" "docker-compose.yaml" "docker-compose.yml"; do
        if [ -f "${dir}/${candidate}" ]; then
            printf '%s' "${dir}/${candidate}"
            return
        fi
    done
    find "${dir}" -maxdepth 2 -type f \( -name 'compose.yaml' -o -name 'compose.yml' -o -name 'docker-compose.yaml' -o -name 'docker-compose.yml' \) 2>/dev/null | head -n 1 || true
}

# Extracts comma-separated EXPOSE ports from a Dockerfile (e.g. "8080,443")
parse_dockerfile_ports() {
    local df="$1"
    [ -f "${df}" ] || return 0
    grep -iE '^[[:space:]]*EXPOSE[[:space:]]+' "${df}" 2>/dev/null \
        | sed -E 's/^[[:space:]]*[Ee][Xx][Pp][Oo][Ss][Ee][[:space:]]+//; s/#.*$//' \
        | tr ' \t' '\n' \
        | grep -E '^[0-9]+(/(tcp|udp))?$' \
        | sed -E 's#/(tcp|udp)$##' \
        | awk '!seen[$0]++' \
        | paste -sd ',' - || true
}

# Extracts comma-separated VOLUME paths from a Dockerfile (e.g. "/data,/config")
parse_dockerfile_volumes() {
    local df="$1"
    [ -f "${df}" ] || return 0
    grep -iE '^[[:space:]]*VOLUME[[:space:]]+' "${df}" 2>/dev/null \
        | sed -E 's/^[[:space:]]*[Vv][Oo][Ll][Uu][Mm][Ee][[:space:]]+//; s/#.*$//' \
        | tr -d '[]"' \
        | tr ', \t' '\n' \
        | grep -E '^/' \
        | awk '!seen[$0]++' \
        | paste -sd ',' - || true
}

# Finds first .env.example / .env.sample / .env.template in repo root
detect_env_example() {
    local dir="$1"
    local f
    for f in ".env.example" ".env.sample" ".env.template" "env.example"; do
        if [ -f "${dir}/${f}" ]; then
            printf '%s' "${dir}/${f}"
            return
        fi
    done
}

# Counts approximate number of services in a compose file (top-level keys under services:)
count_compose_services() {
    local cf="$1"
    [ -f "${cf}" ] || { echo 0; return; }
    awk '
        /^services:[[:space:]]*$/ { in_svc=1; next }
        in_svc && /^[^[:space:]#]/ { in_svc=0 }
        in_svc && /^[[:space:]]{2}[a-zA-Z0-9._-]+:[[:space:]]*(#.*)?$/ { count++ }
        END { print count+0 }
    ' "${cf}" 2>/dev/null || echo 0
}

# Sets global vars: DETECTED_MODE, DETECTED_TYPE, DETECTED_TYPE_LABEL,
# DETECTED_APPHOST, DETECTED_CSPROJ, DETECTED_DOCKERFILE, DETECTED_COMPOSE,
# DETECTED_DOCKER_PORTS, DETECTED_DOCKER_VOLUMES, DETECTED_ENV_EXAMPLE
detect_project_profile() {
    local dir="$1"
    DETECTED_APPHOST="$(detect_apphost "${dir}")"
    DETECTED_CSPROJ="$(detect_dotnet_project "${dir}")"
    DETECTED_DOCKERFILE="$(detect_dockerfile "${dir}")"
    DETECTED_COMPOSE="$(detect_compose_file "${dir}")"
    DETECTED_DOCKER_PORTS=""
    DETECTED_DOCKER_VOLUMES=""
    DETECTED_ENV_EXAMPLE="$(detect_env_example "${dir}")"
    if [ -n "${DETECTED_DOCKERFILE}" ]; then
        DETECTED_DOCKER_PORTS="$(parse_dockerfile_ports "${DETECTED_DOCKERFILE}")"
        DETECTED_DOCKER_VOLUMES="$(parse_dockerfile_volumes "${DETECTED_DOCKERFILE}")"
    fi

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
        return
    elif [ -f "${dir}/pyproject.toml" ] || [ -f "${dir}/requirements.txt" ] || [ -f "${dir}/main.py" ]; then
        DETECTED_TYPE="python"
        DETECTED_TYPE_LABEL="Python 应用"
        return
    elif [ -f "${dir}/go.mod" ]; then
        DETECTED_TYPE="go"
        DETECTED_TYPE_LABEL="Go 应用"
        return
    fi

    # Docker-first repositories (Rust, Java, C++, AI tools, self-hosted stacks, etc.)
    if [ -n "${DETECTED_COMPOSE}" ]; then
        local svc_count
        svc_count="$(count_compose_services "${DETECTED_COMPOSE}")"
        if [ -z "${DETECTED_DOCKERFILE}" ] || [ "${svc_count}" -gt 1 ]; then
            DETECTED_MODE="standalone"
            DETECTED_TYPE="docker-compose"
            DETECTED_TYPE_LABEL="Docker Compose 多容器项目"
            return
        fi
    fi

    if [ -n "${DETECTED_DOCKERFILE}" ]; then
        DETECTED_MODE="hub"
        DETECTED_TYPE="docker-dockerfile"
        DETECTED_TYPE_LABEL="Docker (Dockerfile)"
        return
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
    local template_repo="${6:-}"
    local template_ref="${7:-}"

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

    local new_args=("new" "${template}" "--name" "${name}" "--output" "${target_dir}" "--non-interactive")
    if [ -n "${template_repo}" ]; then
        new_args+=("--template-repository" "${template_repo}")
        if [ -n "${template_ref}" ]; then
            new_args+=("--template-repository-ref" "${template_ref}")
        fi
    fi

    if aspire "${new_args[@]}" > "${log_file}" 2>&1; then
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
        echo "{\"ok\":true,\"name\":\"$(json_escape "${repo_name}")\",\"path\":\"$(json_escape "${target_dir}")\",\"mode\":\"$(json_escape "${DETECTED_MODE}")\",\"project_type\":\"$(json_escape "${DETECTED_TYPE}")\",\"project_type_label\":\"$(json_escape "${DETECTED_TYPE_LABEL}")\",\"apphost\":\"$(json_escape "${DETECTED_APPHOST}")\",\"csproj\":\"$(json_escape "${DETECTED_CSPROJ}")\",\"dockerfile\":\"$(json_escape "${DETECTED_DOCKERFILE}")\",\"compose_file\":\"$(json_escape "${DETECTED_COMPOSE}")\",\"docker_ports\":\"$(json_escape "${DETECTED_DOCKER_PORTS}")\",\"docker_volumes\":\"$(json_escape "${DETECTED_DOCKER_VOLUMES}")\",\"env_example\":\"$(json_escape "${DETECTED_ENV_EXAMPLE}")\",\"sdk\":\"$(json_escape "${detected_sdk}")\",\"branch\":\"$(json_escape "${current_branch}")\",\"log\":\"$(json_escape "$(tail -n 40 "${log_file}")")\"}"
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
    local project_type="${5:-}"

    ensure_directories

    local log_file="${LOGS_DIR}/build-${project_id}.log"
    rotate_log_if_large "${log_file}"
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

    # Docker Image pull & restart
    if [ "${project_type}" = "docker-image" ]; then
        if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
            echo '{"ok":false,"error":"Unraid Docker 服务未运行或不可用。"}'
            exit 1
        fi
        local image_ref="${build_entry}"
        if [ -z "${image_ref}" ]; then
            echo '{"ok":false,"error":"Docker 镜像名称为空。"}'
            exit 1
        fi
        {
            echo "[$(date -Iseconds)] Pulling Docker image ${image_ref}..."
            if [ "${was_hub_running}" = "true" ]; then
                echo "[$(date -Iseconds)] Step 1/3: Stopping Aspire resource '${hub_resource}'..."
                aspire resource "${hub_resource}" stop --apphost "${hub_apphost}" --non-interactive --nologo || true
                sleep 1
            fi
            echo "[$(date -Iseconds)] Step 2/3: Running docker pull ${image_ref}..."
        } > "${log_file}"
        if docker pull "${image_ref}" >> "${log_file}" 2>&1; then
            local restarted="false"
            if [ "${was_hub_running}" = "true" ]; then
                echo "[$(date -Iseconds)] Step 3/3: Pull succeeded! Starting Aspire resource '${hub_resource}'..." >> "${log_file}"
                if aspire resource "${hub_resource}" start --apphost "${hub_apphost}" --non-interactive --nologo >> "${log_file}" 2>&1; then
                    restarted="true"
                fi
            fi
            echo "{\"ok\":true,\"restarted\":${restarted},\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
            return
        else
            echo "{\"ok\":false,\"error\":\"docker pull failed\",\"log\":\"$(json_escape "$(tail -n 80 "${log_file}")")\"}"
            exit 1
        fi
    fi

    # Dockerfile build & restart
    if [ "${project_type}" = "docker-dockerfile" ]; then
        if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
            echo '{"ok":false,"error":"Unraid Docker 服务未运行或不可用。"}'
            exit 1
        fi
        local df_path="${build_entry:-${target_dir}/Dockerfile}"
        if [ ! -f "${df_path}" ]; then
            echo "{\"ok\":false,\"error\":\"Dockerfile 不存在: $(json_escape "${df_path}")\"}"
            exit 1
        fi
        local build_args=(-f "${df_path}")
        if [ "${PROXY_ENABLED:-false}" = "true" ]; then
            [ -n "${HTTP_PROXY:-}" ] && build_args+=(--build-arg "HTTP_PROXY=${HTTP_PROXY}" --build-arg "http_proxy=${HTTP_PROXY}")
            [ -n "${HTTPS_PROXY:-}" ] && build_args+=(--build-arg "HTTPS_PROXY=${HTTPS_PROXY}" --build-arg "https_proxy=${HTTPS_PROXY}")
            [ -n "${NO_PROXY:-}" ] && build_args+=(--build-arg "NO_PROXY=${NO_PROXY}" --build-arg "no_proxy=${NO_PROXY}")
        fi
        {
            echo "[$(date -Iseconds)] Starting Docker build for ${project_id}..."
            if [ "${was_hub_running}" = "true" ]; then
                echo "[$(date -Iseconds)] Step 1/3: Stopping Aspire resource '${hub_resource}'..."
                aspire resource "${hub_resource}" stop --apphost "${hub_apphost}" --non-interactive --nologo || true
                sleep 1
            fi
            echo "[$(date -Iseconds)] Step 2/3: Running docker build ${build_args[*]} ${target_dir}..."
        } > "${log_file}"
        if (cd "${target_dir}" && docker build "${build_args[@]}" "${target_dir}") >> "${log_file}" 2>&1; then
            local restarted="false"
            if [ "${was_hub_running}" = "true" ]; then
                echo "[$(date -Iseconds)] Step 3/3: Docker build succeeded! Starting Aspire resource '${hub_resource}'..." >> "${log_file}"
                if aspire resource "${hub_resource}" start --apphost "${hub_apphost}" --non-interactive --nologo >> "${log_file}" 2>&1; then
                    restarted="true"
                fi
            fi
            echo "{\"ok\":true,\"restarted\":${restarted},\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
            return
        else
            echo "[$(date -Iseconds)] Docker build failed." >> "${log_file}"
            echo "{\"ok\":false,\"error\":\"docker build failed\",\"log\":\"$(json_escape "$(tail -n 80 "${log_file}")")\"}"
            exit 1
        fi
    fi

    if ! command -v dotnet >/dev/null 2>&1; then
        echo '{"ok":false,"error":"未检测到 .NET SDK，无法执行构建。请先通过 dotnetup 安装 .NET SDK。"}'
        exit 1
    fi

    local build_target="${build_entry:-${target_dir}}"

    if [ ! -e "${build_target}" ]; then
        echo '{"ok":false,"error":"Project or AppHost path does not exist."}'
        exit 1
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
    rotate_log_if_large "${log_file}"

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
        for comp_file in "${RUN_DIR}"/*.compose; do
            [ -e "${comp_file}" ] || continue
            local proj_id cdir cfile
            proj_id="$(basename "${comp_file}" .compose)"
            cdir="$(sed -n '1p' "${comp_file}" 2>/dev/null || true)"
            cfile="$(sed -n '2p' "${comp_file}" 2>/dev/null || true)"
            if [ -n "${cdir}" ] && [ -n "${cfile}" ]; then
                cmd_compose_stop "${proj_id}" "${cdir}" "${cfile}" >/dev/null 2>&1 || true
            fi
            rm -f "${comp_file}"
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
    local uptime=""
    local git_branch=""
    local git_commit=""
    local git_dirty=0

    if [ -f "${pid_file}" ]; then
        local p
        p="$(cat "${pid_file}" 2>/dev/null || true)"
        if [ -n "${p}" ] && kill -0 "${p}" 2>/dev/null; then
            running="true"
            pid="${p}"
            uptime="$(ps -o etime= -p "${p}" 2>/dev/null | xargs || true)"
        else
            rm -f "${pid_file}"
        fi
    fi

    if [ -n "${target_dir}" ] && [ -d "${target_dir}/.git" ] && command -v git >/dev/null 2>&1; then
        git_branch="$(git -C "${target_dir}" rev-parse --abbrev-ref HEAD 2>/dev/null || true)"
        git_commit="$(git -C "${target_dir}" rev-parse --short HEAD 2>/dev/null || true)"
        git_dirty="$(git -C "${target_dir}" status --porcelain 2>/dev/null | wc -l | tr -d ' ' || echo 0)"
    fi

    echo "{\"ok\":true,\"running\":${running},\"pid\":${pid},\"uptime\":\"$(json_escape "${uptime}")\",\"branch\":\"$(json_escape "${git_branch}")\",\"commit\":\"$(json_escape "${git_commit}")\",\"dirty\":${git_dirty:-0}}"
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
    echo "{\"ok\":true,\"mode\":\"$(json_escape "${DETECTED_MODE}")\",\"project_type\":\"$(json_escape "${DETECTED_TYPE}")\",\"project_type_label\":\"$(json_escape "${DETECTED_TYPE_LABEL}")\",\"apphost\":\"$(json_escape "${DETECTED_APPHOST}")\",\"csproj\":\"$(json_escape "${DETECTED_CSPROJ}")\",\"dockerfile\":\"$(json_escape "${DETECTED_DOCKERFILE}")\",\"compose_file\":\"$(json_escape "${DETECTED_COMPOSE}")\",\"docker_ports\":\"$(json_escape "${DETECTED_DOCKER_PORTS}")\",\"docker_volumes\":\"$(json_escape "${DETECTED_DOCKER_VOLUMES}")\",\"env_example\":\"$(json_escape "${DETECTED_ENV_EXAMPLE}")\",\"sdk\":\"$(json_escape "${detected_sdk}")\",\"branch\":\"$(json_escape "${branch}")\"}"
}

# ==============================================================================
# Docker Image Inspection & Docker Compose Lifecycle
# ==============================================================================
cmd_inspect_image() {
    local image_ref="${1:-}"
    local auto_pull="${2:-true}"
    if [ -z "${image_ref}" ]; then
        echo '{"ok":false,"error":"Docker 镜像名称不能为空。"}'
        exit 1
    fi
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Unraid Docker 服务未运行或不可用。"}'
        exit 1
    fi

    if ! docker image inspect "${image_ref}" >/dev/null 2>&1; then
        if [ "${auto_pull}" = "true" ]; then
            local pull_out
            if ! pull_out="$(docker pull "${image_ref}" 2>&1)"; then
                echo "{\"ok\":false,\"error\":\"拉取镜像失败: $(json_escape "${image_ref}")\",\"log\":\"$(json_escape "${pull_out}")\"}"
                exit 1
            fi
        else
            echo '{"ok":false,"error":"本地未找到该镜像"}'
            exit 1
        fi
    fi

    local cfg_json
    cfg_json="$(docker image inspect --format '{{json .Config}}' "${image_ref}" 2>/dev/null || echo '{}')"
    if [ -z "${cfg_json}" ] || [ "${cfg_json}" = "null" ]; then
        cfg_json='{}'
    fi
    printf '{"ok":true,"image":"%s","config":%s}\n' "$(json_escape "${image_ref}")" "${cfg_json}"
}

run_compose() {
    if docker compose version >/dev/null 2>&1; then
        docker compose "$@"
    elif command -v docker-compose >/dev/null 2>&1; then
        docker-compose "$@"
    else
        echo "Docker Compose 未安装（需要 docker compose 插件或 docker-compose 命令）" >&2
        return 127
    fi
}

compose_project_name() {
    local project_id="${1:-}"
    local safe
    safe="$(printf '%s' "${project_id}" | tr '[:upper:]' '[:lower:]' | sed -E 's/[^a-z0-9_-]+/_/g')"
    printf 'aspire_%s' "${safe}"
}

load_compose_env() {
    local project_id="${1:-}"
    local proj_data_dir="${2:-${DATA_DIR}/${project_id}}"
    mkdir -p "${proj_data_dir}" 2>/dev/null || true
    export APP_DATA_DIR="${proj_data_dir}"
    export ASPIRE_UNRAID_DATA_DIR="${proj_data_dir}"
    local proj_env_file="${BOOT_CFG_DIR}/env_${project_id}.env"
    if [ -f "${proj_env_file}" ]; then
        set -a
        # shellcheck disable=SC1090
        source "${proj_env_file}"
        set +a
    fi
}

cmd_compose_start() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local compose_file="${3:-}"
    local proj_data_dir="${4:-${DATA_DIR}/${project_id}}"
    local rebuild="${5:-false}"

    ensure_directories
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Unraid Docker 服务未运行或不可用。"}'
        exit 1
    fi
    if [ -z "${compose_file}" ] || [ ! -f "${compose_file}" ]; then
        echo '{"ok":false,"error":"Compose 配置文件不存在。"}'
        exit 1
    fi

    load_compose_env "${project_id}" "${proj_data_dir}"
    # Auto-bootstrap .env from .env.example/.env.sample if missing so `env_file: .env` does not fail
    if [ ! -f "${target_dir}/.env" ]; then
        local env_tpl
        env_tpl="$(detect_env_example "${target_dir}")"
        if [ -n "${env_tpl}" ] && [ -f "${env_tpl}" ]; then
            cp "${env_tpl}" "${target_dir}/.env" 2>/dev/null || true
        fi
    fi
    local comp_proj
    comp_proj="$(compose_project_name "${project_id}")"
    local log_file="${LOGS_DIR}/run-${project_id}.log"
    rotate_log_if_large "${log_file}"
    local track_file="${RUN_DIR}/${project_id}.compose"

    local args=(-p "${comp_proj}" -f "${compose_file}" up -d)
    if [ "${rebuild}" = "true" ]; then
        args+=(--build --force-recreate)
    fi

    {
        echo "============================================================"
        echo "[$(date -Iseconds)] Starting Docker Compose stack ${comp_proj}"
        echo "File: ${compose_file}"
        echo "Data: ${proj_data_dir}"
        echo "============================================================"
    } > "${log_file}"

    if [ "${rebuild}" = "true" ]; then
        echo "[$(date -Iseconds)] Pulling latest images (ignoring locally built services)..." >> "${log_file}"
        (cd "${target_dir}" && run_compose -p "${comp_proj}" -f "${compose_file}" pull --ignore-buildable) >> "${log_file}" 2>&1 || true
    fi

    if (cd "${target_dir}" && run_compose "${args[@]}") >> "${log_file}" 2>&1; then
        printf '%s\n%s\n' "${target_dir}" "${compose_file}" > "${track_file}"
        echo "{\"ok\":true,\"project\":\"$(json_escape "${comp_proj}")\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"docker compose up 失败\",\"log\":\"$(json_escape "$(tail -n 80 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_compose_stop() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local compose_file="${3:-}"
    local track_file="${RUN_DIR}/${project_id}.compose"
    local comp_proj
    comp_proj="$(compose_project_name "${project_id}")"
    local log_file="${LOGS_DIR}/run-${project_id}.log"

    if [ ! -f "${compose_file}" ]; then
        rm -f "${track_file}"
        echo '{"ok":true,"stopped":true,"message":"Compose file missing"}'
        exit 0
    fi

    if (cd "${target_dir}" && run_compose -p "${comp_proj}" -f "${compose_file}" down) >> "${log_file}" 2>&1; then
        rm -f "${track_file}"
        echo '{"ok":true,"stopped":true}'
    else
        echo "{\"ok\":false,\"error\":\"docker compose down 失败\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_compose_status() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local compose_file="${3:-}"
    local running="false"
    local running_count=0
    local total_count=0
    local ports_raw=""
    local services_raw=""
    local git_branch=""
    local git_commit=""
    local git_dirty=0

    if [ -n "${target_dir}" ] && [ -d "${target_dir}/.git" ] && command -v git >/dev/null 2>&1; then
        git_branch="$(git -C "${target_dir}" rev-parse --abbrev-ref HEAD 2>/dev/null || true)"
        git_commit="$(git -C "${target_dir}" rev-parse --short HEAD 2>/dev/null || true)"
        git_dirty="$(git -C "${target_dir}" status --porcelain 2>/dev/null | wc -l | tr -d ' ' || echo 0)"
    fi

    if [ -n "${compose_file}" ] && [ -f "${compose_file}" ] && command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
        local comp_proj
        comp_proj="$(compose_project_name "${project_id}")"
        local ids
        ids="$(docker ps -a --filter "label=com.docker.compose.project=${comp_proj}" --format '{{.Label "com.docker.compose.service"}}|{{.State}}|{{.Ports}}' 2>/dev/null || true)"
        if [ -n "${ids}" ]; then
            total_count="$(printf '%s\n' "${ids}" | wc -l | tr -d ' ')"
            running_count="$(printf '%s\n' "${ids}" | grep -c '|running|' || true)"
            if [ "${running_count}" -gt 0 ]; then
                running="true"
            fi
            ports_raw="$(printf '%s\n' "${ids}" | awk -F'|' '$2=="running"{print $3}' | grep -oE '(0\.0\.0\.0|\[::\]|::|127\.0\.0\.1):[0-9]+->' | sed -E 's/.*:([0-9]+)->/\1/' | awk '!seen[$0]++' | paste -sd ',' - || true)"
            services_raw="$(printf '%s\n' "${ids}" | awk -F'|' '{if($1!="") print $1":"$2}' | paste -sd ',' - || true)"
        fi
    fi

    echo "{\"ok\":true,\"running\":${running},\"running_count\":${running_count:-0},\"total_count\":${total_count:-0},\"ports\":\"$(json_escape "${ports_raw}")\",\"services\":\"$(json_escape "${services_raw}")\",\"branch\":\"$(json_escape "${git_branch}")\",\"commit\":\"$(json_escape "${git_commit}")\",\"dirty\":${git_dirty:-0}}"
}

cmd_batch_compose_status() {
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":true,"rows":""}'
        exit 0
    fi
    local raw
    raw="$(docker ps -a --filter "label=com.docker.compose.project" --format '{{.Label "com.docker.compose.project"}}|{{.Label "com.docker.compose.service"}}|{{.State}}|{{.Ports}}' 2>/dev/null || true)"
    echo "{\"ok\":true,\"rows\":\"$(json_escape "${raw}")\"}"
}

cmd_compose_service_logs() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local compose_file="${3:-}"
    local service="${4:-}"
    local lines="${5:-150}"
    if [[ ! "${service}" =~ ^[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"Invalid service name."}'
        exit 1
    fi
    local comp_proj
    comp_proj="$(compose_project_name "${project_id}")"
    if [ -f "${compose_file}" ] && command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
        local out
        out="$(cd "${target_dir}" && run_compose -p "${comp_proj}" -f "${compose_file}" logs --tail "${lines}" --no-color "${service}" 2>&1 || true)"
        echo "{\"ok\":true,\"log\":\"$(json_escape "${out:-'(该服务暂无日志)'}")\"}"
        return
    fi
    echo '{"ok":false,"error":"Docker 或 Compose 文件不可用。"}'
    exit 1
}

cmd_compose_service_restart() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local compose_file="${3:-}"
    local service="${4:-}"
    if [[ ! "${service}" =~ ^[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"Invalid service name."}'
        exit 1
    fi
    local comp_proj
    comp_proj="$(compose_project_name "${project_id}")"
    if [ ! -f "${compose_file}" ] || ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Docker 或 Compose 文件不可用。"}'
        exit 1
    fi
    local out
    if out="$(cd "${target_dir}" && run_compose -p "${comp_proj}" -f "${compose_file}" restart "${service}" 2>&1)"; then
        echo "{\"ok\":true,\"service\":\"$(json_escape "${service}")\",\"log\":\"$(json_escape "${out}")\"}"
    else
        echo "{\"ok\":false,\"error\":\"重启服务 ${service} 失败\",\"log\":\"$(json_escape "${out}")\"}"
        exit 1
    fi
}

cmd_git_check_updates() {
    local target_dir="${1:-}"
    if [ ! -d "${target_dir}/.git" ]; then
        echo '{"ok":false,"error":"Not a Git repository."}'
        exit 1
    fi
    if ! GIT_TERMINAL_PROMPT=0 git -C "${target_dir}" fetch --quiet 2>/dev/null; then
        echo '{"ok":false,"error":"git fetch 失败，请检查网络或仓库认证。"}'
        exit 1
    fi
    local upstream
    upstream="$(git -C "${target_dir}" rev-parse --abbrev-ref --symbolic-full-name '@{u}' 2>/dev/null || true)"
    if [ -z "${upstream}" ]; then
        echo '{"ok":true,"behind":0,"ahead":0,"upstream":""}'
        exit 0
    fi
    local counts ahead behind
    counts="$(git -C "${target_dir}" rev-list --left-right --count "HEAD...${upstream}" 2>/dev/null || echo '0 0')"
    ahead="$(printf '%s' "${counts}" | awk '{print $1+0}')"
    behind="$(printf '%s' "${counts}" | awk '{print $2+0}')"
    echo "{\"ok\":true,\"ahead\":${ahead:-0},\"behind\":${behind:-0},\"upstream\":\"$(json_escape "${upstream}")\"}"
}

cmd_aspire_secret() {
    local target_dir="${1:-}"
    local subcmd="${2:-list}"
    local env_name="${3:-Development}"
    local key="${4:-}"
    local val="${5:-}"

    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Aspire CLI 未安装。"}'
        exit 1
    fi
    if [ ! -d "${target_dir}" ]; then
        echo '{"ok":false,"error":"AppHost 目录不存在。"}'
        exit 1
    fi
    if [[ ! "${env_name}" =~ ^[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"环境名称不合法。"}'
        exit 1
    fi

    local out
    if [ "${subcmd}" = "list" ]; then
        out="$(cd "${target_dir}" && aspire secret list --environment "${env_name}" --non-interactive --nologo 2>&1 | sed -E 's/\x1B\[[0-9;]*[a-zA-Z]//g' || true)"
        echo "{\"ok\":true,\"log\":\"$(json_escape "${out:-'(该环境下暂无已配置机密)'}")\"}"
    elif [ "${subcmd}" = "set" ]; then
        if [ -z "${key}" ] || [[ ! "${key}" =~ ^[a-zA-Z0-9:._-]+$ ]]; then
            echo '{"ok":false,"error":"机密键名不合法。"}'
            exit 1
        fi
        # Aspire 17.0: pass secret safely via --envvar so secret value never appears in CLI args
        if out="$(cd "${target_dir}" && ASPIRE_UNRAID_SECRET_TMP="${val}" aspire secret set "${key}" --environment "${env_name}" --envvar ASPIRE_UNRAID_SECRET_TMP --non-interactive --nologo 2>&1 | sed -E 's/\x1B\[[0-9;]*[a-zA-Z]//g')"; then
            echo "{\"ok\":true,\"log\":\"$(json_escape "${out}")\"}"
        else
            echo "{\"ok\":false,\"error\":\"设置机密失败\",\"log\":\"$(json_escape "${out}")\"}"
            exit 1
        fi
    elif [ "${subcmd}" = "delete" ]; then
        if [ -z "${key}" ] || [[ ! "${key}" =~ ^[a-zA-Z0-9:._-]+$ ]]; then
            echo '{"ok":false,"error":"机密键名不合法。"}'
            exit 1
        fi
        if out="$(cd "${target_dir}" && aspire secret delete "${key}" --environment "${env_name}" --non-interactive --nologo 2>&1 | sed -E 's/\x1B\[[0-9;]*[a-zA-Z]//g')"; then
            echo "{\"ok\":true,\"log\":\"$(json_escape "${out}")\"}"
        else
            echo "{\"ok\":false,\"error\":\"删除机密失败\",\"log\":\"$(json_escape "${out}")\"}"
            exit 1
        fi
    else
        echo '{"ok":false,"error":"Unsupported secret subcommand."}'
        exit 1
    fi
}

cmd_aspire_init_project() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local lang="${3:-csharp}"
    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Aspire CLI 未安装。"}'
        exit 1
    fi
    if [ ! -d "${target_dir}" ]; then
        echo '{"ok":false,"error":"项目目录不存在。"}'
        exit 1
    fi
    if [[ ! "${lang}" =~ ^(csharp|go|typescript|python)$ ]]; then
        lang="csharp"
    fi
    ensure_directories
    local log_file="${LOGS_DIR}/aspire-init-${project_id}.log"
    if (cd "${target_dir}" && aspire init --language "${lang}" --use-config-source false --non-interactive --nologo) > "${log_file}" 2>&1; then
        echo "{\"ok\":true,\"language\":\"$(json_escape "${lang}")\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"aspire init 失败\",\"log\":\"$(json_escape "$(tail -n 80 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_aspire_add_integration() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local pkg="${3:-}"
    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Aspire CLI 未安装。"}'
        exit 1
    fi
    if [ ! -d "${target_dir}" ]; then
        echo '{"ok":false,"error":"项目目录不存在。"}'
        exit 1
    fi
    if [ -z "${pkg}" ] || [[ ! "${pkg}" =~ ^[a-zA-Z0-9._/@-]+$ ]]; then
        echo '{"ok":false,"error":"集成包名称不合法。"}'
        exit 1
    fi
    ensure_directories
    local log_file="${LOGS_DIR}/aspire-add-${project_id}.log"
    if (cd "${target_dir}" && aspire add "${pkg}" --non-interactive --nologo) > "${log_file}" 2>&1; then
        echo "{\"ok\":true,\"package\":\"$(json_escape "${pkg}")\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"aspire add ${pkg} 失败\",\"log\":\"$(json_escape "$(tail -n 80 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_aspire_publish() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local out_dir="${3:-${APPDATA_DIR}/publish/${project_id}}"
    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Aspire CLI 未安装。"}'
        exit 1
    fi
    if [ ! -d "${target_dir}" ]; then
        echo '{"ok":false,"error":"项目目录不存在。"}'
        exit 1
    fi
    ensure_directories
    mkdir -p "${out_dir}" 2>/dev/null || true
    local log_file="${LOGS_DIR}/publish-${project_id}.log"
    if (cd "${target_dir}" && aspire publish --output-path "${out_dir}" --non-interactive --nologo) > "${log_file}" 2>&1; then
        echo "{\"ok\":true,\"output_dir\":\"$(json_escape "${out_dir}")\",\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"aspire publish 失败（请确认项目已配置部署发布器，如 Docker Compose / Kubernetes 集成）\",\"log\":\"$(json_escape "$(tail -n 80 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_aspire_update_project() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    if ! command -v aspire >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Aspire CLI 未安装。"}'
        exit 1
    fi
    if [ ! -d "${target_dir}" ]; then
        echo '{"ok":false,"error":"项目目录不存在。"}'
        exit 1
    fi
    ensure_directories
    local log_file="${LOGS_DIR}/aspire-update-${project_id}.log"
    if (cd "${target_dir}" && aspire update --non-interactive --nologo) > "${log_file}" 2>&1; then
        echo "{\"ok\":true,\"log\":\"$(json_escape "$(tail -n 60 "${log_file}")")\"}"
    else
        echo "{\"ok\":false,\"error\":\"aspire update 失败\",\"log\":\"$(json_escape "$(tail -n 80 "${log_file}")")\"}"
        exit 1
    fi
}

cmd_compose_pull() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local compose_file="${3:-}"
    if [ ! -f "${compose_file}" ] || ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Docker 或 Compose 文件不可用。"}'
        exit 1
    fi
    local comp_proj out
    comp_proj="$(compose_project_name "${project_id}")"
    if out="$(cd "${target_dir}" && run_compose -p "${comp_proj}" -f "${compose_file}" pull --ignore-buildable 2>&1)"; then
        echo "{\"ok\":true,\"log\":\"$(json_escape "${out}")\"}"
    else
        echo "{\"ok\":false,\"error\":\"docker compose pull 失败\",\"log\":\"$(json_escape "${out}")\"}"
        exit 1
    fi
}

cmd_compose_validate() {
    local target_dir="${1:-}"
    local compose_file="${2:-}"
    if [ ! -f "${compose_file}" ]; then
        echo '{"ok":false,"error":"Compose 文件不存在。"}'
        exit 1
    fi
    if ! command -v docker >/dev/null 2>&1; then
        echo '{"ok":false,"error":"未检测到 docker 命令。"}'
        exit 1
    fi
    local out
    if out="$(cd "${target_dir}" && run_compose -f "${compose_file}" config --quiet 2>&1)"; then
        echo '{"ok":true,"valid":true,"message":"YAML 语法与 Compose 规范校验通过"}'
    else
        echo "{\"ok\":false,\"valid\":false,\"error\":\"Compose YAML 校验失败\",\"log\":\"$(json_escape "${out}")\"}"
        exit 1
    fi
}

cmd_git_status_detail() {
    local target_dir="${1:-}"
    if [ ! -d "${target_dir}/.git" ]; then
        echo '{"ok":false,"error":"Not a Git repository."}'
        exit 1
    fi
    local remote_url branch status_short diff_stat stash_count
    remote_url="$(git -C "${target_dir}" remote get-url origin 2>/dev/null || true)"
    branch="$(git -C "${target_dir}" rev-parse --abbrev-ref HEAD 2>/dev/null || true)"
    status_short="$(git -C "${target_dir}" status --short 2>/dev/null || true)"
    diff_stat="$(git -C "${target_dir}" diff --stat 2>/dev/null || true)"
    stash_count="$(git -C "${target_dir}" stash list 2>/dev/null | wc -l | tr -d ' ' || echo 0)"
    local body
    body="Branch: ${branch}\nRemote: ${remote_url:-'(none)'}\nStashes: ${stash_count}\n\n=== git status --short ===\n${status_short:-'(工作区干净，无未提交改动)'}"
    if [ -n "${diff_stat}" ]; then
        body="${body}\n\n=== git diff --stat ===\n${diff_stat}"
    fi
    echo "{\"ok\":true,\"stash_count\":${stash_count:-0},\"detail\":\"$(json_escape "$(printf '%b' "${body}")")\"}"
}

cmd_git_stash() {
    local target_dir="${1:-}"
    local mode="${2:-push}"
    if [ ! -d "${target_dir}/.git" ]; then
        echo '{"ok":false,"error":"Not a Git repository."}'
        exit 1
    fi
    local out
    if [ "${mode}" = "pop" ]; then
        if out="$(git -C "${target_dir}" stash pop 2>&1)"; then
            echo "{\"ok\":true,\"log\":\"$(json_escape "${out}")\"}"
        else
            echo "{\"ok\":false,\"error\":\"git stash pop 失败\",\"log\":\"$(json_escape "${out}")\"}"
            exit 1
        fi
    else
        if out="$(git -C "${target_dir}" stash push -u -m "aspire-unraid-$(date +%Y%m%d-%H%M%S)" 2>&1)"; then
            echo "{\"ok\":true,\"log\":\"$(json_escape "${out}")\"}"
        else
            echo "{\"ok\":false,\"error\":\"git stash 失败\",\"log\":\"$(json_escape "${out}")\"}"
            exit 1
        fi
    fi
}

cmd_git_log() {
    local target_dir="${1:-}"
    local limit="${2:-20}"
    if [ ! -d "${target_dir}/.git" ]; then
        echo '{"ok":false,"error":"Not a Git repository."}'
        exit 1
    fi
    if [[ ! "${limit}" =~ ^[0-9]+$ ]] || [ "${limit}" -lt 1 ] || [ "${limit}" -gt 100 ]; then
        limit=20
    fi
    local raw
    raw="$(git -C "${target_dir}" log -n "${limit}" --pretty=format:'%h|%cr|%an|%s' 2>/dev/null || true)"
    echo "{\"ok\":true,\"log\":\"$(json_escape "${raw}")\"}"
}

cmd_managed_containers() {
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":true,"rows":""}'
        exit 0
    fi
    local raw
    raw="$(docker ps -a --format '{{.Names}}|{{.Image}}|{{.State}}|{{.Status}}|{{.Ports}}' 2>/dev/null | grep -E '^(aspire-hub-|aspire_)' || true)"
    echo "{\"ok\":true,\"rows\":\"$(json_escape "${raw}")\"}"
}

cmd_container_restart() {
    local cname="${1:-}"
    if [[ ! "${cname}" =~ ^(aspire-hub-|aspire_)[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"仅允许操作本插件托管的容器 (aspire-hub-* / aspire_*)。"}'
        exit 1
    fi
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Unraid Docker 服务未运行或不可用。"}'
        exit 1
    fi
    local out
    if out="$(docker restart "${cname}" 2>&1)"; then
        echo "{\"ok\":true,\"name\":\"$(json_escape "${cname}")\"}"
    else
        echo "{\"ok\":false,\"error\":\"重启容器失败\",\"log\":\"$(json_escape "${out}")\"}"
        exit 1
    fi
}

cmd_restore_data() {
    local safe_name="${1:-app}"
    local data_dir="${2:-}"
    local fname="${3:-}"
    if [[ "${data_dir}" != /mnt/* ]]; then
        echo '{"ok":false,"error":"数据目录必须位于 /mnt/ 下。"}'
        exit 1
    fi
    if [[ ! "${fname}" =~ ^[a-zA-Z0-9._-]+\.tar\.gz$ ]]; then
        echo '{"ok":false,"error":"无效的备份文件名。"}'
        exit 1
    fi
    local backup_dir="${APPDATA_DIR}/backups"
    local src="${backup_dir}/${fname}"
    if [ ! -f "${src}" ]; then
        echo '{"ok":false,"error":"备份文件不存在。"}'
        exit 1
    fi
    safe_name="$(printf '%s' "${safe_name}" | sed -E 's/[^a-zA-Z0-9._-]+/_/g')"
    [ -z "${safe_name}" ] && safe_name="app"
    # Safety: take a pre-restore snapshot before overwriting existing data_dir
    local pre_file=""
    if [ -d "${data_dir}" ] && [ -n "$(ls -A "${data_dir}" 2>/dev/null)" ]; then
        pre_file="${safe_name}-pre-restore-$(date +%Y%m%d-%H%M%S).tar.gz"
        tar -czf "${backup_dir}/${pre_file}" -C "$(dirname "${data_dir}")" "$(basename "${data_dir}")" 2>/dev/null || pre_file=""
    fi
    mkdir -p "$(dirname "${data_dir}")"
    if tar -xzf "${src}" -C "$(dirname "${data_dir}")" 2>/dev/null; then
        echo "{\"ok\":true,\"restored\":\"$(json_escape "${fname}")\",\"pre_backup\":\"$(json_escape "${pre_file}")\"}"
    else
        echo '{"ok":false,"error":"解压恢复失败，原数据已通过 pre-restore 快照保护。"}'
        exit 1
    fi
}

cmd_backup_data() {
    local safe_name="${1:-app}"
    local data_dir="${2:-}"
    local raw_label="${3:-}"
    if [[ "${data_dir}" != /mnt/* ]] || [ ! -d "${data_dir}" ]; then
        echo '{"ok":false,"error":"数据目录不存在或不在 /mnt/ 下。"}'
        exit 1
    fi
    safe_name="$(printf '%s' "${safe_name}" | sed -E 's/[^a-zA-Z0-9._-]+/_/g')"
    [ -z "${safe_name}" ] && safe_name="app"
    local safe_label=""
    if [ -n "${raw_label}" ]; then
        safe_label="$(printf '%s' "${raw_label}" | sed -E 's/[^a-zA-Z0-9_-]+/_/g' | cut -c1-32)"
    fi
    local backup_dir="${APPDATA_DIR}/backups"
    mkdir -p "${backup_dir}" 2>/dev/null || true
    local ts fname dest
    ts="$(date +%Y%m%d-%H%M%S)"
    if [ -n "${safe_label}" ]; then
        fname="${safe_name}-${ts}-${safe_label}.tar.gz"
    else
        fname="${safe_name}-${ts}.tar.gz"
    fi
    dest="${backup_dir}/${fname}"
    if tar -czf "${dest}" -C "$(dirname "${data_dir}")" "$(basename "${data_dir}")" 2>/dev/null; then
        local sz
        sz="$(du -sh "${dest}" 2>/dev/null | awk '{print $1}' || echo '?')"
        echo "{\"ok\":true,\"file\":\"$(json_escape "${fname}")\",\"path\":\"$(json_escape "${dest}")\",\"size\":\"$(json_escape "${sz}")\"}"
    else
        rm -f "${dest}" 2>/dev/null || true
        echo '{"ok":false,"error":"打包数据目录失败（可能磁盘空间不足或权限受限）。"}'
        exit 1
    fi
}

cmd_backup_all() {
    ensure_directories
    local backup_dir="${APPDATA_DIR}/backups"
    local log_file="${LOGS_DIR}/backup.log"
    rotate_log_if_large "${log_file}" 2097152
    mkdir -p "${backup_dir}" 2>/dev/null || true
    local keep="${AUTO_BACKUP_KEEP:-5}"
    if ! [[ "${keep}" =~ ^[0-9]+$ ]] || [ "${keep}" -lt 1 ]; then keep=5; fi

    local backed_up=0 pruned=0 skipped=0 failed=0
    local entries=""
    if [ -f "${PROJECTS_DB}" ] && command -v php >/dev/null 2>&1; then
        entries="$(php -r '
            require_once "/usr/local/emhttp/plugins/aspire-unraid/include/config.php";
            $cfg = aspire_load_config();
            foreach (aspire_load_projects() as $p) {
                $safe = preg_replace("/[^a-zA-Z0-9._-]+/", "_", (string)($p["name"] ?? ($p["id"] ?? "app")));
                $safe = trim($safe, "._-") ?: "app";
                echo $safe . "|" . aspire_project_data_dir($p, $cfg) . "\n";
            }
        ' 2>/dev/null || true)"
    fi
    if [ -z "${entries}" ]; then
        echo '{"ok":true,"backed_up":0,"pruned":0,"skipped":0,"failed":0,"log":"(没有可备份的项目)"}'
        return 0
    fi

    while IFS='|' read -r safe_name data_dir; do
        [ -z "${safe_name}" ] && continue
        if [ -z "${data_dir}" ] || [[ "${data_dir}" != /mnt/* ]] || [ ! -d "${data_dir}" ]; then
            skipped=$((skipped + 1))
            echo "[$(date -Iseconds)] [backup-all] Skip ${safe_name}: data dir missing (${data_dir})" >> "${log_file}" 2>/dev/null || true
            continue
        fi
        local out
        out="$(cmd_backup_data "${safe_name}" "${data_dir}" "auto" 2>&1 || true)"
        if printf '%s' "${out}" | grep -q '"ok":true'; then
            backed_up=$((backed_up + 1))
            echo "[$(date -Iseconds)] [backup-all] Backed up ${safe_name} (${data_dir})" >> "${log_file}" 2>/dev/null || true
            # Prune oldest auto backups beyond keep count
            local old
            old="$(ls -1 "${backup_dir}" 2>/dev/null | grep -E "^${safe_name}-[0-9]{8}-[0-9]{6}-auto\.tar\.gz$" | sort -r | tail -n +$((keep + 1)) || true)"
            if [ -n "${old}" ]; then
                while IFS= read -r f; do
                    [ -z "${f}" ] && continue
                    rm -f "${backup_dir}/${f}" 2>/dev/null && pruned=$((pruned + 1))
                    echo "[$(date -Iseconds)] [backup-all] Pruned old auto backup ${f}" >> "${log_file}" 2>/dev/null || true
                done <<< "${old}"
            fi
        else
            failed=$((failed + 1))
            echo "[$(date -Iseconds)] [backup-all] Failed ${safe_name}: ${out}" >> "${log_file}" 2>/dev/null || true
        fi
    done <<< "${entries}"

    echo "{\"ok\":true,\"backed_up\":${backed_up},\"pruned\":${pruned},\"skipped\":${skipped},\"failed\":${failed},\"keep\":${keep},\"log\":\"$(json_escape "$(tail -n 40 "${log_file}" 2>/dev/null || true)")\"}"
}

cmd_container_inspect() {
    local cname="${1:-}"
    if [ -z "${cname}" ] || [[ ! "${cname}" =~ ^[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"Invalid container name."}'
        exit 1
    fi
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Unraid Docker 服务未运行或不可用。"}'
        exit 1
    fi
    local raw
    if ! raw="$(docker inspect --format 'Name: {{.Name}}\nImage: {{.Config.Image}}\nStatus: {{.State.Status}} (Running={{.State.Running}}, ExitCode={{.State.ExitCode}})\nStartedAt: {{.State.StartedAt}}\nRestartCount: {{.RestartCount}}\nRestartPolicy: {{.HostConfig.RestartPolicy.Name}}\nNetworks: {{range $k,$v := .NetworkSettings.Networks}}{{$k}}={{$v.IPAddress}} {{end}}\nPorts: {{json .NetworkSettings.Ports}}\nMounts:{{range .Mounts}}\n  - {{.Source}} -> {{.Destination}} ({{.Type}}){{end}}' "${cname}" 2>&1)"; then
        echo "{\"ok\":false,\"error\":\"容器 ${cname} 当前不存在（请先启动统一 Hub）\",\"log\":\"$(json_escape "${raw}")\"}"
        exit 1
    fi
    echo "{\"ok\":true,\"detail\":\"$(json_escape "${raw}")\"}"
}

cmd_image_meta() {
    local image_ref="${1:-}"
    if [ -z "${image_ref}" ]; then
        echo '{"ok":false,"error":"Docker 镜像名称不能为空。"}'
        exit 1
    fi
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Unraid Docker 服务未运行或不可用。"}'
        exit 1
    fi
    local raw
    if ! raw="$(docker image inspect --format 'Image: {{index .RepoTags 0}}\nID: {{.Id}}\nCreated: {{.Created}}\nArch/OS: {{.Architecture}}/{{.Os}}\nSize: {{.Size}} bytes\nEntrypoint: {{json .Config.Entrypoint}}\nCmd: {{json .Config.Cmd}}\nExposedPorts: {{json .Config.ExposedPorts}}\nVolumes: {{json .Config.Volumes}}\nDigest: {{index .RepoDigests 0}}' "${image_ref}" 2>&1)"; then
        echo "{\"ok\":false,\"error\":\"本地未找到镜像 ${image_ref}（请先拉取或启动一次）\",\"log\":\"$(json_escape "${raw}")\"}"
        exit 1
    fi
    echo "{\"ok\":true,\"meta\":\"$(json_escape "${raw}")\"}"
}

cmd_docker_rmi() {
    local image_ref="${1:-}"
    if [ -z "${image_ref}" ] || [[ ! "${image_ref}" =~ ^[a-zA-Z0-9._/:@-]+$ ]]; then
        echo '{"ok":false,"error":"Invalid image reference."}'
        exit 1
    fi
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":false,"error":"Unraid Docker 服务未运行或不可用。"}'
        exit 1
    fi
    local out
    if out="$(docker rmi "${image_ref}" 2>&1)"; then
        echo "{\"ok\":true,\"removed\":\"$(json_escape "${image_ref}")\",\"log\":\"$(json_escape "${out}")\"}"
    else
        echo "{\"ok\":false,\"error\":\"无法删除镜像（可能仍被某个容器使用）\",\"log\":\"$(json_escape "${out}")\"}"
        exit 1
    fi
}

cmd_docker_rm() {
    local container_name="${1:-}"
    if [ -z "${container_name}" ] || [[ ! "${container_name}" =~ ^[a-zA-Z0-9._-]+$ ]]; then
        echo '{"ok":false,"error":"Invalid container name."}'
        exit 1
    fi
    if command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
        docker rm -f "${container_name}" >/dev/null 2>&1 || true
    fi
    echo "{\"ok\":true,\"removed\":\"$(json_escape "${container_name}")\"}"
}

cmd_docker_stats() {
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":true,"stats":""}'
        exit 0
    fi
    local raw
    raw="$(docker stats --no-stream --format '{{.Name}}|{{.CPUPerc}}|{{.MemUsage}}' 2>/dev/null || true)"
    echo "{\"ok\":true,\"stats\":\"$(json_escape "${raw}")\"}"
}

cmd_list_local_images() {
    if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
        echo '{"ok":true,"images":""}'
        exit 0
    fi
    local raw
    raw="$(docker images --format '{{.Repository}}:{{.Tag}}|{{.Size}}' 2>/dev/null | grep -v '<none>' | awk '!seen[$0]++' | head -n 60 || true)"
    echo "{\"ok\":true,\"images\":\"$(json_escape "${raw}")\"}"
}

cmd_compose_logs() {
    local project_id="${1:-}"
    local target_dir="${2:-}"
    local compose_file="${3:-}"
    local lines="${4:-150}"
    local comp_proj
    comp_proj="$(compose_project_name "${project_id}")"

    if [ -f "${compose_file}" ] && command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
        local out
        out="$(cd "${target_dir}" && run_compose -p "${comp_proj}" -f "${compose_file}" logs --tail "${lines}" --no-color 2>&1 || true)"
        if [ -n "${out}" ]; then
            echo "{\"ok\":true,\"log\":\"$(json_escape "${out}")\"}"
            return
        fi
    fi
    cmd_logs "${project_id}" "${lines}"
}

cmd_branches() {
    local target_dir="${1:-}"
    if [ ! -d "${target_dir}/.git" ]; then
        echo '{"ok":false,"error":"Not a Git repository."}'
        exit 1
    fi
    local current branches tags
    current="$(git -C "${target_dir}" rev-parse --abbrev-ref HEAD 2>/dev/null || true)"
    branches="$(git -C "${target_dir}" branch --format='%(refname:short)' 2>/dev/null || true)"
    tags="$(git -C "${target_dir}" tag --sort=-creatordate 2>/dev/null | head -n 15 || true)"
    echo "{\"ok\":true,\"current\":\"$(json_escape "${current}")\",\"branches\":\"$(json_escape "${branches}")\",\"tags\":\"$(json_escape "${tags}")\"}"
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
    new)            cmd_new "$@" ;;
    new-dotnet)     cmd_new_dotnet "$@" ;;
    clone)          cmd_clone "$@" ;;
    pull)           cmd_pull "$@" ;;
    branches)       cmd_branches "$@" ;;
    checkout)       cmd_checkout "$@" ;;
    build)          cmd_build "$@" ;;
    start)          cmd_start "$@" ;;
    stop)           cmd_stop "$@" ;;
    stop-all)       cmd_stop_all ;;
    status)         cmd_status "$@" ;;
    logs)           cmd_logs "$@" ;;
    detect)         cmd_detect "$@" ;;
    inspect-image)  cmd_inspect_image "$@" ;;
    docker-rm)      cmd_docker_rm "$@" ;;
    docker-rmi)     cmd_docker_rmi "$@" ;;
    docker-stats)   cmd_docker_stats ;;
    list-images)    cmd_list_local_images ;;
    compose-start)           cmd_compose_start "$@" ;;
    compose-stop)            cmd_compose_stop "$@" ;;
    compose-status)          cmd_compose_status "$@" ;;
    batch-compose-status)    cmd_batch_compose_status ;;
    compose-logs)            cmd_compose_logs "$@" ;;
    compose-service-logs)    cmd_compose_service_logs "$@" ;;
    compose-service-restart) cmd_compose_service_restart "$@" ;;
    compose-validate)        cmd_compose_validate "$@" ;;
    compose-pull)            cmd_compose_pull "$@" ;;
    aspire-update-project)   cmd_aspire_update_project "$@" ;;
    aspire-secret)           cmd_aspire_secret "$@" ;;
    aspire-publish)          cmd_aspire_publish "$@" ;;
    aspire-add)              cmd_aspire_add_integration "$@" ;;
    aspire-init)             cmd_aspire_init_project "$@" ;;
    git-check-updates)       cmd_git_check_updates "$@" ;;
    git-status-detail)       cmd_git_status_detail "$@" ;;
    git-stash)               cmd_git_stash "$@" ;;
    git-log)                 cmd_git_log "$@" ;;
    container-inspect)       cmd_container_inspect "$@" ;;
    managed-containers)      cmd_managed_containers ;;
    container-restart)       cmd_container_restart "$@" ;;
    backup-data)             cmd_backup_data "$@" ;;
    restore-data)            cmd_restore_data "$@" ;;
    backup-all)              cmd_backup_all ;;
    image-meta)              cmd_image_meta "$@" ;;
    *)
        echo "{\"ok\":false,\"error\":\"Unknown project action: $(json_escape "${ACTION}")\"}"
        exit 1
        ;;
esac
