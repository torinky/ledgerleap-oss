#!/bin/bash
#
# LedgerLeap Project Setup Script
#
# This script automates the initial setup of the development environment.
# It builds the Docker containers, installs dependencies, and runs migrations.
#
# Usage:
#   ./bin/setup.sh [-p] [-h]
#
# Options:
#   -p  Use production configuration
#   -h  Show help message
#
# Exit immediately if a command exits with a non-zero status.
set -e

# --- VLM backend decision ---
SETUP_SCRIPT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
# shellcheck source=lib/vlm-backend-resolve.sh
source "$SETUP_SCRIPT_DIR/lib/vlm-backend-resolve.sh"
# shellcheck source=lib/gpu-generation-resolve.sh
source "$SETUP_SCRIPT_DIR/lib/gpu-generation-resolve.sh"
# shellcheck source=lib/build-plan-resolve.sh
source "$SETUP_SCRIPT_DIR/lib/build-plan-resolve.sh"

# --- Helper Functions ---
info() {
    echo "INFO: $1" >&2
}

error() {
    echo "ERROR: $1" >&2
}

warn() {
    echo "WARN: $1"
}

# macOS (BSD sed) requires empty backup extension; GNU sed (Linux) does not
if [[ "$(uname)" == "Darwin" ]]; then
    sed_i() { sed -i '' "$@"; }
else
    sed_i() { sed -i "$@"; }
fi

# .env (デフォルト) に KEY=VALUE を書き込む。既存行があれば置換、なければ追記する。
# `sed -i` はパターン無マッチでも exit 0 を返すため、
# `sed_i "..." .env 2>/dev/null || echo "..." >> .env` という書き方は
# キーが未存在のとき何も書き込まれずに静かに失敗する (Issue #343)。
env_upsert() {
    local key="$1" value="$2" file="${3:-.env}"
    if grep -q "^${key}=" "$file" 2>/dev/null; then
        sed_i "s|^${key}=.*|${key}=${value}|" "$file"
    else
        echo "${key}=${value}" >> "$file"
    fi
}

print_usage() {
    echo "Usage: $0 [-p] [-n] [-d] [-h]"
    echo ""
    echo "Options:"
    echo "  -p  Use production configuration"
    echo "  -n  Build Docker images without cache"
    echo "  -d  Print resolved .env values and COMPOSE_FILE, then exit (no docker build/up, no migrations)"
    echo "  -h  Show this help message"
    echo ""
    echo "Environment detection:"
    echo "  - Architecture:   Automatically detected (ARM64/AMD64)"
    echo "  - NVIDIA GPU:     nvidia-smi + Docker runtime (WSL2 supported)"
    echo "  - PaddleOCR:      GPU if NVIDIA accessible, else CPU (user override via .env)"
    echo "  - Embedding:      torch GPU (cuda) if GPU support is enabled (follows PADDLEOCR_DEVICE), else CPU (user override via .env RAG_DEVICE)"
    echo "  - VLM backend:    auto-selected based on arch/GPU/OS"
    echo "  - Mac Apple Si:   MLX-VLM (Metal) if available, fallback to Docker"
    echo "  - PDF containers: Started if RAM ≥12 GB (marker/mineru)"
    echo "  - Build jobs:     BUILD_JOBS in .env (default 1, max 4)"
    echo ""
    echo "Examples:"
    echo "  $0      # Development environment"
    echo "  $0 -p   # Production environment"
    echo "  $0 -n   # Rebuild without cache"
}

# --- Environment Configuration ---
ENV="development"
NO_CACHE=false
DRY_RUN=false
COMPOSE_FILES_ARRAY=()
MLX_ENABLED=false  # Track whether MLX-VLM backend is active

# 0. .env ファイルの存在確認
if [ ! -f .env ]; then
    info "Creating .env file from .env.example..."
    cp .env.example .env
fi

# .env を読み込む（ユーザー設定値の参照用 — ハードウェア検出は下記で毎回再実行）
if [ -f ".env" ]; then
    set -a
    source .env
    set +a
fi

# 1. ベースファイルの追加
COMPOSE_FILES_ARRAY+=("docker-compose.yml")

# 2. 環境に応じたオーバーライドファイルの判定
while getopts "pndh" opt; do
  case ${opt} in
    p )
      ENV="production"
      if [ ! -f "docker-compose.prod.yml" ]; then
        error "docker-compose.prod.yml not found. This file is excluded from the public repository. Obtain it from the private repository or skip production mode."
        exit 1
      fi
      COMPOSE_FILES_ARRAY+=("docker-compose.prod.yml")
      ;;
    n )
      NO_CACHE=true
      ;;
    d )
      DRY_RUN=true
      ;;
    h )
      print_usage
      exit 0
      ;;
    \? )
      error "Invalid option"
      print_usage
      exit 1
      ;;
  esac
done

# 開発環境では docker-compose.override.yml が自動で読み込まれる
# （Docker Compose のデフォルト挙動）
if [ "$ENV" = "development" ] && [ -f "docker-compose.override.yml" ]; then
    COMPOSE_FILES_ARRAY+=("docker-compose.override.yml")
    info "Added docker-compose.override.yml to COMPOSE_FILE (development mode)"
    # Docker Composeのデフォルトの自動読み込みは、COMPOSE_FILEが明示的に指定された場合は機能しないため、ここで明示的に追加する
fi

