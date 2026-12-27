#!/usr/bin/env bash
#
# bin/uninstall-mlx.sh — Remove MLX-VLM (Mac only)
#
# Removes all MLX-related local artifacts:
#   - .venv-mlx/ (Python virtual environment)
#   - .mlx-server.pid  (PID file)
#   - storage/logs/mlx-vlm.log

set -euo pipefail

PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$PROJECT_ROOT"

echo "=== MLX-VLM Uninstall ==="

# Stop server if running
if [[ -f .mlx-server.pid ]]; then
    PID=$(cat .mlx-server.pid)
    kill "$PID" 2>/dev/null && echo "  ✓ MLX server stopped (PID $PID)" || true
    rm -f .mlx-server.pid
fi

# Remove virtual environment
if [[ -d .venv-mlx ]]; then
    rm -rf .venv-mlx
    echo "  ✓ .venv-mlx/ removed"
fi

# Remove log
if [[ -f storage/logs/mlx-vlm.log ]]; then
    rm -f storage/logs/mlx-vlm.log
    echo "  ✓ MLX log removed"
fi

# Restore .env to Docker defaults (only if currently pointing to host.docker.internal)
if [[ -f .env ]]; then
    if grep -q "VLM_URL=http://host.docker.internal:8000" .env 2>/dev/null; then
        if [[ "$(uname)" == "Darwin" ]]; then
            sed -i '' 's|VLM_URL=http://host.docker.internal:8000|VLM_URL=http://vlm:8000|' .env
            sed -i '' 's|VLM_IMAGE_URL=http://host.docker.internal:8000||' .env
        else
            sed -i 's|VLM_URL=http://host.docker.internal:8000|VLM_URL=http://vlm:8000|' .env
            sed -i 's|VLM_IMAGE_URL=http://host.docker.internal:8000||' .env
        fi
        echo "  ✓ .env restored to Docker defaults"
    fi
fi

echo ""
echo "MLX-VLM has been removed."
echo "Run './bin/setup.sh' to reinstall if needed."