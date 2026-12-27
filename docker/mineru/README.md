# MinerU CPU-optimized Container

## Overview
CPU環境でMinerUを実行するためのDockerコンテナ設定です。

## Current Status (2026-07-04)
- **Version**: 3.4.2 (latest stable)
- **Backend**: pipeline (CPU-compatible, PP-OCRv6 OCR built-in)
- **Config**: `magic-pdf.json` (v3.x compatible format)

## Key Features
- ✅ CPU専用実行（CUDA不要）
- ✅ MinerU 3.4.2 — pipeline backend with PP-OCRv6 OCR
- ✅ 画像/PDF/DOCX/PPTX/XLSX 全フォーマット対応
- ✅ 109言語OCR（日本語は `ch` モデルに統合）
- ✅ 日本語フォント対応（Noto CJK）

## magic-pdf.json Configuration (v3.x format)

```json
{
  "models-dir": "/root/.cache/huggingface/hub",
  "device-mode": "cpu",
  "model-source": "huggingface",
  "config_version": "1.3.2",
  "latex-delimiter-config": {
    "display": { "left": "$$", "right": "$$" },
    "inline": { "left": "$", "right": "$" }
  },
  "table-config": {
    "is_table_recog_enable": true,
    "table_max_time": 400
  },
  "llm-aided-config": {
    "title_aided": {
      "enable": false
    }
  }
}
```

## Build & Run

### ビルド
```bash
docker compose build vlm-mineru --no-cache
```

### 再起動
```bash
docker compose up -d vlm-mineru
```

### ヘルスチェック
```bash
docker exec ledgerleap-vlm-mineru-1 curl -s http://localhost:8000/health
# {"status":"healthy","model":"mineru","device":"cpu"}
```

### バージョン確認
```bash
docker exec ledgerleap-vlm-mineru-1 mineru --version
# mineru, version 3.4.2
```

### OCR テスト
```bash
# 画像ファイル
docker cp receipt.jpg ledgerleap-vlm-mineru-1:/tmp/test.jpg
docker exec ledgerleap-vlm-mineru-1 curl -s -X POST http://localhost:8000/extract/structured \
  -F "file=@/tmp/test.jpg" | python3 -c "import sys,json; d=json.load(sys.stdin); print(d['markdown'][:300])"

# PDF ファイル
docker cp document.pdf ledgerleap-vlm-mineru-1:/tmp/test.pdf
docker exec ledgerleap-vlm-mineru-1 curl -s -X POST http://localhost:8000/extract/structured \
  -F "file=@/tmp/test.pdf" | python3 -c "import sys,json; d=json.load(sys.stdin); print(d['markdown'][:300])"
```

### OCR モデルのダウンロード（初回ビルド時のみ）
```bash
docker exec ledgerleap-vlm-mineru-1 mineru-models-download -s huggingface -m pipeline
```

## Docker Compose Configuration

```yaml
vlm-mineru:
  build:
    context: ./docker/mineru
    dockerfile: Dockerfile
  volumes:
    - .:/var/www/html
  environment:
    - VLM_MODEL=mineru
    - OMP_NUM_THREADS=4
    - MKL_NUM_THREADS=4
  deploy:
    resources:
      limits: { cpus: '4', memory: 16G }
      reservations: { cpus: '2', memory: 8G }
```

## Version History

| Version | Date | Changes |
|---------|------|---------|
| 3.4.2 | 2026-07-04 | 再ビルド後。PP-OCRv6 OCR 動作確認済み |
| 3.4.0 | 2026-06-18 | pipeline OCR PP-OCRv6 アップグレード、magic-pdf.json v3.x 形式へ移行 |
| 3.3 | 2026-06-11 | hybrid-engine 追加、effort=medium/high |
