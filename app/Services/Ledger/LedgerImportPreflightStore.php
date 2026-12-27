<?php

namespace App\Services\Ledger;

use Illuminate\Support\Facades\Cache;

/**
 * 取り込み前の確認（LedgerImportPreflight）を裏の処理で動かすときの、結果の置き場（#637）。
 *
 * 画面（ImportDrawer）が確認を依頼してから、ジョブが終わるまでの状態と結果を、キャッシュに短い間だけ置く。
 * 取り込みの記録（ledger_imports）は取り込みを始めたときに作るので、確認の結果はそこへ入れない。
 *
 * 鍵にテナント、取り込み先の定義、利用者、確認の ID（画面だけが知る乱数）を含める。
 * 別の定義や別の利用者の結果は、鍵が違うので読めない。読めたとしても、中の結びつき
 * （テナント、定義、利用者、取り込み方、ファイルの中身のハッシュ）が今の画面と合わなければ使わない。
 */
class LedgerImportPreflightStore
{
    /** 結果を残す秒数。確認から取り込みを始めるまでの猶予で、長く置く意味はない。 */
    public const TTL_SECONDS = 3600;

    /** 取り込める行数の上限（見出しを除く）。画面の文言「最大 10万行」と同じ数。画面もジョブもこの数で断る。 */
    public const MAX_ROWS = 100000;

    /**
     * 上限の行数。ジョブの照合で使う。試験が小さな値に替えられるよう、設定（ledgerleap.import.max_rows）を先に読む。
     */
    public static function maxRows(): int
    {
        return (int) config('ledgerleap.import.max_rows', self::MAX_ROWS);
    }

    /** 依頼を出した、ワーカーがまだ取っていない。 */
    public const STATUS_PENDING = 'pending';

    /** ワーカーが確認を始めた。始めた時刻（started_at）を持つ。 */
    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    /**
     * @return array{tenant_id: string, ledger_define_id: int, user_id: int, mode: int, file_hash: string}
     */
    public static function binding(string $tenantId, int $ledgerDefineId, int $userId, int $mode, string $fileHash): array
    {
        return [
            'tenant_id' => $tenantId,
            'ledger_define_id' => $ledgerDefineId,
            'user_id' => $userId,
            'mode' => $mode,
            'file_hash' => $fileHash,
        ];
    }

    private static function key(string $tenantId, int $ledgerDefineId, int $userId, string $checkId): string
    {
        return "import-preflight:{$tenantId}:{$ledgerDefineId}:{$userId}:{$checkId}";
    }

    /**
     * 確認を依頼した印を置く。
     *
     * @param  array<string, mixed>  $binding  {@see binding()}
     */
    public function begin(string $checkId, array $binding): void
    {
        $this->put($checkId, $binding, ['status' => self::STATUS_PENDING, 'binding' => $binding]);
    }

    /**
     * ワーカーが確認を始めた印を置く。画面が待つ期限を、順番待ちの間は進めず、ここから数えるため。
     *
     * @param  array<string, mixed>  $binding
     */
    public function running(string $checkId, array $binding): void
    {
        $this->put($checkId, $binding, ['status' => self::STATUS_RUNNING, 'binding' => $binding, 'started_at' => now()->timestamp]);
    }

    /**
     * 確認が終わった結果を置く。
     *
     * @param  array<string, mixed>  $binding
     * @param  array<string, mixed>  $result  counts、owner_change_samples、duplicate_samples、target_samples、check_csv、row_count
     */
    public function done(string $checkId, array $binding, array $result): void
    {
        $this->put($checkId, $binding, ['status' => self::STATUS_DONE, 'binding' => $binding, 'result' => $result]);
    }

    /**
     * 確認が失敗した印を置く。
     *
     * @param  array<string, mixed>  $binding
     * @param  string  $reason  too_many_rows（上限超え）か unreadable（読めなかった）
     */
    public function failed(string $checkId, array $binding, string $reason = 'unreadable'): void
    {
        $this->put($checkId, $binding, ['status' => self::STATUS_FAILED, 'binding' => $binding, 'reason' => $reason]);
    }

    /**
     * 結びつきが今の画面と一致する記録だけを返す。無い、期限切れ、結びつきの不一致は null。
     *
     * @param  array<string, mixed>  $expected  {@see binding()}
     * @return array{status: string, binding: array<string, mixed>, result?: array<string, mixed>, reason?: string, started_at?: int}|null
     */
    public function read(string $checkId, array $expected): ?array
    {
        $record = Cache::get(self::key($expected['tenant_id'], $expected['ledger_define_id'], $expected['user_id'], $checkId));

        if (! is_array($record) || ($record['binding'] ?? null) !== $expected) {
            return null;
        }

        return $record;
    }

    /**
     * 取り込み方とファイルを知らない読み手（確認結果の CSV の受け取り）が、テナント、定義、利用者だけで引く。
     *
     * @return array{status: string, binding: array<string, mixed>, result?: array<string, mixed>, reason?: string, started_at?: int}|null
     */
    public function find(string $checkId, string $tenantId, int $ledgerDefineId, int $userId): ?array
    {
        $record = Cache::get(self::key($tenantId, $ledgerDefineId, $userId, $checkId));
        $binding = is_array($record) ? ($record['binding'] ?? null) : null;

        if (! is_array($binding)
            || [$binding['tenant_id'] ?? null, $binding['ledger_define_id'] ?? null, $binding['user_id'] ?? null] !== [$tenantId, $ledgerDefineId, $userId]) {
            return null;
        }

        return $record;
    }

    public function forget(string $checkId, array $binding): void
    {
        Cache::forget(self::key($binding['tenant_id'], $binding['ledger_define_id'], $binding['user_id'], $checkId));
    }

    /**
     * @param  array<string, mixed>  $binding
     * @param  array<string, mixed>  $record
     */
    private function put(string $checkId, array $binding, array $record): void
    {
        Cache::put(
            self::key($binding['tenant_id'], $binding['ledger_define_id'], $binding['user_id'], $checkId),
            $record,
            self::TTL_SECONDS,
        );
    }
}