# ============================================================
# HARDWARE DETECTION
# .env 参照の前に毎回実行 — 検出結果は下記決定ロジックで
# .env のユーザー明示設定と比較される
# ============================================================

# OS / WSL2 / Apple Silicon の識別
detect_platform() {
    PLATFORM_OS="linux"
    IS_WSL2=false
    IS_APPLE_SILICON=false

    case "$(uname)" in
        Darwin)
            PLATFORM_OS="macos"
            if [[ "$(uname -m)" == "arm64" ]]; then
                IS_APPLE_SILICON=true
            fi
            ;;
        Linux)
            if grep -qi microsoft /proc/version 2>/dev/null; then
                IS_WSL2=true
            fi
            ;;
    esac
}

# CPU アーキテクチャ
detect_arch() {
    ARCH=$(uname -m)
}

# メモリ（Docker 割当 > ホストメモリの優先順位）
detect_ram() {
    DETECTED_RAM_GB=0
    DOCKER_MEM=$(docker info --format '{{.MemTotal}}' 2>/dev/null) || DOCKER_MEM=0
    if [[ $DOCKER_MEM -gt 0 ]]; then
        DETECTED_RAM_GB=$((DOCKER_MEM / 1073741824))
    elif [[ "$PLATFORM_OS" == "macos" ]]; then
        DETECTED_RAM_GB=$(($(sysctl -n hw.memsize) / 1073741824))
    else
        DETECTED_RAM_GB=$(($(awk '/MemTotal/ {print $2}' /proc/meminfo) / 1048576))
    fi
}

# NVIDIA GPU: ホストドライバ + Docker runtime の 2 層確認
# （WSL2 では nvidia-smi が利用可能でも Docker passthrough に制約あり）
detect_gpu() {
    HAS_NVIDIA_GPU=false
    DOCKER_HAS_NVIDIA_RUNTIME=false
    GPU_GPU_ACCESSIBLE=false
    GPU_COMPUTE_CAP=""

    # Layer 1: ホストの NVIDIA ドライバ
    if command -v nvidia-smi &>/dev/null && nvidia-smi &>/dev/null 2>&1; then
        HAS_NVIDIA_GPU=true
        # compute capability (例: "12.0") — vlm-paddleocr-vl の GPU 世代別
        # ビルド分岐 (Issue #432) にのみ使う。複数GPU搭載時は先頭の値を採用。
        GPU_COMPUTE_CAP=$(nvidia-smi --query-gpu=compute_cap --format=csv,noheader 2>/dev/null | head -1 | tr -d '[:space:]')
    fi

    # Layer 2: Docker からの GPU アクセス可能性
    if docker info 2>/dev/null | grep -q 'nvidia'; then
        DOCKER_HAS_NVIDIA_RUNTIME=true
    fi

    # 両方満たせばコンテナからの GPU 利用が可能
    if [[ "$HAS_NVIDIA_GPU" == "true" && "$DOCKER_HAS_NVIDIA_RUNTIME" == "true" ]]; then
        GPU_GPU_ACCESSIBLE=true
    fi

    if [[ "$IS_WSL2" == "true" ]]; then
        if [[ "$HAS_NVIDIA_GPU" == "true" ]]; then
            info "[WSL2] nvidia-smi detected — NVIDIA GPU driver is available"
        fi
        if [[ "$DOCKER_HAS_NVIDIA_RUNTIME" == "true" ]]; then
            info "[WSL2] Docker nvidia runtime available — GPU passthrough is configured"
        fi
    fi
}

# ---- Run detection ----
detect_platform
detect_arch
detect_ram
detect_gpu

PLATFORM_NOTE=""
[[ "$IS_WSL2" == "true" ]] && PLATFORM_NOTE=" (WSL2)"
[[ "$IS_APPLE_SILICON" == "true" ]] && PLATFORM_NOTE=" (Apple Silicon)"
info "System: $(uname) / $ARCH$PLATFORM_NOTE"
info "RAM: ${DETECTED_RAM_GB} GB (detected)"
info "GPU: host driver=$HAS_NVIDIA_GPU, Docker runtime=$DOCKER_HAS_NVIDIA_RUNTIME, accessible=$GPU_GPU_ACCESSIBLE"

# ---- Architecture compose overlay ----

if [[ "$ARCH" == "arm64" || "$ARCH" == "aarch64" ]]; then
    if [ -f "docker-compose.arm64.yml" ]; then
        COMPOSE_FILES_ARRAY+=("docker-compose.arm64.yml")
        info "Using ARM64 architecture configuration"
    fi
elif [[ "$ARCH" == "x86_64" ]]; then
    if [ -f "docker-compose.amd64.yml" ]; then
        COMPOSE_FILES_ARRAY+=("docker-compose.amd64.yml")
        info "Using AMD64 architecture configuration"
    fi
else
    error "Unsupported architecture: $ARCH"
    exit 1
fi

# ---- PADDLEOCR_DEVICE decision ----
#   検出結果と .env のユーザー設定値を比較し、最終値を決定する。
#   - auto/未設定 → 検出値を採用
#   - 検出値と一致 → そのまま（.env 更新不要）
#   - 不一致       → ユーザー設定を尊重し警告メッセージを表示

if [[ "$GPU_GPU_ACCESSIBLE" == "true" ]]; then
    DETECTED_DEVICE="gpu"
else
    DETECTED_DEVICE="cpu"
fi

