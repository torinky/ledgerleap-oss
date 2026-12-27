<?php

namespace App\Livewire\Traits;

use App\Services\ConfidentialityLevelService;
use App\Services\ConfidentialityLoweringService;
use Livewire\Attributes\Locked;

/**
 * 秘密区分を下げる保存の前に、確認のダイアログを挟む（#562、Q9）。
 *
 * 確認はガードレールであって認可ではない。確認を経ずに保存の操作が呼ばれても、
 * 下げた保存には必ず注意の行を残す（ConfidentialityLoweringService::record）。
 * 使う側は confirmedConfidentialityLoweringSave() で保存の操作を呼び直す。
 */
trait ConfirmsConfidentialityLowering
{
    public bool $confirmingConfidentialityLowering = false;

    /** ダイアログに出す前と後の区分の表示名 */
    #[Locked]
    public array $confidentialityLoweringSummary = [];

    /** 同じ往復の中で確認を経たか。往復をまたいで持ち越さない */
    protected bool $confidentialityLoweringConfirmed = false;

    /** 確認を経たあとに、保存の操作を呼び直す */
    abstract protected function confirmedConfidentialityLoweringSave(): void;

    /**
     * 下げる保存で、まだ確認を経ていなければダイアログを開いて true を返す
     *
     * @param  bool  $cascades  配下のフォルダと定義も継承で下がる（既存のフォルダの保存）
     */
    protected function opensConfidentialityLoweringDialog(array $before, array $after, bool $cascades = false): bool
    {
        if (! ConfidentialityLoweringService::isLowering($before, $after) || $this->confidentialityLoweringConfirmed) {
            return false;
        }

        $this->confidentialityLoweringSummary = [
            'before' => ConfidentialityLevelService::label($before['level']),
            'after' => ConfidentialityLevelService::label($after['level']),
            'cascades' => $cascades,
        ];
        $this->confirmingConfidentialityLowering = true;

        return true;
    }

    public function confirmConfidentialityLowering(): void
    {
        $this->confirmingConfidentialityLowering = false;
        $this->confidentialityLoweringConfirmed = true;
        $this->confirmedConfidentialityLoweringSave();
    }
}
