#!/bin/bash
# bin/lib/build-plan-resolve.sh
#
# ビルド対象の収集・重複排除・並列バッチ分割（純粋関数）。
# Docker を呼ばず、ファイルを書かず、結果を標準出力と変数へ返すだけ。
# 実機なしで bin/lib/tests/run.sh から全パターンを検証するための分離
# （bin/lib/vlm-backend-resolve.sh と同じ設計方針）。
#
# bash 3.2 を下限とする。macOS 同梱の /bin/bash が 3.2 で、mapfile /
# readarray / wait -n / 連想配列を持たない（#461 計画書 §2.1）。
#
# 重複の判定はビルド設定の 6 項目（context / dockerfile / target / image /
# args / additional_contexts）の完全一致で行う。image 単独では判定しない —
# image を持たないサービスが 5 件あり、Compose の既定命名でそれぞれ別イメージに
# なるため（#461 計画書 §2.3, §3.3）。args の並び順はキーとしての意味を
# 持たないのでキー名で整列してから比較する。
# additional_contexts は Phase 3 で queue に導入した 6 つ目のビルド入力であり、
# これが違えば同じ Dockerfile でも別のベースから建つ。

BUILD_JOBS_DEFAULT=1
BUILD_JOBS_MAX=4

# resolve_build_plan (stdin: docker compose config --format json)
#   出力: 1 行 1 サービス "name<TAB>representative"
#     representative が空       = そのサービスをビルドする
#     representative がサービス名 = 同じビルド設定の代表が既にあるのでスキップ
#   Compose が返した順序を保つ。失敗時は非ゼロで終了し、何も出力しない。
resolve_build_plan() {
    python3 -c '
import json
import sys

data = json.load(sys.stdin)
services = data.get("services") or {}


def norm(value, default=""):
    if value is None:
        return default
    if isinstance(value, dict):
        return ",".join("%s=%s" % (k, value[k]) for k in sorted(value))
    return str(value)


seen = {}
for name, service in services.items():
    if not isinstance(service, dict):
        continue
    build = service.get("build")
    if not isinstance(build, dict):
        continue
    key = (
        norm(build.get("context")),
        norm(build.get("dockerfile"), "Dockerfile"),
        norm(build.get("target")),
        norm(service.get("image")),
        norm(build.get("args")),
        norm(build.get("additional_contexts")),
    )
    representative = seen.get(key, "")
    if not representative:
        seen[key] = name
    print("%s\t%s" % (name, representative))
'
}

# resolve_build_jobs VALUE
#   BUILD_JOBS の値を 1..BUILD_JOBS_MAX に丸める。既定は 1（現行動作）。
#   結果は RESOLVED_BUILD_JOBS と RESOLVED_BUILD_JOBS_REASON に格納する。
#   理由が無いとき RESOLVED_BUILD_JOBS_REASON は空。
resolve_build_jobs() {
    local raw="${1:-}"
    local digits

    RESOLVED_BUILD_JOBS="$BUILD_JOBS_DEFAULT"
    RESOLVED_BUILD_JOBS_REASON=""

    if [ -z "$raw" ]; then
        return 0
    fi

    case "$raw" in
        -*)
            RESOLVED_BUILD_JOBS_REASON="BUILD_JOBS=$raw is below 1; using $BUILD_JOBS_DEFAULT"
            return 0
            ;;
    esac

    case "$raw" in
        *[!0-9]*)
            RESOLVED_BUILD_JOBS_REASON="BUILD_JOBS=$raw is not a number; using $BUILD_JOBS_DEFAULT"
            return 0
            ;;
    esac

    # 先頭の 0 を落としてから桁数を見る。00001 を上限超過と誤判定しない。
    local trimmed="$raw"
    while [ "${#trimmed}" -gt 1 ] && [ "${trimmed#0}" != "$trimmed" ]; do
        trimmed="${trimmed#0}"
    done

    # 桁あふれで算術展開が巻き戻るのを避ける。上限は 1 桁なので、
    # 5 桁以上は「上限超え」として扱えば足りる。
    if [ "${#trimmed}" -gt 4 ]; then
        RESOLVED_BUILD_JOBS="$BUILD_JOBS_MAX"
        RESOLVED_BUILD_JOBS_REASON="BUILD_JOBS=$raw is above $BUILD_JOBS_MAX; using $BUILD_JOBS_MAX"
        return 0
    fi

    digits=$((10#$trimmed))

    if [ "$digits" -lt 1 ]; then
        RESOLVED_BUILD_JOBS_REASON="BUILD_JOBS=$raw is below 1; using $BUILD_JOBS_DEFAULT"
    elif [ "$digits" -gt "$BUILD_JOBS_MAX" ]; then
        RESOLVED_BUILD_JOBS="$BUILD_JOBS_MAX"
        RESOLVED_BUILD_JOBS_REASON="BUILD_JOBS=$raw is above $BUILD_JOBS_MAX; using $BUILD_JOBS_MAX"
    else
        RESOLVED_BUILD_JOBS="$digits"
    fi
}

# plan_build_batches JOBS name...
#   出力: 1 行 1 バッチ。サービス名を空白区切りで並べる。
#   バッチ単位の wait で足りるため wait -n は使わない（#461 計画書 §3.9）。
plan_build_batches() {
    local jobs="$1"
    shift
    local batch=""
    local count=0
    local name

    for name in "$@"; do
        if [ -z "$name" ]; then
            continue
        fi
        batch="$batch $name"
        count=$((count + 1))
        if [ "$count" -ge "$jobs" ]; then
            echo "${batch# }"
            batch=""
            count=0
        fi
    done

    if [ -n "$batch" ]; then
        echo "${batch# }"
    fi
}