if [[ -z "$PADDLEOCR_DEVICE" || "$PADDLEOCR_DEVICE" == "auto" ]]; then
    PADDLEOCR_DEVICE_FINAL="$DETECTED_DEVICE"
    sed_i "s|^PADDLEOCR_DEVICE=.*|PADDLEOCR_DEVICE=$DETECTED_DEVICE|" .env 2>/dev/null \
        || echo "PADDLEOCR_DEVICE=$DETECTED_DEVICE" >> .env
    info "PADDLEOCR_DEVICE=$DETECTED_DEVICE (auto-detected)"
elif [[ "$PADDLEOCR_DEVICE" == "gpu" && "$DETECTED_DEVICE" == "cpu" && "$HAS_NVIDIA_GPU" == "true" && "$DOCKER_HAS_NVIDIA_RUNTIME" == "false" ]]; then
    # 特殊ケース: ホストに GPU があるが Docker からアクセス不可
    warn "PADDLEOCR_DEVICE=gpu is set but Docker GPU passthrough is not available."
    warn "  → NVIDIA Container Toolkit may not be installed."
    warn "  → Keeping PADDLEOCR_DEVICE=gpu (user setting), but GPU containers may fail."
    PADDLEOCR_DEVICE_FINAL="gpu"
elif [[ "$PADDLEOCR_DEVICE" == "gpu" && "$DETECTED_DEVICE" == "cpu" ]]; then
    warn "PADDLEOCR_DEVICE=gpu is set but no NVIDIA GPU detected on host."
    warn "  → Keeping PADDLEOCR_DEVICE=gpu (user setting). GPU containers will fail without GPU."
    PADDLEOCR_DEVICE_FINAL="gpu"
elif [[ "$PADDLEOCR_DEVICE" == "cpu" && "$DETECTED_DEVICE" == "gpu" ]]; then
    if [[ "$IS_WSL2" == "true" ]]; then
        info "[WSL2] PADDLEOCR_DEVICE=cpu (user setting) — PaddlePaddle GPU may have compatibility issues in WSL2."
        info "  → GPU-capable Docker runtime is available. Run with PADDLEOCR_DEVICE=gpu to test."
    else
        info "PADDLEOCR_DEVICE=cpu is set despite NVIDIA GPU detected."
        info "  → Set PADDLEOCR_DEVICE=gpu to enable GPU-accelerated OCR."
    fi
    PADDLEOCR_DEVICE_FINAL="$PADDLEOCR_DEVICE"
else
    PADDLEOCR_DEVICE_FINAL="$PADDLEOCR_DEVICE"
fi

export PADDLEOCR_DEVICE="$PADDLEOCR_DEVICE_FINAL"

# ---- GPU compose overlay ----
if [ "$PADDLEOCR_DEVICE_FINAL" = "gpu" ]; then
    if [ -f "docker-compose.gpu.yml" ]; then
        COMPOSE_FILES_ARRAY+=("docker-compose.gpu.yml")
        GPU_ENABLED=true
        info "GPU support enabled"
    else
        error "docker-compose.gpu.yml not found, but PADDLEOCR_DEVICE=gpu is set"
        exit 1
    fi
else
    GPU_ENABLED=false
fi

# ---- vlm-paddleocr-vl GPU世代別ビルド引数 (Issue #432) ----
#   ベースイメージ (paddlepaddle/paddle:3.3.1-gpu-cuda12.6-cudnn9.5) 同梱の
#   PaddlePaddle は Blackwell (sm_120, RTX 50系) 用カーネルを含まず起動時に
#   クラッシュするため、Blackwell 検出時だけ cu129 index の Blackwell 対応
#   paddlepaddle-gpu で上書きインストールする。サービス自体は分岐せず、
#   docker-compose.gpu.yml の vlm-paddleocr-vl に渡すビルド引数だけが変わる。
#   GPU_ENABLED=false のホストでは値は空のまま .env に残る(ビルド自体されない)。
if [[ "$GPU_ENABLED" == "true" ]]; then
    resolve_gpu_generation "$GPU_COMPUTE_CAP"
    resolve_paddle_gpu_build_args "$RESOLVED_GPU_GENERATION"
    if [[ "$RESOLVED_GPU_GENERATION" == "blackwell" ]]; then
        info "GPU generation: Blackwell (compute_cap=$GPU_COMPUTE_CAP) — vlm-paddleocr-vl will build with $RESOLVED_PADDLE_GPU_PIP_PACKAGE"
    fi
else
    RESOLVED_PADDLE_GPU_PIP_INDEX=""
    RESOLVED_PADDLE_GPU_PIP_PACKAGE=""
fi
env_upsert VLM_PADDLEOCR_VL_GPU_PIP_INDEX "$RESOLVED_PADDLE_GPU_PIP_INDEX"
env_upsert VLM_PADDLEOCR_VL_GPU_PIP_PACKAGE "$RESOLVED_PADDLE_GPU_PIP_PACKAGE"

# ---- RAG_DEVICE decision ----
#   embedding コンテナの torch 推論デバイス。GPU 検出結果と .env のユーザー設定値を比較し、最終値を決定する。
#   - auto/未設定 → 検出値を採用
#   - ユーザーが明示的に指定 → そのまま尊重（不一致時は警告のみ）
#   注意: embedding イメージが実際に CUDA 版 torch でビルドされるのは docker-compose.gpu.yml が
#   COMPOSE_FILE に含まれる場合のみ（$GPU_ENABLED で判定、PADDLEOCR_DEVICE 起点）。
#   ここでの検出を $GPU_GPU_ACCESSIBLE 単体ではなく $GPU_ENABLED に合わせることで、
#   「RAG_DEVICE=cuda なのに CPU 版イメージがビルドされる」不整合を防ぐ。

