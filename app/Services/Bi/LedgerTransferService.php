<?php

namespace App\Services\Bi;

use App\Http\Requests\Api\V1\Etl\LedgerDeletionTransferRequest;
use App\Http\Requests\Api\V1\Etl\LedgerTransferRequest;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDeletion;
use App\Models\Tag;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * IMP-06c 手順 5、7、8: ETL へ台帳レコードを返す。
 *
 * 1 リクエストは 1 テナントで処理し、テナントを回さない（ADR 3 決定 1）。
 * 返すのは転送の対象に選ばれた定義のレコードだけで、利用者のフォルダ権限では絞らない。
 * 閲覧の可否は folder_id と対応表の口（ReadableFolderMapService）で受け側が絞る（設計書 §5.3）。
 *
 * 増分の取り方:
 * - 1 回の取得は updated_after 以上 updated_before 以下の窓を、主キーの昇順で読む。
 *   絞り込みは ledgers.updated_at（業務の時刻）ではなく ledgers.changed_at（同期の時刻）で行う。
 *   changed_at は Eloquent、DB::table、upsert のどの経路でも MySQL の
 *   ON UPDATE CURRENT_TIMESTAMP(6) が進め、内容が変わらない書き込みでは進まない（#498 §2.1）。
 *   パラメータ名は updated_after / updated_before のまま据え置く（受け側との契約は変えない）。
 * - 窓の境界は呼び出し側が渡す ISO8601 の秒精度で比較するが、changed_at 自体はマイクロ秒まで持つ。
 *   下端（after）は秒の頭からの比較で構わない（境界の行は二度届く前提で受け側が吸収する）。
 *   上端（before）は秒の頭で丸めると、その秒の中で変更された行のマイクロ秒の分だけ
 *   `changed_at <= before` が成立せず取りこぼす。そのため上端は常にその秒の末尾
 *   （`.999999`）まで含めて比較する。
 * - updated_before を省くと、最初のページで現在時刻（秒の頭）を上端に決めて返す。
 *   続きのページは meta.next の値をそのまま送り、窓を動かさない。
 * - 取り切ったら meta.next_run.updated_after を次回の起点にする。上端から重なりを引いた値で、
 *   境界の行は二度届く。ドキュメント ID と外部バージョンで受け側が吸収する（設計書 §4.11）。
 * - meta.scope_hash が前回と違えば、updated_after を付けずに取り直す（scopeHash() を参照）。
 *
 */
class LedgerTransferService
{
    public const DOCUMENT_ID_FORMAT = '{tenant_id}:{record_id}';

    /**
     * 受け側の外部バージョンに使う項目と方式。changed_at（削除は deleted_at）のマイクロ秒単位の
     * UNIX タイムスタンプで、同じ値の再送を受け入れるため external_gte にする
     * （2026-09-25 のユーザー判断。#498 §2.1 で秒からマイクロ秒へ変更）。
     * ledgers.version は状態の変更で上がらないため使わない。
     */
    public const EXTERNAL_VERSION_FIELD = 'transfer_version';

    public const EXTERNAL_VERSION_TYPE = 'external_gte';

    public function __construct(
        private readonly LedgerTransferSettingService $settings,
        private readonly LedgerTransferRecordBuilder $builder,
    ) {}

