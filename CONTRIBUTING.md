# LedgerLeap への貢献

不具合の報告、文書の直し、機能の提案、プルリクエストを歓迎します。
Issue とプルリクエストは日本語でも英語でも構いません。

*Issues and pull requests are welcome in Japanese or English.*

参加する人は [行動規範](CODE_OF_CONDUCT.md) を守ってください。

## 報告と相談

- **不具合と提案**: [Issues](https://github.com/torinky/LedgerLeap-oss/issues) のテンプレートから作成します。
- **脆弱性**: 公開の Issue には書かず、[SECURITY.md](SECURITY.md) の手順で知らせてください。
- **使い方の質問**: [SUPPORT.md](SUPPORT.md) を見てください。

大きな変更は、作り始める前に Issue で相談してください。
方針が合わないまま作業が進むのを防げます。

## 開発環境

Docker が必要です。
リポジトリをフォークしてから、次を実行します。

```bash
git clone https://github.com/<your-account>/LedgerLeap-oss.git
cd LedgerLeap-oss
./bin/setup.sh
```

必要な道具の版や環境ごとの注意は、[開発環境のセットアップ](docs/development/environment-setup.md) にあります。

## 変更からプルリクエストまで

1. `main` から作業用のブランチを作ります。
2. 変更に合わせてテストを足すか直します。
3. コードを整形し、関係するテストを実行します。

   ```bash
   ./vendor/bin/sail pint
   ./vendor/bin/sail test tests/Feature/Example/ExampleTest.php
   ```

4. 画面や動作が変わるときは、`docs/` の説明も直します。
5. `main` に向けてプルリクエストを作ります。

テストは必ず Sail の中で実行してください。
手元の PHP で直接実行すると、開発用のデータベースを消すおそれがあります。
書き方は [テストの手引き](docs/development/testing/README.md)、コードの書き方は [コーディング規約](docs/development/coding_standards.md) にあります。

コミットメッセージは [Conventional Commits](https://www.conventionalcommits.org/ja/v1.0.0/) の形にします。

```text
fix(search): タグを 2 つ選んだときに結果が空になるのを直す
```

## 取り込みの流れ

このリポジトリの `main` は、開発元のリポジトリから書き出した内容で更新します。
プルリクエストの変更は、メンテナーが開発元に取り込み、次の書き出しで `main` に反映します。
そのため、マージではなくクローズで終わることがあります。
取り込んだときは、その旨をプルリクエストに書きます。

## ライセンス

送られた変更は、このプロジェクトと同じ [MIT ライセンス](LICENSE) で公開します。
