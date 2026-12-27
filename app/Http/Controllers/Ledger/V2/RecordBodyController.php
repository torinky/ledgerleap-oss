<?php

namespace App\Http\Controllers\Ledger\V2;

use App\Models\Ledger;
use App\Services\Ledger\RecordActions;
use App\Services\Ledger\RecordBody;
use App\Services\PortalIntroProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 記録の本文を返す口（#553 S1、計画 §2.2・§2.3）。
 *
 * `GET /{tenant}/ledger-v2/record-bodies`。一覧の初回描画では本文を描かず、行を初めて開いたときに
 * この口へ取りに行く。テナントはルートのグループのミドルウェア（InitializeTenancyByPath、
 * EnsureAuthenticatedUserHasCurrentTenantAccess、EnsureFeatureEnabled:ledger_v2）が初期化・検査する。
 * ここでは記録ごとにテナント境界と閲覧権限（ledgerView）を確かめ、閲覧できない記録はエラーにせず
 * `bodies` から外す。
 */
class RecordBodyController
{
    public function __invoke(Request $request, RecordBody $recordBody): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['integer'],
            'variant' => ['nullable', 'string', 'in:row,reader'],
            'highlight' => ['nullable', 'string', 'max:200'],
        ]);

        $variant = $validated['variant'] ?? 'row';
        $highlight = $validated['highlight'] ?? null;
        $tenantKey = tenant()->getTenantKey();

        // 暗黙のルートモデル結合は使わない（結合はテナント初期化より前に走る）。ID で引き、
        // 記録ごとにテナント境界と閲覧権限を確かめる（§2.3）。
        $ledgers = Ledger::query()
            ->whereKey($validated['ids'])
            ->with(['define', 'modifier', 'latestDiff.inspector', 'latestDiff.approver', 'latestDiff.modifier'])
            ->get();

        $bodies = [];
        foreach ($ledgers as $ledger) {
            if ((string) $ledger->tenant_id !== (string) $tenantKey) {
                continue;
            }

            if (! $request->user()->can('ledgerView', $ledger->define)) {
                continue;
            }

            $bodies[(string) $ledger->id] = [
                'version' => (int) $ledger->version,
                'html' => view('components.ledger-v2.record-body', [
                    'body' => $recordBody->forRecord($ledger, $variant, $highlight),
                    'variant' => $variant,
                    'tenantId' => $tenantKey,
                ])->render(),
                // 読むドロワーの操作の帯。この利用者に出してよい操作（サーバーが状態と権限で決める）。
                // 押したときの実行は、WorkflowService が改めて判定する（出した後に状態が変わっても、実行は止まる）。
                'actions' => $variant === 'reader' ? app(RecordActions::class)->forUser($request->user(), $ledger) : [],
            ];
        }

        // 読むドロワーも、レコードを開いたことに数える（マイポータルの「はじめに」。書くのは最初の 1 度だけ）。
        if ($variant === 'reader' && $bodies !== []) {
            app(PortalIntroProgress::class)->complete($request->user(), PortalIntroProgress::RECORD);
        }

        return response()
            ->json(['bodies' => $bodies])
            ->header('Cache-Control', 'private, no-store');
    }
}
