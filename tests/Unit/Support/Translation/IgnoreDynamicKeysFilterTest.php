<?php

use App\Support\Translation\IgnoreDynamicKeysFilter;
use Fidum\LaravelTranslationLinter\Data\ResultObject;
use Symfony\Component\Finder\SplFileInfo;

it('reports only keys that could exist in a language file', function (string $key, bool $reported) {
    $result = new ResultObject(new SplFileInfo(__FILE__, '', ''), $key, 'ja', null, $key);

    expect((new IgnoreDynamicKeysFilter)->shouldReport($result))->toBe($reported);
})->with([
    'static key' => ['ledger.workflow.claim', true],
    'interpolated' => ['ledger.workflow.claim_lead_{$role}', false],
    'concatenated' => ["ledger.v2_related.section.'.\$kind.'_note", false],
]);
