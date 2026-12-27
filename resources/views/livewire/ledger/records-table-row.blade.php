<div class="contents">
    @if ($canView)
        @if (! empty($files))
            <x-ledger.attachment-list
                :files="$files"
                mode="{{ $mode }}"
                :column-id="$columnId"
                :tenant-id="$currentTenantId"
                :search="$highlightKeyword"
                :selected-file-id="$selectedFileId"
            />
        @else
            <x-ledger.empty-message tag="span" class="inline-flex w-full justify-center" />
        @endif
    @else
        <x-ledger.not-authorized-message />
    @endif
</div>