RAG_DEVICE_DETECTED=$([ "$GPU_ENABLED" == "true" ] && echo "cuda" || echo "cpu")

if [[ -z "$RAG_DEVICE" || "$RAG_DEVICE" == "auto" ]]; then
    env_upsert RAG_DEVICE "$RAG_DEVICE_DETECTED"
    info "RAG_DEVICE=$RAG_DEVICE_DETECTED (auto-detected)"
elif [[ "$RAG_DEVICE" == "cuda" && "$RAG_DEVICE_DETECTED" == "cpu" ]]; then
    info "RAG_DEVICE=cuda is set but docker-compose.gpu.yml is not active (PADDLEOCR_DEVICE=$PADDLEOCR_DEVICE_FINAL)."
    info "  → Keeping RAG_DEVICE=cuda (user setting), but the embedding image builds with CPU-only torch and will fail to load the model."
    info "  → Set PADDLEOCR_DEVICE=gpu (or auto, on a GPU-accessible host) to enable the CUDA build."
elif [[ "$RAG_DEVICE" == "cpu" && "$RAG_DEVICE_DETECTED" == "cuda" ]]; then
    info "RAG_DEVICE=cpu is set despite GPU support being enabled (PADDLEOCR_DEVICE=$PADDLEOCR_DEVICE_FINAL)."
    info "  → Set RAG_DEVICE=cuda to enable GPU-accelerated embedding."
fi

# ---- VLM_MODEL decision ----
#   アーキテクチャ・GPU・OS に応じて最適なバックエンドを選択する。
#   決定ロジックは lib/vlm-backend-resolve.sh の resolve_vlm_backend() に委譲する。
#   ユーザーが marker/mineru 等を明示設定している場合はスキップ。
#   - x86_64 + GPU検出（docker-compose.gpu.yml適用時）→ paddleocr-vl
#     （vlm-paddleocr-vl、CUDA同梱の専用サービス。Issue #431）
#   - x86_64（GPU未検出）            → paddleocr（軽量、CPU版 PaddlePaddle）
#   - Mac Apple Silicon              → MLX-VLM (Metal) 優先、不可なら paddleocr
#   - ARM64 Linux（非 Mac）          → RAM 12GB 以上なら mineru、未満なら据え置き+警告
#   - 上記以外                       → paddleocr

VLM_MODEL_USER="${VLM_MODEL:-}"

# 未設定 / auto のときだけ自動判定の対象にする。PADDLEOCR_DEVICE/RAG_DEVICE と
# 同じ規律 — 具体的なバックエンド名をユーザーが明示していれば、それが本スクリプトの
# 既知の値であっても上書きしない。
if is_vlm_model_default "$VLM_MODEL_USER"; then
    VLM_MODEL_IS_DEFAULT=true
else
    VLM_MODEL_IS_DEFAULT=false
fi

