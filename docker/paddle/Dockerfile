# docker/paddle/Dockerfile
# Supports: paddleocr (PP-OCR, CPU), paddleocr-vl-cpu (PaddleOCR-VL-1.6, CPU),
#           paddleocr-vl (GPU, PaddleOCRVL native), marker, mineru
FROM python:3.11-slim

ENV PYTHONUNBUFFERED=1 \
    PYTHONDONTWRITEBYTECODE=1

WORKDIR /var/www/html

# apt の取得を cache mount で再利用する（#461 Phase 2）。
RUN --mount=type=cache,target=/var/cache/apt,sharing=locked,id=apt-archives-py311 \
    --mount=type=cache,target=/var/lib/apt,sharing=locked,id=apt-lists-py311 \
    rm -f /etc/apt/apt.conf.d/docker-clean \
    && echo 'Binary::apt::APT::Keep-Downloaded-Packages "true";' > /etc/apt/apt.conf.d/keep-cache \
    && apt-get update && apt-get install -y --no-install-recommends \
    build-essential \
    libgomp1 \
    libglib2.0-0 \
    libsm6 \
    libxext6 \
    libxrender-dev \
    libgl1 \
    git \
    curl

# pip の cache mount は CPython 3.11 用に分ける。
RUN --mount=type=cache,target=/root/.cache/pip,sharing=locked,id=pip-py311 \
    pip install --upgrade pip

# CPU版 PaddlePaddle を paddleocr より先に明示インストール
# これにより GPU 版自動検出を防止
# Ref: https://www.paddlepaddle.org.cn/en/install/quick?docurl=/documentation/docs/en/develop/install/pip/linux-pip_en.html
RUN --mount=type=cache,target=/root/.cache/pip,sharing=locked,id=pip-py311 \
    pip install paddlepaddle --index-url https://www.paddlepaddle.org.cn/packages/stable/cpu/

COPY requirements.txt .
RUN --mount=type=cache,target=/root/.cache/pip,sharing=locked,id=pip-py311 \
    pip install --retries 10 --timeout 300 -r requirements.txt

COPY entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

EXPOSE 8000

ENTRYPOINT ["/entrypoint.sh"]
CMD ["uvicorn", "docker.paddle.unified_api:app", "--host", "0.0.0.0", "--port", "8000"]
