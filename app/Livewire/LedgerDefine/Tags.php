<?php

namespace App\Livewire\LedgerDefine;

use App\Livewire\BaseLivewireComponent;
use App\Livewire\Traits\InitializesTenantContext;
use App\Models\Tag;
use Illuminate\Support\Facades\Auth;

class Tags extends BaseLivewireComponent
{
    use InitializesTenantContext;

    public $ledgerDefineId;

    public $tags = [];

    public $newTag = '';

    /**
     * 検索範囲に当たったタグ名を強調するためのトークン（Issue #419 後続）。
     *
     * `#[Reactive]` は付けない。付けると画面上のすべての Tags が親の commit ごとに
     * 同一リクエストへ同乗し、検索と無関係な往復でも費用がかかる。更新は呼び出し側の
     * `wire:key` に署名を混ぜて再マウントさせることで行う（計画 §2.3）。
     *
     * @var array<int, string>
     */
    public array $scopeTokens = [];

    public bool $scopePartialMatch = false;

    public function mount($ledgerDefineId, $tags = null, array $scopeTokens = [], bool $scopePartialMatch = false)
    {
        $this->ledgerDefineId = $ledgerDefineId;
        // 親から渡された場合はそれを使用、なければクエリ実行
        // 分類（システムが付けたタグ）は利用者のタグ編集に出さない。見せ方は画面のチケットで決める（IMP-06c）。
        $this->tags = ($tags ?? Tag::where('ledger_define_id', $this->ledgerDefineId)->get())
            ->reject(fn (Tag $tag) => $tag->isSystemSourced())
            ->values();
        $this->scopeTokens = array_values(array_filter($scopeTokens, 'is_string'));
        $this->scopePartialMatch = $scopePartialMatch;
    }

    public function addTag()
    {
        if ($this->newTag !== '') {
            $tagText = mb_convert_kana($this->newTag, 'askV', 'UTF-8');

            $tag = Tag::create([
                'folder_id' => 0,
                'ledger_define_id' => $this->ledgerDefineId,
                'name' => $tagText,
                'creator_id' => Auth::user()->id,
                'modifier_id' => Auth::user()->id,
            ]);
            $this->tags = Tag::where('ledger_define_id', $this->ledgerDefineId)->userSourced()->get();
            $this->newTag = '';
        }
    }

    public function removeTag($tagId)
    {
        // この定義の、利用者が付けたタグだけを消せる。分類と他の定義のタグは ID を渡されても消さない。
        Tag::query()
            ->userSourced()
            ->where('ledger_define_id', $this->ledgerDefineId)
            ->find($tagId)
            ?->delete();
        $this->tags = $this->tags->filter(function ($item) use ($tagId) {
            return $item->id != $tagId;
        });
    }

    public function render()
    {
        return view('livewire.ledger-define.tag');
    }
}