if [[ "$VLM_MODEL_IS_DEFAULT" == "true" ]]; then
    if [[ "$PLATFORM_OS" == "macos" && "$IS_APPLE_SILICON" == "true" ]]; then
        # --- Mac Apple Silicon: MLX-VLM check ---
        info "Mac Apple Silicon — checking MLX-VLM availability..."

        MLX_READY=false
        MIN_MLX_VERSION="0.6.0"

        if [ -f "./scripts/start-vlm-mlx.sh" ]; then
            INSTALL_OK=true
            if [[ "$DRY_RUN" == "true" ]]; then
                info "--dry-run: skipping scripts/start-vlm-mlx.sh --install (dependency install has side effects)"
            elif ! bash ./scripts/start-vlm-mlx.sh --install; then
                INSTALL_OK=false
            fi

            if [[ "$INSTALL_OK" == "true" ]]; then
                if [ -f ".venv-mlx/bin/python" ]; then
                    MLX_VER=$(.venv-mlx/bin/python -c "import mlx_vlm; print(mlx_vlm.__version__)" 2>/dev/null) || MLX_VER=""
                else
                    MLX_VER=""
                fi

                if [[ -n "$MLX_VER" ]]; then
                    VER_CHECK=$(printf '%s\n%s\n' "$MIN_MLX_VERSION" "$MLX_VER" | sort -V | tail -1)
                    if [[ "$VER_CHECK" == "$MLX_VER" ]]; then
                        info "mlx-vlm $MLX_VER installed — OK"
                        MLX_READY=true
                    else
                        info "mlx-vlm $MLX_VER is too old (need >= $MIN_MLX_VERSION)"
                    fi
                else
                    info "mlx-vlm installation could not be verified"
                fi
            else
                info "mlx-vlm installation failed"
            fi
        else
            info "scripts/start-vlm-mlx.sh not found — skipping MLX setup"
        fi

        resolve_vlm_backend "$PLATFORM_OS" "$IS_APPLE_SILICON" "$ARCH" "$GPU_ENABLED" "$MLX_READY" "$DETECTED_RAM_GB"
        VLM_MODEL_FINAL="$RESOLVED_VLM_MODEL"
        MLX_ENABLED="$RESOLVED_MLX_ENABLED"
        env_upsert VLM_MODEL "$VLM_MODEL_FINAL"
        env_upsert VLM_URL "$RESOLVED_VLM_URL"
        env_upsert VLM_IMAGE_URL "$RESOLVED_VLM_IMAGE_URL"
        if [[ "$MLX_ENABLED" == "true" ]]; then
            export VLM_URL="$RESOLVED_VLM_URL"
            export VLM_IMAGE_URL="$RESOLVED_VLM_IMAGE_URL"
            info "VLM backend: MLX-VLM (Metal, Mac-native) — all image traffic → $RESOLVED_VLM_IMAGE_URL"
        else
            info "VLM backend: $VLM_MODEL_FINAL (Docker) — image traffic → $RESOLVED_VLM_IMAGE_URL"
        fi
    elif [[ "$ARCH" == "x86_64" || "$ARCH" == "arm64" || "$ARCH" == "aarch64" ]]; then
        # vlm-paddleocr-vl (docker-compose.gpu.yml) は x86_64 専用サービス。
        # ここは $GPU_ENABLED (compose overlay が含まれるか) ではなく
        # $GPU_GPU_ACCESSIBLE (実ハードウェアが使えるか) で判定する。
        # $GPU_ENABLED はユーザーが PADDLEOCR_DEVICE=gpu を実GPU無しで強制設定
        # した場合も true になる (244-282行目、ユーザー設定を尊重する既存仕様)
        # ため、それをそのまま使うと画像OCRルーティングまで存在しない/クラッシュ
        # する GPU サービスへ倒れてしまう。RAG_DEVICE (300行目) が意図的に
        # $GPU_ENABLED を使うのとは動機が異なる点に注意 — RAG_DEVICE は
        # 「ビルドされた embedding イメージの種類 (CPU/GPU版torch) に一致させる」
        # ためだが、vlm-paddleocr-vl は CPU/GPU で分岐しない単一 GPU 専用ビルド
        # なので、その動機は当てはまらない (Issue #431)。
        GPU_SERVICE_AVAILABLE="false"
        [[ "$ARCH" == "x86_64" ]] && GPU_SERVICE_AVAILABLE="$GPU_GPU_ACCESSIBLE"
        resolve_vlm_backend "$PLATFORM_OS" "$IS_APPLE_SILICON" "$ARCH" "$GPU_ENABLED" "false" "$DETECTED_RAM_GB" "$GPU_SERVICE_AVAILABLE"
        VLM_MODEL_FINAL="$RESOLVED_VLM_MODEL"
        if [[ -n "$VLM_MODEL_FINAL" ]]; then
            env_upsert VLM_MODEL "$VLM_MODEL_FINAL"
            env_upsert VLM_IMAGE_URL "$RESOLVED_VLM_IMAGE_URL"
            info "VLM backend: $VLM_MODEL_FINAL — image traffic → $RESOLVED_VLM_IMAGE_URL"
        else
            warn "$RESOLVED_DEGRADED_REASON"
        fi
    else
        resolve_vlm_backend "$PLATFORM_OS" "$IS_APPLE_SILICON" "$ARCH" "false" "false" "$DETECTED_RAM_GB"
        VLM_MODEL_FINAL="$RESOLVED_VLM_MODEL"
        env_upsert VLM_MODEL "$VLM_MODEL_FINAL"
        env_upsert VLM_IMAGE_URL "$RESOLVED_VLM_IMAGE_URL"
        info "VLM backend: $VLM_MODEL_FINAL"
    fi
    export VLM_MODEL="$VLM_MODEL_FINAL"
else
    case "$VLM_MODEL_USER" in
        paddleocr-vl)
            # vlm-paddleocr-vl (docker-compose.gpu.yml, Issue #431) が GPU ホストで
            # 実在するようになったため、実GPUがあればこの手動設定は正しく動く。
            # 判定は $GPU_ENABLED ではなく $GPU_GPU_ACCESSIBLE を使う —
            # PADDLEOCR_DEVICE=gpu を実GPU無しで強制設定した場合も $GPU_ENABLED
            # は true になるため、それだと本来警告すべきケースを見逃す。
            # GPU 未検出ホストでは vlm-paddleocr-vl 自体が初期化に失敗するため、
            # その場合のみ警告する。ユーザーの意図的な選択と区別できないため
            # 上書きはしない。
            if [[ "$GPU_GPU_ACCESSIBLE" != "true" ]]; then
                warn "VLM_MODEL=paddleocr-vl is set but no GPU was detected on this host."
                warn "  vlm-paddleocr-vl (docker-compose.gpu.yml) requires an NVIDIA GPU and"
                warn "  will fail to initialize without one (paddleocr-vl-cpu is the CPU-safe"
                warn "  alternative, and is not affected by this warning)."
                warn "  Remove the VLM_MODEL line from .env and re-run to get the corrected"
                warn "  default, or confirm VLM_URL/VLM_IMAGE_URL still point at a working backend."
            fi
            ;;
        *)
            info "VLM_MODEL=$VLM_MODEL_USER (user set — keeping as-is)"
            ;;
    esac
fi

# VLM_ENABLED を常に true に設定（無効化する場合は .env で明示的に VLM_ENABLED=false）
if [[ "$(grep -c "^VLM_ENABLED=" .env)" -eq 0 ]]; then
    echo "VLM_ENABLED=true" >> .env
    info "VLM_ENABLED=true added to .env (default: enabled)"
fi

