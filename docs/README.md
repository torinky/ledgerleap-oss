# LedgerLeap 公開ドキュメント

このディレクトリには LedgerLeap の公開向けドキュメントが含まれます。読者の役割に合わせて以下の導線から入ります。

## 読者別導線

| 役割 | 推奨開始点 | 主な関心領域 |
|------|------------|--------------|
| **利用者** | [Getting Started](getting-started/overview.md) | Ledger の作成・編集・ワークフロー・検索・添付ファイル・通知・フォルダ |
| **API / MCP 利用者** | [API Overview](api/overview.md) | REST API 検索・Ledger CRUD・ブートストラップマニフェスト・MCP クライアントガイド |
| **管理者 / オペレータ** | [Users and Organizations](admin/users-and-organizations.md) | ユーザー・組織・ロール・権限・フォルダアクセス・タグ・シノニム・管理者アナウンスバナー |
| **貢献者 / 開発者** | [Architecture Overview](architecture/overview.md) | 開発環境構築・テスト・コーディング規約・MCP 実装・API 仕様（Swagger） |

---

## ドキュメント構成

### Getting Started（利用者向け入門）

| ドキュメント | 概要 |
|--------------|------|
| [概要](getting-started/overview.md) | LedgerLeap とは / 初回ログイン / 基本用語 |
| [スペースコンテキスト](getting-started/tenant-context.md) | スペース切り替え / URL 構造 / 権限スコープ |
| [ポータルとナビゲーション](getting-started/portal-and-navigation.md) | マイポータル / クイックリンク / 通知エントリーポイント |

### Features（機能ガイド）

| ドキュメント | 概要 |
|--------------|------|
| [Ledger ライフサイクル](features/ledger-lifecycle.md) | 作成・編集・複製・インポート・エクスポート・差分履歴・デフォルト並び順・プレフィル |
| [ワークフローとロールバック](features/workflow-and-rollback.md) | 申請・検査・承認・却下・ロールバック・履歴表示・保留一覧 |
| [検索とルックアップ](features/search-and-lookup.md) | キーワード検索 / シノニム / 技術用語 / タグ / MCP 検索ツール |
| [関連レコード](features/related-ledgers.md) | 番号、名前、内容の近さでつながりのあるレコードを探す |
| [添付ファイルとファイルインスペクタ](features/attachments-and-file-inspector.md) | アップロード / OCR・VLM 抽出 / ファイルインスペクタ / 再処理 / セキュアダウンロード |
| [通知・履歴・アナウンス](features/notifications-history-and-announcements.md) | 通知一覧 / 設定 / ワークフロー集約 / アクティビティ履歴 / 権限表示 / 管理者バナー |
| [フォルダとアクセス](features/folders-and-access.md) | フォルダツリー / 作成・編集 / 継承権限 / スペーススコープ |
| [ナビゲーション](features/navigation.md) | お気に入りフォルダ / 最近のフォルダ / スペースごとの表示 |

### Admin / Operations（管理者向けリファレンス）

| ドキュメント | 概要 |
|--------------|------|
| [ユーザーと組織](admin/users-and-organizations.md) | ユーザー管理 / 組織階層 / スペース割り当て / 招待フロー |
| [ロール・権限・フォルダアクセス](admin/roles-permissions-and-folder-access.md) | Spatie Permission / WritableFolderRepository / 2層キャッシュ / 権限マトリクス |
| [タグ・シノニム・検索タクソノミ](admin/tags-synonyms-and-search-taxonomy.md) | タグ管理 / シノニム辞書 / 技術用語辞書 / 検索挙動への影響 |
| [管理者アナウンスバナー](admin/admin-announcement-banner.md) | バナー作成・編集・レベル別配色 / 解除 / スティッキーオフセット |

### API Reference（API / MCP 利用者向け）

| ドキュメント | 概要 |
|--------------|------|
| [API 概要](api/overview.md) | 認証 / レート制限 / エラー形式 / バージョニング / OpenAPI 参照 |
| [API リファレンス（対話型）](api/index.html) | Scalar による OpenAPI ベースの対話的 API リファレンス。リクエストの試行が可能 |
| [検索 API](api/search-api.md) | GET/POST 検索 / シノニム展開 / セマンティックスコア / ページネーション |
| [Ledger API](api/ledger-api.md) | Ledger CRUD / 差分 / ワークフローアクション / 添付ファイル操作 |
| [ブートストラップマニフェスト API](api/bootstrap-manifest-api.md) | クライアントタイプ別 / ロールプロファイル別マニフェスト取得 |
| [MCP クライアントガイド](api/mcp-client-guide.md) | MCP サーバー接続 / ブートストラップリソース / ツール呼び出し / リソーステンプレート |

