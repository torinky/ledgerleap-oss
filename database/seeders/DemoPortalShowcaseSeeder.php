<?php

namespace Database\Seeders;

use App\Enums\WorkflowStatus;
use App\Models\FavoriteFolder;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * マイポータル v2 の実機確認用に、「待っている作業」「チームの作業」「お気に入りのフォルダー」の材料を足す。
 *
 * 経費申請の記録の content[0]（申請番号）が `EXP-P001` から始まるものを印にし、何度流しても増えない。
 * 差し戻しの履歴は WorkflowService::returnToDraft と同じ列の埋め方にする。
 * ledgers / ledger_diffs は Mroonga でトランザクションが効かないので、diff を先に作り、Ledger の latest_diff_id を後で合わせる。
 *
 * 実行: ./vendor/bin/sail artisan db:seed --class=DemoPortalShowcaseSeeder（DemoPhase1ExtensionSeeder の後）
 */
class DemoPortalShowcaseSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::where('id', 'demo-tenant')->first();
        if (! $tenant) {
            $this->command->error('Tenant "demo-tenant" not found. Run DemoMinimalSeeder first.');

            return;
        }
        tenancy()->initialize($tenant);

        $users = User::whereIn('email', [
            'sales1@example.com', 'inspector1@example.com', 'approver1@example.com',
        ])->get()->keyBy('email');
        $define = LedgerDefine::where('title', '[DEMO] 経費申請')->first();

        if ($users->count() < 3 || ! $define) {
            $this->command->error('Run DemoPhase1ExtensionSeeder first (users or 経費申請 not found).');

            return;
        }

        $sales = $users['sales1@example.com'];
        $inspector = $users['inspector1@example.com'];
        $approver = $users['approver1@example.com'];

        $this->ledger($define, 'EXP-P001', $sales, WorkflowStatus::PENDING_INSPECTION, 2, '交通費', 4800,
            '得意先への訪問の電車代です。', inspector: $inspector, requestedDaysAgo: 2);
        $this->ledger($define, 'EXP-P002', $sales, WorkflowStatus::PENDING_INSPECTION, 20, '会議費', 12600,
            '四半期の営業会議の弁当代です。', inspector: $inspector, requestedDaysAgo: 20);
        $this->ledger($define, 'EXP-P003', $sales, WorkflowStatus::PENDING_APPROVAL, 3, '宿泊費', 17000,
            '大阪支社での合同会議の宿泊費です。', inspector: $inspector, approver: $approver, requestedDaysAgo: 4);
        $this->ledger($define, 'EXP-P004', $sales, WorkflowStatus::DRAFT, 1, '交際費', 32000,
            '新規のお客様との会食費です。', inspector: $inspector, returnedBy: $inspector,
            returnReason: '領収書の宛名が個人名になっています。会社名で発行し直したものを添付して、もう一度出してください。参加者の人数も用途説明に書き足してください。');

        $this->favorite($sales, ['営業部', '全社共通']);
        $this->favorite($inspector, ['申請書', '全社共通']);

        $this->command->info('DemoPortalShowcaseSeeder: done.');
    }

    private function ledger(
        LedgerDefine $define,
        string $number,
        User $creator,
        WorkflowStatus $status,
        int $updatedDaysAgo,
        string $type,
        int $amount,
        string $description,
        ?User $inspector = null,
        ?User $approver = null,
        int $requestedDaysAgo = 0,
        ?User $returnedBy = null,
        ?string $returnReason = null,
    ): void {
        $found = Ledger::where('ledger_define_id', $define->id)->get()
            ->filter(fn (Ledger $l) => ($l->content[0] ?? null) === $number);
        if ($found->contains(fn (Ledger $l) => (int) $l->latest_diff_id > 0)) {
            return;
        }
        // diff を作る前に止まった行（Mroonga はロールバックしない）は消して作り直す。
        $found->each->delete();

        $updated = now()->subDays($updatedDaysAgo);
        $content = [0 => $number, 1 => now()->subDays($updatedDaysAgo + 1)->format('Y-m-d'), 2 => $type, 3 => $amount, 4 => $description, 5 => []];
        // Mroonga は NULL の日時を 0000-00-00 で返す。ここで作る行は日時を明示するか null で書く。
        $requestedAt = $status === WorkflowStatus::DRAFT && ! $returnedBy ? null : now()->subDays($requestedDaysAgo);

        $ledger = Ledger::withoutTimestamps(fn () => Ledger::create([
            'ledger_define_id' => $define->id,
            'creator_id' => $creator->id,
            'modifier_id' => $creator->id,
            'status' => $status,
            'content' => $content,
            'created_at' => $updated->copy()->subDay(),
            'updated_at' => $updated,
        ]));

        $diff = LedgerDiff::withoutTimestamps(fn () => LedgerDiff::create([
            'ledger_id' => $ledger->id,
            'content' => '',
            'column_define' => '',
            'ledger_define_id' => $define->id,
            'creator_id' => $creator->id,
            'modifier_id' => $returnedBy?->id ?? $creator->id,
            'status' => $status,
            'version' => $ledger->fresh()->version ?? 1,
            'inspector_id' => $inspector?->id,
            'approver_id' => $approver?->id,
            'requested_at' => $requestedAt,
            'inspected_at' => $status === WorkflowStatus::PENDING_APPROVAL ? now()->subDays($requestedDaysAgo - 1) : null,
            'approved_at' => null,
            'returned_at' => $returnedBy ? $updated : null,
            'comments' => $returnReason,
            'completed_inspector_role_ids' => [],
            'completed_approver_role_ids' => [],
            'created_at' => $updated,
            'updated_at' => $updated,
        ]));

        Ledger::withoutTimestamps(fn () => $ledger->update(['latest_diff_id' => $diff->id, 'updated_at' => $updated]));
        $this->command->info("   ✓ {$number} ({$status->value})");
    }

    /** @param  list<string>  $titles */
    private function favorite(User $user, array $titles): void
    {
        foreach ($titles as $title) {
            $folder = Folder::where('title', $title)->first();
            if (! $folder) {
                $this->command->warn("   folder not found: {$title}");

                continue;
            }
            FavoriteFolder::firstOrCreate(['user_id' => $user->id, 'folder_id' => $folder->id]);
        }
    }
}
