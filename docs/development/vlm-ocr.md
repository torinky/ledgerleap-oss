# VLM/OCR Engine Integration

## Purpose

LedgerLeap integrates three text extraction engines for attached files to achieve high-accuracy, resilient document processing. This guide covers the architecture, configuration, and development workflow for the VLM, OCR, and Tika integration layer.

## Scope

- Architecture of the 3-engine pipeline (VLM → OCR → Tika priority chain)
- Environment variables, model selection, and queue configuration
- Development setup for VLM/OCR containers
- API contracts for the VLM service
- Testing approach and fixture layout
- Troubleshooting common failures
- Known constraints and edge cases

### Out of scope

- User-facing feature descriptions → [Attachment feature](../function/Attachment.md)
- High-level technology selection rationale → [VLM-OCR technology selection](../architecture/vlm-ocr-technology-selection.md)
- Async job flow internals → [Queue processing architecture](../architecture/QueueProcessing.md)
- AttachedFile data model → [AttachedFile model](../models/AttachedFile.md)

## Prerequisites

- Docker and Docker Compose for the VLM/OCR containers
- The `redis-long-running` queue connection and workers for `tika`, `vlm-image`, `vlm-pdf`, and `ocr`
- A VLM backend reachable at `VLM_URL` / `VLM_IMAGE_URL` (see [Automatic setup](#automatic-setup))

## Architecture

LedgerLeap runs three engines in a priority chain:

| Priority | Engine | Role | Output |
|----------|--------|------|--------|
| 1 (preferred) | **PaddleOCR-VL** (VLM) | Visual language model — layout-aware extraction | Markdown, structured JSON |
| 2 (fallback) | **OcrMyPDF** (OCR) | Tesseract-based OCR + PDF optimisation | Plain text, optimised PDF |
| 3 (last resort) | **Apache Tika** (Tika) | Generic document text extraction | Plain text, metadata |

### Processing flow

```
Upload → Tika (immediate, ~5s) → user regains control
         ↓
  VLM + OCR dispatched in parallel (VLM immediate, OCR 2s delay)
         ↓
  Scheduler (every minute) runs FinalizeAttachedFileProcessing
         ↓
  Best source selected: VLM > OCR > Tika → written to the ledger's content_attached
```

User wait time: ~5 seconds (Tika completion). Full pipeline completion: ~1-2 minutes depending on file size and type.

### Key components

| Component | Path | Responsibility |
|-----------|------|----------------|
| VLM extraction job | `app/Jobs/Ledger/ProcessVlmExtraction.php` | Calls PaddleOCR-VL API, stores markdown + structured data |
| OCR optimisation job | `app/Jobs/Ledger/OcrAndOptimizeFile.php` | Runs OcrMyPDF, dispatches Tika re-extraction |
| VLM API client | `app/Services/VlmClientService.php` | Abstracts HTTP communication with the VLM service |
| Finalize command | `app/Console/Commands/Ledger/FinalizeAttachedFileProcessing.php` | Selects the best text source, writes it to the ledger's `content_attached`, and marks `processing_finalized_at` / `finalized_source` |

### Queue settings

VLM and OCR jobs run on dedicated Redis queues, all on the `redis-long-running`
connection. See [Queue worker tuning](#queue-worker-tuning) for the connection's
`retry_after` rationale.

- Queue names: `vlm-image` and `vlm-pdf` (set by `ProcessVlmExtraction`), and `ocr`
- Job attempts: 1 (`$tries = 1`); backend failover is handled by the VLM fallback chain, not by queue retries
- Job timeout: 120 seconds for images, 3600 seconds for PDFs (`VLM_JOB_TIMEOUT_IMAGE` / `VLM_JOB_TIMEOUT_PDF`)
- API request timeout: 300 seconds (`VLM_TIMEOUT`)

### Database schema

Results are stored in `attached_files`:

| Column | Type | Content |
|--------|------|---------|
| `vlm_markdown` | LONGTEXT | VLM-extracted markdown |
| `vlm_structured_data` | JSON | Structured entities, tables |
| `vlm_model` | VARCHAR(100) | Model name used |
| `vlm_confidence` | DECIMAL(5,4) | Confidence score (0–1) |
| `vlm_processing_time_ms` | INT UNSIGNED | Processing duration |
| `vlm_processed_at` | TIMESTAMP | Completion timestamp |
| `vlm_failed_at` | TIMESTAMP | Failure timestamp |
| `ocr_processed_at` | TIMESTAMP | OCR completion |
| `ocr_failed_at` | TIMESTAMP | OCR failure |
| `tika_processed_at` | TIMESTAMP | Tika completion |
| `processing_finalized_at` | TIMESTAMP | Finalization timestamp |
| `finalized_source` | VARCHAR(20) | Winning source: `vlm`, `ocr`, or `tika` |

## Configuration

### Automatic setup

`./bin/setup.sh` detects the host architecture and writes the optimal VLM configuration to `.env`. Manual configuration is not needed unless you have specific requirements.

| Environment | `PADDLEOCR_DEVICE` | `VLM_MODEL` | `VLM_URL` |
|-------------|-------------------|-------------|-----------|
| x86 + NVIDIA GPU | `gpu` | `paddleocr-vl` | `http://vlm-paddleocr-vl:8000` |
| x86 + CPU | `cpu` | `paddleocr` | `http://vlm:8000` |
| Mac Apple Silicon (MLX OK) | `cpu` | `auto` | `http://host.docker.internal:8000` |
| Mac Apple Silicon (MLX fail) | `cpu` | `paddleocr` | `http://vlm:8000` |
| ARM64 Linux | `cpu` | `paddleocr` | `http://vlm:8000` |

> `bin/setup.sh` の自動選択は、画像ルーティング（`VLM_IMAGE_URL`）にも追従する。
> x86 + NVIDIA GPU ホストでは `docker-compose.gpu.yml` が自動適用され、そこで定義される
> `vlm-paddleocr-vl`（`docker/paddleocr-vl`, CUDA 同梱ベースイメージ）へ自動的にルーティングされる。
> GPU が検出されない x86 ホストでは、従来どおり CPU 版 PaddlePaddle をビルドする `vlm-paddleocr`（軽量）が選ばれる。
> `vlm-paddleocr-vl` は `docker-compose.gpu.yml` にのみ定義されているため、GPU 非搭載ホストではサービス自体が存在せず、ビルドも起動もされない。
> 高品質だが低速な CPU 版 VLM が必要な場合は、`VLM_MODEL=paddleocr-vl-cpu` を手動で設定する（`bin/setup.sh` の再実行でも上書きされない）。
> Mac Apple Silicon は、MLX-VLM 導入済みなら常に `http://host.docker.internal:8000` へルーティングされる。
> ARM64 Linux（非 Mac、例: AWS Graviton）では、`vlm-paddleocr` が起動しない。PaddlePaddle に ARM64 Linux 向け CPU wheel が存在しないためである。
> Docker RAM が 12GB 以上あれば代わりに `vlm-mineru` へルーティングされ、12GB 未満の場合は Tika によるプレーンテキスト抽出のみに縮退する。

> **NVIDIA Blackwell (RTX 50系, sm_120) の GPU世代別ビルド分岐**:
> `vlm-paddleocr-vl` のベースイメージ（`paddlepaddle/paddle:3.3.1-gpu-cuda12.6-cudnn9.5`）に同梱の
> PaddlePaddle は Blackwell 用カーネルを含まず、`no kernel image is available for execution on the device`
> で起動時にクラッシュする。`bin/setup.sh` は `nvidia-smi --query-gpu=compute_cap` を検出し、
> Blackwell（`12.x`）を検出した場合のみ `.env` の `VLM_PADDLEOCR_VL_GPU_PIP_INDEX` /
> `VLM_PADDLEOCR_VL_GPU_PIP_PACKAGE` に PaddlePaddle 公式の cu129 index / `paddlepaddle-gpu==3.2.1`
> を書き込む。この2変数は `docker-compose.gpu.yml` の `vlm-paddleocr-vl` サービスの build args
> (`PADDLE_GPU_PIP_INDEX` / `PADDLE_GPU_PIP_PACKAGE`) として渡され、`docker/paddleocr-vl/Dockerfile`
> がベースイメージ同梱の GPU 版 PaddlePaddle を上書きインストールする。既存の GPU 世代
> （Ampere/Ada/Hopper）ではこれらの変数は空のままで、ビルド内容とサービス構成に変化はない。
> サービス自体は分岐しない（`vlm-paddleocr-vl` のまま）ため、`resolve_vlm_backend` のルーティング
> ロジックへの影響もない。決定ロジックは `bin/lib/gpu-generation-resolve.sh`（`resolve_gpu_generation`
> / `resolve_paddle_gpu_build_args`）に純粋関数として分離されており、`bin/lib/tests/run.sh` で
> 実機無しに検証できる。

### Manual configuration

```env
# VLM
VLM_ENABLED=true
VLM_URL=http://vlm:8000
VLM_DEFAULT_MODEL=PaddleOCR-VL-1.6
VLM_TIMEOUT=300
VLM_RETRY_TIMES=2
VLM_RETRY_BACKOFF=300
VLM_JOB_TIMEOUT_IMAGE=120
VLM_JOB_TIMEOUT_PDF=3600
VLM_MODEL=paddleocr
PADDLEOCR_DEVICE=auto

# OCR
OCR_ENABLED=true

# Tika
TIKA_ENABLED=true
TIKA_URL=http://tika:9998
```

### Model selection

| Model | Target | Output | Notes |
|-------|--------|--------|-------|
| `paddleocr` | General | Text + BBox | Stable, production-recommended |
| `paddleocr-vl` | x86 + GPU | Structured (table HTML, layout, labelled blocks) | Highest quality, GPU accelerated |
| `paddleocr-vl-cpu` | x86 + CPU | Structured (table HTML, layout, labelled blocks) | CPU-optimised VL |
| `paddleocr-vl-mlx` | Mac M1–M4 | Plain text only | Metal GPU, runs on host (not Docker) |
| `marker` | General | Markdown | PDF → Markdown specialist. GPU 加速対応: `docker-compose.gpu.yml` で `TORCH_INDEX_URL=""` を指定 |
| `mineru` | General | Markdown | PDF → Markdown specialist. GPU 加速対応: `docker-compose.gpu.yml` で `TORCH_INDEX_URL=""` を指定 |
| `auto` | Any | Auto-detect | Recommended default |

Switch models with:

```bash
./bin/vlm-switch.sh status           # check current model
./bin/vlm-switch.sh paddleocr-vl     # switch to a specific model
docker-compose build vlm --no-cache  # rebuild after switch
docker-compose up -d vlm
```

### Queue worker tuning

`ProcessVlmExtraction` and `OcrAndOptimizeFile` route to a dedicated Redis connection
`redis-long-running` (`config/queue.php`), whose `retry_after` is 3900s:

```php
'connections' => [
    'redis-long-running' => [
        'driver' => 'redis',
        'connection' => 'default',
        'queue' => env('REDIS_QUEUE', 'default'),
        'retry_after' => 3900,
        'block_for' => null,
        'after_commit' => false,
    ],
],
```

`retry_after` is how long Laravel waits before assuming a worker crashed and
redelivering the same job payload to a second worker. A VLM/OCR job can legitimately
run up to 3600s for large PDFs, so the shared `redis` connection's 90s value caused a
still-running job to be redelivered and executed twice — even with the `ShouldBeUnique`
dispatch guard those jobs already have (the lock is acquired once at dispatch time and
does not re-arm on redelivery). The dedicated connection fixes this without slowing
crash-recovery for fast queues (thumbnails, notifications) that stay on `redis`.

Workers must listen on this connection with the matching `--queue`. The VLM job
uses two queue names, so the worker needs both:

```bash
php artisan queue:work redis-long-running --queue=vlm-image,vlm-pdf --sleep=3 --tries=1 --timeout=3600
php artisan queue:work redis-long-running --queue=ocr --sleep=3 --tries=1 --timeout=3600
```

`ProcessVlmExtraction` sets the timeout per file type (120 seconds for images,
3600 for PDFs). The worker `--timeout` must be at least 3600 so that the PDF
limit is not cut short by the worker.

## Development Setup

### Start VLM container

The development compose file publishes `vlm-paddleocr` on host port 8002 (`VLM_PADDLEOCR_PORT`).
The GPU overlay publishes `vlm-paddleocr-vl` on 8003 (`VLM_PADDLEOCR_VL_PORT`).
The `vlm` service exists only in `docker-compose.prod.yml` and is published on 8001 (`VLM_SERVICE_PORT`).

```bash
docker compose up -d vlm-paddleocr
curl http://localhost:8002/health | jq .
# Expected: {"status":"healthy","model":"paddleocr","device":"cpu"}
```

### Mac Apple Silicon (MLX-VLM)

On Apple Silicon, `vlm-paddleocr` (Docker) is disabled. MLX-VLM runs directly on the host (not inside Docker) to use the Metal GPU.

**Architecture:**

```
App (Laravel, Docker)
  ↓ VLM_URL / VLM_IMAGE_URL = http://host.docker.internal:8000
  ↓
MLX-VLM (Mac host, Metal GPU)
  .venv-mlx/bin/uvicorn docker.paddle.unified_api:app
```

**Start all services:**

```bash
./bin/sail up -d
```

This runs `vendor/bin/sail up -d` then starts the MLX-VLM daemon on the host. The daemon writes:

| Artifact | Path |
|----------|------|
| PID file | `.mlx-server.pid` |
| Log | `storage/logs/mlx-vlm.log` |

**Stop all services:**

```bash
./bin/sail down
```

This stops the MLX daemon and runs `vendor/bin/sail down`.

**Health check:**

```bash
curl http://localhost:8000/health | jq .
# Expected: {"status":"healthy","model":"paddleocr-vl-mlx","device":"Metal/ANE"}
```

**Manual daemon control:**

```bash
./scripts/start-vlm-mlx.sh --daemon     # background
./scripts/start-vlm-mlx.sh --stop       # stop
./scripts/start-vlm-mlx.sh              # foreground (debug)
```

**Uninstall:**

```bash
./bin/uninstall-mlx.sh
```

Removes `.venv-mlx/` (Python venv with mlx-vlm, fastapi, uvicorn), PID file, and log. Restores `.env` to Docker defaults.

**Known limitation:** `docker compose up` or `vendor/bin/sail up` (without `bin/sail`) does NOT start MLX. Always use `./bin/sail up` on Mac. On Linux/WSL2, `./bin/sail up` = `./vendor/bin/sail up` (pure passthrough).

### GPU environment

GPU が利用可能な環境では、以下の compose file で Marker / MinerU の GPU 加速が有効になります。

```bash
# Marker + MinerU GPU（GPU 版 PyTorch を自動インストール）
COMPOSE_PROFILES=pdf docker compose \
  -f docker-compose.yml -f docker-compose.gpu.yml \
  build --no-cache vlm-marker vlm-mineru
COMPOSE_PROFILES=pdf docker compose \
  -f docker-compose.yml -f docker-compose.gpu.yml \
  up -d vlm-marker vlm-mineru
```

`docker-compose.gpu.yml` は以下の build arg を上書きします:

| Service | Override | Effect |
|---------|----------|--------|
| `vlm-marker` | `TORCH_INDEX_URL=""` | pip が CUDA 版 PyTorch wheel を自動選択 |
| `vlm-mineru` | `TORCH_INDEX_URL=""` | 同左 |

Runtime では `torch.cuda.is_available()` により自動判別され、`TORCH_DEVICE` / `DEVICE_MODE` / `CUDA_VISIBLE_DEVICES` が動的に設定されます。明示的な環境変数の指定は不要です。

**PaddleOCR の GPU 加速には `vlm-paddleocr`（`docker/paddle`, `python:3.11-slim` ベース）を使わない。** CUDA/cuDNN ランタイムライブラリを含まないベースイメージのため、GPU 版 PaddlePaddle を pip インストールしても実際には動作しない。GPU で PaddleOCR-VL を使う場合は、CUDA 同梱ベースイメージ（`paddlepaddle/paddle:*-gpu-cuda*`）を使う `paddleocr-vl` モデルを選ぶ。

開発環境（Sail）では `bin/setup.sh` が GPU を検出すると `docker-compose.gpu.yml` を自動適用し、そこで定義される `vlm-paddleocr-vl` サービスへ自動的に切り替わる（手動操作不要）。手動で切り替えたい場合は `.env` の `VLM_MODEL=paddleocr-vl` / `PADDLEOCR_DEVICE=gpu` を設定し `docker compose -f docker-compose.yml -f docker-compose.gpu.yml up -d vlm-paddleocr-vl` を実行する。本番運用（`docker-compose.prod.yml`）では引き続き `./bin/vlm-switch.sh paddleocr-vl`（`vlm` サービス）を使う。

#### アーキテクチャ別の注意点

- **x64 Linux + NVIDIA GPU**: GPU 版 PyTorch が自動インストールされ、CUDA が有効になります。PaddleOCR GPU との VRAM 競合に注意（単一 GPU では同時稼働は非推奨）。
- **ARM64 Mac (Apple Silicon)**: Docker 内で Metal GPU にアクセスできないため、CPU 版 PyTorch がインストールされます。`docker-compose.gpu.yml` を指定しても `torch.cuda.is_available()` は `false` を返します。
- **GPU なし / ARM64**: デフォルトの `TORCH_INDEX_URL`（CPU index）が使用され、CPU モードで動作します。`docker-compose.gpu.yml` を指定しても GPU 予約が無視されるだけで影響はありません。

## API Reference

### VLM extraction

```
POST http://vlm:8000/extract/structured
Content-Type: multipart/form-data

file: (binary — PDF, PNG, or JPG)
```

**Response:**

```json
{
  "success": true,
  "markdown": "# Title\n\nContent...",
  "html": "<html>...</html>",
  "structured_data": {
    "tables": [...],
    "images": [...]
  },
  "confidence": 0.95,
  "processing_time_s": 12.5
}
```

### Health check

```
GET http://vlm:8000/health
```

**Response:**

```json
{
  "status": "healthy",
  "model": "paddleocr",
  "device": "cpu"
}
```

## Validation

### Running tests

VLM integration tests require a running VLM backend. They are tagged `#[Group('external')]` and excluded from CI.

```bash
# Full VLM integration suite
./vendor/bin/sail test tests/Feature/Vlm/

# Specific test
./vendor/bin/sail test --filter=test_vlm_extraction_success

# With coverage
./vendor/bin/sail test --coverage
```

#### ARM64 Mac (MLX) の場合

`docker-compose.arm64.yml` により以下の設定が自動適用されます:

- `vlm-paddleocr` コンテナは無効化（`profiles: ["never"]`）
- `laravel` コンテナに `extra_hosts: - 'vlm:host-gateway'` が追加され、`vlm` ホスト名が Mac ホストに解決
- MLX-VLM サーバーが Mac ホスト上で起動していれば、`http://vlm:8000` で到達可能

`.env.testing` には `VLM_URL=http://vlm:8000` が設定されています。AMD64 環境ではそのまま動作し、ARM64 Mac では `extra_hosts` 経由で Mac ホスト上の MLX にルーティングされます。

テストが VLM サービス不在時は自動スキップされます:

```
WARN  Tests\Feature\Vlm\PaddleOcrVlmTest
- → VLM service is not available: cURL error 6: ...
```

### Test fixtures

Place test files in `tests/fixtures/files/`:

```
tests/fixtures/files/
├── invoice_simple.pdf
├── meeting_notes.pdf
├── hand_writing_01.png
└── test.pdf
```

### Mocking the VLM client

```php
use App\Services\VlmClientService;

$mock = Mockery::mock(VlmClientService::class);
$mock->shouldReceive('extract')
    ->once()
    ->andReturn([
        'markdown' => 'Test text',
        'structured_data' => [],
        'confidence' => 0.95,
        'model' => 'paddleocr-vl',
        'processing_time_ms' => 5000,
    ]);

$this->app->instance(VlmClientService::class, $mock);
```

### Cache regression tests

When modifying `docker/paddle/unified_api.py` startup cache detection or offline mode, run:

```bash
python3 -m unittest discover -s docker/paddle/tests -p "test_*.py"
```

These tests lock in the Japanese model cache (`rec/japan/japan_PP-OCRv4_rec_infer`), backward compatibility with older multilingual caches, `VLM_OFFLINE=auto/1/0` logic, and guard against incomplete caches being treated as complete.

CI runs the same tests via `.github/workflows/vlm-cache-regression.yml`.

## Troubleshooting

### VLM container exits immediately

```bash
docker compose logs vlm-paddleocr
docker compose build --no-cache vlm-paddleocr
docker compose up -d vlm-paddleocr
```

Common causes: insufficient memory (minimum 4 GB required), port 8002 already in use (`VLM_PADDLEOCR_PORT`), Docker image build error.

### VLM processing fails

```bash
# Test VLM API directly
curl -X POST http://localhost:8002/extract/structured \
  -F "file=@tests/fixtures/files/invoice_simple.pdf" | jq .

# Check application logs
tail -f storage/logs/laravel.log | grep VLM
```

Common causes: VLM container not running, timeout exceeded (increase `VLM_TIMEOUT` for large files), unsupported file format.

### OCR processing is slow (>2 minutes)

- Switch to a GPU environment if available
- Adjust parallel worker count in `config/queue.php`
- Verify file size (files >10 MB have proportionally longer processing)

### PDF processing (Marker/MinerU) is slow on CPU

Marker は CPU で 248 regions の PDF に約10分要します。GPU 環境では大幅な改善が見込まれます:

```bash
# GPU 対応で再ビルドと起動
COMPOSE_PROFILES=pdf docker compose \
  -f docker-compose.yml -f docker-compose.gpu.yml \
  build --no-cache vlm-marker vlm-mineru
COMPOSE_PROFILES=pdf docker compose \
  -f docker-compose.yml -f docker-compose.gpu.yml \
  up -d vlm-marker vlm-mineru
```

起動後、`torch.cuda.is_available()` が自動検出されます。手動の環境変数設定は不要です。

### Finalization does not run

```bash
./vendor/bin/sail artisan schedule:list
./vendor/bin/sail artisan ledger:finalize-processing --limit=10
```

Common causes: scheduler not running, VLM/OCR not yet complete, timeout too short (recommend ≥300 seconds).

### Processing time reference

| Engine | File type | CPU | GPU |
|--------|-----------|-----|-----|
| VLM | Image (1 MB) | 8–15 s | 2–5 s |
| VLM | PDF (1 page) | 10–18 s | 3–8 s |
| Marker | PDF (invoice, 1 page) | 348 s | — (GPU: 未測定, 公式値 0.18s/page H100) |
| MinerU | PDF (invoice, 1 page) | 19.7 s | — (GPU: 未測定) |
| OCR | Image (1 MB) | 30–60 s | 10–20 s |
| Tika | Office document | 3–5 s | 3–5 s |

Measured on Docker on macOS (ARM64), 4-core CPU, 16 GB RAM. GPU values for Marker/MinerU are not yet benchmarked on this project's stack; `0.18s/page` is the official Marker benchmark on H100.

## Edge Cases and Constraints

### MLX-VLM outputs plain text only

`paddleocr-vl-mlx` (Mac Apple Silicon) performs inference only — it does not include PaddlePaddle's post-processing pipeline (layout detection, table recognition, labelling). Structured output is not available on this backend. On Mac, a custom pipeline (`_detect_text_tables()` + KV extraction + garbage removal) compensates for the missing structured output.

### PaddleOCR-VL structured output limitation

`paddleocr-vl` and `paddleocr-vl-cpu` output structured data via the native PaddlePaddle post-processing pipeline. Only these backends support table HTML, layout detection, and labelled blocks.

### File format support

VLM/extract currently supports PDF, PNG, and JPG. Office documents (DOCX, XLSX) take their final text from Tika.

### Memory requirements

- VLM container: minimum 4 GB RAM
- OCR processing (OcrMyPDF): +300 MB peak
- VLM processing (PaddleOCR-VL): +500 MB peak

### Mroonga full-text search

VLM/OCR/Tika results are written to the ledger's `content_attached` for Mroonga indexing. Mroonga supports single-column `MATCH() AGAINST()` only — composite indexes do not work.

## Related Documentation and Evidence

- Implementation: `app/Jobs/Ledger/ProcessVlmExtraction.php`, `app/Jobs/Ledger/OcrAndOptimizeFile.php`, `app/Services/VlmClientService.php`, `app/Console/Commands/Ledger/FinalizeAttachedFileProcessing.php`
- VLM service: `docker/paddle/unified_api.py`
- VLM cache regression tests: `docker/paddle/tests/`
- Laravel integration tests: `tests/Feature/Vlm/`
- CI workflow: `.github/workflows/vlm-cache-regression.yml`
- Model switching script: `bin/vlm-switch.sh`
- MLX-VLM launcher: `scripts/start-vlm-mlx.sh`
- Setup auto-configuration: `bin/setup.sh`
- Technology selection and benchmarks: [VLM-OCR technology selection](../architecture/vlm-ocr-technology-selection.md)
- Queue architecture: [Queue processing](../architecture/QueueProcessing.md)
