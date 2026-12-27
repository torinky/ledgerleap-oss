<?php

namespace App\Services\Bi;

use App\Enums\ActivityChannel;
use App\Models\ColumnDefine;
use App\Models\CustomActivity;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\Tag;
use App\Models\User;
use App\Services\ConfidentialityLevelService;
use App\Support\CheckboxValue;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * IMP-06c 手順 3、4: 台帳レコードを、列名をキーにした型付きの 1 文書へ組み立てる。
 *
 * content は列 ID を添字にした配列で、値はすべて文字列で入っている（AsColumnArrayJson）。
 * 定義の column_define を列 ID で引き、ColumnDefine::restoreColumnValueFromText() で型へ戻す。
 * 位置ではなく ID で引くため、列を削除して欠番があってもずれない（IMP-06b の欠陥と同じ罠）。
 *
 * メタデータは非正規化して畳む（設計書 §4.7）。閲覧の可否を決める値は畳まず、
 * folder_id までを持たせる（設計書 §5.3）。
 *
 * 1 ページ分のレコードをまとめて受け取り、関連は固定本数のクエリで引く。
 *
 */
class LedgerTransferRecordBuilder
{
    /**
     * @param  Collection<int, Ledger>  $ledgers  define と attachedFiles の件数を読み込み済みのもの
     * @return array<int, array<string, mixed>>
     */
    public function buildMany(Collection $ledgers, bool $includeAttachmentText = false): array
    {
        if ($ledgers->isEmpty()) {
            return [];
        }

        $defines = $ledgers->pluck('define')->filter()->unique('id')->keyBy('id');
        $folders = $this->loadFolders($defines);
        $diffs = LedgerDiff::query()
            ->whereIn('id', $ledgers->pluck('latest_diff_id')->filter()->unique()->values())
            ->get()
            ->keyBy('id');
        $users = $this->loadUsers($ledgers, $diffs);
        $tags = Tag::query()
            ->whereIn('ledger_define_id', $defines->keys())
            ->orderBy('id')
            ->get(['ledger_define_id', 'name', 'source'])
            ->groupBy('ledger_define_id');
        $channels = $this->loadChannels($ledgers);

        $defineContext = $defines->map(fn (LedgerDefine $define) => $this->defineContext($define, $folders, $tags->get($define->id, collect())));

        return $ledgers->map(function (Ledger $ledger) use ($defineContext, $diffs, $users, $channels, $includeAttachmentText) {
            $context = $defineContext->get($ledger->ledger_define_id);
            $diff = $ledger->latest_diff_id ? $diffs->get($ledger->latest_diff_id) : null;

            $record = [
                'record_id' => (int) $ledger->id,
                'tenant_id' => (string) $ledger->tenant_id,
                // 中身の版。ledger_diffs の版と対になり、状態や担当者だけの変更では上がらない。
                'version' => (int) $ledger->version,
                // 受け側の外部バージョン（external_gte）に使う番号。changed_at（同期の時刻）の
                // マイクロ秒単位の UNIX タイムスタンプで、状態の変更でも進む（2026-09-25 のユーザー判断、
                // #498 §2.1 で updated_at の秒から changed_at のマイクロ秒へ変更）。
                'transfer_version' => $this->microEpoch($ledger->getRawOriginal('changed_at')),
                'deleted' => false,
                'ledger_define_id' => (int) $ledger->ledger_define_id,
                'define_title' => $context['define_title'] ?? null,
                'analytics_pattern' => $context['analytics_pattern'] ?? null,
                'workflow_enabled' => $context['workflow_enabled'] ?? false,
                'folder_id' => $context['folder_id'] ?? null,
                'folder_title' => $context['folder_title'] ?? null,
                'folder_path' => $context['folder_path'] ?? [],
                'creator_id' => $this->userId($ledger->creator_id),
                'creator_name' => $users->get((int) $ledger->creator_id)?->name,
                'modifier_id' => $this->userId($ledger->modifier_id),
                'modifier_name' => $users->get((int) $ledger->modifier_id)?->name,
                'inspector_id' => $this->userId($diff?->inspector_id),
                'inspector_name' => $diff ? $users->get((int) $diff->inspector_id)?->name : null,
                'approver_id' => $this->userId($diff?->approver_id),
                'approver_name' => $diff ? $users->get((int) $diff->approver_id)?->name : null,
                'status' => $ledger->status instanceof \BackedEnum ? $ledger->status->value : (string) $ledger->status,
                'created_at' => $this->timestamp($ledger->getRawOriginal('created_at')),
                'updated_at' => $this->timestamp($ledger->getRawOriginal('updated_at')),
                'requested_at' => $this->timestamp($diff?->getRawOriginal('requested_at')),
                'inspected_at' => $this->timestamp($diff?->getRawOriginal('inspected_at')),
                'approved_at' => $this->timestamp($diff?->getRawOriginal('approved_at')),
                'returned_at' => $this->timestamp($diff?->getRawOriginal('returned_at')),
                'tags' => $context['tags'] ?? [],
                'attachment_count' => (int) ($ledger->attached_files_count ?? 0),
                'channel' => $channels->get((int) $ledger->id),
                'confidentiality_level' => $context['confidentiality_level'] ?? null,
                'column_names' => $context['column_names'] ?? [],
                'content' => $this->typedContent($ledger->content, $context['columns'] ?? collect(), $context['column_keys'] ?? []),
            ];

            if ($includeAttachmentText) {
                $record['attachment_text'] = $this->attachmentText($ledger->content_attached, $context['columns'] ?? collect(), $context['column_keys'] ?? []);
            }

            return $record;
        })->values()->all();
    }

