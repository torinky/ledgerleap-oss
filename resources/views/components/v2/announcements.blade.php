@props([
    // true: 上部バーの直下に重ねる（本文が絶対配置の画面）。false: 流れの中の 1 項目（本文が flex-1 の画面）。
    'overlay' => false,
])
{{-- v2 部品: announcements（G1-b #629）。管理者のお知らせの帯を、v2 の単独画面（x-v2.page、台帳フォーム）に出す。
     旧のレイアウト（layouts.app）と同じ AdminAnnouncementService の結果で、同じ閉じた記録（localStorage）を共有する。
     帯の余白は外す（帯の高さと占める高さを同じにして、本文とトーストがその分だけ下がる）。帯の高さは --admin-announcement-banner-offset に出る。取り込みのトーストはその分だけ下がる。 --}}
@php($ll_announcements = app(\App\Services\AdminAnnouncementService::class)->notificationCenterAnnouncements())
@if (! empty($ll_announcements))
    <div data-m="外枠: お知らせの帯" @class(['[&_[data-admin-announcement-banner]]:!m-0', 'absolute inset-x-0 z-[55]' => $overlay, 'flex-none' => ! $overlay]) @if ($overlay) style="top: var(--ll-topbar-h)" @endif>
        <x-admin.announcement-stack :announcements="$ll_announcements" :banner-sync-offset="true" />
    </div>
@endif
