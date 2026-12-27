<?php

namespace App\Enums;

/**
 * タグを付けたのが利用者かシステムかを表す（IMP-06c、設計書 §4.4）。
 *
 * システムが付けるのは台帳定義の分類で、転送先の索引を分けるキーになる。
 * そのため 1 定義に 1 つまでとし、利用者のタグ編集からは消せない。
 */
enum TagSource: string
{
    case User = 'user';
    case System = 'system';
}
