@props(['title', 'count', 'kind', 'note' => null])
{{-- v2 部品: task-heading。タスクの種類の見出し。0 件も数で示し、その下に 1 行で言う（大きな空の箱を置かない）。
     アイコンは種類（kind）から App\Support\SectionIcon の辞書で決める。 --}}
<div data-ll-focus-dim>
    <h2 class="flex items-center gap-1.5 text-base font-bold sm:text-lg">
        <x-mary-icon :name="\App\Support\SectionIcon::of($kind)" class="h-5 w-5 flex-none" />
        <span>{{ $title }}</span>
        <x-v2.count :value="$count" show-zero icon="o-document-text" :label="__('ledger.workflow.tasks_count', ['count' => number_format($count)])" />
    </h2>
    @if ($note)<p class="mt-0.5 text-sm opacity-70">{{ $note }}</p>@endif
</div>
