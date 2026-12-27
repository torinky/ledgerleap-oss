# 開発環境のセットアップ

## 目的

LedgerLeap の開発環境をローカルマシン上に構築する手順です。Docker と 1 つのセットアップスクリプトで、依存関係のインストールからデータベースマイグレーションまでを自動化します。

## 対象範囲

- Docker / Laravel Sail を使った開発環境の初回セットアップ
- アーキテクチャ別の注意点（Intel/AMD, ARM, Apple Silicon, GPU）
- セットアップ後の基本的な動作確認

### 対象外

- サンプルデータの詳しい内容と MCP の接続 → [デモ環境構築ガイド](demo-environment-setup.md)
- 本番環境へのデプロイ（公開しているのは開発用の構成だけです）
- CI/CD パイプラインの構築

## 前提条件

| ツール | 最低バージョン | 確認方法 |
|---|---|---|
| Docker | 24.0+ | `docker --version` |
| Docker Compose | v2+ | `docker compose version` |
| docker buildx | Docker に同梱 | `docker buildx version` |
| Git | 2.40+ | `git --version` |

Docker が未インストールの場合は [Docker Desktop](https://www.docker.com/products/docker-desktop/) をインストールしてください。Linux の場合は `docker` と `docker compose` プラグインを別途セットアップしてください。
`queue` は `additional_contexts` で `laravel` のイメージをベースにするため、buildx も必要です。

## セットアップ手順

```bash
# 1. リポジトリをクローン
git clone https://github.com/torinky/LedgerLeap-oss.git
cd LedgerLeap-oss

# 2. セットアップスクリプトを実行
./bin/setup.sh
```

`./bin/setup.sh` は以下の処理を順に実行します：

1. `.env` ファイルの生成（`.env.example` からコピー、初回のみ）
2. アーキテクチャの自動検出（ARM64 / AMD64）
3. GPU の自動検出（NVIDIA → `PADDLEOCR_DEVICE=gpu` を自動設定）
4. Docker イメージのビルド（同一設定のサービスを 1 回にまとめ、`BUILD_JOBS` の本数で実行）
5. Docker コンテナの起動
6. Composer 依存パッケージのインストール
7. アプリケーションキーの生成（`artisan key:generate`）
8. データベースマイグレーションの実行（`artisan migrate`）
9. npm 依存パッケージのインストール
10. フロントエンドアセットのビルド（`npm run build`）

セットアップが終わると、`http://localhost` で画面が開きます。
この時点では利用者が 1 人もいないため、次の手順で管理者を用意してからログインします。

### 最初のログイン

空の状態から始める方法と、サンプルデータを入れる方法があります。

#### 空の状態から始める

```bash
./vendor/bin/sail artisan app:setup-tenant main "本社" you@your-company.example
```

引数は、スペースの ID、スペースの名前、管理者のメールアドレスの順に書きます。
スペースの ID は URL に使うため、半角の英小文字、数字、ハイフンだけにします。
そのメールアドレスの利用者がいなければ、名前とパスワードを聞かれ、管理者として登録されます。
パスワードは 8 文字以上にします。
作られるのは、管理者、ロールと権限、通知の種類、ルートフォルダーだけです。

2 つ目以降のスペースは、同じコマンドか、管理画面から作ります。

#### サンプルデータを入れる

```bash
./vendor/bin/sail artisan db:seed --class=DemoMinimalSeeder
```

| 利用者 | メールアドレス | パスワード |
|---|---|---|
| 管理者 | `admin@example.com` | `demo1234` |
| 一般の利用者 | `demo@example.com` | `demo1234` |

ログインすると、スペース `demo-tenant` のマイポータルが開きます。
管理画面は `http://localhost/app` です。

パスワードは公開されている値です。
ほかの人がアクセスできる環境では、このデータを入れないでください。
入るデータの内容は [デモ環境構築ガイド](demo-environment-setup.md) を参照してください。

## Docker ビルドの効率化

`./bin/setup.sh` はビルド対象を `docker compose config` から集め、同じビルド設定のサービスを 1 回だけ建てる。
`laravel` と `scheduler` は同一の `sail-8.4/app` を作るため、`scheduler` はビルドを省略して `laravel` の成果を共有する。
省略したサービス名は実行ログに 1 行で出る。

Python 系の 4 イメージ（`embedding`、`marker`、`mineru`、`paddle`）は pip と apt の取得を BuildKit の cache mount に残す。
2 回目以降のビルドはダウンロードをやり直さず、キャッシュから展開する。

`queue` は `laravel` が建てる `sail-8.4/app` をベースにし、Docker CLI とグループ所属だけを足す。
`laravel` を建て直すと `queue` も追随し、差分だけを建てる。
この依存は `additional_contexts` で解決するため `docker buildx` が必要である。
buildx が無い環境では `queue` を建てず、理由を表示して停止する。

### 並列ビルド

`.env` の `BUILD_JOBS` が同時に走らせるサービスビルドの本数を決める。
初期値は `1` で、従来どおり 1 本ずつ直列に建てる。
帯域とメモリに余裕がある環境では `2` から `4` に上げると総時間が縮む。
4 を超える値は 4 に丸め、理由を 1 行表示する。

`BUILD_JOBS` を 2 以上にすると、サービスごとの出力をファイルへ落として完了順に表示する。
1 本が失敗した場合も残りの完了を待ち、失敗したサービス名をまとめて表示して非ゼロで終了する。

CPU とメモリが足りない環境では、ビルダー側の `--oci-max-parallelism` も併用できる。
これはコンテナ実行の並列度だけを絞り、取得の同時実行は残る。

### キャッシュの扱い

`--no-cache`（`./bin/setup.sh -n`）は層のキャッシュだけでなく cache mount の中身も捨てる。
`-n` の直後のビルドは pip と apt の取得をやり直すため、通常より時間がかかる。
`-n` は最初からやり直すための指定であり、この挙動は意図したものである。

cache mount はビルダー `ledgerleap-shared-cache` の内部に置かれ、別のビルダーとは共有しない。
容量は `docker buildx du --builder ledgerleap-shared-cache` で確認できる。
刈り取るときは `docker buildx prune --builder ledgerleap-shared-cache` を実行する。

## セットアップ後の追加設定

### Git hooks（品質チェック）

セットアップスクリプト（`bin/setup.sh`）は自動的に git hooks を設定します
（`git config core.hooksPath githooks`）。commit 時に以下の品質チェックが実行されます：

- デバッグコードの検出（`dd()`、`dump()`、`console.log()` など）
- 未解決の TODO / FIXME マーカーの警告
- 機密情報の漏洩チェック（API キー、パスワードのハードコード）

これらのチェックは機械的であり、外部サービスや AI を利用しません。

## 環境別のセットアップ

### GPU 環境（NVIDIA）

GPU が利用可能な場合、セットアップスクリプトが自動検出して AI 処理（PaddleOCR）の設定を最適化します。手動設定は不要です。

Marker / MinerU の PDF→Markdown 変換も GPU 加速に対応しています。GPU 版 PyTorch をインストールするには `docker-compose.gpu.yml` を併用します:

```bash
# GPU 自動検出あり（通常はこれで十分）
./bin/setup.sh

# Marker + MinerU を GPU 対応でビルド・起動（既存の CPU イメージを上書き）
COMPOSE_PROFILES=pdf docker compose \
  -f docker-compose.yml -f docker-compose.gpu.yml \
  build --no-cache vlm-marker vlm-mineru
COMPOSE_PROFILES=pdf docker compose \
  -f docker-compose.yml -f docker-compose.gpu.yml \
  up -d vlm-marker vlm-mineru
```

GPU 検出の仕組み:

| レイヤー | 検出方法 | 詳細 |
|----------|----------|------|
| Dockerfile build arg | `TORCH_INDEX_URL` の値 | デフォルト=CPU index、GPU override 時は空文字 → pip が CUDA wheel を自動選択 |
| Runtime (unified_api.py) | `torch.cuda.is_available()` | `initialize_mineru()` / `process_with_marker()` 内で `TORCH_DEVICE` / `DEVICE_MODE` を動的設定 |

`docker-compose.gpu.yml` を併用しても ARM64 環境では CPU 版がインストールされるため、Apple Silicon への影響はありません。

### Apple Silicon（M1/M2/M3/M4）

Mac の場合、アーキテクチャが自動検出されます。VLM（Vision Language Model）を使用する場合は、セットアップ完了後に別ターミナルで以下を実行してください：

```bash
./scripts/start-vlm-mlx.sh
```

## 動作確認

セットアップ後、以下のコマンドでアプリケーションの状態を確認できます：

```bash
# コンテナの状態確認
./vendor/bin/sail ps

# データベース接続確認
./vendor/bin/sail artisan db:show

# テストの実行
./vendor/bin/sail test
```

## フロントエンドアセットの開発

`node_modules` はホストとコンテナで共用しません。
native binding（rolldown / tailwind-oxide / lightningcss）が OS ごとに違うため、
各環境で最初の 1 回だけ `npm ci` を行います。以後は `package-lock.json` 変更時のみ再実行です。

```bash
# ホスト側（推奨。HMR の応答が速い）
nvm use
npm ci
npm run dev

# コンテナ側（コンテナ内の PHP から解決される asset を確認したい場合）
./vendor/bin/sail npm ci
./vendor/bin/sail npm run dev
```

両方を同時起動するとポート 5173 が衝突するため、使う方だけ立ててください。
`@vite` は最後に起動した dev サーバを `public/hot` 経由で参照します。

## トラブルシューティング

### セットアップを最初からやり直す

```bash
# コンテナ・ボリューム・イメージをすべて削除
./vendor/bin/sail down --volumes --rmi all

# 再セットアップ
./bin/setup.sh
```

### Docker が起動しない

- macOS / Windows: Docker Desktop が起動していることを確認
- Linux: `sudo systemctl start docker` で Docker サービスを起動

### ポートが競合する

デフォルトではポート 80 を使用します。既存のサービスと競合する場合は `.env` の `APP_PORT` を変更してください：

```bash
APP_PORT=8080
```

変更後、コンテナを再起動します：

```bash
./vendor/bin/sail down && ./vendor/bin/sail up -d
```

### データベース接続エラー

```bash
# マイグレーションを再実行
./vendor/bin/sail artisan migrate:fresh
```

## 制約と注意点

- Windows 環境では WSL2 の使用を推奨します。WSL2 内にリポジトリをクローンし、WSL2 上で Docker を実行してください。詳細は下の「Windows / WSL2」を参照してください。
- Mroonga 全文検索エンジンを使用するため、MySQL のストレージエンジンとして Mroonga が有効である必要があります（セットアップスクリプトが自動設定します）。
- `.env.testing` はテスト実行時に必須です。自動生成されないため、`.env.testing.example` から手動でコピーしてください。

## Windows / WSL2

リポジトリは追跡対象に symlink を含みます。
WSL2 の Linux ファイルシステム側（`$HOME` 配下）へクローンしてください。
Windows 側ドライブ（`/mnt/c`）は symlink の作成に特権を要し、I/O も遅くなります。

`core.symlinks` が `false` のクローンは、symlink をすべて「リンク先のパスを中身に持つ通常ファイル」としてチェックアウトします。
この状態でもコマンドはエラーを返さず `git status` も clean のままなので、症状は「設定ファイルが読まれない」という形でしか現れません。
Git for Windows は symlink を作れない環境でこの設定を自分で書き込み、その設定はクローンが後から Linux ファイルシステムへ移っても残ります。

クローン時に明示しておくと防げます。

```bash
git clone -c core.symlinks=true <URL>
```

既存のクローンが壊れている場合は、実体ファイルを消してから再チェックアウトします。

```bash
git config core.symlinks true
git ls-files -s | grep '^120000' | cut -f2- > /tmp/syms.txt
xargs -a /tmp/syms.txt rm -f
xargs -a /tmp/syms.txt git checkout --
```

環境差の切り分けには `bin/diagnose-env.sh` を使います。
symlink の実測、改行コード、実行ビット、git 設定、マウント種別を 1 本のレポートにまとめます。
リポジトリと git 設定には書き込みません。

```bash
bash bin/diagnose-env.sh --out /tmp/env-wsl.txt
```

macOS 側でも同じものを生成して `diff` を取ると、環境差だけが残ります。

## エビデンス

- セットアップスクリプト: [`bin/setup.sh`](../../bin/setup.sh)
- 依存インストールスクリプト: [`bin/install_dependencies_and_migrate.sh`](../../bin/install_dependencies_and_migrate.sh)
- Git hooks（品質チェック）: [`githooks/pre-commit`](../../githooks/pre-commit)
- Docker Compose 設定: [`docker-compose.yml`](../../docker-compose.yml)
