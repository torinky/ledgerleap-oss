<?php

namespace App\Livewire\Traits;

use App\Services\ConfidentialityLevelService;

/**
 * 公開範囲の選択欄で、候補に無い名前（取引先など）を入力して追加する（P7）。
 *
 * 選択欄（x-mary-choices-offline）は候補の中からしか選べないので、検索欄の Enter で呼ぶ。
 * 選択欄は候補の並びを初期化のときに Alpine へ焼き込み、再描画で読み直さないので、返した候補を JS が並びに加える。
 * 組織とロールの名前と一致すれば、その候補を選ぶ。公開範囲は印であり、権限の判定に使わない。
 * 使う側は public array $confidentialityScopes を持つ。保存は ConfidentialityLevelService::parseScopeChoices() が整える。
 */
trait AddsConfidentialityScopeText
{
    /**
     * @return array{id: string, name: string}|null 選んだ候補（選択欄の JS が候補の並びに加える）。空なら null
     */
    public function addScopeText(string $text): ?array
    {
        $choice = ConfidentialityLevelService::scopeChoiceForText($text);
        if ($choice === null) {
            return null;
        }

        if (! in_array($choice, $this->confidentialityScopes, true)) {
            $this->confidentialityScopes[] = $choice;
        }

        $option = collect(ConfidentialityLevelService::scopeOptionsWith([$choice]))->firstWhere('id', $choice);

        return $option ? ['id' => (string) $option['id'], 'name' => (string) $option['name']] : null;
    }
}
