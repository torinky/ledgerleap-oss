{{-- フォルダーの設定と作成の、右から重ねるシート（モック v13 の folder-sheet、幅 512px、高さ全体。狭い幅は全幅）。
     native の <dialog>（showModal）なので、あとから開いた面が一番上になる。作成のダイアログの上にも重なり、入力は失わない。
     囲い込み、背後の inert、閉じたあとの戻り先はブラウザが持つ。Esc は一番上の面だけを閉じる（R8b）。
     シートが自分で閉じるのは部品の tryClose（変更があれば破棄の確認）だけなので、native の cancel は止める。
     呼ぶ側の部品は showFolderSheet、folderSheetId、folderSheetParentId を持つ。同じ画面に 2 つ置くため、$dialogId で分ける。 --}}
<x-v2.sheet :id="$dialogId" open="$wire.showFolderSheet" close="$wire.showFolderSheet = false" persistent ignore-self
            box-class="overflow-hidden bg-base-100 sm:w-[32rem]" @cancel.prevent="" data-folder="sheet-dialog">
    @if ($showFolderSheet)
        <livewire:folder.v2.folder-form-v2 :modal="true" :folder-id="$folderSheetId" :parent-id="$folderSheetParentId"
                                           :key="$dialogId.'-'.($folderSheetId ?? 0).'-'.($folderSheetParentId ?? 0)" />
    @endif
</x-v2.sheet>
