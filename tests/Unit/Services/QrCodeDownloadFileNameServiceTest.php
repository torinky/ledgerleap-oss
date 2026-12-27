<?php

use App\Services\QrCodeDownloadFileNameService;
use Carbon\Carbon;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-08-17 12:34:56');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('builds a page-share filename with the fallback when no URL is given', function () {
    $service = app(QrCodeDownloadFileNameService::class);

    expect($service->forPageShare())
        ->toBe('画面共有用QR_20260817_123456.svg');
});

it('builds a prefill filename with the fallback when no ledger define name is given', function () {
    $service = app(QrCodeDownloadFileNameService::class);

    expect($service->forPrefill())
        ->toBe('事前入力用QR_20260817_123456.svg');
});

it('includes the sanitized ledger define name in the prefill filename', function () {
    $service = app(QrCodeDownloadFileNameService::class);

    expect($service->forPrefill('売上報告書'))
        ->toBe('売上報告書_事前入力用QR_20260817_123456.svg');
});

it('replaces filesystem-unsafe characters with underscores', function () {
    $service = app(QrCodeDownloadFileNameService::class);

    expect($service->forPrefill('売上/報告:書*第?1"号'))
        ->toBe('売上_報告_書_第_1_号_事前入力用QR_20260817_123456.svg');
});

it('collapses whitespace and repeated underscores and trims edges', function () {
    $service = app(QrCodeDownloadFileNameService::class);

    expect($service->forPrefill('  台帳__名_  '))
        ->toBe('台帳_名_事前入力用QR_20260817_123456.svg');
});

it('strips HTML tags and control characters from the name', function () {
    $service = app(QrCodeDownloadFileNameService::class);

    expect($service->forPrefill("台帳<b>名</b>\n報告"))
        ->toBe('台帳名報告_事前入力用QR_20260817_123456.svg');
});

it('caps long names at 80 characters', function () {
    $service = app(QrCodeDownloadFileNameService::class);
    $longName = str_repeat('あ', 100);

    $filename = $service->forPrefill($longName);

    expect($filename)
        ->toStartWith(str_repeat('あ', 80).'_事前入力用QR_')
        ->toEndWith('.svg');
});
