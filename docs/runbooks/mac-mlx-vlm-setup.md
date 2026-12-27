# Mac MLX-VLM 起動手順とトラブルシューティング

## 最終更新: 2026-07-25

## 概要

Mac Apple Silicon 環境で PaddleOCR-VL (MLX) をホスト上で実行し、Sail 内の Laravel から
`http://host.docker.internal:8000` 経由で利用するための手順。

## 自動セットアップ

```bash
./bin/setup.sh
```

`setup.sh` は以下を自動実行する:
1. Mac + Apple Silicon を検出
2. `start-vlm-mlx.sh --install` で依存パッケージをインストール
3. `VLM_IMAGE_URL=http://host.docker.internal:8000` を `.env` に設定
4. `VLM_MODEL=auto` を `.env` に設定
5. `start-vlm-mlx.sh --daemon` でホスト VLM を起動
6. `COMPOSE_FILE`（`docker-compose.arm64.yml` を含む一覧）を `.env` に永続化

6 番目のステップは同じ障害の再発防止のために追加された。詳細は
「`sail test` の PaddleOcrVlmTest が SIGSEGV でコンテナごと落ちる」の項を参照。

## テスト実行前の自動起動 (`sail test`)

VLM 系テスト (`tests/Feature/Vlm/*Test.php`) を実行する前に、ホスト MLX サーバーの
起動確認・自動起動を行うスクリプトがある。

```bash
./bin/vlm-mlx-ensure.sh
./vendor/bin/sail test tests/Feature/Vlm/PaddleOcrVlmTest.php
```

`bin/vlm-mlx-ensure.sh` は Apple Silicon (Darwin + arm64) のときだけ動作する。
CI (`ubuntu-latest`) を含む他の環境では何もせず終了する。

このスクリプトは `.env` / `.env.testing` の `VLM_URL` を書き換えない。
`VLM_URL=http://vlm:8000` という名前解決を Mac ホストの MLX サーバーへ切り替えるのは
`docker-compose.arm64.yml` の役割であり、テスト実行のたびに書き換える必要はない。

## 手動セットアップ

```bash
# 1. 依存パッケージのインストールと環境チェック
./scripts/start-vlm-mlx.sh --install

# 2. ホスト VLM 起動（バックグラウンド）
./scripts/start-vlm-mlx.sh --daemon

# 3. 起動確認
curl http://localhost:8000/health
# {"status":"healthy","model":"paddleocr-vl-mlx","device":"Metal/ANE"}

# 4. Sail から疎通確認
./vendor/bin/sail artisan tinker --execute="
\$svc = new App\Services\VlmClientService;
echo json_encode(\$svc->healthCheck('image'));
"
```

## 停止

```bash
./scripts/start-vlm-mlx.sh --stop
# または
kill "$(cat .mlx-server.pid)" && rm -f .mlx-server.pid
```

## ログ

```
storage/logs/mlx-vlm.log
```

## 依存パッケージ

`docker/paddle/requirements-mlx.txt` を参照。全パッケージ:

```
mlx-vlm>=0.6.0       # MLX VLM エンジン
fastapi>=0.104.0      # API フレームワーク
uvicorn[standard]     # ASGI サーバー
python-multipart      # ファイルアップロード
PyMuPDF>=1.24.0       # PDF ページレンダリング (fitz)
Pillow>=10.0.0        # 画像処理 (PIL)
torch>=2.0.0          # MLX-VLM の依存
numpy>=1.24.0         # 数値計算
```

## トラブルシューティング

### VLM が全画像ファイルで失敗する

```bash
# 1. ホスト VLM の起動状態確認
curl http://localhost:8000/health

# 2. Sail から接続確認
./vendor/bin/sail artisan tinker --execute="
\$svc = new App\Services\VlmClientService;
echo json_encode(\$svc->healthCheck('image'));
"

# 3. VLM_IMAGE_URL 確認
grep VLM_IMAGE_URL .env
# Mac:  http://host.docker.internal:8000
# 非Mac: http://vlm-paddleocr:8000
```

### "No module named 'fitz'" エラー

```bash
# PyMuPDF が未インストール
.venv-mlx/bin/pip install PyMuPDF

# または再セットアップ
./scripts/start-vlm-mlx.sh --install
```

### "VLM service did not become ready within 60 seconds"

キューが古い env をキャッシュしている可能性:
```bash
./vendor/bin/sail artisan queue:restart
```

### .env の VLM_IMAGE_URL が破損

```bash
# 正常な値
grep VLM_IMAGE_URL .env
# VLM_IMAGE_URL=http://host.docker.internal:8000

# 末尾に z がある、または他の行と連結されている場合は手動修正
```

### ホスト VLM が起動しない

