#!/bin/bash
#
# 同梱の辞書を展開する。展開済みなら何もしない。
#
#   database/wordnet_data/wnjpn.db   日本語 WordNet。検索語の類義語に使う
#   database/tansi/tansi_v110.db     表記ゆれの辞書「たんし」。管理画面で引くだけで、検索には使わない
#
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# unpack TARGET ARCHIVE_PART...
unpack() {
    local target="$1"
    shift

    if [ -s "$target" ]; then
        return 0
    fi
    if [ ! -f "$1" ]; then
        return 0
    fi

    cat "$@" > "$work/dictionary.zip"
    unzip -oq "$work/dictionary.zip" -d "$work" -x '__MACOSX/*'
    # 途中で止まったときに、欠けた辞書を残さない。
    mv "$work/$(basename "$target")" "$target.partial"
    mv "$target.partial" "$target"
    echo "INFO: unpacked $target"
}

unpack database/wordnet_data/wnjpn.db database/wordnet_data/wnjpn.db.zip.aa database/wordnet_data/wnjpn.db.zip.ab
unpack database/tansi/tansi_v110.db database/tansi/tansi_v110.db.zip
