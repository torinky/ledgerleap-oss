# Runbooks Index

LedgerLeap の標準運用手順への入口です。

> [!IMPORTANT]
> LedgerLeap のローカルテスト実行は **Laravel Sail / Docker-based interpreter 前提** です。
> host の `php artisan test` / `./vendor/bin/pest` は使用せず、`./vendor/bin/sail test` / `./vendor/bin/sail pest` を使用してください。

## 一覧
- [台帳 v2 の切り戻し手順](./ledger-v2-rollback.md): フラグ `ledger_v2`（初期値は ON）を OFF にして、旧の画面へ戻す手順と、戻らない範囲
- [添付ファイル hashedbasename 移行手順書](./attached-file-hash-migration-runbook.md): `attached_files` テーブルの `hashedbasename` UNIQUE 制約追加と既存重複レコードの修復手順
- [添付ファイル ハング検出・後処理 運用手順](./attached-file-hang-detection-runbook.md): `attached-files:detect-stuck` コマンドで stuck_processing / status_inconsistency / failed_unrecovered の 3 カテゴリを検出・補正する手順
- [CSV 取り込みの添付待ちを片付ける手順書](./import-attach-files-runbook.md): 取り込みで残った添付待ちを、置き場のファイルと `ledger-import:attach-files` コマンドで添付にする手順
- [Mroonga の UDF を登録する手順](./mroonga-udf-runbook.md): 意味検索が失敗を表に出さず 0 件になるときの見分け方と、`mroonga_command` の登録
- [Mac の MLX で VLM を動かす手順](./mac-mlx-vlm-setup.md): Apple Silicon の Mac で、文字の読み取りを MLX で動かす設定
