#!/bin/bash
#
# Mac Apple Silicon 専用: テスト実行前にローカル MLX-VLM サーバーの起動を
# 確認し、未起動なら起動する。
#
# .env / .env.testing の VLM_URL=http://vlm:8000 は変更不要。
# docker-compose.arm64.yml が laravel コンテナに extra_hosts で
# vlm → host-gateway を解決させ、vlm-paddleocr (Docker版, ARM64非対応) は
# profiles:never で無効化する設計になっている。
#
# 他の OS / アーキテクチャ (CI の Linux/AMD64 含む) では何もしない (no-op)。
#
# Usage:
#   ./bin/vlm-mlx-ensure.sh
#   ./bin/vlm-mlx-ensure.sh && ./vendor/bin/sail test tests/Feature/Vlm/PaddleOcrVlmTest.php
#
# 関連: docs/runbooks/mac-mlx-vlm-setup.md, scripts/start-vlm-mlx.sh,
#       bin/setup.sh, docker-compose.arm64.yml
#
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

if [[ "$(uname -s)" != "Darwin" || "$(uname -m)" != "arm64" ]]; then
    exit 0
fi

echo "INFO: Apple Silicon を検出しました — ローカル MLX-VLM サーバーを確認します..."
"$ROOT_DIR/scripts/start-vlm-mlx.sh" --daemon
