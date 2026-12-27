<?php

namespace Tests\Unit;

use App\Enums\AttachedFileStatus;
use App\Services\Ledger\FormAttachmentPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 台帳フォーム v2 の添付の一覧（#526 F5）が、処理の状態（24 値）を 4 群にまとめる規則を押さえる。
 * 群の名前は画面側（ledgerFormFiles.js、ledger-form-v2.css）が同じ文字列で見る。
 */
class FormAttachmentPresenterTest extends TestCase
{
    #[Test]
    #[DataProvider('statuses')]
    public function every_status_maps_to_the_expected_group(AttachedFileStatus $status, ?string $group): void
    {
        $this->assertSame($group, FormAttachmentPresenter::groupOf($status));
    }

    /**
     * @return array<string, array{0: AttachedFileStatus, 1: string|null}>
     */
    public static function statuses(): array
    {
        return [
            'OCR 待ち' => [AttachedFileStatus::PENDING_OCR, 'wait'],
            '初期処理待ち' => [AttachedFileStatus::PENDING_INITIAL_PROCESSING, 'wait'],
            '初期処理中' => [AttachedFileStatus::INITIAL_PROCESSING, 'busy'],
            'OCR 処理中' => [AttachedFileStatus::OCR_PROCESSING, 'busy'],
            '最適化中' => [AttachedFileStatus::OPTIMIZING, 'busy'],
            'テキスト抽出中' => [AttachedFileStatus::EXTRACTING, 'busy'],
            'OCR 失敗' => [AttachedFileStatus::OCR_FAILED, 'err'],
            'テキスト抽出失敗' => [AttachedFileStatus::EXTRACTION_FAILED, 'err'],
            'ファイル処理失敗' => [AttachedFileStatus::TIKA_FAILED, 'err'],
            'サムネイル作成失敗' => [AttachedFileStatus::THUMBNAIL_FAILED, 'err'],
            '完了は何も出さない' => [AttachedFileStatus::COMPLETED, null],
            '最終化済みは何も出さない' => [AttachedFileStatus::FINALIZED, null],
            'テキスト抽出完了は何も出さない' => [AttachedFileStatus::FINALIZED_BY_OCR, null],
        ];
    }

    #[Test]
    public function every_status_has_a_known_group_or_none(): void
    {
        $allowed = ['wait', 'busy', 'err', null];

        foreach (AttachedFileStatus::cases() as $status) {
            $this->assertContains(
                FormAttachmentPresenter::groupOf($status),
                $allowed,
                "状態 {$status->value} が群に分類されていない"
            );
        }
    }

    #[Test]
    public function a_failed_status_is_never_shown_as_finished(): void
    {
        foreach (AttachedFileStatus::cases() as $status) {
            if (str_contains($status->value, 'failed')) {
                $this->assertSame('err', FormAttachmentPresenter::groupOf($status), "{$status->value} は失敗の群でなければならない");
            }
        }
    }

    #[Test]
    public function the_upload_limit_follows_the_livewire_rule_and_falls_back_to_its_default(): void
    {
        config(['livewire.temporary_file_upload.rules' => null]);
        $this->assertSame(12288, FormAttachmentPresenter::maxUploadKb(), 'Livewire の初期値は 12MB');

        config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:20480']]);
        $this->assertSame(20480, FormAttachmentPresenter::maxUploadKb());
    }
}
