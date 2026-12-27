# paddlepaddle/paddleの公式GPUイメージをベースイメージとして使用
# これにはCUDA、cuDNN、およびGPUサポート付きのPaddlePaddleが含まれています。
FROM paddlepaddle/paddle:3.3.1-gpu-cuda12.6-cudnn9.5

# コンテナ内の作業ディレクトリを設定
WORKDIR /app
ENV PYTHONPATH=/app

# 一般的なユーティリティと依存関係をインストール
RUN apt-get update && \
    apt-get install -y --no-install-recommends \
    libgomp1 \
    libglib2.0-0 \
    libsm6 \
    libxext6 \
    libxrender-dev \
    libgl1 \
    wget \
    curl \
    && rm -rf /var/lib/apt/lists/*

# GPU-generation override (Issue #432): the base image's pre-installed
# paddlepaddle-gpu has no sm_120 (NVIDIA Blackwell, RTX 50 series) kernels and
# crashes at startup with "no kernel image is available for execution on the
# device". When these build args are set (by bin/setup.sh, based on detected
# compute capability), replace the pre-installed GPU paddlepaddle with a
# Blackwell-compatible build before it gets frozen as a constraint below.
# Left empty (default), this is a no-op and behavior is unchanged.
ARG PADDLE_GPU_PIP_INDEX=""
ARG PADDLE_GPU_PIP_PACKAGE=""
RUN if [ -n "$PADDLE_GPU_PIP_PACKAGE" ]; then \
        echo "Overriding GPU paddlepaddle for this GPU generation: $PADDLE_GPU_PIP_PACKAGE (index: $PADDLE_GPU_PIP_INDEX)" && \
        pip install --no-cache-dir --index-url "$PADDLE_GPU_PIP_INDEX" "$PADDLE_GPU_PIP_PACKAGE"; \
    fi

# Install paddleocr WITHOUT replacing the base image's pre-installed GPU paddlepaddle.
# Strategy: freeze current paddlepaddle version as a constraint so pip won't downgrade
# it to CPU-only when resolving paddleocr[doc-parser] dependencies.
# The base image (paddlepaddle/paddle:3.3.1-gpu-cuda12.6-cudnn9.5) ships with
# paddlepaddle-gpu pre-installed — we must preserve it (or the version installed
# by the override step above, if PADDLE_GPU_PIP_PACKAGE was set).
RUN pip freeze | grep -iE '^(paddlepaddle|paddlepaddle-gpu)' > /tmp/paddle-constraint.txt && \
    echo "Preserving GPU paddlepaddle:" && cat /tmp/paddle-constraint.txt && \
    pip install --no-cache-dir --constraint /tmp/paddle-constraint.txt "paddleocr[doc-parser]"

# CRITICAL: PaddleX 3.3.5+ required to fix bfloat16 weight format issue
# This resolves "framework paddle is invalid" error with PaddleOCR-VL-0.9B
RUN pip install --no-cache-dir -U paddlex || \
    (sleep 5 && pip install --no-cache-dir -U paddlex)

# Install special safetensors wheel with PaddlePaddle framework support
# Standard pip safetensors does NOT support Paddle framework
# Fallback to standard safetensors if custom wheel is unavailable
RUN pip install --no-cache-dir \
      https://paddle-whl.bj.bcebos.com/nightly/cu126/safetensors/safetensors-0.6.2.dev0-cp38-abi3-linux_x86_64.whl \
    || pip install --no-cache-dir safetensors

# FastAPI関連のライブラリをインストール
RUN pip install --no-cache-dir \
    fastapi==0.104.1 \
    uvicorn[standard]==0.24.0 \
    python-multipart==0.0.6 \
    requests

# アプリケーションファイルをコピー
# Note: unified_api.py will be available via volume mount in actual deployment

# ポートを公開
EXPOSE 8000

# ヘルスチェック
HEALTHCHECK --interval=30s --timeout=10s --start-period=120s --retries=3 \
    CMD curl -f http://localhost:8000/health || exit 1

# サーバーを起動
# Use unified API that automatically detects VLM_MODEL environment variable
WORKDIR /var/www/html
CMD ["python", "-m", "uvicorn", "docker.paddle.unified_api:app", "--host", "0.0.0.0", "--port", "8000"]