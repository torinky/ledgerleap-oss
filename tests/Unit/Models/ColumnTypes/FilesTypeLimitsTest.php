<?php

namespace Tests\Unit\Models\ColumnTypes;

use App\Models\ColumnDefine;
use App\Models\ColumnTypes\FilesType;
use App\Services\Ledger\FormAttachmentPresenter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 添付の列の制約（#565）。許す形式、1 つの大きさ、件数の上限を、設定の読み取り、入力画面の文、検査で押さえる。
 */
class FilesTypeLimitsTest extends TestCase
{
    private function errors(FilesType $type, array $value): array
    {
        return Validator::make(['content' => ['1' => $value]], ['content.1' => $type->getValidationRules()])
            ->errors()->all();
    }

    #[Test]
    public function settings_that_are_not_valid_are_ignored(): void
    {
        $type = new FilesType(['accept' => 'exe', 'max_size_mb' => 0, 'max_files' => 'many']);

        $this->assertSame(['accept' => null, 'max_size_mb' => null, 'max_files' => null], $type->settings());
        $this->assertFalse($type->hasConstraints());
        $this->assertNull($type->constraintText());
    }

    #[Test]
    public function a_column_without_settings_keeps_the_global_limit_and_shows_no_text(): void
    {
        $type = new FilesType;

        $this->assertSame(FormAttachmentPresenter::maxUploadKb(), $type->maxSizeKb());
        $this->assertSame([], $type->acceptedMimeTypes());
        $this->assertSame(['array'], $type->getValidationRules());
    }

    #[Test]
    public function the_constraint_text_names_the_kind_the_size_and_the_count(): void
    {
        $type = new FilesType(['accept' => 'image', 'max_size_mb' => 10, 'max_files' => 5]);

        $this->assertSame('画像（JPG、PNG）。1つ10MBまで、5件まで', $type->constraintText());
        $this->assertSame('PDF', (new FilesType(['accept' => 'pdf']))->constraintText());
        $this->assertSame('5件まで', (new FilesType(['max_files' => 5]))->constraintText());
    }

    #[Test]
    public function the_size_set_on_a_column_cannot_exceed_the_global_limit(): void
    {
        $globalMb = intdiv(FormAttachmentPresenter::maxUploadKb(), 1024);
        $type = new FilesType(['max_size_mb' => $globalMb + 100]);

        $this->assertSame($globalMb * 1024, $type->maxSizeKb());
    }

    #[Test]
    public function a_new_file_of_another_kind_is_rejected(): void
    {
        $type = new FilesType(['accept' => 'image']);

        $this->assertSame([], $this->errors($type, [UploadedFile::fake()->image('a.png')]));
        $this->assertNotSame([], $this->errors($type, [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')]));
    }

    #[Test]
    public function a_new_file_over_the_column_size_is_rejected(): void
    {
        $type = new FilesType(['max_size_mb' => 1]);

        $this->assertSame([], $this->errors($type, [UploadedFile::fake()->create('ok.pdf', 1000, 'application/pdf')]));
        $this->assertNotSame([], $this->errors($type, [UploadedFile::fake()->create('big.pdf', 1100, 'application/pdf')]));
    }

    #[Test]
    public function saved_attachments_are_not_judged_by_the_kind_but_count_toward_the_limit(): void
    {
        $type = new FilesType(['accept' => 'image', 'max_files' => 2]);

        $this->assertSame([], $this->errors($type, ['hash1' => 'old.pdf', 'hash2' => 'old2.pdf']));
        $this->assertNotSame([], $this->errors($type, ['hash1' => 'old.pdf', 'hash2' => 'old2.pdf', 'hash3' => 'old3.pdf']));
    }

    #[Test]
    public function the_column_define_builds_the_type_from_its_options(): void
    {
        $column = new ColumnDefine(['id' => 1, 'name' => '写真', 'order' => 1, 'type' => 'files', 'options' => ['max_files' => 4]]);

        $this->assertSame(4, $column->getInputType()->maxFiles);
        $this->assertSame(['accept' => null, 'max_size_mb' => null, 'max_files' => 4], $column->contractOptions());
    }
}
