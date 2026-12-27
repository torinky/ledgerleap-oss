#!/usr/bin/env bash
# ============================================================================
# VLM コンテナ プリフライトチェック
#
# LedgerLeap の環境構築・再構築時にホストハードウェアを検出し、最適な
# VLM コンテナ (paddleocr / marker / mineru / mlx) の起動可否を判定する。
#
# ホスト側 (macOS/Linux) で実行する。Docker 内では実行しない。
# 出力の最終行は起動すべき VLM_MODEL のカンマ区切りリスト。
#
# Usage:
#   ./bin/vlm-prefight.sh [--json]
#
# Exit codes:
#   0 = 全コンテナ起動可能
#   1 = 一部のコンテナのみ起動可能 (warnings あり)
#   2 = どの VLM コンテナも起動不可
# ============================================================================

set -euo pipefail

# ---- 出力モード ----
JSON_MODE=false
[[ "${1:-}" == "--json" ]] && JSON_MODE=true

# ---- カラー ----
RED='\033[0;31m'
YELLOW='\033[1;33m'
GREEN='\033[0;32m'
CYAN='\033[0;36m'
BOLD='\033[1m'
NC='\033[0m'

# ---- 検出関数 ----

detect_platform() {
    local os arch is_apple=false brand=""
    os=$(uname -s)
    arch=$(uname -m)

    if [[ "$os" == "Darwin" ]]; then
        brand=$(sysctl -n machdep.cpu.brand_string 2>/dev/null || echo "")
        if [[ "$brand" == Apple* ]]; then
            is_apple=true
        fi
    fi

    echo "$os|$arch|$is_apple|$brand"
}

detect_ram_host() {
    # ホストの物理 RAM (bytes)
    local os
    os=$(uname -s)
    if [[ "$os" == "Darwin" ]]; then
        sysctl -n hw.memsize 2>/dev/null || echo 0
    else
        free -b 2>/dev/null | awk '/^Mem:/ {print $2}' || echo 0
    fi
}

detect_ram_docker() {
    # Docker に割り当てられたメモリ上限 (bytes)
    docker info --format '{{.MemTotal}}' 2>/dev/null || echo 0
}

detect_gpu_cuda() {
    nvidia-smi &>/dev/null && echo "true" || echo "false"
}

detect_metal() {
    # macOS ネイティブの Metal 対応チェック
    if [[ "$(uname -s)" != "Darwin" ]]; then
        echo "false"
        return
    fi
    # Metal 4 > Metal 3 > Metal 2 > Metal
    system_profiler SPDisplaysDataType 2>/dev/null | grep -q "Metal" && echo "true" || echo "false"
}

detect_mlx_vlm() {
    # system python3 と .venv-mlx の両方をチェック
    python3 -c "import mlx_vlm" 2>/dev/null && { echo "true"; return; }
    [[ -f ".venv-mlx/bin/python" ]] && .venv-mlx/bin/python -c "import mlx_vlm" 2>/dev/null && { echo "true"; return; }
    echo "false"
}

# ---- 判定ロジック ----

resolve_backends() {
    local ram_docker_gb=$1
    local has_cuda=$2
    local has_metal=$3
    local has_mlx=$4
    local is_apple=$5

    local backends=()
    local warnings=()

    # --- paddleocr: 常に起動可能 (最軽量) ---
    backends+=("paddleocr")

    # --- paddleocr-vl: CUDA GPU + 8 GB VRAM ---
    if [[ "$has_cuda" == "true" ]]; then
        backends+=("paddleocr-vl")
    fi

    # --- paddleocr-vl-mlx: Metal GPU + mlx-vlm installed ---
    if [[ "$has_metal" == "true" && "$has_mlx" == "true" ]]; then
        backends+=("paddleocr-vl-mlx")
    elif [[ "$is_apple" == "true" ]]; then
        if [[ "$has_metal" == "true" && "$has_mlx" != "true" ]]; then
            warnings+=("Apple Silicon + Metal 対応ですが mlx-vlm が未インストールです。pip install mlx-vlm で paddleocr-vl-mlx が利用可能になります。")
        fi
    fi

    # --- marker: 12 GB RAM 以上 ---
    if [[ "$ram_docker_gb" -ge 12 ]]; then
        backends+=("marker")
        if [[ "$has_cuda" != "true" ]]; then
            warnings+=("marker は GPU 非搭載のため CPU 処理になります (低速)。")
        fi
    elif [[ "$ram_docker_gb" -ge 8 ]]; then
        warnings+=("marker は起動可能ですがメモリ不足 (${ram_docker_gb}GB < 推奨 12GB) のため推奨しません。")
    else
        warnings+=("marker を起動するには Docker に 12GB 以上のメモリ割り当てが必要です (現在: ${ram_docker_gb}GB)。")
    fi

    # --- mineru: 16 GB RAM 以上 ---
    if [[ "$ram_docker_gb" -ge 12 ]]; then
        backends+=("mineru")
        if [[ "$ram_docker_gb" -lt 16 ]]; then
            warnings+=("mineru は推奨メモリ未達 (${ram_docker_gb}GB < 推奨 16GB) です。")
        fi
    else
        warnings+=("mineru を起動するには Docker に 12GB 以上のメモリ割り当てが必要です (現在: ${ram_docker_gb}GB)。")
    fi

    echo "${backends[*]}"$'\n'"${warnings[*]}"
}

# ---- メイン ----

