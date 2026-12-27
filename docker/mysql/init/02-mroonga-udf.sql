-- mroonga_command は Mroonga の UDF で、イメージによっては自動登録されない。
-- 2026-10 以降の groonga/mroonga:mysql-8.4-latest では mysql.func に入っておらず、
-- RAG のベクトル検索（App\Services\RagSearchService）が黙って空を返す。
-- 登録はサーバー全体に効くので、データベースを問わず 1 回で足りる。
CREATE FUNCTION IF NOT EXISTS mroonga_command RETURNS STRING SONAME 'ha_mroonga.so';
