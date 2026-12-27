<?php

namespace App\Support\Translation;

use Fidum\LaravelTranslationLinter\Contracts\Filters\Filter;
use Fidum\LaravelTranslationLinter\Data\ResultObject;

/**
 * 変数を連結したキーを `translation:missing` の指摘から外す。
 *
 * 検査は Blade と PHP を正規表現で読むため、`__('ledger.a.'.$b)` を `ledger.a.'.$b` という 1 つのキーと取り違える。
 * 引用符か `$` を含む文字列は、実在するキーになり得ない。
 * 外したキーに訳があるかは、この検査では分からない。
 */
class IgnoreDynamicKeysFilter implements Filter
{
    public function shouldReport(ResultObject $object): bool
    {
        return strpbrk($object->namespaceHintedKey, '\'"$') === false;
    }
}
