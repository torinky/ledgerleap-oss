<?php

namespace App\Services\AttachedFile;

use App\Enums\AttachedFileStatus;
use App\Models\AttachedFile;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * ハングした添付ファイルの検出条件を 1 箇所に集める。
 *
 * 監視コマンド（DetectStuckAttachedFiles）と管理画面（HangingAttachedFileResource）の
 * 両方がこのクラスを通る。条件をここで定義することで、閾値や最終進捗時刻の式が
 * 二重定義になり片方だけが更新される事故を防ぐ（Issue #415）。
 *
 * finder は Builder を返す。get() も並び順も決めない。
 * コマンドは ->get([...]) でコレクションにし、Filament はページングとソートのために
 * ビルダのまま受け取る。
 */
final class StuckAttachedFileFinder
{
    public const CATEGORY_STUCK_PROCESSING = 'stuck_processing';

    public const CATEGORY_STATUS_INCONSISTENCY = 'status_inconsistency';

    public const CATEGORY_FAILED_UNRECOVERED = 'failed_unrecovered';

    /**
     * 処理中表記のステータス群。
     * stuck_processing と status_inconsistency の両方がこの一覧を使う。
     *
     * @var list<string>
     */
    private const PROCESSING_STATUSES = [
        AttachedFileStatus::VLM_PROCESSING->value,
        AttachedFileStatus::OCR_PROCESSING->value,
        AttachedFileStatus::PARALLEL_PROCESSING->value,
        AttachedFileStatus::INITIAL_PROCESSING->value,
        AttachedFileStatus::PENDING_VLM->value,
        AttachedFileStatus::PENDING_OCR->value,
        AttachedFileStatus::PENDING_INITIAL_PROCESSING->value,
    ];

    /**
     * 処理中表記のステータス値一覧。
     *
     * @return list<string>
     */
    public static function processingStatuses(): array
    {
        return self::PROCESSING_STATUSES;
    }

    /**
     * 失敗系のステータス値一覧。
     *
     * @return list<string>
     */
    public static function failedStatuses(): array
    {
        return [
            AttachedFileStatus::TIKA_FAILED->value,
            AttachedFileStatus::VLM_FAILED->value,
            AttachedFileStatus::OCR_FAILED->value,
        ];
    }

    /**
     * @return list<string>
     */
    public static function categories(): array
    {
        return [
            self::CATEGORY_STUCK_PROCESSING,
            self::CATEGORY_STATUS_INCONSISTENCY,
            self::CATEGORY_FAILED_UNRECOVERED,
        ];
    }

    /**
     * 指定カテゴリのいずれかに該当するレコードのクエリを返す。
     *
     * @param  array<int, string>  $categories  1 つ以上のカテゴリ
     * @param  array<int, string>  $tenantIds  絞り込むテナント ID。空配列なら 1 件も返さない
     */
    public function query(array $categories, CarbonImmutable $threshold, array $tenantIds): Builder
    {
        $query = AttachedFile::query()->whereIn('tenant_id', $tenantIds);

        if ($tenantIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $outer) use ($categories, $threshold): void {
            foreach ($categories as $category) {
                $outer->orWhere(fn (Builder $inner) => $this->applyCategory($inner, $category, $threshold));
            }
        });
    }

    /**
     * カテゴリ 1 つ分の条件を返す。
     * Filament のタブが `->where($finder->categoryConstraint(...))` の形で重ねて使う。
     */
    public function categoryConstraint(string $category, CarbonImmutable $threshold): Closure
    {
        return function (Builder $query) use ($category, $threshold): Builder {
            return $this->applyCategory($query, $category, $threshold);
        };
    }

    /**
     * 最終進捗時刻を求める SQL 式。
     * last_retried_at、tika_processed_at、ocr_processed_at、vlm_processed_at、created_at の
     * うち最も新しいもの（Issue #283）。
     */
    public function lastProgressExpression(): string
    {
        return 'GREATEST(
            COALESCE(last_retried_at, created_at),
            COALESCE(tika_processed_at, created_at),
            COALESCE(ocr_processed_at, created_at),
            COALESCE(vlm_processed_at, created_at)
        )';
    }

    /**
     * レコードが該当するカテゴリを返す。該当しなければ null。
     *
     * 管理画面の一覧は各行で categoryOf を呼ぶため、この SQL EXISTS 方式は N+1 になる。
     * HangingAttachedFileResource はロード済みカラムで純 PHP 判定する独自 categoryOf() を持ち、
     * このメソッドは使われない。将来の再利用に備えてコメントで残す。
     */
    public function categoryOf(AttachedFile $file, CarbonImmutable $threshold): ?string
    {
        foreach (self::categories() as $category) {
            $exists = AttachedFile::query()
                ->whereKey($file->getKey())
                ->where($this->categoryConstraint($category, $threshold))
                ->exists();

            if ($exists) {
                return $category;
            }
        }

        return null;
    }

    private function applyCategory(Builder $query, string $category, CarbonImmutable $threshold): Builder
    {
        return match ($category) {
            self::CATEGORY_STUCK_PROCESSING => $query
                ->whereIn('status', self::PROCESSING_STATUSES)
                ->whereNull('processing_finalized_at')
                ->whereRaw($this->lastProgressExpression().' < ?', [$threshold]),
            self::CATEGORY_STATUS_INCONSISTENCY => $query
                ->whereNotNull('processing_finalized_at')
                ->whereNotNull('finalized_source')
                ->whereIn('status', self::PROCESSING_STATUSES)
                ->where('updated_at', '<', $threshold),
            self::CATEGORY_FAILED_UNRECOVERED => $query
                ->whereIn('status', self::failedStatuses())
                ->whereNull('tika_processed_at')
                ->whereRaw($this->lastProgressExpression().' < ?', [$threshold]),
            default => throw new \InvalidArgumentException("不明なカテゴリ: {$category}"),
        };
    }
}