### Architecture（アーキテクチャ解説）

| ドキュメント | 概要 |
|--------------|------|
| [概要](architecture/overview.md) | システム全体像 / 主要コンポーネント / データフロー |
| [マルチテナント境界](architecture/multi-tenancy-boundaries.md) | テナント識別 / データ分離 / 共有リソース / 横断クエリの制約 |
| [権限とフォルダアクセスモデル](architecture/permission-and-folder-access-model.md) | 2層 ACL / キャッシュ戦略 / 継承解決 / テナント境界での制約 |
| [権限管理のペルソナと業務シナリオ](architecture/permission-personas-and-scenarios.md) | 権限管理ペルソナ A1〜A6 / 境界付き業務シナリオ / 権限ライフサイクル |
| [ファイル処理パイプライン](architecture/file-processing-pipeline.md) | アップロード → OCR → VLM → インデックス → インスペクタ / 非同期ジョブ / 再処理 |

### Development & Testing（開発者向けガイド）

| ドキュメント | 概要 |
|--------------|------|
| [API 仕様（OpenAPI Reference）](api/index.html) | Scalar による対話的な API リファレンス。OpenAPI 3 準拠、リクエストの試行が可能 |
| [API 仕様（OpenAPI JSON）](api/openapi.json) | OpenAPI 3 JSON。コード生成・CI/CD パイプラインでの自動検証に使用 |
| [環境構築](development/environment-setup.md) | Sail / Docker 開発環境のセットアップ |
| [デモ環境の構築](development/demo-environment-setup.md) | サンプルデータの投入とログイン |
| [テストベストプラクティス](development/Testing-Best-Practices.md) | テスト戦略 / データベーストレイト選択 / テナント初期化 / CI 留意点 |
| [テストガイド（詳細）](development/testing/README.md) | 01 基礎〜08 VLM キャッシュ回帰まで、テーマ別テスト解説 |
| [Livewire ベストプラクティス](development/Livewire-Best-Practices.md) | Livewire 4 のコンポーネント設計・パフォーマンス・テスト |
| [MCP アーキテクチャとフロー](development/MCP_Architecture_and_Flow.md) | MCP サーバー実装の内部設計 / 認証・認可フロー |
| [マルチテナントガイドライン](development/multi-tenancy-guidelines.md) | stancl/tenancy の使い方 / データ分離 / テストでの注意点 |
| [コーディング規約](development/coding_standards.md) | PHP / Blade / JS のコーディングスタイル・命名規則 |
| [パフォーマンス最適化](development/performance-optimization.md) | キャッシュ設計 / N+1 対策 / クエリ最適化 |
| [データベースシーディング](development/database-seeding-guide.md) | シーダーの作成・実行 / テストデータパターン |

---

## ドキュメント種別の読み方

| 種別 | 目的 | 期待される読み方 |
|------|------|------------------|
| **Tutorial**（チュートリアル） | 学習者が手を動かしてゴールに到達する | 手順通りに実行し、検証ステップで確認する |
| **How-to**（手順書） | 明確な目的を達成する最短手順を知る | 前提条件を確認し、手順を実行する |
| **Reference**（リファレンス） | 契約・パラメータ・制約を正確に確認する | 必要な項目だけを引く |
| **Explanation**（解説） | なぜその設計なのか、トレードオフを理解する | 背景・文脈・代替案を読み、判断材料にする |

本リポジトリの公開ドキュメントは原則として **Explanation** または **Reference** に分類されます。Getting Started のみ Tutorial 的な要素を含みます。

---

## バージョニングと更新ポリシー

- ドキュメントは **CalVer（vYYYY.MM.patch）** でバージョン管理されます
- 破壊的変更がある場合のみメジャーバージョン（年月）が進みます

---

## フィードバックと貢献

- 誤記、不明点、改善の提案は [GitHub Issues](https://github.com/torinky/LedgerLeap-oss/issues) へ
- 開発への参加方法は [CONTRIBUTING.md](../CONTRIBUTING.md) を参照してください
- 日本語文書は [japanese-tech-writing](https://github.com/k16shikano/japanese-tech-writing) の規範（一文一行、LLM 空句禁止、ダッシュ類不使用、パラグラフライティング）に従います

---

## ライセンス

LedgerLeap は [MIT ライセンス](../LICENSE) で公開しています。
