#!/usr/bin/env bash
# Architecture 1.5: colors, font sizes and dp values come only from theme tokens in :core:designsystem.
# Fails if Kotlin sources outside :core:designsystem hard-code Color(0x…), N.dp or N.sp.
set -euo pipefail
cd "$(dirname "$0")/.."
dirs=()
for d in app/src feature/*/src core/*/src; do
  [[ "$d" == core/designsystem/src ]] && continue
  [[ -d "$d" ]] && dirs+=("$d")
done
if grep -rnE 'Color\(0x|\b[0-9]+(\.[0-9]+)?\.(dp|sp)\b' --include='*.kt' "${dirs[@]}"; then
  echo "Hard-coded colors or sizes outside :core:designsystem (architecture 1.5)." >&2
  exit 1
fi
echo "Design tokens check passed."
