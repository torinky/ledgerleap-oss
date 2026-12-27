<?php

namespace Tests\Feature\Components;

use Tests\TestCase;

class AttachmentListComponentTest extends TestCase
{
    public function test_attachment_list_renders_direct_download_link_for_rpa()
    {
        $files = [
            [
                'id' => 1,
                'filename' => 'test.pdf',
                'mime' => 'application/pdf',
                'status' => 'completed',
                'downloadUrl' => 'http://example.com/download/1',
            ],
        ];

        $view = $this->blade('<x-ledger.attachment-list :files="$files" mode="compact" />', ['files' => $files]);

        // RPA compatibility check: Verify class "direct-download-link" exists
        $view->assertSee('direct-download-link');
        $view->assertSee('href="http://example.com/download/1"', false);
    }

    public function test_attachment_list_renders_icon_only_mode()
    {
        $files = [
            [
                'id' => 1,
                'filename' => 'test.jpg',
                'mime' => 'image/jpeg',
                'status' => 'completed',
                'downloadUrl' => '#',
            ],
        ];

        $view = $this->blade('<x-ledger.attachment-list :files="$files" mode="icon-only" />', ['files' => $files]);

        // Verify icon-only specific markup (e.g., small button, no filename text visible in same way)
        // Adjust assertion based on actual implementation details for icon-only
        $view->assertSee('fa-file-image');
        $view->assertSee('direct-download-link');
    }

    public function test_attachment_list_renders_processing_status()
    {
        $files = [
            [
                'id' => 1,
                'filename' => 'processing.pdf',
                'mime' => 'application/pdf',
                'status' => 'processing',
                'downloadUrl' => '#',
            ],
        ];

        $view = $this->blade('<x-ledger.attachment-list :files="$files" mode="compact" />', ['files' => $files]);

        $view->assertSee('animate-ping');
        $view->assertSee('bg-warning');
    }

    public function test_attachment_list_includes_alpine_display_limit_attributes()
    {
        $files = array_fill(0, 8, [
            'id' => 1,
            'filename' => 'test.pdf',
            'mime' => 'application/pdf',
            'status' => 'completed',
            'downloadUrl' => '#',
        ]);

        $view = $this->blade('<x-ledger.attachment-list :files="$files" mode="compact" />', ['files' => $files]);

        // Verify Alpine.js data includes displayLimit and totalCount
        $view->assertSee('displayLimit: 4', false); // compact mode default
        $view->assertSee('totalCount: 8', false);
        $view->assertSee('showAll: false', false);
    }

    public function test_attachment_list_includes_correct_event_payload_for_file_inspector()
    {
        $files = [
            [
                'id' => 123,
                'filename' => 'test.pdf',
                'mime' => 'application/pdf',
                'status' => 'completed',
                'downloadUrl' => '#',
                'column_id' => 456,
            ],
        ];

        $view = $this->blade(
            '<x-ledger.attachment-list :files="$files" mode="compact" columnId="789" search="keyword" />',
            ['files' => $files]
        );

        // Verify the handleFileClick function dispatches correct event payload structure
        $view->assertSee('id: fileId', false);
        $view->assertSee('column_id: fileColumnId || this.columnId', false);
        $view->assertSee("closest('[data-search]')", false);
        $view->assertSee('data-search="keyword"', false);

        // Verify Alpine x-data includes required properties
        $view->assertSee('columnId:', false);
    }

    public function test_attachment_list_full_mode_carries_search_into_file_inspector_dispatch()
    {
        $files = [
            [
                'id' => 321,
                'filename' => 'detail.pdf',
                'mime' => 'application/pdf',
                'status' => 'completed',
                'downloadUrl' => '#',
                'column_id' => 654,
            ],
        ];

        $view = $this->blade(
            '<x-ledger.attachment-list :files="$files" mode="full" columnId="789" search="detail-keyword" />',
            ['files' => $files]
        );

        $view->assertSee('data-search="detail-keyword"', false);
        $view->assertSee('handleFileClick(321, 654, $event)', false);
        $view->assertSee("closest('[data-search]')", false);
    }

    public function test_attachment_list_shows_more_button_when_files_exceed_limit()
    {
        $files = array_fill(0, 6, [
            'id' => 1,
            'filename' => 'test.pdf',
            'mime' => 'application/pdf',
            'status' => 'completed',
            'downloadUrl' => '#',
        ]);

        $view = $this->blade('<x-ledger.attachment-list :files="$files" mode="compact" />', ['files' => $files]);

        // compact mode has displayLimit=4, so with 6 files we should see "show more" button
        $view->assertSee('x-on:click="toggleShowAll()"', false);
        $view->assertSee('+2'); // hidden count
    }

    public function test_attachment_list_does_not_show_more_button_when_within_limit()
    {
        $files = array_fill(0, 3, [
            'id' => 1,
            'filename' => 'test.pdf',
            'mime' => 'application/pdf',
            'status' => 'completed',
            'downloadUrl' => '#',
        ]);

        $view = $this->blade('<x-ledger.attachment-list :files="$files" mode="compact" />', ['files' => $files]);

        // compact mode has displayLimit=4, so with 3 files we should NOT see "show more" button
        $view->assertDontSee('x-on:click="toggleShowAll()"', false);
    }