    /**
     * （パターン、テナント）ごとの列名と型を返すため、定義 1 本の列を名前と型へ直す。
     *
     * @return array<int, array{name: string, type: string, value_type: string}>
     */
    public function columnSchema(LedgerDefine $define): array
    {
        $columns = $this->columns($define);
        $keys = $this->columnKeys($columns);

        return $columns
            ->map(fn (ColumnDefine $column, int $id) => [
                'name' => $keys[$id],
                'type' => $column->getType(),
                'value_type' => self::valueType($column->getType()),
            ])
            ->values()
            ->all();
    }

    /**
     * 列の型が転送後にどの JSON の型になるか。受け側がマッピングを組むために返す（設計書 §4.10）。
     */
    public static function valueType(string $type): string
    {
        return match ($type) {
            'number' => 'number',
            'YMD' => 'date',
            'YMDHM' => 'datetime',
            'chk', 'files' => 'array',
            default => 'string',
        };
    }

    /**
     * @param  Collection<int, Tag>  $tags
     * @return array<string, mixed>
     */
    private function defineContext(LedgerDefine $define, Collection $folders, Collection $tags): array
    {
        $folder = $folders->get((int) $define->folder_id);
        $columns = $this->columns($define);

        try {
            $confidentiality = ConfidentialityLevelService::getEffectiveLevel($define)['level'] ?? null;
        } catch (Throwable) {
            $confidentiality = null;
        }

        return [
            'define_title' => $define->title,
            'workflow_enabled' => (bool) $define->workflow_enabled,
            'analytics_pattern' => $tags->first(fn (Tag $tag) => $tag->isSystemSourced())?->name,
            'tags' => $tags->reject(fn (Tag $tag) => $tag->isSystemSourced())->pluck('name')->unique()->values()->all(),
            'folder_id' => $folder ? (int) $folder->id : ((int) $define->folder_id ?: null),
            'folder_title' => $folder?->title,
            'folder_path' => $folder ? $this->folderPath($folder, $folders) : [],
            'confidentiality_level' => $confidentiality,
            'columns' => $columns,
            'column_keys' => $this->columnKeys($columns),
            'column_names' => array_values($this->columnKeys($columns)),
        ];
    }

