# VLM モデル切り替えガイド

**作成日:** 2025-10-26  
**最終更新:** 2026-11-08  

## 概要

`bin/vlm-switch.sh` で PaddleOCR のバリアント（PP-OCRv4 / PP-OCRv6 / PaddleOCR-VL）を切り替えられます。

> ⚠️ **2026-06-28 Sprint 4 以降の構成変更:** Marker / MinerU は独立コンテナ（`vlm-marker` / `vlm-mineru`）として常時起動します。
> これらのバックエンドは `config/vlm.php` のデフォルト URL で自動解決されるため、切り替えの必要はありません。
> `vlm-switch.sh` の `marker` / `mineru` オプションは互換性維持のためのスタブであり、実質的な切り替え機能は提供しません。

## 対応モデル

| コマンド | バージョン | モデル | API | 備考 |
|----------|-----------|--------|-----|------|
| `paddleocr` | paddleocr 2.7.3 | PP-OCRv4 | v2 (`use_angle_cls`, `use_gpu`) | 旧版、安定 |
| `paddleocr-v6` | paddleocr 3.7.0 | PP-OCRv6 | v3 (`use_textline_orientation`, PaddleX) | **最新（推奨）** |
| `paddleocr-vl` | - | PaddleOCR-VL 1.6 | GPU native | GPU必須 |
| `paddleocr-vl-cpu` | - | PaddleOCR-VL 1.6 | CPU（llama.cpp の GGUF） | 実験的 |
| `marker` | - | Marker | CLI | PDF特化（Sprint 4 以降スタブ） |
| `mineru` | - | MinerU | CLI | PDF特化（Sprint 4 以降スタブ） |

## 切り替え方法

```bash
# 新バージョン PP-OCRv6（推奨）
./bin/vlm-switch.sh paddleocr-v6

# 旧バージョン PP-OCRv4
./bin/vlm-switch.sh paddleocr

# 現在の状態確認
./bin/vlm-switch.sh status

# PaddleOCR-VL（GPU）
./bin/vlm-switch.sh paddleocr-vl
```

スクリプトは以下を自動実行:
1. `.env` の設定値更新
2. コンテナ停止 → `docker compose build` → `docker compose up -d`

スクリプトが操作する `vlm` サービスは `docker-compose.prod.yml` にだけ定義されています。
ローカルの `docker-compose.yml` では OCR 用コンテナの名前が `vlm-paddleocr` なので、`.env` の `PADDLEOCR_VERSION` と `VLM_PADDLEOCR_MODEL` を書き換えたうえで `vlm-paddleocr` を再ビルドしてください。

## PaddleOCR 新旧切り替えの仕組み

- `PADDLEOCR_VERSION` 環境変数で制御（例: `PADDLEOCR_VERSION=3.7.0`）
- `entrypoint.sh` が起動時に該当バージョンを pip install
- `unified_api.py` が実行時に `paddleocr.__version__` を読んで 2.x / 3.x API を自動分岐

## 動作確認

```bash
# ヘルスチェック（ローカルの OCR コンテナは 8002、GPU 版は 8003、本番構成は 8001）
curl http://localhost:8002/health

# OCRテスト
curl -X POST -F "file=@tests/fixtures/files/hand_writing_01.png" \
  http://localhost:8002/extract/structured
```

## 既知の問題

### PIR + OneDNN 非互換（PP-OCRv6）
- PP-OCRv6 モデルは OneDNN PIR 変換未対応
- `enable_mkldnn=False` で回避、CPU モードでは約80秒/画像

### PaddleOCR-VL CPU クラッシュ
- `paddleocr-vl-cpu` は `cv worker: std::exception` でファイルごとにクラッシュ

### PaddleOCR-VL GPU 要件
- NVIDIA Container Toolkit 必須
- `docker info` に nvidia runtime が表示されない場合は `./bin/vlm-switch.sh paddleocr-vl` がエラー終了

## テスト

```bash
# VLM のテストを実行（外部コンテナが起動している前提）
./vendor/bin/sail test --filter=Vlm
```

## 関連ドキュメント

- [VLM/OCR 技術選定](../architecture/vlm-ocr-technology-selection.md)
- [VLM 並列処理の統合](../architecture/vlm-parallel-processing-integration.md)
- [ファイル処理パイプライン](../architecture/file-processing-pipeline.md)

---

**更新履歴:**
- 2026-11-08: PaddleOCR-VL のモデル名を 1.6 に直し、ローカル構成のポートとコンテナ名を実態に合わせた。関連ドキュメントを現在の設計文書に差し替えた
- 2026-06-28: Sprint 4 マルチバックエンド構成に対応。Marker/MinerU は常時起動独立コンテナとなり、切り替え不要になったことを追記
- 2026-06-23: `bin/vlm-switch.sh` に `paddleocr-v6`（3.7.0 PP-OCRv6）追加、`paddleocr` を 2.7.3 に固定。`entrypoint.sh` + `PADDLEOCR_VERSION` による runtime 切り替え方式に全面改訂
- 2025-10-26: 初版作成（`switch-paddleocr-version.sh` + `app.py.v2` 方式）