    /**
     * @param  array<string, mixed>  $params  LedgerTransferRequest で検証済みの値
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function records(array $params): array
    {
        $this->ensureTenant();

        $limit = $this->limit($params);
        // DB の時刻はアプリのタイムゾーンで入っている。ETL が別の時差（+09:00 など）で送り返しても
        // 同じ瞬間を指すよう、比べる前にアプリのタイムゾーンへ直す。
        $timezone = config('app.timezone');
        $after = isset($params['updated_after']) ? Carbon::parse($params['updated_after'])->setTimezone($timezone) : null;
        // 上端は現在時刻より先へ出さない。先の時刻を上端にすると、次回の起点が未来になり、
        // それまでに更新された行を重なりで拾えず落とす。
        $now = now()->setTimezone($timezone)->startOfSecond();
        $before = isset($params['updated_before'])
            ? Carbon::parse($params['updated_before'])->setTimezone($timezone)->min($now)
            : $now;
        if ($after && $after->greaterThan($before)) {
            throw ValidationException::withMessages(['updated_before' => 'updated_before は updated_after 以降にしてください。']);
        }
        $lastId = (int) ($params['last_id'] ?? 0);

        // 論理削除した定義は外す。そのレコードはアーカイブへ移り、削除の口で伝わる。
        $enabledDefineIds = $this->settings->enabledDefineIds();
        $defineIds = $this->narrowDefineIds($enabledDefineIds, $params);

        // Carbon を素の束縛値として渡すと Connection::prepareBindings() が秒精度の書式
        // （Illuminate\Database\Grammar::getDateFormat()）へ丸める。changed_at はマイクロ秒まで
        // 持つため、明示的にマイクロ秒つきの文字列へ整形してから比べる（#498 §2.1）。
        $afterBound = $after?->format('Y-m-d H:i:s.u');
        $beforeBound = $before->format('Y-m-d H:i:s').'.999999';

        $rows = $defineIds->isEmpty() ? collect() : Ledger::query()
            ->whereIn('ledger_define_id', $defineIds->all())
            ->when($afterBound, fn ($q) => $q->where('changed_at', '>=', $afterBound))
            ->where('changed_at', '<=', $beforeBound)
            ->where('id', '>', $lastId)
            ->orderBy('id')
            ->limit($limit + 1)
            ->with('define')
            ->withCount('attachedFiles')
            ->get();

        $hasMore = $rows->count() > $limit;
        $page = $rows->take($limit)->values();
        $data = $this->builder->buildMany($page, (bool) ($params['include_attachment_text'] ?? false));

        $window = [
            'updated_after' => $after?->toIso8601String(),
            'updated_before' => $before->toIso8601String(),
        ];

        return [
            'data' => $data,
            'meta' => [
                'tenant_id' => (string) tenant()->getTenantKey(),
                'count' => count($data),
                'limit' => $limit,
                'window' => $window,
                'has_more' => $hasMore,
                // 続きのページは、この値をそのまま条件として送る。絞り込みと件数も引き継ぐ。
                'next' => $hasMore ? $this->nextParams($params, $window, (int) $page->last()->id) : null,
                'next_run' => [
                    'updated_after' => $before->copy()->subSeconds($this->overlapSeconds())->toIso8601String(),
                ],
                'scope_hash' => $this->scopeHash($enabledDefineIds),
                'document_id_format' => self::DOCUMENT_ID_FORMAT,
                'external_version_field' => self::EXTERNAL_VERSION_FIELD,
                'external_version_type' => self::EXTERNAL_VERSION_TYPE,
            ],
        ];
    }

    /**
     * 削除を伝える。アーカイブ表を主キーの昇順で読む（設計書 §4.12）。
     *
     * 転送の対象かどうかで絞らない。対象から外したあとや、転送しないフォルダへ定義を移したあとに
     * 消したレコードも、受け側には過去に送った分が残っているためである。受け側が持っていない
     * レコードへの削除は何も起こさない。返すのは ID、定義 ID、削除の時刻と理由だけで、中身は含めない。
     * transfer_version は削除の時刻のマイクロ秒単位の UNIX タイムスタンプで、
     * 削除の前に送ったどの版の transfer_version 以上になる（#498 §2.1）。
     *
     * @param  array<string, mixed>  $params  LedgerDeletionTransferRequest で検証済みの値
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function deletions(array $params): array
    {
        $this->ensureTenant();

        $limit = $this->limit($params);
        $lastId = (int) ($params['last_id'] ?? 0);
        // アーカイブ行は主キーを採番したあとで派生データと本体を消し、最後に completed_at を付ける
        // （LedgerArchiveService::archiveAndDelete、トランザクションは無い）。同時に走った削除では
        // 主キーの順と完了の順が入れ替わる。未完了の行を越えて起点を進めると、あとで完了した行が
        // 二度と届かないため、最も小さい未完了の主キーの手前で止める。
        $blockedBy = LedgerDeletion::query()
            ->whereNull('completed_at')
            ->where('id', '>', $lastId)
            ->min('id');

        $rows = LedgerDeletion::query()
            ->completed()
            ->where('id', '>', $lastId)
            ->when($blockedBy !== null, fn ($q) => $q->where('id', '<', $blockedBy))
            ->orderBy('id')
            ->limit($limit + 1)
            // スナップショットは添付の抽出テキストを含み大きい。要るのは版の番号だけなので DB で取り出す。
            ->select(['id', 'tenant_id', 'ledger_id', 'ledger_define_id', 'deleted_reason', 'deleted_at'])
            // 壊れた JSON の行が 1 つあると JSON_EXTRACT はクエリ全体を失敗させるため、JSON_VALID で守る。
            ->selectRaw("CASE WHEN JSON_VALID(ledger_snapshot) THEN JSON_UNQUOTE(JSON_EXTRACT(ledger_snapshot, '$.version')) END as snapshot_version")
            ->get();

        $hasMore = $rows->count() > $limit;
        $page = $rows->take($limit)->values();

        $data = $page->map(function (LedgerDeletion $deletion) {
            $version = is_numeric($deletion->snapshot_version) ? (int) $deletion->snapshot_version : 0;

            return [
                'deletion_id' => (int) $deletion->id,
                'record_id' => (int) $deletion->ledger_id,
                'tenant_id' => (string) $deletion->tenant_id,
                'ledger_define_id' => (int) $deletion->ledger_define_id,
                'deleted' => true,
                'deleted_reason' => $deletion->deleted_reason,
                'deleted_at' => $deletion->deleted_at?->toIso8601String(),
                'version' => $version,
                'transfer_version' => $this->builder->microEpoch($deletion->deleted_at),
            ];
        })->all();

        return [
            'data' => $data,
            'meta' => [
                'tenant_id' => (string) tenant()->getTenantKey(),
                'count' => count($data),
                'limit' => $limit,
                'has_more' => $hasMore,
                'next' => $hasMore ? ['last_id' => (int) $page->last()->id] : null,
                'next_run' => ['last_id' => $page->isEmpty() ? $lastId : (int) $page->last()->id],
                // 完了していない削除がこの主キーで止まっている。続きはその行が完了するまで返さない。
                // 止まったままの行は ledger:recover-interrupted-deletions が毎時片付ける（#493）。
                'blocked_by_incomplete_deletion_id' => $blockedBy !== null ? (int) $blockedBy : null,
                'document_id_format' => self::DOCUMENT_ID_FORMAT,
                'external_version_field' => self::EXTERNAL_VERSION_FIELD,
                'external_version_type' => self::EXTERNAL_VERSION_TYPE,
            ],
        ];
    }

    /**
     * 受け付ける条件の一覧と、（パターン、テナント）ごとの列名と型を返す（設計書 §4.10、§4.11）。
     *
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        $this->ensureTenant();

        $defines = LedgerDefine::query()
            ->whereIn('id', $this->settings->enabledDefineIds()->all())
            ->orderBy('id')
            ->get();
        $patterns = Tag::query()
            ->systemSourced()
            ->whereIn('ledger_define_id', $defines->pluck('id'))
            ->orderBy('id')
            ->get(['ledger_define_id', 'name'])
            ->unique('ledger_define_id')
            ->pluck('name', 'ledger_define_id');

        $byPattern = [];
        foreach ($defines as $define) {
            $pattern = $patterns->get($define->id);
            $key = $pattern ?? '';
            foreach ($this->builder->columnSchema($define) as $column) {
                $entry = $byPattern[$key][$column['name']] ?? ['name' => $column['name'], 'value_types' => [], 'types' => [], 'ledger_define_ids' => []];
                $entry['value_types'][] = $column['value_type'];
                $entry['types'][] = $column['type'];
                $entry['ledger_define_ids'][] = (int) $define->id;
                $byPattern[$key][$column['name']] = $entry;
            }
            $byPattern[$key] ??= [];
        }

        $columnsByPattern = collect($byPattern)->map(function (array $columns, string $pattern) {
            return [
                // 分類が付いていない定義は analytics_pattern が null の組として返す。
                'analytics_pattern' => $pattern === '' ? null : $pattern,
                'columns' => collect($columns)->map(function (array $entry) {
                    $valueTypes = array_values(array_unique($entry['value_types']));

                    return [
                        'name' => $entry['name'],
                        'value_types' => $valueTypes,
                        'types' => array_values(array_unique($entry['types'])),
                        // 同じ名前で型が違う列。受け側の 1 フィールドに収まらない。
                        'type_conflict' => count($valueTypes) > 1,
                        'ledger_define_ids' => array_values(array_unique($entry['ledger_define_ids'])),
                    ];
                })->values()->all(),
            ];
        })->values()->all();

        return [
            'tenant_id' => (string) tenant()->getTenantKey(),
            'endpoints' => [
                'ledgers' => ['parameters' => LedgerTransferRequest::allowedParameters()],
                'ledger_deletions' => ['parameters' => LedgerDeletionTransferRequest::allowedParameters()],
                'readable_folders' => ['parameters' => []],
                'schema' => ['parameters' => []],
            ],
            'unknown_parameters' => 'rejected',
            'document_id_format' => self::DOCUMENT_ID_FORMAT,
            'external_version_field' => self::EXTERNAL_VERSION_FIELD,
            'external_version_type' => self::EXTERNAL_VERSION_TYPE,
            'overlap_seconds' => $this->overlapSeconds(),
            'limit' => [
                'default' => (int) config('bi.ledger_transfer.default_limit', 100),
                'max' => (int) config('bi.ledger_transfer.max_limit', 1000),
            ],
            'transfer_enabled_define_count' => $defines->count(),
            'scope_hash' => $this->scopeHash($defines->pluck('id')->map(fn ($id) => (int) $id)->values()),
            'columns_by_pattern' => $columnsByPattern,
        ];
    }

    /**
     * 転送の対象の定義を、台帳定義、フォルダ、タグの条件で狭める。
     * 対象の外へは広げない（交わりだけを取る）。
     *
     * @param  Collection<int, int>  $defineIds
     * @param  array<string, mixed>  $params
     * @return Collection<int, int>
     */
    private function narrowDefineIds(Collection $defineIds, array $params): Collection
    {
        if (! empty($params['ledger_define_id'])) {
            $defineIds = $defineIds->intersect(array_map('intval', $params['ledger_define_id']));
        }

        if (! empty($params['folder_id'])) {
            $root = Folder::query()->find((int) $params['folder_id']);
            $folderIds = $root ? Folder::query()
                ->where('_lft', '>=', $root->_lft)
                ->where('_rgt', '<=', $root->_rgt)
                ->pluck('id') : collect();
            $inFolders = LedgerDefine::query()->whereIn('folder_id', $folderIds)->pluck('id')->map(fn ($id) => (int) $id);
            $defineIds = $defineIds->intersect($inFolders);
        }

        if (! empty($params['tags'])) {
            // 既存の検索 API と同じ AND 条件。分類のタグも条件に使える。
            $names = array_values(array_unique($params['tags']));
            $tagged = Tag::query()
                ->whereIn('name', $names)
                ->get(['ledger_define_id', 'name'])
                ->groupBy('ledger_define_id')
                ->filter(fn (Collection $tags) => $tags->pluck('name')->unique()->count() === count($names))
                ->keys()
                ->map(fn ($id) => (int) $id);
            $defineIds = $defineIds->intersect($tagged);
        }

        return $defineIds->values();
    }