```bash
# ログ確認
tail -20 storage/logs/mlx-vlm.log

# 手動でフォアグラウンド起動してエラー確認
./scripts/start-vlm-mlx.sh
# Ctrl+C で停止

# venv 再作成
rm -rf .venv-mlx
./scripts/start-vlm-mlx.sh --install
```

### `sail test` の PaddleOcrVlmTest が SIGSEGV でコンテナごと落ちる

**症状**: `health check` は成功するが
`extract structured from simple invoice pdf` などが `ConnectionException` で失敗し、
`docker ps -a` を見ると `ledgerleap-vlm-paddleocr-1` が `Exited (139)` になっている。

**原因**: Docker 版 PaddleOCR コンテナ (`vlm-paddleocr`) は、Apple Silicon の
Docker Desktop 内で実推論すると PaddlePaddle が SIGSEGV する既知の環境制約がある
（Docker Desktop の Linux VM からは Metal API にアクセスできないため）。

この制約自体は `docker-compose.arm64.yml` の overlay で回避済みだった。

- `vlm-paddleocr` を `profiles: ["never"]` で無効化する
- `laravel` コンテナに `extra_hosts: vlm:host-gateway` を追加し、`vlm` という
  名前解決先を Mac ホスト（MLX サーバー）へすり替える

ただし `bin/setup.sh` が組み立てる `COMPOSE_FILE` は、そのシェルプロセスの中で
`export` されるだけで `.env` には永続化されていなかった（2026-07-25 の修正で
`.env` への書き込みを追加済み）。そのため `setup.sh` を経由せずに
`docker compose up` / `sail up` でコンテナが再作成されると、この overlay を
持たないコンテナができてしまい、以後何度 `sail test` してもクラッシュが
再現し続けるという状態になっていた。

**確認手順**:

```bash
# 1. .env に arm64 overlay が含まれているか
grep COMPOSE_FILE .env
# COMPOSE_FILE=docker-compose.yml:docker-compose.override.yml:docker-compose.arm64.yml

# 2. vlm-paddleocr コンテナが存在しない/起動していないこと
docker ps -a --filter name=vlm-paddleocr

# 3. vlm という名前が Mac ホストの MLX サーバーへ解決すること
docker exec ledgerleap-laravel-1 curl -s http://vlm:8000/health
# {"status":"healthy","model":"paddleocr-vl-mlx","device":"Metal/ANE"}
```

**COMPOSE_FILE が抜けていた場合の復旧**:

```bash
# 1. .env の COMPOSE_FILE を復旧（setup.sh の再実行でも良い）
./bin/setup.sh

# 2. 既存コンテナを overlay 込みで作り直す
docker compose up -d --force-recreate laravel
docker compose stop vlm-paddleocr 2>/dev/null
docker compose rm -f vlm-paddleocr 2>/dev/null
```

`.env.testing` の `VLM_URL=http://vlm:8000` はこの手順の対象外。書き換えは不要。

## アーキテクチャ

```
Sail Container (laravel.test)          Host (macOS)
  │                                      │
  ├─ VLM_IMAGE_URL ──────────────────→  host.docker.internal:8000
  │                                      │  unified_api.py
  ├─ VLM_PDF_URL ──→ vlm-marker:8000    │  ├─ paddleocr-vl-mlx (Metal/ANE)
  │                  (Docker 内)         │  ├─ PyMuPDF (PDF ページ変換)
  └─ VLM_FALLBACK ──→ vlm-mineru:8000   │  └─ Pillow (画像処理)
                     (Docker 内)         │
                                         └─ PID: cat .mlx-server.pid
                                            Log: storage/logs/mlx-vlm.log
```

## 関連ファイル

| ファイル | 役割 |
|----------|------|
| `scripts/start-vlm-mlx.sh` | ホスト VLM 起動スクリプト |
| `bin/vlm-mlx-ensure.sh` | `sail test` 前の起動確認・自動起動 (Apple Silicon のみ) |
| `docker/paddle/unified_api.py` | VLM API サーバー |
| `docker/paddle/requirements-mlx.txt` | MLX 依存パッケージ定義 |
| `docker/paddle/hardware_detect.py` | ハードウェア検出・バックエンド選択 |
| `bin/setup.sh` | 自動セットアップ (L290-356: MLX 検出, `COMPOSE_FILE` 永続化含む) |
| `docker-compose.arm64.yml` | `vlm-paddleocr` 無効化 + `vlm` の extra_hosts 切り替え |
| `.env` | `VLM_IMAGE_URL`, `VLM_MODEL`, `COMPOSE_FILE` |
| `.env.testing` | `VLM_URL`（テストの接続先。書き換え不要） |
| `.mlx-server.pid` | ホスト VLM の PID ファイル |
| `storage/logs/mlx-vlm.log` | ホスト VLM のログ |