# ---- PDF containers (marker/mineru) ----
#   vlm-prefight.sh に実ハードウェア検出を委譲。戻り値 JSON の
#   backends リストに基づき、RAM 要件を満たすもののみ起動する。
#   marker: ≥12 GB RAM (GPU-first), mineru: ≥12 GB RAM (CPU pipeline)
info "Running VLM preflight check..."
VLM_PREFLIGHT=$(./bin/vlm-prefight.sh --json 2>/dev/null) || VLM_PREFLIGHT=""

if [[ -n "$VLM_PREFLIGHT" ]]; then
    BACKENDS=$(echo "$VLM_PREFLIGHT" | python3 -c "
import json,sys
data=json.load(sys.stdin)
print(','.join(data['backends']))
" 2>/dev/null) || BACKENDS="paddleocr"

    if echo "$BACKENDS" | grep -q "marker"; then
        info "marker (PDF→Markdown) will be started (RAM sufficient)"
        sed_i "s|^#\?VLM_PDF_URL=.*|VLM_PDF_URL=http://vlm-marker:8000|" .env 2>/dev/null
    else
        info "marker skipped — check bin/vlm-prefight.sh for details"
        sed_i "s|^VLM_PDF_URL=.*|# VLM_PDF_URL not set (marker requires ≥12 GB Docker RAM)|" .env 2>/dev/null
    fi

    if echo "$BACKENDS" | grep -q "mineru"; then
        info "mineru (PDF→Markdown, CPU pipeline) will be started (RAM sufficient)"
        sed_i "s|^#\?VLM_FALLBACK_URL=.*|VLM_FALLBACK_URL=http://vlm-mineru:8000|" .env 2>/dev/null
    else
        info "mineru skipped — check bin/vlm-prefight.sh for details"
        sed_i "s|^VLM_FALLBACK_URL=.*|# VLM_FALLBACK_URL not set (mineru requires ≥12 GB Docker RAM)|" .env 2>/dev/null
    fi

    if echo "$BACKENDS" | grep -qE "marker|mineru"; then
        export COMPOSE_PROFILES=pdf
        info "COMPOSE_PROFILES=pdf — marker/mineru containers will be started"
    else
        info "No PDF backends available — skipping COMPOSE_PROFILES=pdf"
    fi
else
    warn "vlm-prefight.sh failed — PDF containers (marker/mineru) will not be started"
    warn "Run './bin/vlm-prefight.sh' manually to diagnose."
fi

# ---- COMPOSE_FILE ----
export COMPOSE_FILE=$(IFS=: ; echo "${COMPOSE_FILES_ARRAY[*]}")
info "Using COMPOSE_FILE: $COMPOSE_FILE"

# .env に永続化する。export だけだとこの setup.sh のシェルプロセス限りで消えるため、
# 以後 setup.sh を経由しない `sail up` / `docker compose up` がアーキテクチャ別
# overlay (docker-compose.arm64.yml 等) を含まずにコンテナを再作成してしまい、
# Apple Silicon 向けの VLM 切り替え設定 (vlm-paddleocr 無効化 + extra_hosts) が
# 失われる問題があった。docker compose CLI は .env の COMPOSE_FILE を自動で読む。
# (Issue #343)
env_upsert COMPOSE_FILE "$COMPOSE_FILE"

if [[ "$DRY_RUN" == "true" ]]; then
    info "--dry-run: stopping before docker build/up, dependency install, migrations."
    exit 0
fi

# --- Prerequisites Check ---

# vendor/ がない場合は Docker 経由で Composer をブートストラップする
# (vendor/ は .gitignore 対象のため fresh clone では存在しない)
if [ ! -f "./vendor/bin/sail" ]; then
    info "vendor/ not found. Bootstrapping Composer dependencies via Docker..."
    if ! command -v docker &> /dev/null; then
        error "Docker is not installed or not in PATH. Please install Docker and try again."
        exit 1
    fi
    # 指定しないと Linux と WSL では vendor/ が root の持ち物になり、後の sail composer install が書き込めない。
    docker run --rm \
        -u "$(id -u):$(id -g)" \
        -e COMPOSER_HOME=/tmp/composer \
        -v "$(pwd):/app" \
        -w /app \
        composer:latest install --ignore-platform-reqs --no-scripts
    info "Composer bootstrap complete."
fi

# --- Main Setup ---

info "Starting LedgerLeap setup..."

# Build and start Docker containers
info "Building and starting Docker containers with Sail... (This may take a while)"

BUILD_ARGS=()
if [ "$NO_CACHE" = true ]; then
    info "Building without cache..."
    info "  --no-cache also discards BuildKit cache mounts (pip / apt) kept for the next build."
    BUILD_ARGS+=("--no-cache")
fi

setup_shared_builder() {
    local builder_name="ledgerleap-shared-cache"

    if ! docker buildx version >/dev/null 2>&1; then
        # stdout は「ビルダー名」の返り値なので、警告は必ず stderr へ出す。
        # ここを stdout に書くと SHARED_BUILDER が警告文になり、
        # buildx 不在の判定（空であること）が壊れる。
        warn "docker buildx is not available. Falling back to the default Docker builder cache." >&2
        echo ""
        return 1
    fi

    if ! docker buildx inspect "$builder_name" >/dev/null 2>&1; then
        info "Creating shared cache builder: $builder_name"
        docker buildx create --name "$builder_name" --driver docker-container >/dev/null
    fi

    echo "$builder_name"
}

build_service() {
    local service="$1"

    if [ -n "$SHARED_BUILDER" ]; then
        ./bin/sail build "${BUILD_ARGS[@]}" --builder "$SHARED_BUILDER" "$service"
    else
        ./bin/sail build "${BUILD_ARGS[@]}" "$service"
    fi
}

# run_parallel_build JOBS SERVICE...
#   サービスビルドを JOBS 本ずつのバッチへ分けて並列に起動し、バッチ単位で待つ。
#   bash 3.2 には wait -n が無いため、バッチの外へは出ない（#461 計画書 §3.9）。
#   出力はサービスごとのファイルへ落とし、完了順に見出しを付けて stderr へ流す。
#   BUILD_JOBS が 1 のときは使わない（現行どおり素通し）。
run_parallel_build() {
    local jobs="$1"
    shift

    local tmpdir
    local failed_names=""
    local batch_no=0
    local batch
    local pids
    local name
    local pid
    local status

    tmpdir=$(mktemp -d "${TMPDIR:-/tmp}/ledgerleap-build.XXXXXX") || {
        error "Could not create a temporary directory for parallel build logs"
        exit 1
    }

    while IFS= read -r batch; do
        [ -z "$batch" ] && continue
        batch_no=$((batch_no + 1))
        pids=""

        for name in $batch; do
            info "Building service: $name (batch $batch_no, BUILD_JOBS=$jobs)"
            (
                set +e
                build_service "$name" >"$tmpdir/$name.log" 2>&1
                echo "$?" >"$tmpdir/$name.exit"
                # 完了順を残す。1 行の追記は同時実行でも混ざらない。
                echo "$name" >>"$tmpdir/done"
            ) &
            pids="$pids $!"
        done

        for pid in $pids; do
            wait "$pid" || true
        done

        if [ -f "$tmpdir/done" ]; then
            while IFS= read -r name; do
                [ -z "$name" ] && continue
                echo "" >&2
                echo "===== $name =====" >&2
                cat "$tmpdir/$name.log" >&2 2>/dev/null || true
                status=$(cat "$tmpdir/$name.exit" 2>/dev/null) || status=""
                [ -z "$status" ] && status=1
                if [ "$status" -ne 0 ]; then
                    failed_names="$failed_names $name"
                fi
            done <"$tmpdir/done"
            : >"$tmpdir/done"
        fi

        if [ -n "$failed_names" ]; then
            break
        fi
    done <<EOF
$(plan_build_batches "$jobs" "$@")
EOF

    rm -rf "$tmpdir"

    if [ -n "$failed_names" ]; then
        error "Build failed for:${failed_names}"
        exit 1
    fi
}

SHARED_BUILDER="$(setup_shared_builder || true)"

resolve_build_jobs "${BUILD_JOBS:-}"
if [ -n "$RESOLVED_BUILD_JOBS_REASON" ]; then
    warn "$RESOLVED_BUILD_JOBS_REASON"
fi
BUILD_JOBS="$RESOLVED_BUILD_JOBS"
export BUILD_JOBS

BUILD_PLAN=$(docker compose config --format json 2>/dev/null | resolve_build_plan) || BUILD_PLAN=""

BUILD_SERVICES=()
SKIPPED_SERVICES=()
SKIPPED_REPRESENTATIVES=()
while IFS=$'\t' read -r build_service_name build_service_representative; do
    [ -z "$build_service_name" ] && continue
    if [ -n "$build_service_representative" ]; then
        SKIPPED_SERVICES+=("$build_service_name")
        SKIPPED_REPRESENTATIVES+=("$build_service_representative")
    else
        BUILD_SERVICES+=("$build_service_name")
    fi
done <<EOF
$BUILD_PLAN
EOF

i=0
while [ "$i" -lt "${#SKIPPED_SERVICES[@]}" ]; do
    info "Skipping build for ${SKIPPED_SERVICES[$i]} (build configuration is identical to ${SKIPPED_REPRESENTATIVES[$i]})"
    i=$((i + 1))
done

# queue は additional_contexts で laravel (= sail-8.4/app) を同じビルド呼び出しへ
# 引き込む。laravel を別の呼び出しでも建てると、--no-cache のときに
# sail-8.4/app を 2 回フルビルドする。queue があるときは laravel を単独で呼ばない。
QUEUE_IN_PLAN=false
for service in "${BUILD_SERVICES[@]}"; do
    if [ "$service" = "queue" ]; then
        QUEUE_IN_PLAN=true
    fi
done

if [ "$QUEUE_IN_PLAN" = true ]; then
    REMAINING_SERVICES=()
    for service in "${BUILD_SERVICES[@]}"; do
        if [ "$service" = "laravel" ]; then
            info "Skipping build for laravel (queue builds it as an additional_contexts dependency)"
        else
            REMAINING_SERVICES+=("$service")
        fi
    done
    BUILD_SERVICES=("${REMAINING_SERVICES[@]}")
fi

if [ -z "$SHARED_BUILDER" ]; then
    if [ ${#BUILD_SERVICES[@]} -eq 0 ]; then
        error "Could not resolve the build target list, and docker buildx is not available."
        error "queue is built through additional_contexts, so setup cannot rule it out of a one-shot build."
        error "Install docker buildx (it ships with Docker Desktop and Docker Engine 23+) and re-run."
        exit 1
    fi
    for service in "${BUILD_SERVICES[@]}"; do
        if [ "$service" = "queue" ]; then
            error "queue is built on sail-8.4/app through additional_contexts, which the classic builder cannot resolve."
            error "Install docker buildx (it ships with Docker Desktop and Docker Engine 23+) and re-run."
            exit 1
        fi
    done
fi

if [ ${#BUILD_SERVICES[@]} -eq 0 ]; then
    warn "Could not resolve build service list. Falling back to one-shot build."
    if [ -n "$SHARED_BUILDER" ]; then
        ./bin/sail build "${BUILD_ARGS[@]}" --builder "$SHARED_BUILDER"
    else
        ./bin/sail build "${BUILD_ARGS[@]}"
    fi
elif [ "$BUILD_JOBS" -le 1 ]; then
    info "Building services serially with shared cache: ${BUILD_SERVICES[*]}"
    for service in "${BUILD_SERVICES[@]}"; do
        info "Building service: $service"
        build_service "$service"
    done
else
    info "Building services in batches of $BUILD_JOBS with shared cache: ${BUILD_SERVICES[*]}"
    run_parallel_build "$BUILD_JOBS" "${BUILD_SERVICES[@]}"
fi

./bin/sail up -d

# Start PDF profile containers (marker/mineru) if preflight approved them
# Note: images are already built by `./bin/sail build` above — only `up -d` is needed.
if [[ "${COMPOSE_PROFILES:-}" == "pdf" ]]; then
    info "Starting PDF profile containers (marker/mineru)..."
    docker compose --profile pdf up -d vlm-marker vlm-mineru
    info "PDF containers started — marker (PDF→Markdown, GPU-first) + mineru (CPU pipeline)"
fi

# Install dependencies and run migrations
info "Installing dependencies and running migrations..."

./bin/install_dependencies_and_migrate.sh

# Ensure storage/logs is writable by any container user.
# Without this, scheduler/queue processes running inside Docker
# may create log files owned by root (UID 0) on the host,
# blocking Laravel's rotating log handler.
if [ -d storage/logs ]; then
    # X はフォルダーだけに実行の印を付ける。ファイルに付くと Git の変更になる。
    chmod -R a+rwX storage/logs/
    info "storage/logs is writable by every container user"
fi

# queue と scheduler は、APP_KEY と表ができる前に起動している。
info "Restarting the queue and scheduler with the final settings..."
./bin/sail restart queue scheduler

# ============================================================
# POST-SETUP STATUS
# ============================================================

# Install git hooks
info "Setting up git hooks..."
if git config core.hooksPath 2>/dev/null | grep -q 'githooks'; then
    info "  core.hooksPath already set to githooks/"
else
    git config core.hooksPath githooks
    info "  git config core.hooksPath = githooks (pre-commit hook enabled)"
fi
echo ""
echo "=========================================="
echo "  LedgerLeap — Setup Complete"
echo "=========================================="
echo ""

# Mac Apple Silicon: start MLX-VLM daemon
if [[ "$MLX_ENABLED" == "true" ]]; then
    echo ">>> Starting MLX-VLM server (Mac Metal GPU)..."
    bash ./scripts/start-vlm-mlx.sh --daemon || {
        echo "WARN: MLX-VLM daemon failed to start."
        echo "  Start manually: ./scripts/start-vlm-mlx.sh"
    }
    echo ""
fi

# Status summary
echo "--- Service Status ---"

# Docker containers
docker compose ps --format "table {{.Name}}\t{{.Status}}" 2>/dev/null | grep -v "^NAME" | while IFS=$'\t' read -r name status; do
    icon="●"
    [[ "$status" == *"Exit"* || "$status" == *"unhealthy"* ]] && icon="○"
    printf "  %s  %-30s %s\n" "$icon" "${name#ledgerleap_}" "$status"
done

echo ""
echo "--- Endpoint ---"

# Determine the VLM backend description
if [[ "$MLX_ENABLED" == "true" ]]; then
    VLM_DESC="MLX-VLM (Mac Metal, native)"
    VLM_STATUS="●"
    MLX_PID=$(cat .mlx-server.pid 2>/dev/null || echo "?")
    VLM_DETAIL="PID $MLX_PID"
else
    VLM_DESC="paddleocr (Docker)"
    VLM_STATUS="●"  # assume up since compose succeeded
    VLM_DETAIL="container"
fi

APP_ENDPOINT="http://localhost"
[ "${APP_PORT:-80}" != "80" ] && APP_ENDPOINT="http://localhost:${APP_PORT}"
if [[ "$MLX_ENABLED" == "true" ]]; then
    VLM_PORT=8000
elif [[ "$GPU_ENABLED" == "true" ]]; then
    VLM_PORT="${VLM_PADDLEOCR_VL_PORT:-8003}"
else
    VLM_PORT="${VLM_PADDLEOCR_PORT:-8002}"
fi

printf "  %s  %-30s %s\n" "●" "Laravel" "$APP_ENDPOINT"
printf "  %s  %-30s http://localhost:$VLM_PORT/health  (%s)\n" "$VLM_STATUS" "VLM" "$VLM_DETAIL"

echo ""
echo "Open $APP_ENDPOINT in your browser."
echo "Create the first space and its administrator:"
echo "  ./vendor/bin/sail artisan app:setup-tenant main \"Head office\" you@your-company.example"
echo ""
echo "Daily usage:"
echo "  ./bin/sail up -d     # Start all services"
echo "  ./bin/sail down      # Stop all services"
echo "  ./bin/sail artisan   # Run artisan commands"
echo ""