    public function test_attachment_list_icon_only_mode_has_higher_display_limit()
    {
        $files = array_fill(0, 5, [
            'id' => 1,
            'filename' => 'test.pdf',
            'mime' => 'application/pdf',
            'status' => 'completed',
            'downloadUrl' => '#',
        ]);

        $view = $this->blade('<x-ledger.attachment-list :files="$files" mode="icon-only" />', ['files' => $files]);

        // icon-only mode has displayLimit=5
        $view->assertSee('displayLimit: 5', false);
        $view->assertSee('totalCount: 5', false);
    }

    // #498 スプリント 4b: 添付待ちの表示 ---------------------------------------------

    public function test_pending_attachment_is_inert_and_has_no_click_handler_in_icon_only_mode()
    {
        $files = [
            [
                'pending' => true,
                'pending_status' => 'pending',
                'filename' => '写真1.jpg',
                'ledger_import_id' => 123,
                'column_id' => 10,
                'is_hit' => false,
            ],
        ];

        $view = $this->blade('<x-ledger.attachment-list :files="$files" mode="icon-only" />', ['files' => $files]);

        $view->assertSee('aria-disabled="true"', false);
        $view->assertDontSee('x-on:click="handleFileClick(', false);
        $view->assertSee(__('ledger.pending_attachment.status_pending'));
    }

    public function test_pending_attachment_is_inert_in_compact_mode_and_carries_import_number_in_tooltip()
    {
        $files = [
            [
                'pending' => true,
                'pending_status' => 'pending',
                'filename' => '写真1.jpg',
                'ledger_import_id' => 123,
                'column_id' => 10,
                'is_hit' => false,
            ],
        ];

        $view = $this->blade('<x-ledger.attachment-list :files="$files" mode="compact" />', ['files' => $files]);

        $view->assertSee('写真1.jpg');
        $view->assertSee('aria-disabled="true"', false);
        $view->assertDontSee('x-on:click="handleFileClick(', false);
        $view->assertDontSee('x-on:click="handleDownload(', false);
        $view->assertSee('#123', false); // ツールチップは取り込みの番号だけを出す
    }

    public function test_missing_and_duplicate_pending_attachments_use_distinct_warning_wording_in_full_mode()
    {
        $files = [
            [
                'pending' => true,
                'pending_status' => 'missing',
                'filename' => '図面.pdf',
                'ledger_import_id' => 123,
                'column_id' => 10,
                'is_hit' => false,
            ],
            [
                'pending' => true,
                'pending_status' => 'duplicate',
                'filename' => '重複.pdf',
                'ledger_import_id' => 123,
                'column_id' => 10,
                'is_hit' => false,
            ],
        ];

        $view = $this->blade('<x-ledger.attachment-list :files="$files" mode="full" />', ['files' => $files]);

        $view->assertSee(__('ledger.pending_attachment.status_missing'));
        $view->assertSee(__('ledger.pending_attachment.status_duplicate'));
        $view->assertSee('border-warning', false); // 意味トークンの警告色（daisyUI）で枠を出す
        $view->assertSee('text-warning', false);
    }

    public function test_pending_attachment_tooltip_does_not_include_importer_name()
    {
        $files = [
            [
                'pending' => true,
                'pending_status' => 'pending',
                'filename' => '写真1.jpg',
                'ledger_import_id' => 123,
                'column_id' => 10,
                'is_hit' => false,
            ],
        ];

        $view = $this->blade('<x-ledger.attachment-list :files="$files" mode="compact" />', ['files' => $files]);

        // 画面案の確認事項: ツールチップには取り込みの番号だけを出し、取り込んだ人の名前は出さない
        $view->assertDontSee('太郎', false);
        $view->assertDontSee('data-importer', false);
    }

    public function test_compact_shortens_long_names_in_the_middle_but_keeps_the_full_name_for_search_and_screen_readers()
    {
        $name = '2026年度上期 会議室と共用設備の利用申請に関する取り扱い要領の改定案_総務会議.docx';
        $files = [['id' => 1, 'filename' => $name, 'mime' => 'application/pdf', 'status' => 'completed', 'downloadUrl' => '#', 'size' => 8192]];
        $shown = fn (string $html) => preg_match('/data-ll-att-name>(.*?)<\/span>/su', $html, $m) ? strip_tags($m[1]) : null;

        $html = (string) $this->blade('<x-ledger.attachment-list :files="$files" mode="compact" />', ['files' => $files]);
        $this->assertStringContainsString('…', $shown($html));
        $this->assertStringEndsWith('_総務会議.docx', $shown($html));
        $this->assertStringContainsString('aria-label="'.$name.' 8.00 KB"', $html);

        // 省いた所に検索語があるときは、強調が消えないように全文を出す
        $html = (string) $this->blade('<x-ledger.attachment-list :files="$files" mode="compact" search="利用申請" />', ['files' => $files]);
        $this->assertSame($name, $shown($html));
    }
}
