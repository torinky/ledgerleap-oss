{{-- v2 部品: person（#658、承認したモックの人の行 `.ll-person`）。1 人 = 1 行。
     頭文字の丸、名前（1 行目）、副の文とメールの文字（2 行目）、末尾にメールのボタン。
     表示の設定: 行の高さと丸の大きさは `--ll-row-h` から決める。5 段で寸法が変わる。色は daisyUI の意味色で、明暗に追従する。
     メールのボタンは、`mailHref` を渡すか、`about`（`App\Support\ContactMail` の引数）を渡すと出る。どちらも無ければ出さない。 --}}
@props([
    // 名前（必須）。
    'name',
    // メールアドレス。無ければ 2 行目に出さず、ボタンも出さない。
    'email' => null,
    // 2 行目の副の文（役目、所属とロール、日付の順）。配列なら「、」でつなぐ。
    'sub' => null,
    // メールのボタンの href（`mailto:`）。渡さず about を渡すと組み立てる。
    'mailHref' => null,
    // 問い合わせの対象。`ContactMail::href()` の第 3 引数。
    'about' => null,
    // メールの URL に使うテナントの ID。無ければ今のテナント（`tenant()`）。
    'tenantId' => null,
])
@php
    $subText = is_array($sub) ? implode('、', array_filter($sub, fn ($part) => $part !== null && $part !== '')) : (string) $sub;
    $initial = mb_strtoupper(mb_substr(preg_replace('/\s+/u', '', (string) $name), 0, 1));
    $href = $mailHref ?? (($email && $about) ? \App\Support\ContactMail::href($email, $name, $about, $tenantId) : null);
@endphp
<div {{ $attributes->class(['ll-person']) }} data-ll-person>
    <span class="ll-person__av" aria-hidden="true">{{ $initial }}</span>
    <span class="ll-person__main">
        <span class="ll-person__name">{{ $name }}</span>
        @if ($subText !== '' || $email)
            <span class="ll-person__sub">
                @if ($subText !== '')<span>{{ $subText }}</span>@endif
                @if ($email)<span class="ll-person__mail">{{ $email }}</span>@endif
            </span>
        @endif
    </span>
    <span class="ll-person__act">
        {{ $slot }}
        @if ($href && $email)
            <a class="btn btn-soft btn-sm btn-square ll-icon-btn" href="{{ $href }}" data-ll-person-mail
               aria-label="{{ __('ledger.owner.mail_to', ['name' => $name, 'email' => $email]) }}" title="{{ $email }}">
                <x-mary-icon name="o-envelope" class="h-4 w-4" />
            </a>
        @endif
    </span>
</div>
