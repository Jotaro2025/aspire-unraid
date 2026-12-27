#!/bin/bash
# ==============================================================================
# Build script for Aspire Unraid Plugin (.txz + .plg MD5 update)
# Run on Linux / WSL / Git Bash with tar + xz + md5sum
# ==============================================================================
set -euo pipefail

PLUGIN_NAME="aspire-unraid"
VERSION="${1:-$(date +%Y.%m.%d)}"
PKG_NAME="${PLUGIN_NAME}-${VERSION}-x86_64-1.txz"
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
STAGE_DIR="${ROOT_DIR}/.build_stage"
ARCHIVE_DIR="${ROOT_DIR}/archive"

rm -rf "${STAGE_DIR}"
mkdir -p "${STAGE_DIR}" "${ARCHIVE_DIR}"

cp -a "${ROOT_DIR}/source/." "${STAGE_DIR}/"
printf '%s\n' "${VERSION}" > "${STAGE_DIR}/usr/local/emhttp/plugins/${PLUGIN_NAME}/VERSION"

# Ensure Unix LF line endings and executable permissions for scripts & event hooks
find "${STAGE_DIR}" -type f \( -name '*.sh' -o -path '*/event/*' \) -exec sed -i 's/\r$//' {} +
find "${STAGE_DIR}" -type f \( -name '*.sh' -o -path '*/event/*' \) -exec chmod 755 {} +

(
    cd "${STAGE_DIR}"
    tar --owner=0 --group=0 -cJf "${ARCHIVE_DIR}/${PKG_NAME}" .
)

MD5="$(md5sum "${ARCHIVE_DIR}/${PKG_NAME}" | awk '{print $1}')"
echo "Built: archive/${PKG_NAME}"
echo "MD5:   ${MD5}"

# Update version and MD5 in aspire-unraid.plg
sed -i -E "s|(<!ENTITY version[[:space:]]+\")[^\"]+(\">)|\1${VERSION}\2|" "${ROOT_DIR}/${PLUGIN_NAME}.plg"
sed -i -E "s|(<!ENTITY pkgMD5[[:space:]]+\")[^\"]+(\">)|\1${MD5}\2|" "${ROOT_DIR}/${PLUGIN_NAME}.plg"

rm -rf "${STAGE_DIR}"
echo "Updated ${PLUGIN_NAME}.plg with version=${VERSION} and pkgMD5=${MD5}"
