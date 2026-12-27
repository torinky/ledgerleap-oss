# docker/mineru/Dockerfile
# CPU-only MinerU service for LedgerLeap
# Based on official MinerU Dockerfile but optimized for CPU
FROM python:3.10-slim

# Set working directory
WORKDIR /app

# Install system dependencies
# apt の取得を cache mount で再利用する（#461 Phase 2）。marker と id を共有する。
RUN --mount=type=cache,target=/var/cache/apt,sharing=locked,id=apt-archives-py310 \
    --mount=type=cache,target=/var/lib/apt,sharing=locked,id=apt-lists-py310 \
    rm -f /etc/apt/apt.conf.d/docker-clean \
    && echo 'Binary::apt::APT::Keep-Downloaded-Packages "true";' > /etc/apt/apt.conf.d/keep-cache \
    && apt-get update && apt-get install -y \
    libgomp1 \
    libglib2.0-0 \
    libsm6 \
    libxext6 \
    libxrender-dev \
    libgl1 \
    fonts-noto-core \
    fonts-noto-cjk \
    fontconfig \
    curl \
    && fc-cache -fv

# Build arg: default CPU index, override empty for GPU (via docker-compose.gpu.yml)
ARG TORCH_INDEX_URL=https://download.pytorch.org/whl/cpu
# Install PyTorch (CPU or GPU depending on build arg)
# pip の cache mount は CPython 3.10 で共有する（marker と同じ wheel を使う）。
# --extra-index-url pypi.org: CPU index は PyPI のパッケージを壊れたメタデータで
# 複製しており（typing_extensions の Name 不一致 → sdist ビルド → flit_core 不在で
# 失敗）、依存解決だけ PyPI に逃がす。torch 本体は +cpu の local version が
# 素の版より新しいため CPU index 側が選ばれる。
RUN --mount=type=cache,target=/root/.cache/pip,sharing=locked,id=pip-py310 \
    pip install --upgrade pip && \
    pip install torch torchvision ${TORCH_INDEX_URL:+--index-url $TORCH_INDEX_URL --extra-index-url https://pypi.org/simple}

# Install MinerU with core dependencies
# 版は固定する。4 系はコマンドの引数が変わり、unified_api.py の `mineru -p` が動かない。
RUN --mount=type=cache,target=/root/.cache/pip,sharing=locked,id=pip-py310 \
    pip install 'mineru[core]==3.4.2' && \
    if [ -z "${TORCH_INDEX_URL}" ]; then \
        pip install onnxruntime-gpu; \
    else \
        pip install onnxruntime; \
    fi

# Install FastAPI for API service
RUN --mount=type=cache,target=/root/.cache/pip,sharing=locked,id=pip-py310 \
    pip install \
    'fastapi>=0.110.0' \
    'uvicorn[standard]==0.24.0' \
    'python-multipart==0.0.6'

# Download models using the correct command
# MinerU v2.6+ uses magic-pdf-models-download
RUN echo "=== Downloading MinerU models ===" && \
    magic-pdf-models-download || \
    (echo "Trying alternative command..." && \
     mineru-models-download -s huggingface -m all) || \
    echo "WARNING: Model download failed"

# Verify models were downloaded
RUN echo "=== Verifying models ===" && \
    ls -lah /root/.cache/huggingface/hub/ 2>/dev/null || \
    echo "No HuggingFace cache found" && \
    find /root -name "*.pt" -o -name "*.onnx" 2>/dev/null | head -10 || \
    echo "No model files found"

# Copy configuration file to home directory (MinerU expects it here)
COPY magic-pdf.json /root/magic-pdf.json

# Verify configuration
RUN echo "=== Configuration ===" && \
    cat /root/magic-pdf.json && \
    echo ""

# Unified API will be available via volume mount at /var/www/html/docker/paddle/unified_api.py

# Create models directory
RUN mkdir -p /app/models

# Runtime environment (device detection done by unified_api.py)
ENV MINERU_MODEL_SOURCE=local \
    HF_HUB_OFFLINE=1 \
    OMP_NUM_THREADS=4 \
    MKL_NUM_THREADS=4

# Expose port
EXPOSE 8000

# Health check
HEALTHCHECK --interval=30s --timeout=10s --start-period=60s --retries=3 \
    CMD curl -f http://localhost:8000/health || exit 1

# Run FastAPI application with unified API
# In production, this will be available via volume mount at /var/www/html
WORKDIR /var/www/html
CMD ["uvicorn", "docker.paddle.unified_api:app", "--host", "0.0.0.0", "--port", "8000"]
