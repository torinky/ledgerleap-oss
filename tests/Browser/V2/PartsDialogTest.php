<?php

/**
 * 画面をまたぐ部品（components/v2 の confirm と sheet）が、寄せたあとも開いて閉じること。P1（#598）。
 * 見た目の差分は QualitySweepTest のスクリーンショットが見る。ここは、スクリーンショットに映らない「開いた状態」を見る。
 */

use Illuminate\Support\Carbon;
use Tests\Browser\Support\V2Screens;
use Tests\Browser\Support\V2World;

beforeEach(function () {
    Carbon::setTestNow('2026-11-07 09:00:00');
    $this->world = V2World::build($this->getTenant());
    $this->actingAs($this->world->user);
});

/** 画面を開き、エラーページでないことを確かめてから返す（QualitySweepTest の v2Visit と同じ。単独で流せるよう、ここに持つ）。 */
function partsVisit(string $screen, V2World $w)
{
    $page = visit(V2Screens::all()[$screen]['path']($w));
    $text = (string) $page->script('document.body.innerText.slice(0, 80)');
    expect($text)->not->toMatch('/^\s*(403|404|419|500|503)\b/u', "{$screen} がエラーページになっている: {$text}");

    return $page;
}

it('台帳定義のプレビューのシート（v2/sheet）が開き、Esc で閉じる', function () {
    $page = partsVisit('台帳定義（編集）', $this->world)->wait(1);
    $page->script("document.querySelector('[data-define=\"preview\"]').click()");
    $page->wait(2);
    expect($page->script("document.querySelector('#define-v2-preview').open"))->toBeTrue();
    expect($page->script("Math.round(document.querySelector('#define-v2-preview .modal-box').getBoundingClientRect().height) === window.innerHeight"))->toBeTrue();

    $page->keys('html > body', 'Escape')->wait(1);
    expect($page->script("document.querySelector('#define-v2-preview').open"))->toBeFalse();
});

it('台帳定義の削除の確認（v2/confirm）が開き、Esc で閉じる', function () {
    $page = partsVisit('台帳定義（編集）', $this->world)->wait(1);
    // 削除の入口（⋯ のメニュー）は権限で出し分けられるので、画面の状態を直接立てて、確認の部品だけを見る
    $page->script("[...document.querySelectorAll('[x-data]')].map((e) => Alpine.\$data(e)).find((d) => 'delOpen' in d).delOpen = true");
    $page->wait(2);
    expect($page->script("document.querySelector('#define-v2-delete').open"))->toBeTrue();
    expect($page->script("document.querySelector('#define-v2-delete').getAttribute('role')"))->toBe('alertdialog');

    $page->keys('html > body', 'Escape')->wait(1);
    expect($page->script("document.querySelector('#define-v2-delete').open"))->toBeFalse();
});
