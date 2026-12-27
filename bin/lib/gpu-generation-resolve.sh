#!/bin/bash
# bin/lib/gpu-generation-resolve.sh
#
# NVIDIA GPU の compute capability から、vlm-paddleocr-vl (docker/paddleocr-vl)
# のビルドに使う PaddlePaddle GPU パッケージの上書き有無を決定する純粋関数。
#
# 背景 (Issue #432): ベースイメージ paddlepaddle/paddle:3.3.1-gpu-cuda12.6-cudnn9.5
# 同梱の PaddlePaddle は sm_120 (NVIDIA Blackwell, RTX 50系) 用カーネルを含まず、
# 「no kernel image is available for execution on the device」で起動時クラッシュ
# する。Blackwell を検出したホストだけ、PaddlePaddle 公式が提供する cu129 index
# の paddlepaddle-gpu (Blackwell 対応) をベースイメージ同梱の GPU 版に上書き
# インストールする (docker/paddleocr-vl/Dockerfile の PADDLE_GPU_PIP_* ARG 経由)。
# サービス自体は既存の vlm-paddleocr-vl のまま分岐しない — ビルド引数だけが
# ホストの GPU 世代に応じて変わる。
#
# 副作用なし — bin/lib/tests/run.sh から実機無しで検証できるようにするための分離
# (bin/lib/vlm-backend-resolve.sh と同じ設計方針)。

# resolve_gpu_generation COMPUTE_CAP
#   COMPUTE_CAP: `nvidia-smi --query-gpu=compute_cap` の出力 (例: "12.0", "8.9")。
#                GPU 非搭載/取得失敗時は空文字列を渡す。
#   結果は RESOLVED_GPU_GENERATION ("blackwell" | "standard") に格納する。
resolve_gpu_generation() {
    local compute_cap="$1"
    if [[ "$compute_cap" == 12.* ]]; then
        RESOLVED_GPU_GENERATION="blackwell"
    else
        RESOLVED_GPU_GENERATION="standard"
    fi
}

# resolve_paddle_gpu_build_args GPU_GENERATION
#   GPU_GENERATION: resolve_gpu_generation() の結果 ("blackwell" | "standard")
#   結果は RESOLVED_PADDLE_GPU_PIP_INDEX / RESOLVED_PADDLE_GPU_PIP_PACKAGE に
#   格納する。"standard" では両方空文字列 — docker/paddleocr-vl/Dockerfile は
#   この場合ベースイメージ同梱の PaddlePaddle をそのまま使う(従来どおり)。
resolve_paddle_gpu_build_args() {
    local gpu_generation="$1"

    if [[ "$gpu_generation" == "blackwell" ]]; then
        RESOLVED_PADDLE_GPU_PIP_INDEX="https://www.paddlepaddle.org.cn/packages/stable/cu129/"
        RESOLVED_PADDLE_GPU_PIP_PACKAGE="paddlepaddle-gpu==3.2.1"
    else
        RESOLVED_PADDLE_GPU_PIP_INDEX=""
        RESOLVED_PADDLE_GPU_PIP_PACKAGE=""
    fi
}
