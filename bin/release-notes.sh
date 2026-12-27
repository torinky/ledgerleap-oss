#!/usr/bin/env bash
# CHANGELOG.md から 1 つの版の節を取り出し、GitHub Release の本文として標準出力へ書く。
#
# 使い方: bash bin/release-notes.sh v2026.1.0-alpha.5 > /tmp/notes.md
#
# Release の画面では相対リンクが開けないため、文書へのリンクをその版のタグの絶対 URL に直す。
set -euo pipefail

TAG="${1:?usage: bin/release-notes.sh <tag>}"
CHANGELOG="$(dirname "$0")/../CHANGELOG.md"
BASE="https://github.com/torinky/LedgerLeap-oss/blob/${TAG}"

notes="$(awk -v head="## [${TAG}]" '
    /^## / { if (found) exit; if (index($0, head) == 1) { found = 1; next } }
    found && $0 != "---" { print }
' "$CHANGELOG")"

if [ -z "$notes" ]; then
    echo "CHANGELOG.md に ${TAG} の節がありません" >&2
    exit 1
fi

printf '%s\n' "$notes" | sed -E "s#\]\((docs/|LICENSE|SECURITY\.md|README)#](${BASE}/\1#g"
