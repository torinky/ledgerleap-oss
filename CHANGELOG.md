# Changelog

本プロジェクトは [CalVer](https://calver.org/) に準拠します。
このフォーマットは [Keep a Changelog](https://keepachangelog.com/ja/1.0.0/) に従っています。

- **License:** [MIT](LICENSE)
- **Issues:** https://github.com/torinky/LedgerLeap-oss/issues
- **Releases:** https://github.com/torinky/LedgerLeap-oss/releases

## [v2026.1.0-alpha.5] - 2026-12-27

最初に公開する版です。アルファ版のため、機能、画面、API、データベースの形は今後の版で変わることがあります。

### Added

- **新しい画面**: 台帳リスト、レコードの詳細、入力フォーム、台帳とフォルダーの設定、通知、活動履歴、関連レコード、マイポータル、プロフィールを作り直し、標準の画面にした。前の画面へ戻すには `.env` に `LEDGER_V2_ENABLED=false` を書く。([ポータルとナビゲーション](docs/getting-started/portal-and-navigation.md), [台帳ライフサイクル](docs/features/ledger-lifecycle.md))
  - 対象: `operator` `field-leader` `administrator`
- **読めないレコードの件数と問い合わせ先**: 検索に一致しても閲覧の権限が無いレコードは、中身を出さずに件数と問い合わせ先を示す。画面、API、MCP のどれでも同じ件数を返す。([検索とルックアップ](docs/features/search-and-lookup.md))
  - 対象: `operator` `field-leader`
- **関連レコードの探し方**: 識別番号、名前、語、意味の近さを手がかりに、つながりのあるレコードを探せるようにした。([関連レコード](docs/features/related-ledgers.md))
  - 対象: `operator` `field-leader`
- **取り込み前の確認**: CSV を取り込む前に、変わるレコードと前後の値を確かめられる。結果は全件を CSV で保存できる。取り込みは CSV の ID を保ち、変わった行ごとに版を残す。([台帳ライフサイクル](docs/features/ledger-lifecycle.md))
  - 対象: `operator` `administrator`
- **同時編集の確認**: 編集しているあいだに他の人が保存していたら、上書きする前に違いを示して選べるようにした。API と MCP でも、読んだ時点の版を渡すと照合する。([台帳ライフサイクル](docs/features/ledger-lifecycle.md), [Ledger API](docs/api/ledger-api.md))
  - 対象: `operator` `developer`
- **列の設定の追加**: 入力の例示文、添付の種類と大きさと件数の上限、選択肢の説明と廃止、参考画像を設定できる。([台帳定義](docs/features/ledger-define.md))
  - 対象: `administrator` `field-leader`
- **台帳定義の復元**: 台帳定義を削除すると、レコード、変更履歴、添付ファイルを保管してから消す。管理者は `php artisan ledger-define:restore` でまとめて戻せる。レコード 1 件の削除は戻せない。([台帳ライフサイクル](docs/features/ledger-lifecycle.md))
  - 対象: `administrator`
- **見本データ無しの開始**: `php artisan app:setup-tenant` で、管理者を決めて空のスペースを作れる。([README](README.md))
  - 対象: `administrator`
- **API キーの画面**: キーの発行、停止、接続の手順を画面で扱えるようにした。([MCP クライアントガイド](docs/api/mcp-client-guide.md))
  - 対象: `administrator` `developer`
- **スペースを指定する API**: URL のパスでスペースを指定できるようにし、利用できるスペースの一覧を返す `GET /api/v1/tenants` を足した。([API の概要](docs/api/overview.md))
  - 対象: `developer`
- **外部の分析基盤への転送**: 活動記録をログファイルに書き出し、選んだ台帳のレコードを API で渡せるようにした。初期の設定では、レコードを転送しない。
  - 対象: `administrator` `developer`
- **読み取り結果の信頼度**: 画像から読み取った文字に信頼度を示し、別の読み取り結果と食い違う箇所を知らせる。([添付ファイルとファイルインスペクター](docs/features/attachments-and-file-inspector.md))
  - 対象: `operator`

### Changed

- **大量のレコードでの表示**: 台帳リストの最初の表示を速くした。レコード 60 万件の試験環境では、約 100 秒かかっていた表示が約 10 秒になった。
  - 対象: `operator` `administrator`
- **ワークフローのボタン**: 「引き受ける」を「担当になる」に変えた。([ワークフローとロールバック](docs/features/workflow-and-rollback.md))
  - 対象: `operator` `field-leader`

### Fixed

- **同義語での検索**: 日本語の同義語で言い換えたレコードが、キーワード検索に当たらなかった問題を直した。([検索とルックアップ](docs/features/search-and-lookup.md))
  - 対象: `operator`
- **CSV の出力範囲**: 出力した CSV の中身が、一覧の絞り込みと合わないことがある問題を直した。([台帳ライフサイクル](docs/features/ledger-lifecycle.md))
  - 対象: `operator` `administrator`
- **検索候補の待ち時間**: 意味検索のサービスが止まっていると、検索候補が出るまで待たされる問題を直した。
  - 対象: `operator` `administrator`
- **透過 PNG の文字の読み取り**: 背景が透明な PNG でも文字を読み取れるようにした。([添付ファイルとファイルインスペクター](docs/features/attachments-and-file-inspector.md))
  - 対象: `operator`
- **最初のセットアップ**: Linux と WSL で、導入が途中で止まる問題と、添付ファイルの置き場所に書き込めない問題を直した。([README](README.md))
  - 対象: `administrator` `developer`

### Security

- **BREAKING: CSV 出力の API の削除**: フォルダーの権限を確かめずに CSV を返していた `GET /api/ledger/{ledgerDefineId}/download-excel-csv` を削除した。CSV は台帳リストから出力する。
  - 対象: `administrator` `developer`
- **API と MCP の権限**: 閲覧、作成、更新の権限を画面とそろえた。閲覧の権限が無い利用者は、API からも更新できない。([ロール・権限・フォルダアクセス](docs/admin/roles-permissions-and-folder-access.md))
  - 対象: `administrator` `developer`
- **API キーの能力**: キーを、読み取りだけ、MCP の読み書き、すべての 3 段に分けた。期限の切れたキーは拒む。([Ledger API](docs/api/ledger-api.md), [MCP クライアントガイド](docs/api/mcp-client-guide.md))
  - 対象: `administrator` `developer`
- **Super Admin の保護**: Super Admin の指名と解除、そのアカウントと API キーの操作を、Super Admin だけができるようにした。自分が持たない権限は、Super Admin でなければ他の人に付けられない。([ロール・権限・フォルダアクセス](docs/admin/roles-permissions-and-folder-access.md))
  - 対象: `administrator`
- **CSV の置き場所**: 出力した CSV を、URL を知っていれば誰でも開ける場所に置かないようにした。
  - 対象: `administrator`

## [v2026.1.0-alpha.4] - 2026-08-22

### Added

- **添付ファイルのハング監視と自動リカバリ**: 抽出処理が滞留したファイルを最終進捗時刻から検知し、自動リカバリの進行状況を利用者画面へ表示。ハングファイル管理画面（4タブ・フィルタ・行/一括操作）をトップメニュー・ダッシュボード・アラートメールの3導線から開けるようにした。([添付ファイルとファイルインスペクター](docs/features/attachments-and-file-inspector.md))
  - 対象: `operator` `field-leader` `administrator`
- **フォルダツリーの絞り込みとバッジ**: フォルダツリーに台帳の枠組み数とレコード件数のバッジを追加し、権限の無いフォルダにも表示。ツリーの絞り込みと検索窓を双方向に同期し、絞り込み中の件数とタグ総計を表示する。([検索とルックアップ](docs/features/search-and-lookup.md), [フォルダとアクセス権限](docs/features/folders-and-access.md))
  - 対象: `operator` `field-leader`
- **テナントアクセス判定の二層化**: URL のテナント ID を書き換えるだけで他テナントのコンテキストへ入れる穴を、ルート層と Livewire 層の2層で塞いだ。([ロール・権限・フォルダアクセス](docs/admin/roles-permissions-and-folder-access.md))
  - 対象: `administrator` `developer`
- **活動履歴の絞り込み拡充**: 経路（web/api/mcp/console）を絞り込み軸に追加し、台帳レコード・添付ファイル・検索記録の内容表示をフォルダ権限に応じた2層可視性へ変更。([通知・履歴・お知らせ](docs/features/notifications-history-and-announcements.md))
  - 対象: `administrator` `field-leader`
- **API の増分同期フィルタ**: 台帳一覧 API に `updated_from` / `updated_to` フィルタと `updated_at` ソート（ID タイブレーク付き）を追加。([Ledger API](docs/api/ledger-api.md))
  - 対象: `developer`
- **VLM/OCR: HTML テーブル処理の改善**: 見出し行の thead 化、空行除去、結合セル（colspan/rowspan）の保持を実装。
  - 対象: `developer`

### Fixed

- **検索: タグとキーワードの積が成立しない不具合**: `#タグ名` の一致を既定で完全一致に変更し、`Urgentcase` のような部分一致するフォルダ名までヒットしていた問題を解消。部分一致を使いたい場合のトグルと、空白を含む名前を1トークンとして指す引用構文を追加。件数カードが古い値を確定値として出し続ける不具合も修正。([検索とルックアップ](docs/features/search-and-lookup.md))
  - 対象: `operator` `field-leader`
- **権限: AutoLinkPolicy が組織由来の権限を取りこぼす問題**: 直付けの権限しか見ない `can()` 呼び出しを `UserService::hasPermission()` に統一し、ロール変更後のキャッシュ反映漏れも解消。([自動リンク管理](docs/admin/auto-link-management.md))
  - 対象: `administrator`
- **翻訳の網羅性**: 未定義の翻訳キー50件超を解消（messages/file/auth 系、文字列直書きキー、日本語言語ファイルの不足エントリ）。
  - 対象: `operator` `field-leader` `administrator`
- **ファイルインスペクター**: Safari でタブが縦並びになる問題と OCR 通知の白文字×白背景を修正。
  - 対象: `operator` `field-leader`
- **VLM/OCR の堅牢化**: サーキットブレーカーを Cache へ永続化してプロセス間で共有、専用キュー接続へのルーティングで retry_after タイムアウトを解消、重複完了時の処理順序保持、結合セルの保持、依存関係不足（C コンパイラ等）を修正。
  - 対象: `administrator` `developer`

### Changed

- **依存関係更新**: composer / npm 依存を最新へ更新。`spatie/laravel-activitylog` を v4 系から v5 系へ移行。
  - 対象: `developer`

## [v2026.1.0-alpha.3] - 2026-07-26

### Added

- **トップナビゲーション刷新**: 新デザイン・グループ構成・ドロップダウン排他制御を導入。お気に入りフォルダ、最近使ったフォルダ、保存済み検索をトップナビへ統合。管理▾メニューを3セクション構成へ再編し、AutoLink をプロジェクト管理へ移管。([ポータルとナビゲーション](docs/getting-started/portal-and-navigation.md))
  - 対象: `operator` `field-leader` `administrator`
- **モバイルナビゲーション対応**: ハンバーガーメニュー移動、ドロワー全画面化、モバイルメニューグループ開閉状態のユーザー・テナント別永続化。
  - 対象: `operator` `field-leader`
- **Filament 管理画面の daisyUI ナビ統合**: Filament トップバーへ daisyUI テーマ共存・ナビ状態注入を実装し、管理メニューと一般ナビの一貫性を確保。
  - 対象: `administrator`
- **通知バッジのテナント次元追加**: 未読件数・管理者お知らせ件数にテナント単位の集計を追加。
  - 対象: `operator` `field-leader` `administrator`
- **テナントスイッチャー**: Filament 管理画面向けに Global⇔Tenant 切替導線を実装。中央ルートのテナント文脈復元ミドルウェアを追加。
  - 対象: `administrator`
- **LDAP 認証**: LDAP コンテナの自動ライフサイクル管理（起動時ヘルスチェック・起動順序保証）と LDAP トグルを実装。
  - 対象: `administrator`
- **ユーザーレベル実効権限ビューア**: 自身の実効権限をツリー表示し、根拠フォルダ（アクセス権の由来）を識別可能に。現場リーダー向け発見導線を追加。([ロール・権限・フォルダアクセス](docs/admin/roles-permissions-and-folder-access.md))
  - 対象: `field-leader` `administrator`
- **フォルダ権限管理の強化**: 権限表示をツリー化、キーワードフィルタ追加、フォルダ権限タブを現場リーダーへ安全に開放し操作ログを付与。
  - 対象: `field-leader` `administrator`
- **フォルダツリーのフォルダ名フィルタ**: 台帳一覧等のフォルダツリーにフォルダ名フィルタを追加。
  - 対象: `operator` `field-leader`
- **保存済み検索**: 検索条件の保存・呼び出し・削除・アコーディオン統合を実装。([検索とルックアップ](docs/features/search-and-lookup.md))
  - 対象: `operator` `field-leader`
- **組織経由の参加者統合表示**: 組織経由の参加者を参加ユーザー一覧へ統合表示。
  - 対象: `operator` `field-leader`
- **操作ログの拡充**: 組織メンバーシップ・フォルダ権限・ロール/権限割り当て・ロール解除の操作ログを記録。
  - 対象: `administrator`
- **SVG favicon**: ブランドカラーを適用した favicon を追加。
  - 対象: `operator` `field-leader` `administrator`
- **QR 共有のローディング改善**: QR ボタンクリック時にスピナーを表示。
  - 対象: `operator`
- **MCP 検索レスポンス再設計**: リレーション埋め込み肥大化を解消し添付ファイルヒット検出・ペイロード最適化を追加。([MCP アーキテクチャ](docs/development/MCP_Architecture_and_Flow.md))
  - 対象: `developer`
- **OpenAPI Scalar リファレンス**: API ドキュメントのブラウジングと AI 連携を導入。([検索 API](docs/api/search-api.md))
  - 対象: `developer`

### Fixed

- **テナント間リークの遮断**: AutoNumberPatternService のテナント文脈外呼び出しを遮断。WritableFolderRepository のキャッシュキーがテナントを跨ぐ問題を修正。
  - 対象: `administrator` `developer`
- **テナントスイッチャー重複実装の統合**: Filament 管理画面向けの重複コンポーネントを既存 TenantSwitcher へ統合。
  - 対象: `administrator`
- **Filament リソースの認可強化**: Tag・Tenant・Synonym リソースに認可チェック追加、RoleResource のフォルダ権限割り当てを管理可能フォルダに制限。
  - 対象: `administrator`
- **ナビゲーションの z-index 競合**: ナビドロップダウン・sticky 検索ヘッダー・機密スタンプ・テナントスイッチャーの重なり順を整理。([z-index 階層](docs/development/ui-z-index-hierarchy.md))
  - 対象: `operator` `field-leader`
- **Lazy フォルダツリーのテナント ID 欠落**: `#[Lazy]` コンポーネントがテナント文脈を失う問題を修正。
  - 対象: `operator`
- **フォルダツリー移動後のリロード**: URL パスとクエリパラメータの同期不足によりフォルダ位置が維持されない問題を修正。
  - 対象: `operator`
- **最近使ったフォルダの `<details>` open 状態**: Livewire 再描画時に開閉状態が失われる問題を修正。
  - 対象: `operator`
- **保存済み検索の不具合**: プレビュー不全・キーワード同期不備・トースト非表示・アクティブ表示・削除確認を修正。
  - 対象: `operator`
- **通知アイコンバッジ**: 未読件数のバッジ統一直前・99+上限・ローカライズ漏れを修正。
  - 対象: `operator` `field-leader` `administrator`
- **翻訳の網羅性**: 権限翻訳キー整備、Filament リソース全体の翻訳リーク修正、Base64 バリデーションメッセージの日本語翻訳追加、i18n ツール強化。
  - 対象: `operator` `field-leader` `administrator`
- **UI 表示の修正**: フォルダ・台帳一覧カードのレスポンシブボタンパターン標準化、Choices ドロップダウンのモーダル内フォーカス問題、favicon 重なり、Filament daisyUI テーマ注入が Vite dev server で欠落する問題。
  - 対象: `operator` `field-leader` `administrator`
- **パフォーマンス**: RecordsTable 行描画の冗長再描画を削減（renderless 化・フラグメントキャッシュ・x-expandable-content 直書き化）。
  - 対象: `operator`
- **テストの安定化**: 通知・自動採番・VLM 各テストの環境依存不具合を修正。
  - 対象: `developer`
- **CI の堅牢化**: Mroonga イメージのバージョン可視化と TRUNCATE の隠れた失敗を修正。
  - 対象: `developer`
- **依存関係の是正**: 環境セットアップスクリプトのバグ解消、依存アップグレード追従漏れ是正、PaddleOCR Pillow 12.2.0、Roave/SecurityAdvisories 制約反映、embedding transformers バージョン制約追加。
  - 対象: `developer`
- **ActivityLog の堅牢性**: nullable なプロパティの安全な処理、欠落フォルダの安全なハンドリング。
  - 対象: `developer`

### Changed

- **Docker: Mroonga イメージを MySQL 8.4 にアップグレード**。
  - 対象: `developer`
- **依存アップグレード**: composer 直接依存、embedding torch 2.13.0、package-lock.json/composer.lock セキュリティ更新。
  - 対象: `developer`
- **サムネイル処理**: Intervention Image を Laravel Image facade に置き換え。
  - 対象: `developer`
- **ロール名のローカライズ簡素化**: 翻訳フォールバックを除去しロール名管理を簡素化。
  - 対象: `developer`
- **UI コンポーネント**: 通知画面のタブをカスタムタブマークアップに置き換え。
  - 対象: `operator` `field-leader`
- **モデルリファクタリング**: User/Organization の `removeRole` を可変長引数対応に。フォルダ ADMIN 経由のロール管理判定を共通化。
  - 対象: `developer`

### Security

- **Filament 管理画面の認可ギャップ解消**: RoleResource のフォルダ権限割り当てスコープ制限、Tag/Tenant/Synonym リソースへの認可チェック追加、Filament テナントコンテキスト初期化への認可チェック追加。
  - 対象: `administrator`
- **テナント間キャッシュリーク修正**: WritableFolderRepository のキャッシュキーがテナントを跨いで漏洩する問題を修正。組織変更時の全テナント機密スコープキャッシュクリア追加。
  - 対象: `administrator`

### Docs

- **ポータル・ナビゲーション公開文書を改訂**: トップナビゲーション刷新に合わせて公開ドキュメントを更新。([ポータルとナビゲーション](docs/getting-started/portal-and-navigation.md))
  - 対象: `operator` `field-leader` `developer`
- **権限管理の公開文書化**: 実効権限・フォルダ権限・ロール管理のペルソナ定義と操作シナリオを追加。([ロール・権限・フォルダアクセス](docs/admin/roles-permissions-and-folder-access.md))
  - 対象: `administrator` `field-leader`
- **MCP tools preview 画像を実画像に差し替え**。
  - 対象: `developer`

## [v2026.1.0-alpha.2] - 2026-07-06

### Added
- 検索サジェスト機能: DB基盤・形態素解析・全文サジェスト・IMEガード
- VLM/OCR 統合: マルチバックエンドルーティング・MLX-VLM移行・フォールバック設定・サーキットブレーカー
- ファイルインスペクター: Phase D DOM保護・信頼度表示・Alpine.data抽出
- ドキュメント自動化: ADR記録・README/CHANGELOG自動化

### Fixed
- テスト安定化: CI serial execution 耐性向上
- ファイルインスペクター: Safari Snapshot cascade・DOM破壊・プレビュー高さ
- VLM: MLX依存関係・GPU自動検出・MIMEベースルーティング改善
- sortable JS: Livewire ディレクティブタイミング問題

### Changed
- ドキュメント整理: de-AI-ification LP/スライド刷新
- OSS公開準備: 公開ドキュメント基盤・セットアップ分割
- Laravel 13 / Livewire 4 バージョン参照更新

### Docs
- 全般的なドキュメント整理: テスト分離・インシデント記録
- GitHub Pages 公開基盤: Jekyll設定・README移行・スライド追加
- OSSドキュメント公開準備: AI開発参照除去・セットアップ分割

---

## バージョン履歴について

初回公開リリース以前の変更履歴は、本ドキュメントでは記録していません。
初回リリース以降、各バージョンの変更をこのファイルに追記します。
