{{-- API キーの設定の手順（#666）。プロフィールの「API キー」の節と、発行の直後のダイアログから 1 回で着く。
     スペースの外のルート。入れるスペースの無い人も開ける。キーの値はここに出さない。 --}}
@php
    $t = fn (string $key) => __('api_key.guide.'.$key);
    $code = 'mt-2 overflow-x-auto rounded-box bg-base-200 p-3 font-mono text-xs leading-relaxed';
    $url = fn (array $space) => url('/'.$space['id'].'/mcp/ledgerleap');
@endphp
<x-v2.page :title="$t('title')">
    <main class="min-h-0 flex-1 overflow-y-auto px-3 pb-8 sm:px-6" data-m="手順: 画面" x-data="llApiKeyCopy">
        <div class="mx-auto w-full max-w-3xl space-y-4 text-sm">
            <div>
                <a href="{{ route('profile.edit') }}#api" class="link ll-hit-link mt-5 inline-flex items-center gap-1" data-m="手順: 戻る"><x-mary-icon name="o-arrow-left" class="h-4 w-4 shrink-0" />{{ $t('back') }}</a>
                <h1 class="mt-3 flex items-center gap-2 text-xl font-semibold"><x-mary-icon name="o-key" class="h-5 w-5 shrink-0" />{{ $t('title') }}</h1>
                <p class="mt-1 text-base-content/70">{{ $t('lead') }}</p>
            </div>
            <x-v2.section kind="prepare" :title="$t('before')">
                <ul class="list-disc space-y-1 pl-5">@foreach ($t('before_items') as $item)<li>{{ $item }}</li>@endforeach</ul>
            </x-v2.section>
            <x-v2.section kind="connect" :title="$t('which')">
                <p>{{ $t('which_text') }}</p>
            </x-v2.section>
            <x-v2.section kind="spaces" :title="$t('spaces')" data-m="手順: スペースの ID と接続先">
                <p class="mb-3">{{ $t('spaces_text') }}</p>
                @if ($spaces->isEmpty())
                    <p class="text-base-content/70">{{ $t('spaces_empty') }}</p>
                @else
                    <ul class="space-y-2">
                        @foreach ($spaces as $space)
                            <li class="rounded-box border border-base-300 px-3 py-2">
                                <b class="break-words">{{ $space['name'] }}</b>
                                @foreach (['copy_id' => [__('api_key.issued.space_id'), $space['id']], 'copy_url' => [$t('url'), $url($space)]] as $label => [$heading, $value])
                                    <div class="mt-1 flex items-center gap-2">
                                        <div class="min-w-0 grow"><div class="text-xs text-base-content/70">{{ $heading }}</div><code class="break-all font-mono">{{ $value }}</code></div>
                                        <button type="button" class="btn btn-soft btn-sm ll-tap-secondary shrink-0" @click="copy(@js($value))" :class="done === @js($value) && 'btn-success'" aria-label="{{ __('api_key.guide.'.$label, ['name' => $space['name']]) }}">
                                            <x-mary-icon name="o-clipboard-document" class="h-4 w-4 shrink-0" /><span x-text="done === @js($value) ? @js(__('api_key.issued.copied')) : @js(__('api_key.issued.copy'))">{{ __('api_key.issued.copy') }}</span>
                                        </button>
                                    </div>
                                @endforeach
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-v2.section>
            <x-v2.section kind="connect-http" :title="$t('http')" data-m="手順: HTTP">
                <ol class="list-decimal space-y-1 pl-5">@foreach ($t('http_steps') as $item)<li>{{ $item }}</li>@endforeach</ol>
                <pre class="{{ $code }}">Authorization: Bearer {{ __('api_key.issued.this_key') }}</pre>
                <p class="mt-2">{{ $t('http_rest') }}</p>
            </x-v2.section>
            <x-v2.section kind="connect-stdio" :title="$t('stdio')" data-m="手順: stdio">
                <ol class="list-decimal space-y-1 pl-5">@foreach ($t('stdio_steps') as $item)<li>{{ $item }}</li>@endforeach</ol>
                <pre class="{{ $code }}">MCP_AUTH_TOKEN={{ __('api_key.issued.this_key') }}
MCP_TENANT=&lt;{{ __('api_key.issued.space_id') }}&gt;</pre>
            </x-v2.section>
            @foreach (['safety' => 'safety', 'stop' => 'stop', 'check' => 'trouble'] as $part => $kind)
                <x-v2.section :kind="$kind" :title="$t($part)">
                    <ul class="list-disc space-y-1 pl-5">@foreach ($t($part.'_items') as $item)<li>{{ $item }}</li>@endforeach</ul>
                </x-v2.section>
            @endforeach
        </div>
    </main>
</x-v2.page>
