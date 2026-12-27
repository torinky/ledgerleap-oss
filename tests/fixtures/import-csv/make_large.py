"""取り込みの手動テスト用に、大きなダミー CSV（04 から 06）をこのフォルダーに作る。

使い方: python3 tests/fixtures/import-csv/make_large.py
作ったファイルは .gitignore で外してある。
"""
import csv
import io
from pathlib import Path

OUT = Path(__file__).resolve().parent

HEAD = ["点検番号", "点検日", "設備名", "点検区分", "点検項目", "所見・特記事項",
        "[[[id]]]", "[[[ledger_define_id]]]", "[[[updated_at]]]", "[[[modifier_id]]]",
        "[[[created_at]]]", "[[[creator_id]]]"]
ITEMS = '["外観異常なし","動作正常"]'


def write(name, rows):
    buf = io.StringIO()
    w = csv.writer(buf, quoting=csv.QUOTE_ALL, lineterminator="\r\n")
    w.writerow(HEAD)
    w.writerows(rows)
    path = OUT / name
    path.write_text(buf.getvalue(), encoding="utf-8")
    print(f"{name}\t{path.stat().st_size:,} bytes")


def new(n):
    return [f"NEW-{n:06d}", "2026-11-20", f"ダミー設備{n}", "月次点検", ITEMS, "ダミーの取り込み",
            "", "3", "", "", "", ""]


write("04_新規のみ_6000行.csv", (new(i) for i in range(1, 6001)))
write("05_新規のみ_50000行_実行しない.csv", (new(i) for i in range(1, 50001)))
# 12MB の上限より先に行数の上限で断られるように、1 行を短くする。
write("06_10万行超_断られる.csv", ([f"X{i}"] + [""] * 11 for i in range(1, 100002)))
