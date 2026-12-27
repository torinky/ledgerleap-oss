<?php

namespace Tests\Feature\Support;

use App\Models\Folder;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Folder\FolderBranchIndexBuilder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

/**
 * 絞り込み索引が実運用規模でも線形であることを固定する（ADD-20c §4.3 / Issue #362）。
 *
 * `TreeTest::it_keeps_the_filter_index_linear_in_folder_count` も同じ性質を見るが、
 * そちらは setUp の 15 フォルダ程度で、線形性が崩れる規模には届かない。
 * 本テストは 341 / 781 / 1,365 フォルダの合成ツリーへ出荷する builder をかけ、
 * 1 フォルダあたりのバイト数がフォルダ数によって変わらないことを assert する。
 *
 * **実行するたび §4.3 の表を出力する。** 索引の形を変えたらこの出力で測り直し、
 * `内部の設計メモ` §4.3 を更新する。
 * IMP-10 以前は各行が「自身＋全祖先＋全子孫」を連結していたため、ここが線形にならなかった。
 */
class FolderBranchIndexScaleTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    protected Tenant $tenant;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = Tenant::factory()->create([
            'id' => 'measure-'.uniqid('', true),
            'name' => 'Measure Tenant',
        ]);

        $this->tenant->run(function () {
            $this->user = User::factory()->create(['email' => 'm-'.uniqid('', true).'@example.com']);
        });

        tenancy()->initialize($this->tenant);
    }

    #[Test]
    public function it_measures_the_filter_index_size(): void
    {
        $rows = [];

        foreach ([[4, 5], [5, 5], [4, 6]] as [$branching, $depth]) {
            $rows[] = $this->measure($branching, $depth);
        }

        echo "\n\n| フォルダ数 | Phase 3 の形 | Phase 4 の形 | 倍率 | 1 フォルダあたり | 最長の 1 行 |\n";
        echo "|---|---|---|---|---|---|\n";

        foreach ($rows as $r) {
            printf(
                "| %s | %s KB | %s KB | x%.2f | %d B | %s KB |\n",
                number_format($r['folders']),
                number_format($r['phase3'] / 1024, 1),
                number_format($r['phase4'] / 1024, 1),
                $r['phase4'] / $r['phase3'],
                (int) round($r['phase4'] / $r['folders']),
                number_format($r['longest'] / 1024, 1),
            );
        }

        echo "\n";

        // 線形であることの確認: 1 フォルダあたりのバイト数が一定に収まる。
        $perFolder = array_map(fn ($r) => $r['phase4'] / $r['folders'], $rows);
        $this->assertLessThan(
            1.15,
            max($perFolder) / min($perFolder),
            '1 フォルダあたりのバイト数がフォルダ数によって変わってはならない'
        );
    }

    /**
     * @return array{folders: int, phase3: int, phase4: int, longest: int}
     */
    private function measure(int $branching, int $depth): array
    {
        DB::table('folders')->where('tenant_id', $this->tenant->id)->delete();

        // 合成ツリーを一括で入れる。NestedSet の列は索引の構築に使わないため 0 で埋める。
        //
        // プライマリキーはハードコードせず auto_increment に任せる。PK を 1..N で
        // 明示挿入すると、serial 実行時に他テストが残した folders 行（id=1 等）と
        // 衝突して Duplicate entry で失敗するためである（Issue #398）。
        $now = now();
        $rows = [];
        $parentLogicalId = []; // 挿入順 index => 論理的な親 id（親が無ければ null）
        $build = function (int $level, ?int $logicalParentId) use (&$build, &$rows, &$parentLogicalId, $branching, $depth, $now) {
            $logicalId = count($rows) + 1;
            $rows[] = [
                'title' => "営業部門支店{$logicalId}",
                'parent_id' => null,
                'tenant_id' => $this->tenant->id,
                'creator_id' => $this->user->id,
                'modifier_id' => $this->user->id,
                '_lft' => 0,
                '_rgt' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $parentLogicalId[] = $logicalParentId;

            if ($level < $depth) {
                for ($i = 0; $i < $branching; $i++) {
                    $build($level + 1, $logicalId);
                }
            }
        };
        $build(1, null);

        // 挿入して実 ID を採番する。MySQL の複数行 INSERT は連番になるため、
        // チャンク先頭の lastInsertId から各行の実 ID を計算できる。
        $actualIds = [];
        $offset = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('folders')->insert($chunk);
            $first = (int) DB::getPdo()->lastInsertId();
            foreach ($chunk as $i => $_) {
                $actualIds[$offset + $i] = $first + $i;
            }
            $offset += count($chunk);
        }

        // parent_id を実 ID へ解決する（論理 id は挿入順で 1 始まりの連番）。
        foreach ($parentLogicalId as $index => $logicalParentId) {
            if ($logicalParentId === null) {
                continue;
            }

            DB::table('folders')->where('id', $actualIds[$index])->update([
                'parent_id' => $actualIds[$logicalParentId - 1],
            ]);
        }

        $all = Folder::query()->withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->get();
        $byParent = $all->groupBy('parent_id');

        foreach ($all as $folder) {
            $folder->setRelation('children', $byParent->get($folder->id, collect())->values());
        }

        $roots = $all->whereNull('parent_id')->values();

        // 追加語は全フォルダが持つ。台帳定義 2 件、タグは合計 5 件（§4.3 と同条件）。
        $scopeIndex = [];

        foreach ($all as $folder) {
            $scopeIndex[$folder->id] = [
                ['name' => "月次営業日報{$folder->id}", 'records' => 41, 'tags' => ['営業', '日次']],
                ['name' => "四半期見積書{$folder->id}", 'records' => 15, 'tags' => ['金額', '要確認', '承認待ち']],
            ];
        }

        $index = FolderBranchIndexBuilder::build($roots, $scopeIndex);

        $phase4 = strlen(json_encode($index, JSON_UNESCAPED_UNICODE));

        // Phase 3 の形へ戻して比べる。
        $legacy = ['terms' => [], 'parents' => $index['parents']];
        $longest = 0;

        foreach ($index['terms'] as $fid => $term) {
            $names = [];

            foreach ($term['d'] as $define) {
                $names[] = $define['n'];

                foreach ($define['g'] as $tag) {
                    $names[] = $tag;
                }
            }

            $legacy['terms'][$fid] = ['t' => $term['t'], 'x' => implode(' ', array_unique($names))];
            $longest = max($longest, strlen(json_encode($term, JSON_UNESCAPED_UNICODE)));
        }

        return [
            'folders' => count($index['terms']),
            'phase3' => strlen(json_encode($legacy, JSON_UNESCAPED_UNICODE)),
            'phase4' => $phase4,
            'longest' => $longest,
        ];
    }
}
