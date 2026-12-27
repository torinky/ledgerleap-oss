@props(['contact'])
{{-- v2 部品: membership-contact。所属とロールが無い人に、連絡する管理者の名前とメールのリンクを出す（#643）。
     contact は MembershipContactService::for の戻り値。該当者がいなければ何も出さない。件名はマイポータルの「権限を依頼」と同じ。 --}}
@if ($contact)
    <div {{ $attributes->class('flex flex-wrap items-center gap-2') }} data-ll-membership-contact>
        <span class="text-sm">{{ __('ledger.portal_v2.intro.step_ask_hint', ['name' => $contact['name']]) }}</span>
        <a class="btn btn-soft btn-sm" href="mailto:{{ $contact['email'] }}?subject={{ rawurlencode(__('ledger.portal_v2.roles.ask_subject')) }}"><x-mary-icon name="o-envelope" class="h-4 w-4 flex-none" />{{ __('ledger.portal_v2.roles.ask') }}</a>
    </div>
@endif
