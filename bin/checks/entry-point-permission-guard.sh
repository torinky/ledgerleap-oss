#!/bin/bash
# bin/checks/entry-point-permission-guard.sh
#
# Pre-commit check: every MCP and REST entry point must show a permission check.
#
# An entry point passes when one of these holds:
#   1. its own file (comments stripped) contains a permission marker
#   2. it is listed below as "delegate": its file names the delegate class, and the
#      delegate file contains a permission marker
#   3. it is listed below as "pattern": its file matches the given regex
#      (for example a predicate on the assignee)
#   4. it is listed below as "open": it deliberately returns no tenant content
#   5. it is listed in bin/checks/baseline/entry-point-permission-guard.txt as known debt
#
# Entry points are enumerated the way the runtime registers them, not by directory:
#   - MCP: the classes in $tools, $resources and $prompts of LedgerLeapServer
#   - REST: the controllers imported by routes/api.php, by the route files it loads with
#     group(base_path('routes/...')), and by every routes/api*.php
#
# This checks the PRESENCE of a marker only. It does not judge whether the check is
# correct, whether every code path reaches it, or whether tenant membership is checked.
# Closures in routes/api.php are not scanned.
#
# Convention:
#   exit 0 = ok
#   exit 1 = violation found, or the entry points could not be enumerated
#   exit 2 = blocked (a required input file is missing)
#
# Evidence: #470, #471, #480, #481;
# 内部の設計メモ section 3.

set -uo pipefail

PROJECT_ROOT=$(cd "$(dirname "$0")/../.." && pwd)
NAME="entry-point-permission-guard"
SERVER="app/Mcp/Servers/LedgerLeapServer.php"
ROUTES="routes/api.php"
BASELINE="bin/checks/baseline/entry-point-permission-guard.txt"

MARKERS='checkFolderPermission|Gate::|->authorize\(|get(Accessible|Readable|Writable|Manageable)FolderIds|readableFolderIds|isReadableFolderForUser|isWritableFolderForUser|hasFolderPermission|ActivityRowScope|canAccessTenantId'

# Short class name~mode~target~reason ("~" because a pattern may contain "|"). This list grows with the code base, so it lives
# here and not in bin/checks/baseline/ (see 開発規約).
ALLOW='
SearchController~delegate~app/Services/LedgerService.php~searchLedgersForApi が読めるフォルダで絞る
SearchLedgersTool~delegate~app/Services/LedgerService.php~searchLedgersForApi が読めるフォルダで絞る
ReadMcpResourceTool~delegate~app/Services/Mcp/McpResourceBridgeService.php~添付は LedgerPolicy::view と所属で絞る（#471）
LedgerDefineController~delegate~app/Services/Search/SearchScopeCandidateService.php~folderIdsForDefines が読めるフォルダか書けるフォルダで絞る（#477）
GetLedgerDefinesTool~delegate~app/Services/Search/SearchScopeCandidateService.php~folderIdsForDefines が読めるフォルダか書けるフォルダで絞る（#477）
GetFolderStatsTool~delegate~app/Services/AnalyticsService.php~読めるフォルダで数える
GetLedgerStatsTool~delegate~app/Services/AnalyticsService.php~読めるフォルダで数える
GetUserActivityStatsTool~delegate~app/Services/AnalyticsService.php~読めるフォルダで数える
ClaimWorkflowTaskTool~delegate~app/Services/WorkflowService.php~claimTask が点検と承認のフォルダ権限を確かめる
ExecuteApprovalTool~delegate~app/Services/WorkflowService.php~approve と returnToDraft がフォルダの承認と点検の権限を確かめる。canApprove はボタンの表示判定で担当者を見ない
TenantController~pattern~getAccessibleTenants~所属から導いたテナントの ID と名前だけを返す。印に入れないのは、テナントを回して中身を絞らない口（#466）まで通すため（#475）
OutsideSpaceHitsController~pattern~OutsideSpaceHitService->|OutsideSpaceHitService::|service->forUser~所属していないスペースの件数と情報オーナーの名前だけを返す専用の口。所属の外を数えるのが目的なので読めるフォルダでは絞れない。台帳名、記録の ID、リンク、中身は返さない（#472、ADR 3 決定 1）
GetOutsideSpaceHitsTool~pattern~OutsideSpaceHitService::|service->forUser~同上（REST の OutsideSpaceHitsController と同じサービスを通る）
GetPendingApprovalsTool~pattern~(inspector_id|approver_id).{0,8}\$user->id~自分に割り当てられた台帳だけを返す
GetClientBootstrapManifestTool~open~-~クライアントの設定手順で、テナントのデータを読まない
BootstrapClientResource~open~-~クライアントの設定手順で、テナントのデータを読まない
BootstrapClientSkillsPrompt~open~-~クライアントの設定手順で、テナントのデータを読まない
BootstrapManifestController~open~-~クライアントの設定手順で、テナントのデータを読まない
GetSearchTermsTool~open~-~同義語の語彙。俯瞰表 3 節の例外（#353）
'

