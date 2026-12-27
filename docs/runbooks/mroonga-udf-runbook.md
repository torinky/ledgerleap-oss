# Mroonga の UDF を登録する手順

**最終更新:** 2026-11-08

---

## 概要

意味検索のベクトル検索は `mroonga_command('status')` で Groonga の状態を読む。

この関数は Mroonga が提供する UDF で、MySQL のサーバーに登録されていなければ呼べない。

登録の無い環境では SQL が `1305 FUNCTION … does not exist` で失敗する。

アプリはこの失敗を握りつぶして空の結果を返すため、検索は 0 件になるが画面にはエラーが出ない。

2026-10-26 に用意した `groonga/mroonga:mysql-8.4-latest` のイメージでは、登録が無かった。

## 見分け方

`rag:chunk-status` の先頭に、ベクトル検索が使えるかが出る。

```bash
./vendor/bin/sail artisan rag:chunk-status
```

使えるときは `Vector search: ready (mroonga_command is registered).`、使えないときは `Vector search: unavailable.` と直し方が出る。

SQL で直接確かめるなら、次を実行する。

```bash
./vendor/bin/sail exec mysql mysql -u root -e "SELECT mroonga_command('status');"
```

登録済みなら JSON が返る。未登録なら `ERROR 1305 (42000): FUNCTION ... does not exist` になる。

登録されている関数の一覧は `SELECT name FROM mysql.func;` で見られる。

## 登録

```bash
./vendor/bin/sail exec mysql mysql -u root -e "CREATE FUNCTION mroonga_command RETURNS STRING SONAME 'ha_mroonga.so';"
```

関数は MySQL のサーバー全体に効くため、登録は 1 回で足りる。

登録はサーバーを再起動しても残る。

イメージを差し替えても、データの置き場を作り直さない限り残る。

## 新しい環境

`docker/mysql/init/02-mroonga-udf.sql` が初期化のときに同じ登録を流す。

初期化のスクリプトは空のデータの置き場でしか走らない。既にあるデータの置き場には上のコマンドを手で流す。

CI では `.github/actions/laravel-test-setup/action.yml` が権限を与えた直後に登録している。

## 確認

`rag:chunk-status` が `Vector search: ready` を出す。

意味検索の試験が通る。

```bash
./vendor/bin/sail test tests/Feature/RagSearchServiceTest.php tests/Feature/Mcp/SearchLedgersToolSemanticSearchTest.php
```
