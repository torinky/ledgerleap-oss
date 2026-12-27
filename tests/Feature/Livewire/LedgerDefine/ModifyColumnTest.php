<?php

namespace Tests\Feature\Livewire\LedgerDefine;

use App\Livewire\LedgerDefine\ModifyColumn;
use App\Livewire\LedgerDefine\Preview;
use App\Models\ColumnDefine;
use App\Models\ColumnTypes\DateType;
use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\GrantsLedgerDefineEdit;
use Tests\Traits\RefreshDatabaseWithTenant;

class ModifyColumnTest extends TestCase
{
    use GrantsLedgerDefineEdit;
    use RefreshDatabaseWithTenant;

    #[Test]
    public function it_can_mount_without_explicit_parameters()
    {
        Livewire::test(ModifyColumn::class)
            ->assertStatus(200);

        Livewire::test(Preview::class)
            ->assertStatus(200);
    }

    protected Tenant $tenant;

    protected User $user;

    protected Folder $folder;

    protected LedgerDefine $ledgerDefine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();

        $this->tenant = $this->getTenant();
        $this->user = User::factory()->create();

        $this->actingAs($this->user);

        $this->folder = Folder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'creator_id' => $this->user->id,
        ]);
        $this->grantLedgerDefineEdit($this->user, $this->folder);

        $this->ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'title' => 'Initial Title',
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 0,
                    'name' => 'Column 1',
                    'type' => 'text',
                    'order' => 1,
                ]),
            ],
        ]);
    }

    #[Test]
    public function it_dispatches_sync_event_when_saving_individual_column()
    {
        Livewire::test(ModifyColumn::class, [
            'ledgerDefineId' => $this->ledgerDefine->id,
        ])
            ->set('columns.0.name', 'Updated Column Name')
            ->call('saveColumn', 0)
            ->assertDispatched('ledgerDefineRecordStored')
            ->assertHasNoErrors();

        $this->ledgerDefine->refresh();
        $this->assertEquals('Updated Column Name', $this->ledgerDefine->column_define[0]->name);
    }

    #[Test]
    public function it_dispatches_sync_event_when_saving_all_columns()
    {
        Livewire::test(ModifyColumn::class, [
            'ledgerDefineId' => $this->ledgerDefine->id,
        ])
            ->set('columns.0.name', 'Bulk Updated Name')
            ->call('save')
            ->assertDispatched('ledgerDefineRecordStored')
            ->assertHasNoErrors();

        $this->ledgerDefine->refresh();
        $this->assertEquals('Bulk Updated Name', $this->ledgerDefine->column_define[0]->name);
    }

    #[Test]
    public function preview_component_reloads_data_on_sync_event()
    {
        // 1. Initial preview state
        $preview = Livewire::test(Preview::class, [
            'ledgerDefineId' => $this->ledgerDefine->id,
        ]);
        $preview->assertSee('Column 1');

        // 2. Modify data in background (simulate save from another component)
        $this->ledgerDefine->column_define = [
            new ColumnDefine((object) [
                'id' => 0,
                'name' => 'Injected Name',
                'type' => 'text',
                'order' => 1,
            ]),
        ];
        $this->ledgerDefine->save();

        // 3. Dispatch event and assert preview updates
        $preview->dispatch('ledgerDefineRecordStored');

        $preview->assertSee('Injected Name');
        $preview->assertDontSee('Column 1');
    }

    #[Test]
    public function preview_background_images_refresh_on_sync_event()
    {
        $ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 0,
                    'name' => 'Background Image',
                    'type' => 'files',
                    'order' => 1,
                ]),
            ],
        ]);

        $preview = Livewire::test(Preview::class, [
            'ledgerDefineId' => $ledgerDefine->id,
        ]);

        $this->assertNull($preview->get('backgroundImages')[0]);

        $ledgerDefine->column_define = [
            new ColumnDefine((object) [
                'id' => 0,
                'name' => 'Background Image',
                'type' => 'files',
                'order' => 1,
                'file' => [
                    'name' => 'background.png',
                    'path' => 'column_files/background.png',
                ],
            ]),
        ];
        $ledgerDefine->save();

        $preview->dispatch('ledgerDefineRecordStored');

        $expectedUrl = route('ledgerDefine.background-image', [
            'tenant' => $this->tenant->id,
            'ledgerDefineId' => $ledgerDefine->id,
            'columnId' => 0,
            'thumbnail' => true,
        ]);

        $this->assertSame($expectedUrl, $preview->get('backgroundImages')[0]);
    }

    #[Test]
    public function preview_background_images_use_secure_routes()
    {
        $ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 0,
                    'name' => 'Background Image',
                    'type' => 'files',
                    'order' => 1,
                    'file' => [
                        'name' => 'background.png',
                        'path' => 'column_files/background.png',
                    ],
                ]),
            ],
        ]);

        $preview = Livewire::test(Preview::class, [
            'ledgerDefineId' => $ledgerDefine->id,
        ]);

        $expectedUrl = route('ledgerDefine.background-image', [
            'tenant' => $this->tenant->id,
            'ledgerDefineId' => $ledgerDefine->id,
            'columnId' => 0,
            'thumbnail' => true,
        ]);

        $this->assertSame($expectedUrl, $preview->get('backgroundImages')[0]);
    }

    #[Test]
    public function modify_column_initial_files_include_secure_background_image_routes()
    {
        $ledgerDefine = LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 0,
                    'name' => 'Background Image',
                    'type' => 'files',
                    'order' => 1,
                    'file' => [
                        'name' => 'background.png',
                        'path' => 'column_files/background.png',
                    ],
                ]),
            ],
        ]);

        $component = Livewire::test(ModifyColumn::class, [
            'ledgerDefineId' => $ledgerDefine->id,
        ]);

        $expectedOriginalUrl = route('ledgerDefine.background-image', [
            'tenant' => $this->tenant->id,
            'ledgerDefineId' => $ledgerDefine->id,
            'columnId' => 0,
        ]);
        $expectedThumbnailUrl = route('ledgerDefine.background-image', [
            'tenant' => $this->tenant->id,
            'ledgerDefineId' => $ledgerDefine->id,
            'columnId' => 0,
            'thumbnail' => true,
        ]);

        $this->assertSame($expectedOriginalUrl, $component->get('columns')[0]['file']['url']);
        $this->assertSame($expectedThumbnailUrl, $component->get('columns')[0]['file']['thumbnail_url']);
    }

    // --- Date Type Specific Tests (Migrated from ModifyColumnDateTypeTest) ---

    #[Test]
    public function date_column_shows_default_offset_input_field(): void
    {
        $ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 0,
                    'name' => 'Date Field',
                    'type' => 'YMD',
                    'order' => 1,
                    'options' => ['default_offset' => '1d'],
                ]),
            ],
        ]);

        $ledgerDefine->refresh();
        $column = $ledgerDefine->column_define[0];
        $this->assertEquals('1d', $column->options['default_offset'] ?? null);

        $inputType = $column->getInputType();
        $this->assertInstanceOf(DateType::class, $inputType);
        $this->assertEquals('1d', $inputType->default_offset);
    }

    #[Test]
    public function can_save_date_column_with_valid_default_offset(): void
    {
        $ledgerDefine = LedgerDefine::factory()->create([
            'folder_id' => $this->folder->id,
            'column_define' => [
                new ColumnDefine((object) [
                    'id' => 0,
                    'name' => 'Date Field',
                    'type' => 'YMD',
                    'order' => 1,
                ]),
            ],
        ]);

        $column = $ledgerDefine->column_define[0];
        $column->options = ['default_offset' => '2d'];
        $ledgerDefine->column_define = [$column];
        $ledgerDefine->save();

        $ledgerDefine->refresh();
        $column = $ledgerDefine->column_define[0];
        $this->assertEquals('2d', $column->options['default_offset'] ?? null);
    }

    #[Test]
    public function can_save_date_column_with_various_offset_formats(): void
    {
        $validOffsets = ['0d', '1d', '-1d', '1w', '-2w', '1M', '-1M', '1y', '-1y', '30d'];

        foreach ($validOffsets as $offset) {
            $ledgerDefine = LedgerDefine::factory()->create([
                'folder_id' => $this->folder->id,
                'column_define' => [
                    new ColumnDefine((object) [
                        'id' => 0,
                        'name' => 'Date Field',
                        'type' => 'YMD',
                        'order' => 1,
                    ]),
                ],
            ]);

            $column = $ledgerDefine->column_define[0];
            $column->options = ['default_offset' => $offset];
            $ledgerDefine->column_define = [$column];
            $ledgerDefine->save();

            $ledgerDefine->refresh();
            $column = $ledgerDefine->column_define[0];
            $this->assertEquals($offset, $column->options['default_offset'] ?? null, "Failed for offset: {$offset}");
        }
    }

    #[Test]
    public function it_sets_is_dirty_when_background_file_is_uploaded()
    {
        Storage::fake('public');

        $file = UploadedFile::fake()->image('background.png');

        Livewire::test(ModifyColumn::class, [
            'ledgerDefineId' => $this->ledgerDefine->id,
        ])
            ->assertSet('isDirty', false)
            ->set('columnUploadedFile.0', $file)
            ->assertSet('isDirty', true);
    }

    #[Test]
    public function it_stores_uploaded_background_file_on_bulk_save()
    {
        Storage::fake('public');

        $file = UploadedFile::fake()->image('background.png');

        Livewire::test(ModifyColumn::class, [
            'ledgerDefineId' => $this->ledgerDefine->id,
        ])
            ->set('columnUploadedFile.0', $file)
            ->call('save')
            ->assertDispatched('ledgerDefineRecordStored')
            ->assertHasNoErrors();

        $this->ledgerDefine->refresh();
        $savedFileProperty = $this->ledgerDefine->column_define[0]->file;

        $this->assertIsArray($savedFileProperty);
        $this->assertEquals('background.png', $savedFileProperty['name']);

        Storage::disk('public')->assertExists($savedFileProperty['path']);
    }

    // --- 列IDと表示順（order）の分離 ---
    // 列IDは台帳レコードの content に紐づく永続番号、表示順は order。編集画面が配列の位置で
    // 入力欄を結び付けていたため、並べ替えで選択肢が隣の列へずれたり消えたりした。

    /**
     * 列IDの並びと表示順が食い違い、列IDに欠番がある定義を作る。
     * 表示順: 優先度(id 4) → 状態(id 1) → 件名(id 0)。id 2, 3 は削除済みの欠番。
     */
    private function createDefineWithGapsAndShuffledOrder(): LedgerDefine
    {
        return LedgerDefine::factory()->create([
            'tenant_id' => $this->tenant->id,
            'folder_id' => $this->folder->id,
            'column_define' => [
                new ColumnDefine((object) ['id' => 0, 'name' => '件名', 'type' => 'text', 'order' => 3]),
                new ColumnDefine((object) [
                    'id' => 1, 'name' => '状態', 'type' => 'select', 'order' => 2,
                    'useOptions' => true, 'options' => ['未着手', '対応中', '完了'],
                ]),
                new ColumnDefine((object) [
                    'id' => 4, 'name' => '優先度', 'type' => 'select', 'order' => 1,
                    'useOptions' => true, 'options' => ['高', '中', '低'],
                ]),
            ],
        ]);
    }

    /**
     * @return array<int, array{name: string, order: int, options: mixed}>
     */
    private function savedColumnsById(LedgerDefine $ledgerDefine): array
    {
        return collect($ledgerDefine->fresh()->column_define)
            ->map(fn (ColumnDefine $c) => ['name' => $c->name, 'order' => $c->order, 'options' => $c->options])
            ->all();
    }

    #[Test]
    public function it_keys_columns_by_column_id_and_renders_them_in_order(): void
    {
        $ledgerDefine = $this->createDefineWithGapsAndShuffledOrder();

        $component = Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $ledgerDefine->id]);

        $columns = $component->get('columns');
        $this->assertEqualsCanonicalizing([0, 1, 4], array_keys($columns));
        foreach ($columns as $columnId => $column) {
            $this->assertSame($columnId, $column['id']);
        }

        // 列IDの順（0 → 1 → 4）ではなく order の順に並ぶ
        $this->assertColumnsRenderedInOrder($component->html(), [4, 1, 0]);
    }

    /**
     * 列の行（wire:key="column-{列ID}"）が指定の順に描画されていることを確かめる。
     * 更新後の応答は JSON で日本語がエスケープされるため、assertSeeInOrder は使わない。
     *
     * @param  array<int, int>  $columnIds
     */
    private function assertColumnsRenderedInOrder(string $html, array $columnIds): void
    {
        $positions = array_map(function (int $columnId) use ($html) {
            $position = strpos($html, "wire:key=\"column-{$columnId}\"");
            $this->assertNotFalse($position, "column-{$columnId} が描画されていない");

            return $position;
        }, $columnIds);

        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
    }

    #[Test]
    public function it_binds_inputs_by_column_id_not_by_position(): void
    {
        $ledgerDefine = $this->createDefineWithGapsAndShuffledOrder();

        $component = Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $ledgerDefine->id]);

        $html = $component->html();
        foreach ([0, 1, 4] as $columnId) {
            $this->assertStringContainsString("wire:model.live=\"columns.{$columnId}.type\"", $html);
            $this->assertStringContainsString("removeColumn({$columnId})", $html);
            $this->assertStringContainsString("saveColumn({$columnId})", $html);
        }
        // 選択肢欄（maryUI の tags）は wire:model を entangle に変えて出力する
        $this->assertStringContainsString("entangle('columns.1.options')", $html);
        $this->assertStringContainsString("entangle('columns.4.options')", $html);
        // 位置（0 始まりの 2 番目）に当たる結び付けは出ない
        $this->assertStringNotContainsString('columns.2.', $html);
    }

    #[Test]
    public function reordering_keeps_each_columns_options_and_bindings(): void
    {
        $ledgerDefine = $this->createDefineWithGapsAndShuffledOrder();

        // 件名 → 優先度 → 状態 へ並べ替える。wire:sortable と同じ形で送る
        // （value は列ID、order は 1 始まりの位置）
        $component = Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $ledgerDefine->id])
            ->call('updateColumnOrder', [
                ['value' => '0', 'order' => 1],
                ['value' => '4', 'order' => 2],
                ['value' => '1', 'order' => 3],
            ])
            ->assertSet('isDirty', true)
            ->assertSet('columns.0.order', 1)
            ->assertSet('columns.4.order', 2)
            ->assertSet('columns.1.order', 3)
            ->assertSet('columns.1.options', ['未着手', '対応中', '完了'])
            ->assertSet('columns.4.options', ['高', '中', '低']);
        $this->assertColumnsRenderedInOrder($component->html(), [0, 4, 1]);

        // 並べ替えた後も、選択肢欄は同じ列IDに結び付いたまま
        $html = $component->html();
        $this->assertStringContainsString("entangle('columns.1.options')", $html);
        $this->assertStringContainsString("entangle('columns.4.options')", $html);

        // 並べ替え後に別の列の選択肢を編集しても、他の列へ波及しない
        $component->set('columns.4.options', ['至急', '通常'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([
            0 => ['name' => '件名', 'order' => 1, 'options' => []],
            4 => ['name' => '優先度', 'order' => 2, 'options' => ['至急', '通常']],
            1 => ['name' => '状態', 'order' => 3, 'options' => ['未着手', '対応中', '完了']],
        ], $this->savedColumnsById($ledgerDefine));
    }

    #[Test]
    public function saved_column_define_is_stored_in_display_order(): void
    {
        $ledgerDefine = $this->createDefineWithGapsAndShuffledOrder();

        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $ledgerDefine->id])
            ->call('save')
            ->assertHasNoErrors();

        $stored = json_decode($ledgerDefine->fresh()->getRawOriginal('column_define'), true);
        $this->assertTrue(array_is_list($stored));
        $this->assertSame([4, 1, 0], array_column($stored, 'id'));
        $this->assertSame([1, 2, 3], array_column($stored, 'order'));
    }

    #[Test]
    public function removing_a_column_keeps_other_column_ids_and_never_reuses_ids(): void
    {
        $ledgerDefine = $this->createDefineWithGapsAndShuffledOrder();

        $component = Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $ledgerDefine->id])
            ->call('removeColumn', 1);

        $this->assertEqualsCanonicalizing([0, 4], array_keys($component->get('columns')));
        $component->assertSet('columns.4.order', 1)
            ->assertSet('columns.0.order', 2)
            ->assertSet('columns.4.options', ['高', '中', '低']);

        // 新しい列は最大の列ID + 1 を受け取り、末尾に並ぶ。削除した id 1 は再利用しない
        $component->call('addColumn');
        $this->assertEqualsCanonicalizing([0, 4, 5], array_keys($component->get('columns')));
        $component->assertSet('columns.5.id', 5)
            ->assertSet('columns.5.order', 3);

        $component->set('columns.5.name', '備考')
            ->call('save')
            ->assertHasNoErrors();

        $saved = $this->savedColumnsById($ledgerDefine);
        $this->assertSame([4, 0, 5], array_keys($saved));
        $this->assertSame(['高', '中', '低'], $saved[4]['options']);
        $this->assertSame('備考', $saved[5]['name']);
    }

    #[Test]
    public function changing_a_columns_type_affects_only_that_column_id(): void
    {
        $ledgerDefine = $this->createDefineWithGapsAndShuffledOrder();

        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $ledgerDefine->id])
            ->set('columns.4.type', 'text')
            ->assertSet('columns.4.useOptions', false)
            ->assertSet('columns.4.options', [])
            ->assertSet('columns.1.options', ['未着手', '対応中', '完了'])
            ->assertDispatched('column-type-changed', columnId: 4);
    }

    #[Test]
    public function saving_a_single_column_uses_its_column_id(): void
    {
        $ledgerDefine = $this->createDefineWithGapsAndShuffledOrder();

        Livewire::test(ModifyColumn::class, ['ledgerDefineId' => $ledgerDefine->id])
            ->set('columns.4.name', '重要度')
            ->call('saveColumn', 4)
            ->assertHasNoErrors();

        $saved = $this->savedColumnsById($ledgerDefine);
        $this->assertSame('重要度', $saved[4]['name']);
        $this->assertSame(['高', '中', '低'], $saved[4]['options']);
        $this->assertSame('状態', $saved[1]['name']);
    }
}