cd "$PROJECT_ROOT" || exit 2

for required in "$SERVER" "$ROUTES"; do
    if [ ! -f "$required" ]; then
        echo "[$NAME] blocked: $required not found." >&2
        exit 2
    fi
done

# Strip whole-line comments and docblock lines, so a marker named in prose does not count.
# Callers pipe this into grep WITHOUT -q: under pipefail, grep -q closes the pipe on the
# first match, sed dies of SIGPIPE, and a match reads as a miss.
strip_comments() {
    sed -E '/^[[:space:]]*(\/\/|#|\*|\/\*)/d' "$1"
}

# Resolve a short class name to a file through the "use" lines of the importing file.
resolve_class() {
    local importer="$1" short="$2" fqn
    fqn=$(grep -E "^use [A-Za-z0-9_\\\\]+\\\\${short};" "$importer" | head -1 | sed -E 's/^use ([^;]+);/\1/')
    if [ -z "$fqn" ]; then
        return 1
    fi
    echo "$fqn" | sed -E 's#^App\\#app/#; s#\\#/#g; s#$#.php#'
}

ENTRIES=""
COUNT_TOOLS=0
COUNT_RESOURCES=0
COUNT_PROMPTS=0
COUNT_REST=0
FAIL=0

for prop in tools resources prompts; do
    # Read the header line too, and every class on a line: a one-line array such as
    # "$resources = [A::class, B::class];" must not be skipped (fail-open found in review).
    # substr() starts right after an ASCII match, so it never splits a multibyte character.
    classes=$(awk -v prop="$prop" '
        {
            line = $0
            if (!inside) {
                if (line !~ ("protected array \\$" prop " = \\[")) next
                inside = 1
                sub(/.*= *\[/, "", line)
            }
            done = (line ~ /\];/)
            if (done) sub(/\].*/, "", line)
            while (match(line, /[A-Za-z0-9_]+::class/)) {
                print substr(line, RSTART, RLENGTH - 7)
                line = substr(line, RSTART + RLENGTH)
            }
            if (done) inside = 0
        }
    ' "$SERVER")
    for short in $classes; do
        if ! file=$(resolve_class "$SERVER" "$short"); then
            echo "[$NAME] $SERVER: cannot resolve $short (no matching use line)." >&2
            FAIL=1
            continue
        fi
        ENTRIES="$ENTRIES$short|$file
"
        case "$prop" in
            tools) COUNT_TOOLS=$((COUNT_TOOLS + 1)) ;;
            resources) COUNT_RESOURCES=$((COUNT_RESOURCES + 1)) ;;
            prompts) COUNT_PROMPTS=$((COUNT_PROMPTS + 1)) ;;
        esac
    done
done

# routes/api.php, the route files it loads with group(base_path('routes/...')), and every
# routes/api*.php. #476 moved the content routes to routes/api-content.php and loads it from
# both routes/api.php and RouteServiceProvider; the glob catches a route file registered
# anywhere, so a missed include cannot silently drop its controllers (review of #476).
ROUTE_FILES="$ROUTES"
for candidate in routes/api*.php; do
    [ -f "$candidate" ] || continue
    case " $ROUTE_FILES " in *" $candidate "*) ;; *) ROUTE_FILES="$ROUTE_FILES $candidate" ;; esac
done
for included in $(grep -oE "base_path\(['\"]routes/[A-Za-z0-9_.-]+\.php['\"]\)" "$ROUTES" | sed -E "s/base_path\(['\"](.*)['\"]\)/\1/"); do
    case " $ROUTE_FILES " in *" $included "*) continue ;; esac
    if [ ! -f "$included" ]; then
        echo "[$NAME] $ROUTES loads $included, which does not exist." >&2
        FAIL=1
        continue
    fi
    ROUTE_FILES="$ROUTE_FILES $included"
done

