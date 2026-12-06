#!/usr/bin/env bash
# Plan 1.4.9 (architecture 10.22): the release APK has nothing of the debug build. Fails if it is debuggable, has the
# debug-only widget host, allows plain HTTP, or carries the debug API address. Run after `./gradlew :app:assembleRelease`.
# Needs build-tools 36.0.0 (aapt2) in ANDROID_HOME or the sdk.dir of local.properties.
set -euo pipefail
cd "$(dirname "$0")/.."

sdk="${ANDROID_HOME:-}"
if [[ -z "$sdk" && -f local.properties ]]; then
  sdk="$(sed -n 's/^sdk\.dir=//p' local.properties)"
fi
aapt2="$sdk/build-tools/36.0.0/aapt2"
[[ -x "$aapt2" ]] || { echo "aapt2 not found at $aapt2" >&2; exit 1; }

apk="$(ls app/build/outputs/apk/release/app-release*.apk | head -1)"
manifest="$("$aapt2" dump xmltree --file AndroidManifest.xml "$apk")"
fail=0
if grep -q 'android:debuggable' <<<"$manifest"; then
  echo "Release APK is debuggable." >&2; fail=1
fi
if grep -q 'WidgetPreviewActivity' <<<"$manifest"; then
  echo "Release APK contains the debug-only widget host." >&2; fail=1
fi
# Resource shrinking renames files (res/xml/network_security_config.xml becomes e.g. res/8G.xml): find it by name.
config_file="$("$aapt2" dump resources "$apk" | grep -A2 'xml/network_security_config$' | grep -oE 'res/[^ ]+\.xml' | head -1)"
config="$("$aapt2" dump xmltree --file "$config_file" "$apk")"
if ! grep -q 'cleartextTrafficPermitted=false' <<<"$config" || grep -q 'domain-config' <<<"$config"; then
  echo "Release network security config allows plain HTTP for some hosts." >&2; fail=1
fi
if unzip -p "$apk" 'classes*.dex' | LC_ALL=C grep -aq '10\.0\.2\.2:8080'; then
  echo "Release APK carries the debug API address." >&2; fail=1
fi
[[ $fail -eq 0 ]] && echo "Release APK check passed: $apk"
exit $fail
