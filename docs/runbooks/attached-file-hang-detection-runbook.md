# 添付ファイル ハング検出・後処理 運用手順

**最終更新:** 2026-08-15

---

## 概要

マルチ VLM バックエンド並列ルーティングの運用後、UI から 10 ファイルを一括アップロードすると一部のファイルが **処理中のまま停止**する事例が報告されました。

本 runbook では、`attached-files:detect-stuck` artisan コマンドを用いたハングファイルの検出と、`status_inconsistency` カテゴリの補正手順を説明します。

## 検出される 3 カテゴリ

| カテゴリ | 検出条件 | 補正 |
|---|---|---|
| `stuck_processing` | `status` が処理中 (`vlm_processing` / `ocr_processing` / `parallel_processing` / `initial_processing` / `pending_*`) かつ `processing_finalized_at IS NULL` かつ最終進捗時刻 < `now() - threshold` | 自動リカバリが再投入（`--monitor` 時） |
| `status_inconsistency` | `processing_finalized_at` が記録済み (=Tika/OCR/VLM いずれかで最終化済み) にもかかわらず `status` が処理中表記のまま | `--fix` で `FINALIZED_BY_TIKA` / `FINALIZED_BY_OCR` / `FINALIZED_BY_VLM` に補正可 |
| `failed_unrecovered` | `status IN (VLM_FAILED, OCR_FAILED)` かつ `tika_processed_at IS NULL` かつ最終進捗時刻が閾値超過 | 自動リカバリが再投入（`--monitor` 時） |

最終進捗時刻は `last_retried_at`、`tika_processed_at`、`ocr_processed_at`、`vlm_processed_at`、`created_at` のうち最も新しいもの。再投入したレコードは `last_retried_at` が最終進捗時刻になり、閾値時間が経過するまで再検出されない。

> **Note**: 本命の条件は `stuck_processing` のみですが、本実装では `status_inconsistency` と `failed_unrecovered` を追加しています。`status_inconsistency` は「Tika 補完で `processing_finalized_at` は記録されたが `status` が更新されていない」レコード (本命の条件では `processing_finalized_at IS NULL` でないため検出されない) を捕捉します。

## 前提

- `./vendor/bin/sail` (Docker / Laravel Sail) 経由で実行
- 監視閾値のデフォルトは 70 分 (`--threshold-minutes` で変更可)
- 単一テナント / 全テナントの両方をサポート
- `--fix` 実行前に必ず `--dry-run` で対象を確認

---

## 検出手順

### Step 1: 全テナント・全カテゴリのドライラン

```bash
./vendor/bin/sail artisan attached-files:detect-stuck --dry-run
```

**期待結果**: 現状のハングファイル件数と該当 ID が出力される。

```
=== 集計 ===
stuck_processing: 1 件
status_inconsistency: 0 件
failed_unrecovered: 0 件
```

### Step 2: 特定テナントのみに絞る

```bash
./vendor/bin/sail artisan attached-files:detect-stuck --tenant=demo-tenant
```

### Step 3: カテゴリを限定して詳細確認

```bash
# 本命の条件のみ検査
./vendor/bin/sail artisan attached-files:detect-stuck --category=stuck_processing

# status 不整合のみ検査 (id=10 パターン)
./vendor/bin/sail artisan attached-files:detect-stuck --category=status_inconsistency

# 失敗系のみ検査
./vendor/bin/sail artisan attached-files:detect-stuck --category=failed_unrecovered
```

### Step 4: 閾値を一時的に緩める (緊急時)

```bash
# デフォルト 60分 → 10分に短縮 (CI / ステージング検証用)
./vendor/bin/sail artisan attached-files:detect-stuck --threshold-minutes=10
```

---

## 補正手順 (`status_inconsistency` のみ)

`status_inconsistency` カテゴリのレコードは **Tika 補完で既に最終化済み** であるため、status を `finalized_source` に対応する `FINALIZED_BY_*` に揃えるだけで整合性を回復できます。`stuck_processing` / `failed_unrecovered` は再投入が必要なため、本 runbook では扱いません。

### Step A: 補正対象のドライラン確認

```bash
./vendor/bin/sail artisan attached-files:detect-stuck \
    --category=status_inconsistency \
    --fix \
    --dry-run
```

**確認項目**:
- 出力されたテーブルの `status` 列が処理中表記 (`ocr_processing` 等) で、`finalized_source` が `tika` / `ocr` / `vlm` のいずれかであること
- 補正後の `status` が予測可能な値 (`finalized_by_tika` 等) になること

### Step B: 補正の実行

```bash
./vendor/bin/sail artisan attached-files:detect-stuck \
    --category=status_inconsistency \
    --fix
```

**期待結果**: `status_inconsistency 補正完了: N 件` が出力され、各レコードの `status` が `finalized_source` に合わせて更新される。

### Step C: 補正後の検証

```bash
# 補正対象が 0 件になっていることを確認
./vendor/bin/sail artisan attached-files:detect-stuck \
    --category=status_inconsistency

# 個別レコードの状態確認 (Tinker)
./vendor/bin/sail tinker
> App\Models\AttachedFile::find(10)->status
= App\Enums\AttachedFileStatus::FINALIZED_BY_TIKA
> App\Models\AttachedFile::find(10)->processing_finalized_at
= Carbon\Carbon @2026-06-28 04:55:46
```

---

## 自動監視への組み込み

`attached-files:detect-stuck --monitor` をスケジュールに登録し、30 分ごとに検知・通知・自動リカバリを実行する。

### 監視モードの仕様

