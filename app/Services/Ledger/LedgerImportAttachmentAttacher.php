<?php

namespace App\Services\Ledger;

use App\Enums\LedgerDiffChangeSource;
use App\Enums\LedgerImportAttachmentStatus;
use App\Models\AttachedFile;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\LedgerImportAttachment;
use App\Models\LedgerImportRun;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * CSV 取り込みの添付待ちを、管理者が置いたフォルダのファイルで片付ける（#498 §2.9、スプリント 4c）。
 *
 * `ledger-import:attach-files` コマンドの本体。呼び出し側はテナントを初期化しておくこと
 * （取り込みの検索は BelongsToTenant に頼り、フォルダのパスもそのテナントの ID から組む）。
 *
 * 守ること（メモ §12.6、§12.7 処置 3）:
 * - 読むフォルダは `imports/attach/{tenant_id}/{ledger_import_id}` の直下だけ。パスは ID から組み、利用者入力は使わない。
 * - レコードの状態、updated_at、作成者、更新者は変えない。changed_at は自動で進む。
 * - 版は 1 回の実行につき 1 レコード 1 つ（import_attach、import_row は 0）。
 * - 添付待ちのファイル名は content に入れない。添付を作った後の正規のハッシュ名だけを入れる。
 */
class LedgerImportAttachmentAttacher
{
    /** ledger_diffs.import_row の値。取り込みの特定の行に紐づかない版は 0（計画書 §2.3）。 */
    private const NO_IMPORT_ROW = 0;

    public function __construct(
        private readonly AttachmentStoreService $storeService,
        private readonly LedgerImportAttachmentReuseService $reuseService,
        private readonly LedgerImportRowClassifier $classifier,
    ) {}

    /**
     * この取り込みの添付待ちを置き場のファイルで片付ける。
     *
     * @return array{
     *     folder: string,
     *     files: int,
     *     subfolders: int,
     *     ignored_entries: int,
     *     targets: int,
     *     attached: int,
     *     reused: int,
     *     already_attached: int,
     *     missing: list<array{ledger_id: int, filename: string, reason: string}>,
     *     duplicate: list<array{ledger_id: int, filename: string}>,
     *     skipped_records: int,
     *     versions: int,
     *     rows: list<array{ledger_id: int, column_id: int, filename: string, outcome: string}>,
     *     failure: string|null
     * }
     */
    public function attach(LedgerImportRun $import, bool $dryRun): array
    {
        $folder = $this->folderPath($import);
        [$files, $subfolders, $ignored] = $this->scanFolder($folder);

        $result = [
            'folder' => $folder,
            'files' => count($files, COUNT_RECURSIVE) - count($files),
            'subfolders' => $subfolders,
            'ignored_entries' => $ignored,
            'targets' => 0,
            'attached' => 0,
            'reused' => 0,
            'already_attached' => 0,
            'missing' => [],
            'duplicate' => [],
            'skipped_records' => 0,
            'versions' => 0,
            'rows' => [],
            'failure' => null,
        ];

        $rows = LedgerImportAttachment::query()
            ->where('ledger_import_id', $import->id)
            ->whereIn('status', [
                LedgerImportAttachmentStatus::PENDING->value,
                LedgerImportAttachmentStatus::MISSING->value,
                LedgerImportAttachmentStatus::DUPLICATE->value,
            ])
            ->orderBy('id')
            ->get();
        $result['targets'] = $rows->count();

        $define = LedgerDefine::find($import->ledger_define_id);
        if ($define === null || $rows->isEmpty()) {
            return $result;
        }

        $ledgers = Ledger::query()->whereIn('id', $rows->pluck('ledger_id')->unique()->all())->get()->keyBy('id');
        $sources = AttachedFile::query()
            ->whereIn('id', $rows->pluck('source_attached_file_id')->filter()->unique()->all())
            ->get()
            ->keyBy('id');

        foreach ($rows->groupBy('ledger_id') as $ledgerId => $ledgerRows) {
            $ledger = $ledgers->get((int) $ledgerId);

            // 取り込みの後に消えた、または別の定義のレコードは、状態を変えずに飛ばす。
            if ($ledger === null || (int) $ledger->ledger_define_id !== (int) $define->id) {
                $result['skipped_records'] += $ledgerRows->count();
                foreach ($ledgerRows as $row) {
                    $result['rows'][] = $this->rowLine($row, 'skipped_record');
                }

                continue;
            }

            try {
                $this->processLedger($import, $define, $ledger, $ledgerRows->all(), $files, $sources->all(), $dryRun, $result);
            } catch (Throwable $e) {
                // それまでに確定したレコードの結果は残す。呼び出し側が後始末（キャッシュ破棄、活動記録）を行い、
                // 失敗として終える。このレコードで作った添付は processLedger() が消している。
                $result['failure'] = get_class($e).': '.mb_substr($e->getMessage(), 0, 300);

                break;
            }
        }

        return $result;
    }