    /**
     * 列 ID ごとの、転送で使うキー（列名）。
     *
     * 同じ定義の中で列名が重なると、後の列の値が前の列を上書きして消える。
     * 2 本目以降は「列名#列 ID」をキーにして、値を失わない。
     *
     * @param  Collection<int, ColumnDefine>  $columns
     * @return array<int, string>
     */
    private function columnKeys(Collection $columns): array
    {
        $keys = [];
        $used = [];
        foreach ($columns as $id => $column) {
            $name = (string) $column->name;
            $key = isset($used[$name]) ? "{$name}#{$id}" : $name;
            $used[$name] = true;
            $keys[$id] = $key;
        }

        return $keys;
    }

    /**
     * 列 ID をキーにした ColumnDefine の一覧。
     *
     * @return Collection<int, ColumnDefine>
     */
    private function columns(LedgerDefine $define): Collection
    {
        return collect($define->column_define ?? [])
            ->map(fn ($raw) => $raw instanceof ColumnDefine ? $raw : new ColumnDefine($raw))
            ->filter(fn (ColumnDefine $column) => $column->id !== null)
            ->keyBy(fn (ColumnDefine $column) => (int) $column->id);
    }

    /**
     * @param  Collection<int, ColumnDefine>  $columns
     * @param  array<int, string>  $keys
     * @return array<string, mixed>
     */
    private function typedContent(mixed $content, Collection $columns, array $keys): array
    {
        $result = [];
        foreach ($columns as $id => $column) {
            $raw = is_array($content) ? ($content[$id] ?? null) : null;
            $result[$keys[$id] ?? (string) $column->name] = $this->typedValue($column, $raw);
        }

        return $result;
    }

    /**
     * 添付の抽出テキストを、列ごとにファイルの数だけ並べる。
     *
     * content_attached は列 ID の下にファイルのキー（hashedbasename）を持ち、本文は
     * ['meta']['content'] にある（ProcessAttachedFile、AttachedFile の読み出しと同じ形）。
     *
     * 抽出は非同期で終わり、updated_at を動かさない（LedgerTimestampSuppressionTest が固定）。
     * 増分の取得では、あとから届いた本文は送り直されない。取り直しで拾う。
     *
     * @param  Collection<int, ColumnDefine>  $columns
     * @param  array<int, string>  $keys
     * @return array<string, array<int, string>>
     */
    private function attachmentText(mixed $contentAttached, Collection $columns, array $keys): array
    {
        $result = [];
        if (! is_array($contentAttached)) {
            return $result;
        }
        foreach ($columns as $id => $column) {
            $files = $contentAttached[$id] ?? null;
            if (! is_array($files)) {
                continue;
            }
            $texts = [];
            foreach ($files as $file) {
                $text = is_array($file) ? data_get($file, 'meta.content') : null;
                if (is_string($text) && $text !== '') {
                    $texts[] = $text;
                }
            }
            if ($texts !== []) {
                $result[$keys[$id] ?? (string) $column->name] = $texts;
            }
        }

        return $result;
    }

    private function typedValue(ColumnDefine $column, mixed $raw): mixed
    {
        $type = $column->getType();

        if ($raw === null || $raw === '' || $raw === []) {
            return in_array($type, ['chk', 'files'], true) ? [] : null;
        }

        try {
            $value = $column->restoreColumnValueFromText($raw);
        } catch (Throwable) {
            return is_scalar($raw) ? (string) $raw : $raw;
        }

        // チェックボックスは並びと対応表の2つの形で保存されている。表示と同じ表示名の並びにそろえる（#564）。
        if ($type === 'chk') {
            return CheckboxValue::labels($value);
        }

        // DateType は UNIX 時刻を返す。受け側で日付として扱える ISO 8601 の文字列へ直す。
        if (in_array($type, ['YMD', 'YMDHM'], true)) {
            if (! is_int($value)) {
                return null;
            }
            $date = Carbon::createFromTimestamp($value, config('app.timezone'));

            return $type === 'YMD' ? $date->format('Y-m-d') : $date->toIso8601String();
        }

        if ($type === 'number' && ! is_float($value)) {
            // 数値に直せない値は文字列のまま返し、受け側のマッピングで弾けるようにする。
            return (string) $value;
        }

        return $value;
    }