    /**
     * 続きのページの条件。受け取った絞り込みを引き継ぎ、窓と続きの位置を固定する。
     * 配列の条件はカンマ区切りへ戻し、空の値は含めない。
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, string|null>  $window
     * @return array<string, int|string>
     */
    private function nextParams(array $params, array $window, int $lastId): array
    {
        $next = [];
        foreach (LedgerTransferRequest::allowedParameters() as $name) {
            $value = $params[$name] ?? null;
            if (is_array($value)) {
                $value = implode(',', $value);
            } elseif (is_bool($value)) {
                $value = $value ? 1 : 0;
            }
            if ($value !== null && $value !== '') {
                $next[$name] = $value;
            }
        }

        return array_filter(array_merge($next, $window, ['last_id' => $lastId]), fn ($v) => $v !== null && $v !== '');
    }

    /**
     * 転送の範囲と、レコードへ畳むメタデータの指紋。
     *
     * 増分の取得は台帳の updated_at だけを見る。定義を後から転送の対象にしたとき、
     * 定義名やフォルダ名、分類を変えたときは、既存のレコードの updated_at が動かず届かない。
     * この値が前回と違えば、ETL は updated_after を付けずに取り直す。
     *
     * @param  Collection<int, int>  $enabledDefineIds
     */
    private function scopeHash(Collection $enabledDefineIds): string
    {
        $defines = LedgerDefine::query()
            ->whereIn('id', $enabledDefineIds->all())
            ->orderBy('id')
            ->get(['id', 'title', 'folder_id', 'workflow_enabled', 'confidentiality_level', 'column_define'])
            ->map(fn (LedgerDefine $define) => [
                $define->id,
                $define->title,
                $define->folder_id,
                (bool) $define->workflow_enabled,
                $define->confidentiality_level,
                collect($define->column_define ?? [])->map(fn ($c) => [data_get($c, 'id'), data_get($c, 'name'), data_get($c, 'type')])->all(),
            ])
            ->all();
        // 転送の対象の定義が置かれたフォルダと、その祖先だけを含める。関係の無いフォルダの改名で取り直させない。
        $all = Folder::query()->get(['id', 'title', 'parent_id', 'confidentiality_level', '_lft', '_rgt']);
        $homes = $all->whereIn('id', collect($defines)->pluck(2)->unique()->all());
        $folders = $all
            ->filter(fn (Folder $f) => $homes->contains(fn (Folder $home) => $f->_lft <= $home->_lft && $f->_rgt >= $home->_rgt))
            ->sortBy('id')
            ->map(fn (Folder $folder) => [$folder->id, $folder->title, $folder->parent_id, $folder->confidentiality_level])
            ->values()
            ->all();
        $tags = Tag::query()->whereIn('ledger_define_id', $enabledDefineIds->all())->orderBy('id')
            ->get(['ledger_define_id', 'name', 'source'])
            ->map(fn (Tag $tag) => [$tag->ledger_define_id, $tag->name, $tag->source->value])
            ->all();

        return hash('sha256', json_encode([$defines, $folders, $tags], JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function limit(array $params): int
    {
        return (int) ($params['limit'] ?? config('bi.ledger_transfer.default_limit', 100));
    }

    private function overlapSeconds(): int
    {
        return max(0, (int) config('bi.ledger_transfer.overlap_seconds', 60));
    }

    private function ensureTenant(): void
    {
        if (! tenancy()->initialized) {
            throw new LogicException('LedgerTransferService はテナントの初期化後に呼んでください。');
        }
    }
}
