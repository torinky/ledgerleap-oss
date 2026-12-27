# docker/marker/Dockerfile
# プラットフォーム指定なし → setup.sh + docker-compose.{arm64,amd64}.yml で制御
FROM python:3.10-slim

# 作業ディレクトリ
WORKDIR /app

# システム依存パッケージ
# build-essential: Triton (CUDAカーネルJITコンパイル) に gcc が必要
# apt の取得を cache mount で再利用する（#461 Phase 2）。mineru と id を共有する。
RUN --mount=type=cache,target=/var/cache/apt,sharing=locked,id=apt-archives-py310 \
    --mount=type=cache,target=/var/lib/apt,sharing=locked,id=apt-lists-py310 \
    rm -f /etc/apt/apt.conf.d/docker-clean \
    && echo 'Binary::apt::APT::Keep-Downloaded-Packages "true";' > /etc/apt/apt.conf.d/keep-cache \
    && apt-get update && apt-get install -y \
    build-essential \
    curl \
    libgomp1 \
    libglib2.0-0 \
    libsm6 \
    libxext6 \
    libxrender-dev \
    libgl1

# Pythonパッケージ
COPY requirements.txt .
# Build arg: default CPU index, override empty for GPU (via docker-compose.gpu.yml)
ARG TORCH_INDEX_URL=https://download.pytorch.org/whl/cpu
# Install PyTorch (CPU or GPU depending on build arg)
# torch と torchvision を同時に解決する。ARM64 では配布元によって nms の有無が異なる。
# pip の cache mount は mineru と id を共有する（どちらも CPython 3.10）。
# --extra-index-url pypi.org: CPU index は PyPI のパッケージを壊れたメタデータで
# 複製しており（typing_extensions の Name 不一致 → sdist ビルド → flit_core 不在で
# 失敗）、依存解決だけ PyPI に逃がす。torch 本体は +cpu の local version が
# 素の版より新しいため CPU index 側が選ばれる。
RUN --mount=type=cache,target=/root/.cache/pip,sharing=locked,id=pip-py310 \
    pip install torch torchvision ${TORCH_INDEX_URL:+--index-url $TORCH_INDEX_URL --extra-index-url https://pypi.org/simple} && \
    pip install -r requirements.txt && \
    marker_single --help >/dev/null

# Unified API will be available via volume mount at /var/www/html/docker/paddle/unified_api.py

# ポート公開
EXPOSE 8000

# 起動 (Pythonのバッファリングを無効化)
ENV PYTHONUNBUFFERED=1

# DPI is handled internally by marker/surya since v1.10

# Use unified API that handles VLM_MODEL environment variable
# In production, this will be available via volume mount at /var/www/html
WORKDIR /var/www/html
CMD ["uvicorn", "docker.paddle.unified_api:app", "--host", "0.0.0.0", "--port", "8000"]
