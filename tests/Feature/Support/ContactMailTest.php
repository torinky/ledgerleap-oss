<?php

namespace Tests\Feature\Support;

use App\Support\ContactMail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 情報オーナーへの問い合わせのメール（#658）。文面は 内部の設計メモ §14 の表と承認したモックの `llMail()` に合わせる。
 */
class ContactMailTest extends TestCase
{
    /** @return array{subject: string, body: string, to: string} */
    private function parse(string $href): array
    {
        $this->assertStringStartsWith('mailto:', $href);
        [$to, $query] = explode('?', substr($href, 7), 2);
        parse_str($query, $q);

        return ['to' => $to, 'subject' => $q['subject'], 'body' => $q['body']];
    }

    #[Test]
    public function a_record_with_an_identifier_names_it_in_the_subject_and_links_through_the_lookup(): void
    {
        $mail = $this->parse(ContactMail::href('yamada@example.com', '山田花子', [
            'kind' => ContactMail::KIND_RECORD,
            'identifier' => 'INS-2026-00122',
            'title' => '射出成形機の点検',
            'def' => '[DEMO] 設備点検表',
        ], 'demo-tenant'));

        $this->assertSame('yamada@example.com', $mail['to']);
        $this->assertSame('【台帳の問い合わせ】INS-2026-00122 射出成形機の点検', $mail['subject']);
        $lines = explode("\r\n", $mail['body']);
        $this->assertSame('山田花子様', $lines[0]);
        $this->assertSame('', $lines[1]);
        $this->assertSame('次のレコードについて、詳しい内容を確かめたく、ご連絡しました。', $lines[2]);
        $this->assertContains('識別番号: INS-2026-00122', $lines);
        $this->assertContains('題: 射出成形機の点検', $lines);
        $this->assertContains('台帳: [DEMO] 設備点検表', $lines);
        $this->assertStringEndsWith('/demo-tenant/l/INS-2026-00122', collect($lines)->first(fn ($l) => str_starts_with($l, 'レコード: ')));
        $this->assertSame('お手数ですが、ご確認をお願いします。', end($lines));
    }

    #[Test]
    public function a_record_without_an_identifier_says_so_and_links_by_the_record_id(): void
    {
        $mail = $this->parse(ContactMail::href('a@example.com', '田中太郎', [
            'kind' => ContactMail::KIND_RECORD,
            'identifier' => null,
            'ledgerId' => 1234,
            'title' => '作業日報',
            'def' => '日報',
        ], 'demo-tenant'));

        $this->assertSame('【台帳の問い合わせ】台帳「日報」の 作業日報', $mail['subject']);
        $this->assertStringContainsString('識別番号: なし（この台帳は識別番号を使っていません）', $mail['body']);
        $this->assertStringContainsString('/demo-tenant/ledger/1234', $mail['body']);
    }

    #[Test]
    public function define_and_folder_use_their_names_and_the_list_urls(): void
    {
        $define = $this->parse(ContactMail::href('a@example.com', '鈴木次郎', ['kind' => ContactMail::KIND_DEFINE, 'name' => '設備点検表', 'targetId' => 12], 'demo-tenant'));
        $this->assertSame('【台帳の問い合わせ】台帳「設備点検表」', $define['subject']);
        $this->assertStringContainsString('次の台帳について', $define['body']);
        $this->assertStringContainsString('台帳: 設備点検表', $define['body']);
        $this->assertStringContainsString('/demo-tenant/ledger-v2/define/12', $define['body']);

        $folder = $this->parse(ContactMail::href('a@example.com', '鈴木次郎', ['kind' => ContactMail::KIND_FOLDER, 'name' => '設備点検', 'targetId' => 3], 'demo-tenant'));
        $this->assertSame('【台帳の問い合わせ】フォルダー「設備点検」', $folder['subject']);
        $this->assertStringContainsString('/demo-tenant/ledger-v2/folder/3', $folder['body']);
    }

    #[Test]
    public function a_list_with_a_query_says_what_was_searched_and_the_record_being_viewed(): void
    {
        $mail = $this->parse(ContactMail::href('a@example.com', null, [
            'kind' => ContactMail::KIND_LIST, 'q' => 'EXP-9999', 'ctx' => 'INSP-0001',
        ], 'demo-tenant'));

        $this->assertSame('【台帳の問い合わせ】台帳リスト', $mail['subject']);
        $lines = explode("\r\n", $mail['body']);
        $this->assertSame('', $lines[0], '宛名が無いときは先頭を空にする');
        $this->assertSame('次の番号か語で探しましたが、見つかりませんでした。', $lines[2]);
        $this->assertContains('探した番号か語: EXP-9999', $lines);
        $this->assertStringContainsString('見ていたレコード: INSP-0001（', $mail['body']);
        $this->assertStringContainsString('/demo-tenant/l/INSP-0001', $mail['body']);
    }

    #[Test]
    public function an_identifier_with_special_characters_is_encoded_in_the_url_and_the_href(): void
    {
        $href = ContactMail::href('a@example.com', '山田花子', ['kind' => ContactMail::KIND_RECORD, 'identifier' => 'A&B C/1', 'title' => '題'], 'demo-tenant');

        $this->assertStringNotContainsString(' ', $href, 'mailto の href に空白を残さない');
        $this->assertSame('【台帳の問い合わせ】A&B C/1 題', $this->parse($href)['subject']);
    }
}
