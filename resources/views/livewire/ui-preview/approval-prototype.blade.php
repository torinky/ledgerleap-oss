{{-- G2-a R6（#630）の試作。文言は直書き（R7 で lang/ja へ移す。TODO(#630-R7)）。部位の名前（data-m）は R4 のモックと同じ。 --}}
@php
    // 識別は RecordDisplayName（識別番号の列、無ければ最初の文字の列、無ければ # の絵とレコード ID）。default_sort_value ではない（R6 の判断）。
    $ident = fn ($l) => app(\App\Services\Ledger\RecordDisplayName::class)->describe($l, $l->define->column_define->filter(fn ($c) => ($c->display_level ?? 1) <= 1), (string) $l->define->title);
@endphp

<div class="flex min-h-0 flex-1 flex-col">
@if ($fullId && $this->ledger)
    {{-- 全画面（URL を直接開いたときの形。決定 2）。 --}}
    <div class="flex min-h-0 flex-1 flex-col overflow-y-auto" data-m="詳細: 全画面">
        @include('livewire.ui-preview.partials.approval-prototype-body', ['ledger' => $this->ledger, 'full' => true])
    </div>
@else
    <main class="flex min-h-0 flex-1 flex-col overflow-y-auto p-4">
        <div class="mb-3 flex items-center gap-2" data-m="通知: 見出し">
            <x-mary-icon name="o-bell" class="size-5" /><h1 class="text-xl font-bold">通知とタスク</h1>
            <span class="badge badge-neutral badge-sm" data-m="通知: 件数">{{ $this->tasks->count() }}</span>
            <button type="button" class="btn btn-soft btn-sm ll-tap-secondary ml-2" wire:click="sortToggle" data-m="通知: 滞留時間で並べる"><x-mary-icon :name="$sort === 'asc' ? 'o-arrow-up' : 'o-arrow-down'" class="size-4" />滞留時間</button>
        </div>
        <div class="overflow-x-auto" data-m="通知: 未処理タスク">
            <table class="table table-fixed">
                <thead><tr><th class="w-40">識別</th><th>台帳名</th><th class="w-28">状態</th><th class="w-32">申請者</th><th class="w-56 text-right">操作</th></tr></thead>
                <tbody>
                @for ($i = 0; $i < $scale; $i++)
                    @foreach ($this->tasks as $t)
                        <tr wire:key="t-{{ $i }}-{{ $t->id }}" data-ll-record-id="{{ $t->id }}" data-ll-record-version="{{ $t->version }}">
                            <td class="truncate text-xs font-semibold" data-m="通知: タスクのレコード名"><x-ledger-v2.record-name :name="$ident($t)" mode="id" /></td>
                            <td class="truncate" title="{{ $t->define?->title }}">{{ $t->define?->title }}</td>
                            <td><span class="badge badge-sm gap-1 {{ $t->status->colorClass() }}" data-m="通知: 状態の札"><x-mary-icon :name="$t->status->heroicon()" class="size-3" />{{ $t->status->label() }}</span></td>
                            <td class="truncate">{{ $t->creator?->name }}</td>
                            <td>
                                <div class="flex justify-end gap-1">
                                    <button type="button" class="btn btn-sm btn-success ll-tap-secondary" wire:click="approveTask({{ $t->id }})" data-m="通知: 行の承認申請"><x-mary-icon name="o-check-badge" class="size-4" />{{ $t->status->value === 'pending_approval' ? '承認' : '承認申請' }}</button>
                                    <button type="button" class="btn btn-sm btn-soft ll-tap-secondary" @click="$dispatch('ll-open-reader', { ledgerId: {{ $t->id }}, columnId: null })" data-m="通知: 行の詳細"><x-mary-icon name="o-eye" class="size-4" />詳細</button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                @endfor
                </tbody>
            </table>
            @if ($this->tasks->isEmpty())
                <p class="p-6 text-center text-base-content/60">未処理のタスクはありません</p>
            @endif
        </div>
    </main>

    {{-- 読むドロワーは、一覧の部品（x-ledger-v2.read-pane）をそのまま使う。行の data-ll-record-id と ll-open-reader で開く。 --}}
    <x-ledger-v2.read-pane :tenant="$this->tenantId" :actions="true" />
    <livewire:ledger.v2.workflow-action-host />
@endif
</div>
