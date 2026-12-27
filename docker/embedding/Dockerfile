# docker/embedding/Dockerfile
FROM python:3.11-slim

WORKDIR /app

# apt の取得を cache mount で再利用する（#461 Phase 2）。
# docker-clean は .deb を毎回削除するため無効化し、索引リストも消さない。
RUN --mount=type=cache,target=/var/cache/apt,sharing=locked,id=apt-archives-py311 \
    --mount=type=cache,target=/var/lib/apt,sharing=locked,id=apt-lists-py311 \
    rm -f /etc/apt/apt.conf.d/docker-clean \
    && echo 'Binary::apt::APT::Keep-Downloaded-Packages "true";' > /etc/apt/apt.conf.d/keep-cache \
    && apt-get update && apt-get install -y \
    curl \
    build-essential

# Build arg: default CPU index, override empty for GPU (via docker-compose.gpu.yml)
ARG TORCH_INDEX_URL=https://download.pytorch.org/whl/cpu
# Install PyTorch first (CPU or GPU depending on build arg), then the rest
# pip の cache mount は Python のマイナー版で分ける（wheel の ABI タグが違うため）。
# --extra-index-url pypi.org: CPU index は PyPI のパッケージを壊れたメタデータで
# 複製しており（typing_extensions の Name 不一致 → sdist ビルド → flit_core 不在で
# 失敗）、依存解決だけ PyPI に逃がす。torch 本体は +cpu の local version が
# 素の版より新しいため CPU index 側が選ばれる。
RUN --mount=type=cache,target=/root/.cache/pip,sharing=locked,id=pip-py311 \
    pip install --retries 10 --timeout 300 torch==2.13.0 ${TORCH_INDEX_URL:+--index-url $TORCH_INDEX_URL --extra-index-url https://pypi.org/simple}

# Python依存関係のインストール
COPY requirements.txt .
RUN --mount=type=cache,target=/root/.cache/pip,sharing=locked,id=pip-py311 \
    pip install --retries 10 --timeout 300 -r requirements.txt

# アプリケーションコードのコピー
COPY app.py .

# ヘルスチェック用エンドポイント
EXPOSE 8000

CMD ["uvicorn", "app:app", "--host", "0.0.0.0", "--port", "8000"]