main() {
    local platform_info ram_host ram_docker has_cuda has_metal has_mlx is_apple

    platform_info=$(detect_platform)
    IFS='|' read -r os arch is_apple brand <<< "$platform_info"

    ram_host=$(detect_ram_host)
    ram_docker=$(detect_ram_docker)
    has_cuda=$(detect_gpu_cuda)
    has_metal=$(detect_metal)
    has_mlx=$(detect_mlx_vlm)

    local ram_host_gb=$(( ram_host / 1024 / 1024 / 1024 ))
    local ram_docker_gb=$(( ram_docker / 1024 / 1024 / 1024 ))

    # 判定
    local result warnings
    result=$(resolve_backends "$ram_docker_gb" "$has_cuda" "$has_metal" "$has_mlx" "$is_apple")

    # 1 行目 = バックエンドリスト, 2 行目以降 = warnings
    local backends_str
    backends_str=$(echo "$result" | head -1)
    warnings=$(echo "$result" | tail -n +2 | grep -v '^$' || true)

    local -a backends
    IFS=' ' read -ra backends <<< "$backends_str"

    # ---- JSON 出力 ----
    if $JSON_MODE; then
        printf '{\n'
        printf '  "platform": {"os": "%s", "arch": "%s", "is_apple_silicon": %s},\n' "$os" "$arch" "$is_apple"
        printf '  "ram": {"host_gb": %d, "docker_gb": %d},\n' "$ram_host_gb" "$ram_docker_gb"
        printf '  "gpu": {"cuda": %s, "metal": %s, "mlx_vlm": %s},\n' "$has_cuda" "$has_metal" "$has_mlx"
        printf '  "backends": ['
        for i in "${!backends[@]}"; do
            printf '"%s"' "${backends[$i]}"
            [[ $i -lt $((${#backends[@]} - 1)) ]] && printf ', '
        done
        printf '],\n'
        printf '  "warnings": ['
        if [[ -n "$warnings" ]]; then
            local first=true
            while IFS= read -r line; do
                [[ -z "$line" ]] && continue
                $first && first=false || printf ', '
                printf '"%s"' "$line"
            done <<< "$warnings"
        fi
        printf ']\n'
        printf '}\n'
        exit 0
    fi

    # ---- 可読テキスト出力 ----
    echo ""
    printf "${BOLD}${CYAN}================================================================================${NC}\n"
    printf "${BOLD}${CYAN}  VLM コンテナ プリフライトチェック${NC}\n"
    printf "${BOLD}${CYAN}================================================================================${NC}\n"
    echo ""
    printf "  Platform:       ${GREEN}%s / %s${NC}\n" "$os" "$arch"
    printf "  Apple Silicon:  ${GREEN}%s${NC}" "$is_apple"
    [[ -n "$brand" ]] && printf " (%s)" "$brand"
    echo ""
    printf "  ホスト RAM:     ${GREEN}%d GB${NC}\n" "$ram_host_gb"
    printf "  Docker 割当:    ${GREEN}%d GB${NC}\n" "$ram_docker_gb"
    printf "  CUDA GPU:       ${GREEN}%s${NC}\n" "$has_cuda"
    printf "  Metal GPU:      ${GREEN}%s${NC}\n" "$has_metal"
    printf "  mlx-vlm:        ${GREEN}%s${NC}\n" "$has_mlx"
    echo ""

    # Warnings
    if [[ -n "$warnings" ]]; then
        while IFS= read -r line; do
            [[ -z "$line" ]] && continue
            printf "  ${YELLOW}⚠  ${line}${NC}\n"
        done <<< "$warnings"
        echo ""
    fi

    # 起動可否サマリ
    echo "  ${BOLD}起動可能なコンテナ:${NC}"
    for b in "${backends[@]}"; do
        printf "    ${GREEN}✓${NC} %s\n" "$b"
    done

    # 起動不可なものを赤字で表示
    local all_models=("paddleocr-vl" "paddleocr-vl-mlx" "marker" "mineru")
    echo ""
    echo "  ${BOLD}起動できないコンテナ:${NC}"
    local any_refused=false
    for m in "${all_models[@]}"; do
        local found=false
        for b in "${backends[@]}"; do
            [[ "$b" == "$m" ]] && found=true && break
        done
        if ! $found; then
            any_refused=true
            printf "    ${RED}✗${NC} %s\n" "$m"
        fi
    done
    if ! $any_refused; then
        printf "    (なし)\n"
    fi

    echo ""
    printf "${BOLD}${CYAN}================================================================================${NC}\n"
    printf "${BOLD}  COMPOSE_PROFILES=pdf で起動されるコンテナ:${NC}\n"
    if [[ " ${backends[*]} " =~ " marker " ]] && [[ " ${backends[*]} " =~ " mineru " ]]; then
        printf "  vlm-paddleocr, vlm-marker, vlm-mineru\n"
    elif [[ " ${backends[*]} " =~ " marker " ]]; then
        printf "  vlm-paddleocr, vlm-marker\n"
    elif [[ " ${backends[*]} " =~ " mineru " ]]; then
        printf "  vlm-paddleocr, vlm-mineru\n"
    else
        printf "  vlm-paddleocr のみ\n"
    fi
    printf "${BOLD}${CYAN}================================================================================${NC}\n"
    echo ""

    # Exit code
    if [[ -n "$warnings" ]]; then
        exit 1
    fi
    exit 0
}

main
