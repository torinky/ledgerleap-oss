#!/bin/bash
# bin/lib/vlm-backend-resolve.sh
#
# VLM backend の .env 決定ロジック(純粋関数)。
#
# bin/setup.sh のハードウェア検出結果を受け取り、.env に書き込むべき
# VLM_MODEL / VLM_URL / VLM_IMAGE_URL / MLX_ENABLED を決定する。
# docker/.env/ネットワークへの副作用は一切持たない — bin/lib/tests/ から
# 実機無しで全プラットフォームパターンを検証できるようにするための分離。
#
# 設計の前提:
#   - x86 の自動選択 (VLM_MODEL 未指定/auto) は docker/paddle/hardware_detect.py
#     の resolve_backend(requested="auto", ...) と同じ結論にする: GPU 高スペック
#     のときだけ VL、それ以外は常に軽量な paddleocr。paddleocr-vl-cpu は auto では
#     一度も選ばれない — hardware_detect.py 自身がそう設計されている。
#   - GPU 専用サービス (vlm-paddleocr-vl) が無い間は、GPU を検出しても
#     vlm-paddleocr (CPU 版 PaddlePaddle) へ paddleocr-vl を絶対に送らない。
#     GPU の存在検出 (nvidia-smi ベース) はインストール済み PaddlePaddle が
#     GPU 対応かまでは見ないため、送ると初期化例外でコンテナが unhealthy になる。
#   - 非 Mac の ARM64 Linux は vlm-paddleocr が全 ARM64 で無効化されている
#     (PaddlePaddle CPU に ARM64 Linux wheel が無い) ため、mineru (ARM64 対応・
#     画像処理可能) へ RAM 要件を満たす場合にルーティングする。

# is_vlm_model_default VALUE
#   VALUE が空文字列または "auto" なら true (自動判定の対象)。
#   PADDLEOCR_DEVICE/RAG_DEVICE と同じ「未設定/auto のときだけ自動上書き」規律。
is_vlm_model_default() {
    local value="$1"
    [[ -z "$value" || "$value" == "auto" ]]
}

# resolve_vlm_backend PLATFORM_OS IS_APPLE_SILICON ARCH GPU_ENABLED MLX_READY RAM_GB [GPU_SERVICE_AVAILABLE]
#
#   PLATFORM_OS          : "macos" | "linux"
#   IS_APPLE_SILICON      : "true" | "false"
#   ARCH                  : "x86_64" | "arm64" | "aarch64" | 他
#   GPU_ENABLED           : "true" | "false"
#   MLX_READY             : "true" | "false"  (Mac 限定。mlx-vlm インストール済みか)
#   RAM_GB                : Docker が使える RAM (GB、整数)
#   GPU_SERVICE_AVAILABLE : "true" | "false"  (既定 "false")。GPU 専用サービスが
#                            存在するか。未実装の間は常に "false" を渡す。
#
# 結果はグローバル変数に格納する(bash 3.2 互換のため連想配列は使わない — macOS
# 標準 /bin/bash は 3.2 系で declare -A が無い):
#   RESOLVED_VLM_MODEL / RESOLVED_VLM_URL / RESOLVED_VLM_IMAGE_URL /
#   RESOLVED_MLX_ENABLED / RESOLVED_REQUIRES_PDF_PROFILE / RESOLVED_DEGRADED_REASON
resolve_vlm_backend() {
    local platform_os="$1"
    local is_apple_silicon="$2"
    local arch="$3"
    local gpu_enabled="$4"
    local mlx_ready="$5"
    local ram_gb="${6:-0}"
    local gpu_service_available="${7:-false}"

    RESOLVED_MLX_ENABLED=false
    RESOLVED_VLM_MODEL=""
    RESOLVED_VLM_URL=""
    RESOLVED_VLM_IMAGE_URL=""
    RESOLVED_REQUIRES_PDF_PROFILE=false
    RESOLVED_DEGRADED_REASON=""

    local is_arm64=false
    [[ "$arch" == "arm64" || "$arch" == "aarch64" ]] && is_arm64=true

    if [[ "$platform_os" == "macos" && "$is_apple_silicon" == "true" ]]; then
        if [[ "$mlx_ready" == "true" ]]; then
            # Mac Apple Silicon + MLX-VLM 導入済み: ホスト上の MLX デーモンへ
            RESOLVED_VLM_MODEL="auto"
            RESOLVED_VLM_URL="http://host.docker.internal:8000"
            RESOLVED_VLM_IMAGE_URL="http://host.docker.internal:8000"
            RESOLVED_MLX_ENABLED=true
        else
            # Mac Apple Silicon だが MLX 未導入: Docker 版の素の PaddleOCR
            RESOLVED_VLM_MODEL="paddleocr"
            RESOLVED_VLM_URL="http://vlm-paddleocr:8000"
            RESOLVED_VLM_IMAGE_URL="http://vlm-paddleocr:8000"
        fi
        return 0
    fi

    if [[ "$is_arm64" == "true" ]]; then
        # 非 Mac の ARM64 Linux: vlm-paddleocr は全 ARM64 で無効化されている
        # (PaddlePaddle CPU に ARM64 Linux wheel が無い)。MLX も存在しない。
        # mineru は ARM64 対応済み・画像も処理できるため、RAM 要件を満たせば
        # そちらへルーティングする。満たさなければ VLM/OCR 無しの縮退状態を
        # 明示する (呼び出し側が警告を出せるように理由を残す)。
        if [[ "$ram_gb" -ge 12 ]]; then
            RESOLVED_VLM_MODEL="mineru"
            RESOLVED_VLM_URL="http://vlm-mineru:8000"
            RESOLVED_VLM_IMAGE_URL="http://vlm-mineru:8000"
            RESOLVED_REQUIRES_PDF_PROFILE=true
        else
            RESOLVED_DEGRADED_REASON="ARM64 Linux (non-Mac): vlm-paddleocr unsupported, vlm-mineru needs >=12GB Docker RAM (detected: ${ram_gb}GB). Falling back to Tika-only text extraction for images."
        fi
        return 0
    fi

    if [[ "$arch" == "x86_64" ]]; then
        if [[ "$gpu_enabled" == "true" && "$gpu_service_available" == "true" ]]; then
            RESOLVED_VLM_MODEL="paddleocr-vl"
            RESOLVED_VLM_URL="http://vlm-paddleocr-vl:8000"
            RESOLVED_VLM_IMAGE_URL="http://vlm-paddleocr-vl:8000"
        else
            RESOLVED_VLM_MODEL="paddleocr"
            RESOLVED_VLM_URL="http://vlm-paddleocr:8000"
            RESOLVED_VLM_IMAGE_URL="http://vlm-paddleocr:8000"
        fi
        return 0
    fi

    RESOLVED_VLM_MODEL="paddleocr"
    RESOLVED_VLM_URL="http://vlm-paddleocr:8000"
    RESOLVED_VLM_IMAGE_URL="http://vlm-paddleocr:8000"
    return 0
}
