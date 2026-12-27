<?php

namespace App\Support;

/**
 * 入力画面のプレビュー（#542 X8）で、編集の画面からプレビューへ未保存の定義を渡す、ブラウザ側の鍵の名前。
 * BroadcastChannel の名前とローカルの領域の鍵に同じ文字列を使う。テナント、利用者、定義で分けるので、
 * 同じ端末を使う別の利用者や別のテナントの未保存の定義は届かない。
 */
class DefinePreviewChannel
{
    public static function key(string|int|null $tenantId, string|int|null $userId, int $defineId): string
    {
        return 'll-define-preview:'.rawurlencode((string) $tenantId).':'.rawurlencode((string) $userId).':'.$defineId;
    }
}