    /**
     * @param  Collection<int, LedgerDefine>  $defines
     * @return Collection<int, Folder> 定義のフォルダとその祖先
     */
    private function loadFolders(Collection $defines): Collection
    {
        $folderIds = $defines->pluck('folder_id')->filter()->unique();
        if ($folderIds->isEmpty()) {
            return collect();
        }

        $folders = Folder::withTrashed()->whereIn('id', $folderIds)->get(['id', 'title', 'parent_id', '_lft', '_rgt']);
        $ancestors = Folder::withTrashed()
            ->where(function ($query) use ($folders) {
                foreach ($folders as $folder) {
                    $query->orWhere(fn ($q) => $q->where('_lft', '<', $folder->_lft)->where('_rgt', '>', $folder->_rgt));
                }
            })
            ->get(['id', 'title', 'parent_id', '_lft', '_rgt']);

        return $folders->merge($ancestors)->keyBy('id');
    }

    /**
     * ルートから定義のフォルダまでのタイトルの並び。
     *
     * @param  Collection<int, Folder>  $folders
     * @return array<int, string>
     */
    private function folderPath(Folder $folder, Collection $folders): array
    {
        return $folders
            ->filter(fn (Folder $f) => $f->_lft <= $folder->_lft && $f->_rgt >= $folder->_rgt)
            ->sortBy('_lft')
            ->pluck('title')
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, User>
     */
    private function loadUsers(Collection $ledgers, Collection $diffs): Collection
    {
        $ids = $ledgers->pluck('creator_id')
            ->merge($ledgers->pluck('modifier_id'))
            ->merge($diffs->pluck('inspector_id'))
            ->merge($diffs->pluck('approver_id'))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        return tenancy()->central(fn () => User::withTrashed()->whereIn('id', $ids)->get(['id', 'name']))->keyBy('id');
    }

    /**
     * レコードを作った経路（ADD-10）。作成の活動記録の properties.channel から引く。
     *
     * @return Collection<int, string|null>
     */
    private function loadChannels(Collection $ledgers): Collection
    {
        return CustomActivity::query()
            ->where('subject_type', (new Ledger)->getMorphClass())
            ->whereIn('subject_id', $ledgers->pluck('id'))
            ->where('event', 'created')
            ->orderBy('id')
            ->get(['subject_id', 'properties'])
            ->unique('subject_id')
            ->mapWithKeys(function (CustomActivity $activity) {
                $channel = $activity->properties['channel'] ?? null;

                return [(int) $activity->subject_id => ActivityChannel::tryFrom((string) $channel)?->value];
            });
    }

    /**
     * DB の時刻（アプリのタイムゾーン）を UNIX 秒へ直す。読めなければ 0。
     */
    /**
     * マイクロ秒単位の UNIX タイムスタンプ整数。
     *
     * ledgers.changed_at と ledger_deletions.deleted_at を同じ単位で比べられるようにする
     * （#498 §2.1）。DATETIME(6) / TIMESTAMP(6) の生の列値（文字列）と Carbon インスタンスの
     * どちらも受け付ける。'U' が秒、'u' が 6 桁ゼロ埋めのマイクロ秒で、連結して整数にする。
     */
    public function microEpoch(mixed $raw): int
    {
        if ($raw === null || $raw === '') {
            return 0;
        }

        try {
            $date = $raw instanceof DateTimeInterface ? Carbon::instance($raw) : Carbon::parse($raw, config('app.timezone'));

            return (int) $date->format('Uu');
        } catch (Throwable) {
            return 0;
        }
    }

    private function userId(mixed $id): ?int
    {
        $id = (int) $id;

        return $id > 0 ? $id : null;
    }

    /**
     * Mroonga のストレージモードは NULL を列の既定値へ変えるため、未設定の時刻が
     * 0 や 1970 年として入りうる。1971 年より前は未設定として NULL を返す。
     */
    private function timestamp(mixed $raw): ?string
    {
        if ($raw === null || $raw === '' || str_starts_with((string) $raw, '0000')) {
            return null;
        }

        try {
            $date = Carbon::parse($raw);
        } catch (Throwable) {
            return null;
        }

        return $date->year < 1971 ? null : $date->toIso8601String();
    }
}
