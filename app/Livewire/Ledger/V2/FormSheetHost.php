<?php

namespace App\Livewire\Ledger\V2;

use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Policies\LedgerDefinePolicy;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Mary\Traits\Toast;

/**
 * 台帳フォーム再設計 F3（#524）のサイドシートの入れ物。新一覧（IndexManager）の上に、新フォームを重ねて開く（計画 §6.2）。置く条件は ledger_v2 のフラグだけ（#530 F8）。
 *
 * URL の ?sheet=edit:123 か ?sheet=create:45 でシートを開く。開くと履歴に 1 段積み、ブラウザの戻るで閉じる。
 * URL は誰でも書けるので、開く前に、記録が一覧と同じテナントにあること、利用者がそのテナントに属すること、
 * 編集か作成の権限があることを確かめる。開けない値は、シートを開かずに通知する（一覧ごと 403 にしない）。
 * シートの中の部品の mount も、同じ判定を独立に行う（openSheet は /livewire/update から呼ばれ、
 * テナントの中間処理を通らないため。#352）。
 * フォームの JS（FilePond、EasyMDE）は、シートを開くときに読み込む（遅延読み込み、F3 の §8.3）。
 */
class FormSheetHost extends Component
{
    use Toast;

    /** 開いているシート。`edit:{ledgerId}` か `create:{ledgerDefineId}`。 */
    #[Url(as: 'sheet', history: true)]
    public ?string $sheet = null;

    /** 一覧のテナント。ページを開いたときの経路（InitializeTenancyByPath）から決め、以後は書き換えさせない。 */
    #[Locked]
    public ?string $tenantId = null;

    /** mount の時点でシートが開いていたか。開いていればフォームの JS を最初から読む。 */
    #[Locked]
    public bool $openedOnLoad = false;

    /** 作成フォームの置き直しの回数。保存して続けて作成で上げ、コンポーネントの key を変えて空のフォームにする（#530 F8 S6）。 */
    #[Locked]
    public int $formEpoch = 0;

    public function mount(): void
    {
        $this->tenantId = tenant()?->getTenantKey();
        $requested = $this->sheet;
        $this->sheet = $this->resolve($requested) ? $requested : null;
        $this->openedOnLoad = $this->sheet !== null;

        // URL に書かれたシートが開けないときも、openSheet と同じ通知を出す（URL の ?sheet= は null で消える）。
        if ($requested !== null && $this->sheet === null) {
            $this->error(__('ledger.form_v2.sheet_unavailable'));
        }
    }

    public function openSheet(string $spec): void
    {
        if ($this->resolve($spec) === null) {
            $this->sheet = null;
            $this->error(__('ledger.form_v2.sheet_unavailable'));

            return;
        }
        $this->sheet = $spec;
    }

    /** シートの中の「保存して続けて作成」。シートは開いたまま、同じ台帳定義の空の作成フォームに置き直す。 */
    #[On('ll-form-sheet-reopen')]
    public function reopenCreate(): void
    {
        if (str_starts_with((string) $this->sheet, 'create:')) {
            $this->formEpoch++;
        }
    }

    public function closeSheet(): void
    {
        $this->sheet = null;
    }

    /**
     * シートの値を読み、開いてよければ対象を返す。
     *
     * @return array{mode: string, id: int, define_id: int}|null
     */
    protected function resolve(?string $spec): ?array
    {
        if ($spec === null || $this->tenantId === null || ! preg_match('/\A(edit|create):(\d+)\z/', $spec, $m)) {
            return null;
        }
        $target = ['mode' => $m[1], 'id' => (int) $m[2]];
        $user = auth()->user();
        if ($user === null) {
            return null;
        }
        $hasTenantAccess = app(TenantAccessService::class)->getAccessibleTenants($user)
            ->contains(fn ($tenant): bool => $tenant->getTenantKey() === $this->tenantId);
        if (! $hasTenantAccess) {
            return null;
        }

        if ($target['mode'] === 'edit') {
            $ledger = Ledger::withoutTenancy()->where('ledgers.id', $target['id'])->first();

            // define_id は幅の保存キー（台帳定義ごと）にだけ使う。サーバの判定には使わない。
            return $ledger && $ledger->tenant_id === $this->tenantId && $user->can('update', $ledger) ? $target + ['define_id' => (int) $ledger->ledger_define_id] : null;
        }

        $define = LedgerDefine::withoutTenancy()->find($target['id']);

        return $define && $define->tenant_id === $this->tenantId
            && app(UserService::class)->hasPermission($user, 'create_ledgers')
            && app(LedgerDefinePolicy::class)->ledgerCreate($user, $define) ? $target + ['define_id' => (int) $define->id] : null;
    }

    public function render(): View
    {
        return view('livewire.ledger.v2.form-sheet-host', [
            'target' => $this->resolve($this->sheet),
        ]);
    }
}
