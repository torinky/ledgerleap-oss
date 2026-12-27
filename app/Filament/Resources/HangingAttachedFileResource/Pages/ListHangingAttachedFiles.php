<?php

namespace App\Filament\Resources\HangingAttachedFileResource\Pages;

use App\Filament\Resources\HangingAttachedFileResource;
use App\Models\AttachedFile;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Contracts\View\View;

class ListHangingAttachedFiles extends ListRecords
{
    protected static string $resource = HangingAttachedFileResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return HangingAttachedFileResource::tabs();
    }

    /**
     * 一覧の下にファイルインペクター（ドロワー）を埋め込む。
     *
     * 台帳詳細ページへ遷移せず、一覧から直接ファイル検査を開くために置く。
     * ファイル名のクリックは TextColumn::action() が dispatch する
     * `open-file-inspector` イベントをここで受け取る。
     */
    public function getFooter(): ?View
    {
        return view('filament.resources.hanging-attached-files.pages.list-hanging-attached-files-footer');
    }

    public function openInspector(int $id): void
    {
        // 一覧で見えるのはアクセス可能テナントのファイルだけ。
        // ドロワー経由の任意 id 指定によるテナント横断読み出しをここで遮断する。
        $file = AttachedFile::query()->find($id);
        if (! $file || ! in_array((string) $file->tenant_id, HangingAttachedFileResource::accessibleTenantIds(), true)) {
            return;
        }

        $this->dispatch('open-file-inspector', id: $id);
    }
}