- `--monitor` は通知と自動リカバリを有効にする。
- 監視モードは検出件数にかかわらず終了コード 0 を返す。スケジュール実行では検出を失敗として扱わないためである。手動実行と CI は従来どおり検出 1 件以上で FAILURE を返す。
- 通知先は `HANG_MONITOR_NOTIFY_EMAILS`（カンマ区切り）で指定する。テナントループの外で 1 回だけ集約して送る。
- 自動リカバリは `stuck_processing` と `failed_unrecovered` を再投入する。`retry_count` が `HANG_MONITOR_MAX_RETRY`（既定 3）に達したレコードは再投入せず通知のみにする。
- 再投入は `ProcessAttachedFile` ジョブを `tika` キューへ再 dispatch する。`ProcessAttachedFile` はタイムアウト 900 秒・試行 1 回・失敗時 `tika_failed` へ遷移する。
- 再投入の記録（`retry_count` の加算と `last_retried_at` の更新）は `AttachedFile::retryProcessing()` が行う。利用者の手動再試行も監視の自動再投入も同じ経路を通るため、片方だけ記録が残って残り回数を消費する状態を作らない。
- 再投入が既存のユニクロックへ衝突しないことは、閾値（既定 70 分 = 4200 秒）が再投入経路の全ジョブの `uniqueFor` の最大を上回ることで担保する。経路は `ProcessAttachedFile` / `ProcessVlmExtraction` / `OcrAndOptimizeFile`（各 3900 秒）と `GenerateThumbnail`（900 秒）で、worst case は 3900 秒。閾値を変更するときはこの関係を崩さないこと。関係はテスト（`threshold_minutes_exceeds_max_unique_for`）で固定されている。

### 性能と回復時間への影響

第 0 層は障害を減らす一方で、正常系の性質も変えている。

1. `ProcessAttachedFile` が `default` キュー（`numprocs=2`）から `tika` キュー（`numprocs=1`）へ移り、添付の初期処理が 1 プロセスの直列になった。タイムアウトが 900 秒なので、大きな 1 件が最大 15 分ほど後続を止める。詰まりを疑うときは `queue-tika` のログを見る。
2. 一時的な失敗からの回復時間が伸びた。以前はワーカーの `--tries=3` が数秒で再試行していたが、`$tries` が 1 になり回復は監視サイクル待ちになる。アップロード直後の失敗では最終進捗時刻の起点が `created_at` なので、閾値 70 分に巡回間隔 30 分を足した最長 100 分を要する。

### 設定

| 環境変数 | 既定 | 説明 |
|---|---|---|
| `HANG_MONITOR_THRESHOLD_MINUTES` | `70` | 処理中停滞とみなす経過時間（分）。再投入経路の全ジョブの `uniqueFor` の最大（3900 秒）より長く取る必要がある |
| `HANG_MONITOR_MAX_RETRY` | `3` | 自動リカバリの再投入上限 |
| `HANG_MONITOR_MAX_LISTED` | `20` | 通知本文に含めるレコード数の上限 |
| `HANG_MONITOR_NOTIFY_EMAILS` | 空 | 通知先メール（カンマ区切り）。空だと通知しない |
| `HANG_MONITOR_SLACK_WEBHOOK_URL` | 空 | Slack 通知は後続チケットで実装予定 |

### スケジュール登録

`app/Console/Kernel.php` に `everyThirtyMinutes()` で登録済み。`withoutOverlapping(10)` と `onOneServer()` を付け、多重実行と複数サーバーでの重複を防ぐ。

### 手動実行

```bash
# 検知・通知・再投入を一度に実行（検出があっても終了コード 0）
./vendor/bin/sail artisan attached-files:detect-stuck --monitor

# 通知のみ（再投入しない）手動確認
./vendor/bin/sail artisan attached-files:detect-stuck --dry-run

# 閾値を一時的に変えて確認
./vendor/bin/sail artisan attached-files:detect-stuck --threshold-minutes=10 --monitor
```

### トラブルシューティング

| 症状 | 原因 | 対処 |
|---|---|---|
| `テナント ID XXX が見つかりません` | `--tenant` 値の typo | `SELECT id FROM tenants;` で実 ID を確認 |
| `stuck_processing: 0 件` のはずが大量検出 | 閾値が短すぎる | `--threshold-minutes=180` 等に延長 |
| `--fix` 後に `status` が変わらない | 該当カテゴリのレコードがない、または `finalized_source` が `tika`/`ocr`/`vlm` 以外 | Step A で `--dry-run` 出力を再確認 |
| `Array to string conversion` などのエラー | `--category` に未定義の値を指定 | `stuck_processing` / `status_inconsistency` / `failed_unrecovered` のいずれかを指定 |
| 再投入しても `retry_count` が増えない | `retry_count` が `HANG_MONITOR_MAX_RETRY` に達している、または `AttachedFile::retryProcessing()` の dispatch が例外で巻き戻された | `storage/logs/laravel.log` の `[HangMonitor] Auto retry dispatch failed` を確認 |

## 関連ファイル

- 実装: `app/Console/Commands/AttachedFiles/DetectStuckAttachedFiles.php`
- テスト: `tests/Feature/Console/DetectStuckAttachedFilesTest.php`
- 類似コマンド: `app/Console/Commands/AttachedFiles/CheckStorageConsistency.php`, `DetectDuplicateHashedBasenames.php`
- スキーマ: `database/schema/mysql-schema.sql` の `attached_files` (`processing_finalized_at`, `finalized_source`)
- ステータス遷移: `app/Enums/AttachedFileStatus.php`, `app/Jobs/Embedding/VectorizeAttachedFile.php`

## 調査エビデンス

- 検証ログ: `storage/logs/laravel-2026-06-28.log` (ledger_id=32, column_id=9, demo-tenant)
- 該当レコード: `attached_files.id=10` (`hand_writing_01.png`)
- 作業メモ: 非公開作業記録 (vlm ディレクトリ)
