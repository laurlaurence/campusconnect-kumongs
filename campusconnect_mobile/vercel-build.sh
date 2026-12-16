#!/usr/bin/env bash
set -euo pipefail

echo "[vercel] CampusConnect Flutter Web build"

if [[ -z "${BASE_URL:-}" ]]; then
  echo "[vercel] ERROR: BASE_URL is required (example: https://campusconnect-api.onrender.com/api/v1)" >&2
  exit 1
fi

case "${BASE_URL}" in
  *localhost*|*127.0.0.1*|*0.0.0.0*)
    echo "[vercel] ERROR: BASE_URL must not point at localhost for production builds: ${BASE_URL}" >&2
    exit 1
    ;;
esac

FLUTTER_VERSION="${FLUTTER_VERSION:-3.24.5}"
FLUTTER_ROOT="${FLUTTER_ROOT:-$HOME/flutter}"

if [[ ! -x "${FLUTTER_ROOT}/bin/flutter" ]]; then
  echo "[vercel] Installing Flutter SDK ${FLUTTER_VERSION}..."
  rm -rf "${FLUTTER_ROOT}"
  git clone https://github.com/flutter/flutter.git --depth 1 -b "${FLUTTER_VERSION}" "${FLUTTER_ROOT}"
fi

export PATH="${FLUTTER_ROOT}/bin:${PATH}"
export PUB_CACHE="${PUB_CACHE:-$HOME/.pub-cache}"

flutter --version
flutter config --no-analytics
flutter precache --web
flutter pub get

echo "[vercel] Building web release with BASE_URL=${BASE_URL}"
flutter build web --release --dart-define="BASE_URL=${BASE_URL}"

echo "[vercel] Output ready at build/web"
