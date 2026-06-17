#!/usr/bin/env bash
#
# Bundle PhotoSort's Python dependencies (Pillow + hachoir) into ./vendor as
# Linux x86_64 / CPython 3.13 wheels — the runtime the Nextcloud container uses
# (nextcloud:apache ships /usr/bin/python3 = CPython 3.13, no pip, no site deps).
#
# Pillow is a C extension, so a plain `pip install --target` on macOS would
# produce arm64 .so files that ImportError in the container. We therefore
# cross-target the Linux wheels explicitly with --only-binary. hachoir is pure
# Python and portable, but we fetch it the same way for reproducibility.
#
# Safe to run from any OS. Re-run to refresh. The result (./vendor) is bundled
# into the app dir and put on PYTHONPATH by the PHP service at runtime.
#
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
VENDOR="$HERE/vendor"

# Must match the container's CPython. nextcloud:apache (NC 33) = Python 3.13.
PY_VERSION="${PY_VERSION:-313}"
# manylinux2014 == manylinux_2_17; broadly compatible with the Debian-based image.
PLATFORM="${PLATFORM:-manylinux2014_x86_64}"

PYBIN="${PYBIN:-python3}"

echo "==> Vendoring Pillow + hachoir (linux x86_64, cp${PY_VERSION}) into ./vendor"
rm -rf "$VENDOR"
mkdir -p "$VENDOR"

"$PYBIN" -m pip install --target="$VENDOR" \
    --platform "$PLATFORM" --python-version "$PY_VERSION" \
    --implementation cp --abi "cp${PY_VERSION}" --only-binary=:all: \
    Pillow hachoir

# Drop bytecode/metadata cruft we don't need at runtime to keep the bundle lean.
find "$VENDOR" -name '__pycache__' -type d -prune -exec rm -rf {} + 2>/dev/null || true

echo
echo "Done. vendor/ now contains:"
ls -1 "$VENDOR"
echo
echo "NOTE: verify the wheels import in the container after deploy:"
echo "  docker exec <container> sh -c 'PYTHONPATH=/var/www/html/custom_apps/photosort/vendor /usr/bin/python3 -c \"import PIL, hachoir; print(PIL.__version__)\"'"