for route_file in $ROUTE_FILES; do
    controllers=$(grep -E '^use App\\Http\\Controllers\\' "$route_file" | sed -E 's/^use .*\\([A-Za-z0-9_]+);/\1/')
    for short in $controllers; do
        if ! file=$(resolve_class "$route_file" "$short"); then
            echo "[$NAME] $route_file: cannot resolve $short (no matching use line)." >&2
            FAIL=1
            continue
        fi
        ENTRIES="$ENTRIES$short|$file
"
        COUNT_REST=$((COUNT_REST + 1))
    done
done

TOTAL=$((COUNT_TOOLS + COUNT_RESOURCES + COUNT_PROMPTS + COUNT_REST))
if [ "$COUNT_TOOLS" -eq 0 ] || [ "$TOTAL" -eq 0 ]; then
    echo "[$NAME] could not enumerate any MCP tool from $SERVER. The \$tools array format may have changed; fix the parser before trusting a pass." >&2
    exit 1
fi

BASELINE_NAMES=""
if [ -f "$BASELINE" ]; then
    BASELINE_NAMES=$(sed -E 's/#.*$//; s/[[:space:]]+$//' "$BASELINE" | grep -vE '^[[:space:]]*$' || true)
fi

MARKED=0
DELEGATED=0
PATTERNED=0
OPEN=0
DEBT=0
DEBT_CLEARED=""

while IFS='|' read -r short file; do
    [ -z "$short" ] && continue
    if [ ! -f "$file" ]; then
        echo "[$NAME] $short: file $file not found." >&2
        FAIL=1
        continue
    fi

    in_baseline=0
    if printf '%s\n' "$BASELINE_NAMES" | grep -x "$short" >/dev/null; then
        in_baseline=1
    fi

    if strip_comments "$file" | grep -E "$MARKERS" >/dev/null; then
        MARKED=$((MARKED + 1))
        if [ "$in_baseline" -eq 1 ]; then
            DEBT_CLEARED="$DEBT_CLEARED $short"
        fi
        continue
    fi

    rule=$(printf '%s\n' "$ALLOW" | grep -E "^${short}~" | head -1)
    if [ -n "$rule" ]; then
        mode=$(printf '%s' "$rule" | cut -d'~' -f2)
        target=$(printf '%s' "$rule" | cut -d'~' -f3)
        case "$mode" in
            delegate)
                delegate_class=$(basename "$target" .php)
                if [ ! -f "$target" ]; then
                    echo "[$NAME] $short: delegate $target not found." >&2
                    FAIL=1
                elif ! strip_comments "$file" | grep "$delegate_class" >/dev/null; then
                    echo "[$NAME] $short ($file) no longer refers to its delegate $delegate_class." >&2
                    FAIL=1
                elif ! strip_comments "$target" | grep -E "$MARKERS" >/dev/null; then
                    echo "[$NAME] $short: delegate $target has no permission marker." >&2
                    FAIL=1
                else
                    DELEGATED=$((DELEGATED + 1))
                fi
                ;;
            pattern)
                if strip_comments "$file" | grep -E "$target" >/dev/null; then
                    PATTERNED=$((PATTERNED + 1))
                else
                    echo "[$NAME] $short ($file) no longer matches its pattern: $target" >&2
                    FAIL=1
                fi
                ;;
            open)
                OPEN=$((OPEN + 1))
                ;;
            *)
                echo "[$NAME] $short: unknown mode $mode in the allow list." >&2
                FAIL=1
                ;;
        esac
        continue
    fi

    if [ "$in_baseline" -eq 1 ]; then
        DEBT=$((DEBT + 1))
        continue
    fi

    echo "[$NAME] $short ($file) shows no permission check." >&2
    echo "[$NAME]   Add a folder permission check (checkFolderPermission, Gate, readable folder IDs), or list it in the ALLOW table of this script with its delegate and reason." >&2
    FAIL=1
done <<EOF
$ENTRIES
EOF

if [ -n "$DEBT_CLEARED" ]; then
    echo "[$NAME] now passes, remove from $BASELINE:$DEBT_CLEARED" >&2
    FAIL=1
fi

if [ "$FAIL" -ne 0 ]; then
    exit 1
fi

echo "[$NAME] OK — scanned $TOTAL entry point(s): MCP tools $COUNT_TOOLS, resources $COUNT_RESOURCES, prompts $COUNT_PROMPTS; REST controllers $COUNT_REST. marker $MARKED, delegate $DELEGATED, pattern $PATTERNED, open $OPEN, baseline $DEBT."
echo "[$NAME] coverage: presence of a permission marker in the entry file or its listed delegate. Correctness, every code path, tenant membership, and closures in $ROUTES are not judged."
exit 0