    /**
     * 置き場のフォルダ（ディスク 'local' の相対パス）。テナント ID と取り込み ID だけから組む。
     */
    public function folderPath(LedgerImportRun $import): string
    {
        $tenantId = (string) $import->tenant_id;
        if ($tenantId === '' || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $tenantId) !== 1 || str_contains($tenantId, '..')) {
            throw new InvalidArgumentException('テナント ID がフォルダ名に使えない形です。');
        }

        return 'imports/attach/'.$tenantId.'/'.(int) $import->id;
    }

    /**
     * フォルダ直下のファイルを、正規化した名前ごとにまとめる。サブフォルダは読まず数える。
     *
     * Storage の列挙は使わない。local ディスクは既定でシンボリックリンクを禁止しており、
     * フォルダにリンクがあると列挙が例外を投げて落ちるため、ID から組んだ実パスを scandir で直下だけ読む。
     * ドットで始まる項目、シンボリックリンク、ディレクトリ以外の特殊ファイルは読まずに数える。
     *
     * @return array{0: array<string, array<string, string>>, 1: int, 2: int} [正規化名 => [実際の名前 => 実パス]、サブフォルダ数、無視した項目数]
     */
    private function scanFolder(string $folder): array
    {
        $files = [];
        $ignored = 0;
        $subfolders = 0;

        $directory = Storage::disk('local')->path($folder);
        if (! is_dir($directory) || is_link($directory)) {
            return [$files, $subfolders, $ignored];
        }

        $entries = scandir($directory);
        if ($entries === false) {
            throw new RuntimeException('置き場のフォルダを読めません。');
        }

        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $absolute = $directory.DIRECTORY_SEPARATOR.$name;

            // .DS_Store など。シンボリックリンクはフォルダの外を指しうるため読まない。
            if (str_starts_with($name, '.') || is_link($absolute)) {
                $ignored++;

                continue;
            }
            if (is_dir($absolute)) {
                $subfolders++;

                continue;
            }
            if (! is_file($absolute)) {
                $ignored++;

                continue;
            }
            $files[$this->classifier->normalizeAttachmentName($name)][$name] = $absolute;
        }

        return [$files, $subfolders, $ignored];
    }

    /**
     * 1 レコード分の添付待ちを片付ける。
     *
     * @param  list<LedgerImportAttachment>  $rows
     * @param  array<string, array<string, string>>  $files  正規化名 => [実際の名前 => 実パス]
     * @param  array<int, AttachedFile>  $sources
     * @param  array<string, mixed>  $result  参照渡し
     */
    private function processLedger(
        LedgerImportRun $import,
        LedgerDefine $define,
        Ledger $ledger,
        array $rows,
        array $files,
        array $sources,
        bool $dryRun,
        array &$result,
    ): void {
        // このレコードの集計だけを巻き戻せるよう、前の状態を控える（失敗、またはレコードが消えていたとき）。
        $snapshot = $result;
        $created = [];

        try {
            $this->processLedgerRows($import, $define, $ledger, $rows, $files, $sources, $dryRun, $result, $snapshot, $created);
        } catch (Throwable $e) {
            // 保存したファイルと AttachedFile を残すと、行は pending のまま再実行でまた増える。
            $this->discardCreated($created);
            $result = $snapshot;

            throw $e;
        }
    }

    /**
     * @param  list<LedgerImportAttachment>  $rows
     * @param  array<string, array<string, string>>  $files
     * @param  array<int, AttachedFile>  $sources
     * @param  array<string, mixed>  $result  参照渡し
     * @param  array<string, mixed>  $snapshot  このレコードに入る前の $result
     * @param  list<AttachedFile>  $created  参照渡し。このレコードで作った添付
     */
    private function processLedgerRows(
        LedgerImportRun $import,
        LedgerDefine $define,
        Ledger $ledger,
        array $rows,
        array $files,
        array $sources,
        bool $dryRun,
        array &$result,
        array $snapshot,
        array &$created,
    ): void {
        $content = is_array($ledger->content) ? $ledger->content : [];
        $rowUpdates = [];
        $additions = [];

        foreach ($rows as $row) {
            $columnId = (int) $row->column_id;
            $sameNameHash = $this->findSameNameHash($content[$columnId] ?? [], $row->filename);

            // 画面で先に同じ名前の添付が付いた行は、複製せずに片付いた扱いにする（メモ §12.7 処置 3）。
            if ((int) $row->source_attached_file_id === 0 && $sameNameHash !== null) {
                $existing = AttachedFile::query()
                    ->where('ledger_id', $ledger->id)
                    ->where('column_id', $columnId)
                    ->where('hashedbasename', $sameNameHash)
                    ->first();
                $rowUpdates[] = [$row, LedgerImportAttachmentStatus::ATTACHED, $existing->id ?? 0];
                $result['already_attached']++;
                $result['rows'][] = $this->rowLine($row, 'already_attached');

                continue;
            }

            if ((int) $row->source_attached_file_id !== 0) {
                $this->processReuseRow($define, $import, $ledger, $row, $sources, $dryRun, $rowUpdates, $additions, $created, $result);

                continue;
            }

            $normalized = $this->classifier->normalizeAttachmentName($row->filename);
            $candidates = $files[$normalized] ?? [];

            if ($candidates === []) {
                $rowUpdates[] = [$row, LedgerImportAttachmentStatus::MISSING, 0];
                $result['missing'][] = ['ledger_id' => (int) $ledger->id, 'filename' => $row->filename, 'reason' => 'not_found'];
                $result['rows'][] = $this->rowLine($row, 'missing');

                continue;
            }

            if (count($candidates) > 1) {
                $rowUpdates[] = [$row, LedgerImportAttachmentStatus::DUPLICATE, 0];
                $result['duplicate'][] = ['ledger_id' => (int) $ledger->id, 'filename' => $row->filename];
                $result['rows'][] = $this->rowLine($row, 'duplicate');

                continue;
            }

            if ($dryRun) {
                // 本番と同じく、同じレコード、同じ列の同じ名前の 2 行目は「先に添付済み」相当に数える。
                $content[$columnId] = is_array($content[$columnId] ?? null) ? $content[$columnId] : [];
                $content[$columnId]['dry-run:'.count($content[$columnId])] = $row->filename;
                $result['attached']++;
                $result['rows'][] = $this->rowLine($row, 'attach');

                continue;
            }

            $absolute = array_values($candidates)[0];
            $uploaded = new UploadedFile($absolute, $row->filename, null, null, true);
            $stored = $this->storeService->store($uploaded, (int) $define->id, $columnId, $row->filename);
            $attachedFile = $this->storeService->createRecord(
                $stored['attributes'], (int) $ledger->id, (int) $define->id, (int) $import->user_id, dispatch: false
            );
            $created[] = $attachedFile;

            $additions[] = ['column_id' => $columnId, 'hash' => $stored['hashedBaseName'], 'name' => $row->filename, 'meta' => null];
            // 同じレコード、同じ列、同じ名前の別の行が続いても二重に付けない。
            $content[$columnId][$stored['hashedBaseName']] = $row->filename;
            $rowUpdates[] = [$row, LedgerImportAttachmentStatus::ATTACHED, (int) $attachedFile->id];
            $result['attached']++;
            $result['rows'][] = $this->rowLine($row, 'attach');
        }

        if ($dryRun) {
            return;
        }

        // commitLedger() はレコードを保存した時点で $created を空にする。保存後の失敗で、
        // content が指す添付を消さないためである。抽出の投入には保存前の一覧を使う。
        $toDispatch = $created;
        $outcome = $this->commitLedger($import, $define, $ledger, $rowUpdates, $additions, $created);

        if ($outcome === 'gone') {
            // 書く直前にレコードが消えていた。作った添付を捨て、このレコードの行は状態を変えずに飛ばす。
            $this->discardCreated($created);
            $created = [];
            $result = $snapshot;
            $result['skipped_records'] += count($rows);
            foreach ($rows as $row) {
                $result['rows'][] = $this->rowLine($row, 'skipped_record');
            }

            return;
        }

        if ($outcome === 'version') {
            $result['versions']++;
        }

        // レコードは保存済みなので、投入の失敗で添付を消したり集計を巻き戻したりしない。
        // 投入できなかった添付は、既存の抽出のやり直し（AttachedFile::retryProcessing()）で拾える。
        // 保存後に控えの更新が失敗した場合はここへ届かず、再実行も「先に添付済み」になって投入しない。
        // その添付も同じやり直しで拾う（まれな二重の失敗のため、集計の巻き戻しとあわせて既知の制限とする）。
        foreach ($toDispatch as $attachedFile) {
            try {
                $this->storeService->dispatchProcessing($attachedFile);
            } catch (Throwable $e) {
                Log::warning('[ledger-import:attach-files] 抽出の投入に失敗した', [
                    'attached_file_id' => $attachedFile->id,
                    'ledger_id' => $ledger->id,
                    'error' => get_class($e).': '.mb_substr($e->getMessage(), 0, 300),
                ]);
            }
        }
    }

    /**
     * 付け直しの控え（source_attached_file_id が 0 でない）を、フォルダではなく複製元から作り直す。
     *
     * @param  array<int, AttachedFile>  $sources
     * @param  list<array{0: LedgerImportAttachment, 1: LedgerImportAttachmentStatus, 2: int}>  $rowUpdates  参照渡し
     * @param  list<array{column_id: int, hash: string, name: string, meta: array<string, mixed>|null}>  $additions  参照渡し
     * @param  list<AttachedFile>  $created  参照渡し
     * @param  array<string, mixed>  $result  参照渡し
     */
    private function processReuseRow(
        LedgerDefine $define,
        LedgerImportRun $import,
        Ledger $ledger,
        LedgerImportAttachment $row,
        array $sources,
        bool $dryRun,
        array &$rowUpdates,
        array &$additions,
        array &$created,
        array &$result,
    ): void {
        $columnId = (int) $row->column_id;
        $newHash = (string) $row->hashedbasename;

        // 複製までは済んでいて控えの更新だけが残った場合（途中で止まったやり直し）。
        $already = $newHash === '' ? null : AttachedFile::query()
            ->where('ledger_id', $ledger->id)
            ->where('hashedbasename', $newHash)
            ->first();
        if ($already !== null) {
            $rowUpdates[] = [$row, LedgerImportAttachmentStatus::ATTACHED, (int) $already->id];
            $result['reused']++;
            $result['rows'][] = $this->rowLine($row, 'reuse');

            return;
        }

        $source = $sources[(int) $row->source_attached_file_id] ?? null;
        // 複製元が同じ台帳定義にあり、実体が保管領域に残っているときだけ複製する（定義の外へは写さない）。
        $usable = $source !== null
            && (int) $source->ledger_define_id === (int) $define->id
            && $newHash !== ''
            && (string) $source->path !== ''
            && Storage::disk('public')->exists($source->path);

        if (! $usable) {
            $rowUpdates[] = [$row, LedgerImportAttachmentStatus::MISSING, 0];
            $result['missing'][] = ['ledger_id' => (int) $ledger->id, 'filename' => $row->filename, 'reason' => 'source_gone'];
            $result['rows'][] = $this->rowLine($row, 'missing');

            return;
        }

        if ($dryRun) {
            $result['reused']++;
            $result['rows'][] = $this->rowLine($row, 'reuse');

            return;
        }

        $duplicated = $this->reuseService->duplicate(
            $source, $define, (int) $ledger->id, $columnId, (int) $import->user_id, $newHash
        );
        $newFile = $duplicated['attachedFile'];
        $created[] = $newFile;

        // 抽出の本文は、複製元がまだ使える状態のときだけ写す（再抽出に回したものは自分で書く）。
        $meta = ['meta' => ['content' => '']];
        if (! $duplicated['reprocessed']) {
            $sourceLedger = Ledger::find((int) $source->ledger_id);
            $meta = $sourceLedger?->content_attached[$source->column_id][$source->hashedbasename] ?? $meta;
        }

        $additions[] = ['column_id' => $columnId, 'hash' => $newHash, 'name' => $row->filename, 'meta' => is_array($meta) ? $meta : ['meta' => ['content' => '']]];
        $rowUpdates[] = [$row, LedgerImportAttachmentStatus::ATTACHED, (int) $newFile->id];
        $result['reused']++;
        $result['rows'][] = $this->rowLine($row, 'reuse');
    }

    /**
     * 控えの更新とレコードの書き換え、版の作成を 1 つのトランザクションで行う。
     *
     * 状態、updated_at、作成者、更新者は書き換えない。版の status は今の状態のままにし、
     * 承認の経過（点検者、承認者、完了したロール）は直前の版から引き継ぐ。
     *
     * @param  list<array{0: LedgerImportAttachment, 1: LedgerImportAttachmentStatus, 2: int}>  $rowUpdates
     * @param  list<array{column_id: int, hash: string, name: string, meta: array<string, mixed>|null}>  $additions
     * @param  list<AttachedFile>  $created  参照渡し。レコードを保存した時点で空にする（保存後の失敗で捨てさせない）
     * @return 'version'|'none'|'gone' 版を作った、書き換え無し、書く直前にレコードが消えていた
     */
    private function commitLedger(LedgerImportRun $import, LedgerDefine $define, Ledger $ledger, array $rowUpdates, array $additions, array &$created): string
    {
        return DB::transaction(function () use ($import, $define, $ledger, $rowUpdates, $additions, &$created): string {
            if ($additions === []) {
                $this->saveRowUpdates($rowUpdates);

                return 'none';
            }

            // 画面の編集と行き違わないよう、書く直前に最新を引いて足す。
            $fresh = Ledger::query()->whereKey($ledger->id)->lockForUpdate()->first();
            if ($fresh === null) {
                return 'gone';
            }

            $content = is_array($fresh->content) ? $fresh->content : [];
            $contentAttached = $this->fillColumns(is_array($fresh->content_attached) ? $fresh->content_attached : [], $define);

            foreach ($additions as $addition) {
                $columnId = $addition['column_id'];
                $content[$columnId] = is_array($content[$columnId] ?? null) ? $content[$columnId] : [];
                $content[$columnId][$addition['hash']] = $addition['name'];
                // AsColumnArrayJson::set() は 1 階層目を詰め直すため、0 から隙間なく埋めた配列に足す。
                $contentAttached[$columnId][$addition['hash']] = $addition['meta'];
            }

            $previous = $fresh->latest_diff_id ? LedgerDiff::find($fresh->latest_diff_id) : null;
            $newVersion = (int) $fresh->version + 1;

            // ledgers と ledger_diffs は Mroonga でトランザクションが効かない。落ちたときに食い違いにくいよう、
            // 版を先に作り、レコードは content、content_attached、version、latest_diff_id を 1 回の保存で書く。
            // 版だけが残る失敗はあっても、レコードが存在しない版を指す状態にはならない。
            $fresh->setRelation('define', $define);
            $fresh->fill(['content' => $content, 'content_attached' => $contentAttached]);

            $diff = LedgerDiff::create(array_merge(
                $this->carriedWorkflowFields($previous),
                [
                    'ledger_id' => $fresh->id,
                    'content' => $fresh->content,
                    'column_define' => $define->column_define,
                    'ledger_define_id' => $define->id,
                    'creator_id' => $fresh->creator_id,
                    'modifier_id' => $import->user_id,
                    'status' => $fresh->status,
                    'version' => $newVersion,
                    'change_source' => LedgerDiffChangeSource::IMPORT_ATTACH,
                    'ledger_import_id' => $import->id,
                    'import_row' => self::NO_IMPORT_ROW,
                ]
            ));

            // updated_at と更新者は CSV と利用者が決めた業務の値。添付は取り込みの続きなので上書きしない。
            $fresh->version = $newVersion;
            $fresh->latest_diff_id = $diff->id;
            $fresh->timestamps = false;
            $fresh->disableLogging();
            $fresh->save();
            $fresh->timestamps = true;

            // ここから先の失敗では、作った添付を捨ててはいけない。content が既にそれを指している
            // （ledgers は Mroonga で、例外でも保存は巻き戻らない）。控えが pending のまま残っても、
            // 再実行は content の同じ名前を見て「先に添付済み」として片付ける。
            $created = [];

            // 控えはレコードの保存が成功した後に更新する。先に更新すると、保存に失敗したとき
            // 添付があるのに content に入らない行が片付いた扱いになり、再実行の対象から外れる。
            $this->saveRowUpdates($rowUpdates);

            return 'version';
        });
    }

    /**
     * このレコードで作った AttachedFile と、保存したファイル（public ディスク、VLM の画像）を消す。
     *
     * @param  list<AttachedFile>  $created
     */
    private function discardCreated(array $created): void
    {
        foreach ($created as $attachedFile) {
            try {
                $public = Storage::disk('public');
                foreach ([$attachedFile->path, $attachedFile->original_file_path] as $path) {
                    if (is_string($path) && $path !== '') {
                        $public->delete($path);
                    }
                }
                if ($attachedFile->hashedbasename !== '' && $attachedFile->tenant_id) {
                    Storage::disk('local')->deleteDirectory('tenants/'.$attachedFile->tenant_id.'/Ledger/vlm-images/'.$attachedFile->hashedbasename);
                }
                $attachedFile->forceDelete();
            } catch (Throwable) {
                // 後始末の失敗で元の例外を隠さない。残ったものは使われない添付として runbook に記す。
            }
        }
    }

    /**
     * @param  list<array{0: LedgerImportAttachment, 1: LedgerImportAttachmentStatus, 2: int}>  $rowUpdates
     */
    private function saveRowUpdates(array $rowUpdates): void
    {
        foreach ($rowUpdates as [$row, $status, $attachedFileId]) {
            $row->status = $status;
            $row->attached_file_id = $attachedFileId;
            $row->save();
        }
    }

    /**
     * 直前の版から引き継ぐ承認の経過。
     *
     * ledger_diffs は Mroonga のため、NULL の日時は零値（0000-00-00）で返る。Carbon に通すと
     * 年が 1 未満になり、strict モードの INSERT で拒否されるため、零値は null に戻す。
     * inspector_id と approver_id は NOT NULL の 0 が「未設定」で、そのまま写してよい。
     *
     * @return array<string, mixed>
     */
    private function carriedWorkflowFields(?LedgerDiff $previous): array
    {
        if ($previous === null) {
            return ['completed_inspector_role_ids' => [], 'completed_approver_role_ids' => []];
        }

        $fields = $previous->only([
            'inspector_id', 'approver_id', 'comments', 'completed_inspector_role_ids', 'completed_approver_role_ids',
        ]);

        foreach (['requested_at', 'inspected_at', 'approved_at', 'returned_at'] as $column) {
            $raw = $previous->getRawOriginal($column);
            $isZero = ! is_string($raw) || $raw === '' || str_starts_with($raw, '0000-00-00');
            $fields[$column] = $isZero ? null : $previous->{$column};
        }

        return $fields;
    }

    /**
     * 列 0 から最大の列 ID まで隙間なく埋める（Mroonga のベクターカラム対策。LedgerImportWriter と同じ）。
     *
     * @param  array<int, mixed>  $contentAttached
     * @return array<int, array<string, mixed>>
     */
    private function fillColumns(array $contentAttached, LedgerDefine $define): array
    {
        $max = (int) $define->column_define->max('id');
        $filled = [];
        for ($columnId = 0; $columnId <= $max; $columnId++) {
            $filled[$columnId] = is_array($contentAttached[$columnId] ?? null) ? $contentAttached[$columnId] : [];
        }

        return $filled;
    }

    /**
     * 列の content（ハッシュ名 => 元の名前）に、同じ元の名前（NFC、大文字小文字を区別しない）があればそのハッシュ名。
     */
    private function findSameNameHash(mixed $columnContent, string $filename): ?string
    {
        if (! is_array($columnContent)) {
            return null;
        }

        $wanted = $this->classifier->normalizeAttachmentName($filename);
        foreach ($columnContent as $hash => $name) {
            if (is_string($name) && $this->classifier->normalizeAttachmentName($name) === $wanted) {
                return (string) $hash;
            }
        }

        return null;
    }

    /**
     * @return array{ledger_id: int, column_id: int, filename: string, outcome: string}
     */
    private function rowLine(LedgerImportAttachment $row, string $outcome): array
    {
        return [
            'ledger_id' => (int) $row->ledger_id,
            'column_id' => (int) $row->column_id,
            'filename' => $row->filename,
            'outcome' => $outcome,
        ];
    }
}
