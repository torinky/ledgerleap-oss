{{-- 添付待ち（取り込みで準備中、見つからない、重複）。モック v1.4 の「取り込みの添付待ち」。
     FilePond と一覧は wire:ignore の中にあるので、サーバが描くこの枠は、その外（直下）に置く。
     取り下げの確認は、この枠の中のダイアログ（活動記録に残ることを先に伝える。#548）。
     受け取る変数: $cid、$pendingAttachments。 --}}
@if (! empty($pendingAttachments))
    @php $firstImportId = $pendingAttachments[0]['ledger_import_id'] ?? null; @endphp
    <div class="mt-2 grid gap-1.5 rounded-box border border-info p-2 text-sm" wire:key="pending-attachments-{{ $cid }}" data-ll-pending="{{ $cid }}">
        <div class="flex items-center gap-1 font-bold">
            <x-mary-icon name="o-clock" class="h-4 w-4 shrink-0" />
            {{ __('ledger.pending_attachment.section_title', ['count' => count($pendingAttachments)]) }}
        </div>
        <p class="text-xs opacity-80">{{ __('ledger.pending_attachment.section_description', ['import_id' => $firstImportId]) }}</p>
        @foreach ($pendingAttachments as $pending)
            @php
                $isWarning = in_array($pending['status'] ?? 'pending', ['missing', 'duplicate'], true);
                $statusLabel = match ($pending['status'] ?? 'pending') {
                    'missing' => __('ledger.pending_attachment.status_missing'),
                    'duplicate' => __('ledger.pending_attachment.status_duplicate'),
                    default => __('ledger.pending_attachment.status_pending'),
                };
                $cancelLabel = __('ledger.pending_attachment.cancel_named', ['filename' => $pending['filename']]);
            @endphp
            <div class="flex flex-wrap items-center gap-x-2 gap-y-1" wire:key="pending-attachment-{{ $pending['id'] }}">
                <span class="badge badge-sm shrink-0 gap-1 whitespace-nowrap {{ $isWarning ? 'badge-warning badge-soft' : 'badge-ghost' }}">
                    <x-mary-icon :name="$isWarning ? 'o-exclamation-triangle' : 'o-clock'" class="h-3.5 w-3.5" />{{ $statusLabel }}
                </span>
                {{-- 狭い幅では、名前を 2 段目の全幅に回す。バッジとボタンの間に挟むと、名前が 1 字ずつ縦に折り返される。 --}}
                <span class="order-last min-w-0 basis-full break-all @[600px]:order-none @[600px]:basis-0 @[600px]:flex-1" title="{{ $pending['filename'] }}">{{ $pending['filename'] }}</span>
                <div class="contents" x-data="{ cancelOpen: false }">
                    <button type="button" class="btn btn-outline btn-xs shrink-0 gap-1 whitespace-nowrap ll-tap-secondary" title="{{ $cancelLabel }}" aria-label="{{ $cancelLabel }}"
                            @click="cancelOpen = true" data-ll-pending-cancel>
                        <x-mary-icon name="o-x-circle" class="h-4 w-4" />{{ __('ledger.pending_attachment.cancel') }}
                    </button>
                    {{-- 取り下げの確認。活動記録に残ることを先に伝える（モック #cancel-pending-modal）。 --}}
                    <x-v2.confirm id="ll-pending-cancel-{{ (int) $pending['id'] }}" open="cancelOpen" close="cancelOpen = false" title="{{ __('ledger.pending_attachment.cancel_confirm_title', ['filename' => $pending['filename']]) }}" data-ll-pending-cancel-modal>
                        <p class="text-sm">{{ __('ledger.pending_attachment.cancel_confirm_body') }}</p>
                        <x-slot:actions>
                            <button type="button" class="btn btn-outline ll-tap-secondary gap-1" @click="cancelOpen = false" autofocus>
                                <x-mary-icon name="o-x-mark" class="h-4 w-4" />{{ __('ledger.pending_attachment.cancel_keep') }}
                            </button>
                            <button type="button" class="btn btn-error ll-tap-secondary gap-1" @click="cancelOpen = false; $wire.cancelPendingAttachment({{ (int) $pending['id'] }})" data-ll-pending-cancel-apply>
                                <x-mary-icon name="o-x-circle" class="h-4 w-4" />{{ __('ledger.pending_attachment.cancel') }}
                            </button>
                        </x-slot:actions>
                    </x-v2.confirm>
                </div>
            </div>
        @endforeach
    </div>
@endif
