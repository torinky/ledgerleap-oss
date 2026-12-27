<?php

namespace App\Filament\Resources;

use App\Enums\AttachedFileStatus;
use App\Filament\Resources\HangingAttachedFileResource\Pages;
use App\Models\AttachedFile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AttachedFile\StuckAttachedFileFinder;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class HangingAttachedFileResource extends Resource
{
    protected static ?string $model = AttachedFile::class;

    protected static bool $shouldRegisterNavigation = false;

    public static function getNavigationGroup(): ?string
    {
        return __('common.navigation_system_management');
    }

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-exclamation-triangle';

    public static function getLabel(): string
    {
        return __('attached_file.hang_monitor.title');
    }

    public static function getModelLabel(): string
    {
        return __('attached_file.hang_monitor.title');
    }

    public static function getPluralModelLabel(): string
    {
        return __('attached_file.hang_monitor.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('attached_file.hang_monitor.title');
    }

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && app(UserService::class)->hasPermission($user, 'manage_attachments');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        $tenantIds = $user instanceof User
            ? app(TenantAccessService::class)->getAccessibleTenants($user)->pluck('id')->all()
            : [];

        return app(StuckAttachedFileFinder::class)->query(
            StuckAttachedFileFinder::categories(),
            self::threshold(),
            array_map('strval', $tenantIds),
        );
    }

    public static function threshold(): CarbonImmutable
    {
        $minutes = (int) config('ledgerleap.hang_monitor.threshold_minutes', 70);

        return CarbonImmutable::now()->subMinutes($minutes);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function table(Table $table): Table
    {
        $finder = app(StuckAttachedFileFinder::class);

        return $table
            ->defaultSort('stalled_at', 'asc')
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label(__('attached_file.hang_monitor.column.id'))
                    ->copyable(),
                Tables\Columns\TextColumn::make('tenant_id')
                    ->label(__('attached_file.hang_monitor.column.tenant'))
                    ->getStateUsing(fn (AttachedFile $record): string => self::tenantLabel($record->tenant_id)),
                Tables\Columns\TextColumn::make('ledger_id')
                    ->label(__('attached_file.hang_monitor.column.ledger')),
                Tables\Columns\TextColumn::make('filename')
                    ->label(__('attached_file.hang_monitor.column.filename'))
                    ->searchable()
                    ->limit(40)
                    ->tooltip(fn (AttachedFile $record): string => $record->filename)
                    ->wrap()
                    ->action(function (HasTable $livewire, AttachedFile $record): void {
                        $livewire->openInspector($record->id);
                    }),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('attached_file.hang_monitor.column.status'))
                    ->badge()
                    ->color(fn (AttachedFile $record): string => self::statusColor($record)),
                Tables\Columns\TextColumn::make('category')
                    ->label(__('attached_file.hang_monitor.column.category'))
                    ->getStateUsing(fn (AttachedFile $record): string => self::categoryLabel(self::categoryOf($record, self::threshold())))
                    ->visible(function (HasTable $livewire): bool {
                        return blank($livewire->activeTab) || $livewire->activeTab === 'all';
                    }),
                Tables\Columns\TextColumn::make('stalled_at')
                    ->label(__('attached_file.hang_monitor.column.stalled_for'))
                    ->getStateUsing(fn (AttachedFile $record): string => self::stalledForLabel($record))
                    ->tooltip(fn (AttachedFile $record): string => self::stalledAtTooltip($record))
                    ->sortable(query: fn (Builder $query) => $query->orderByRaw($finder->lastProgressExpression())),
                Tables\Columns\TextColumn::make('retry_count')
                    ->label(__('attached_file.hang_monitor.column.retry_count'))
                    ->getStateUsing(fn (AttachedFile $record): string => self::retryCountLabel($record))
                    ->color(fn (AttachedFile $record): string => (int) $record->retry_count >= (int) config('ledgerleap.hang_monitor.max_retry', 3) ? 'danger' : 'gray'),
                Tables\Columns\TextColumn::make('last_retried_at')
                    ->label(__('attached_file.hang_monitor.column.last_retried_at'))
                    ->dateTime('Y-m-d H:i')
                    ->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('tenant_id')
                    ->label(__('attached_file.hang_monitor.filter.tenant'))
                    ->options(fn (): array => self::accessibleTenantOptions()),
                TernaryFilter::make('at_limit')
                    ->label(__('attached_file.hang_monitor.filter.at_limit'))
                    ->trueLabel(__('attached_file.hang_monitor.filter.at_limit_true'))
                    ->falseLabel(__('attached_file.hang_monitor.filter.at_limit_false'))
                    ->queries(
                        true: fn (Builder $query): Builder => $query->where('retry_count', '>=', (int) config('ledgerleap.hang_monitor.max_retry', 3)),
                        false: fn (Builder $query): Builder => $query->where('retry_count', '<', (int) config('ledgerleap.hang_monitor.max_retry', 3)),
                    ),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('openLedger')
                        ->label(__('attached_file.hang_monitor.action.open_ledger'))
                        ->icon('heroicon-o-arrow-top-right-on-square')
                        ->url(fn (AttachedFile $record): string => route('ledger.show', [
                            'tenant' => $record->tenant_id,
                            'ledgerId' => $record->ledger_id,
                            'file' => $record->id,
                        ]))
                        ->openUrlInNewTab(),
                    Action::make('retry')
                        ->label(__('attached_file.hang_monitor.action.retry'))
                        ->icon('heroicon-o-arrow-path')
                        ->requiresConfirmation()
                        ->modalHeading(__('attached_file.hang_monitor.action.retry_confirm_title'))
                        ->modalDescription(__('attached_file.hang_monitor.action.retry_confirm'))
                        ->modalSubmitActionLabel(__('attached_file.hang_monitor.action.submit'))
                        ->modalCancelActionLabel(__('attached_file.hang_monitor.action.cancel'))
                        ->visible(fn (AttachedFile $record): bool => self::canRetryRecord($record))
                        ->action(function (AttachedFile $record): void {
                            self::retryRecord($record);
                        }),
                ]),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('bulkRetry')
                        ->label(__('attached_file.hang_monitor.action.bulk_retry'))
                        ->icon('heroicon-o-arrow-path')
                        ->requiresConfirmation()
                        ->modalHeading(__('attached_file.hang_monitor.action.bulk_retry'))
                        ->modalDescription(__('attached_file.hang_monitor.action.bulk_retry_confirm'))
                        ->modalSubmitActionLabel(__('attached_file.hang_monitor.action.submit'))
                        ->modalCancelActionLabel(__('attached_file.hang_monitor.action.cancel'))
                        ->deselectRecordsAfterCompletion()
                        ->visible(fn (): bool => self::canBulkRetry())
                        ->action(function (Collection $records): void {
                            self::bulkRetry($records);
                        }),
                ]),
            ])
            ->emptyStateHeading(__('attached_file.hang_monitor.empty_title'))
            ->emptyStateDescription(function (HasTable $livewire): string {
                return self::emptyStateDescription($livewire);
            })
            ->emptyStateIcon('heroicon-o-exclamation-triangle')
            ->description(fn (): string => self::thresholdNotice());
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListHangingAttachedFiles::route('/'),
        ];
    }

    /**
     * ページ側（ListHangingAttachedFiles）からタブ定義を組み立てるために使う。
     *
     * @return array<string, Tab>
     */
    public static function tabs(): array
    {
        $finder = app(StuckAttachedFileFinder::class);
        $threshold = self::threshold();
        $tenantIds = self::accessibleTenantIds();

        // バッジの件数は 1 リクエスト内で 1 回だけ数える。
        // accessibleTenantIds() の解決もここで済ませ、タブごとに再実行しない。
        $counts = [
            'all' => $finder->query(StuckAttachedFileFinder::categories(), $threshold, $tenantIds)->count(),
        ];
        foreach (StuckAttachedFileFinder::categories() as $category) {
            $counts[$category] = $finder->query([$category], $threshold, $tenantIds)->count();
        }

        $categoryTabs = [];
        foreach (StuckAttachedFileFinder::categories() as $category) {
            $categoryTabs[$category] = Tab::make(__('attached_file.hang_monitor.category.'.$category))
                ->badge($counts[$category])
                ->badgeColor(self::categoryBadgeColor($category))
                ->modifyQueryUsing(fn (Builder $query) => $query->where($finder->categoryConstraint($category, $threshold)));
        }

        return [
            'all' => Tab::make(__('attached_file.hang_monitor.category.all'))
                ->badge($counts['all']),
            ...$categoryTabs,
        ];
    }

    /**
     * 一覧で見えるテナント ID の一覧。
     *
     * ドロワー経由の任意 id 指定によるテナント横断読み出しを遮断するために
     * ページ側（openInspector）からも参照する。
     *
     * @return array<int, string>
     */
    public static function accessibleTenantIds(): array
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return [];
        }

        return array_map('strval', app(TenantAccessService::class)->getAccessibleTenants($user)->pluck('id')->all());
    }

    private static function accessibleTenantOptions(): array
    {
        return self::accessibleTenantNameMap();
    }

    private static function tenantLabel(string $tenantId): string
    {
        return self::accessibleTenantNameMap()[$tenantId] ?? $tenantId;
    }

    /**
     * アクセス可能テナントの名前マップを 1 回だけ解決する。
     * 行ごとに Tenant::find() を呼ぶと一覧表示で N+1 になるため、一覧の描画ではこのマップを共有する。
     *
     * @return array<string, string> tenant_id => name
     */
    private static function accessibleTenantNameMap(): array
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $user = auth()->user();
        if (! $user instanceof User) {
            return $cache = [];
        }

        return $cache = app(TenantAccessService::class)
            ->getAccessibleTenants($user)
            ->mapWithKeys(fn (Tenant $tenant): array => [(string) $tenant->id => $tenant->name ?: (string) $tenant->id])
            ->all();
    }

    private static function categoryBadgeColor(string $category): string
    {
        return match ($category) {
            StuckAttachedFileFinder::CATEGORY_STUCK_PROCESSING => 'warning',
            StuckAttachedFileFinder::CATEGORY_FAILED_UNRECOVERED => 'danger',
            StuckAttachedFileFinder::CATEGORY_STATUS_INCONSISTENCY => 'info',
            default => 'gray',
        };
    }

    private static function categoryLabel(?string $category): string
    {
        if ($category === null) {
            return '-';
        }

        return __('attached_file.hang_monitor.category.'.$category);
    }

    /**
     * ロード済みカラムからカテゴリを判定する。
     *
     * finder の categoryOf() は 1 カテゴリにつき 1 本の EXISTS を発行する。
     * 「すべて」タブの一覧表示で行ごとに呼ぶと N+1（20 行で最大 60 本の SELECT）になるため、
     * この画面ではロード済みカラム（status / processing_finalized_at / finalized_source / 各タイムスタンプ）と
     * 閾値だけで判定する。判定条件は StuckAttachedFileFinder::applyCategory() と同じである。
     */
    private static function categoryOf(AttachedFile $record, CarbonImmutable $threshold): ?string
    {
        $status = $record->status->value;
        $isProcessing = in_array($status, StuckAttachedFileFinder::processingStatuses(), true);
        $isFailed = in_array($status, StuckAttachedFileFinder::failedStatuses(), true);
        $isStalled = self::lastProgressOf($record)?->lt($threshold) ?? false;

        if ($isProcessing && $record->processing_finalized_at === null && $isStalled) {
            return StuckAttachedFileFinder::CATEGORY_STUCK_PROCESSING;
        }

        if (
            $isProcessing && $record->processing_finalized_at !== null
            && $record->finalized_source !== null
            && $record->updated_at?->lt($threshold)
        ) {
            return StuckAttachedFileFinder::CATEGORY_STATUS_INCONSISTENCY;
        }

        if ($isFailed && $record->tika_processed_at === null && $isStalled) {
            return StuckAttachedFileFinder::CATEGORY_FAILED_UNRECOVERED;
        }

        return null;
    }

    private static function statusColor(AttachedFile $record): string
    {
        return match ($record->status) {
            AttachedFileStatus::TIKA_FAILED,
            AttachedFileStatus::VLM_FAILED,
            AttachedFileStatus::OCR_FAILED,
            AttachedFileStatus::THUMBNAIL_FAILED,
            AttachedFileStatus::PROCESSING_FAILED,
            AttachedFileStatus::OPTIMIZE_FAILED,
            AttachedFileStatus::EXTRACTION_FAILED => 'danger',
            AttachedFileStatus::COMPLETED,
            AttachedFileStatus::FINALIZED,
            AttachedFileStatus::FINALIZED_BY_TIKA,
            AttachedFileStatus::FINALIZED_BY_OCR,
            AttachedFileStatus::FINALIZED_BY_VLM => 'success',
            default => 'warning',
        };
    }

    private static function stalledForLabel(AttachedFile $record): string
    {
        $lastProgress = self::lastProgressOf($record);

        return $lastProgress ? $lastProgress->diffForHumans(short: true) : '-';
    }

    private static function stalledAtTooltip(AttachedFile $record): string
    {
        return self::lastProgressOf($record)?->format('Y-m-d H:i:s') ?? '-';
    }

    private static function lastProgressOf(AttachedFile $record): ?CarbonInterface
    {
        $candidates = array_filter([
            $record->last_retried_at,
            $record->tika_processed_at,
            $record->ocr_processed_at,
            $record->vlm_processed_at,
            $record->created_at,
        ]);

        return $candidates ? max($candidates) : null;
    }

    private static function retryCountLabel(AttachedFile $record): string
    {
        return sprintf('%d / %d', $record->retry_count, (int) config('ledgerleap.hang_monitor.max_retry', 3));
    }

    private static function canBulkRetry(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && app(UserService::class)->hasPermission($user, 'bulk_retry_attachments');
    }

    private static function canRetryRecord(AttachedFile $record): bool
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return false;
        }

        return app(UserService::class)->hasPermission($user, 'manage_attachments');
    }

    private static function retryRecord(AttachedFile $record): void
    {
        $tenant = Tenant::find($record->tenant_id);
        if (! $tenant) {
            Notification::make()
                ->title(__('attached_file.hang_monitor.retried_failed_title'))
                ->body(__('attached_file.hang_monitor.retried_failed_body'))
                ->danger()
                ->send();

            return;
        }

        $failed = false;

        $tenant->run(function () use ($record, &$failed): void {
            $file = AttachedFile::query()->find($record->id);
            if (! $file) {
                $failed = true;

                return;
            }

            $file->retryProcessing();

            activity()
                ->performedOn($file)
                ->withProperties(['retry_count' => $file->retry_count, 'source' => 'admin_screen'])
                ->log('attached_file_admin_retry');
        });

        Notification::make()
            ->title($failed
                ? __('attached_file.hang_monitor.retried_failed_title')
                : __('attached_file.hang_monitor.retried_title'))
            ->body($failed
                ? __('attached_file.hang_monitor.retried_failed_body')
                : __('attached_file.hang_monitor.retried_body'))
            ->color($failed ? 'danger' : 'success')
            ->send();
    }

    private static function bulkRetry(Collection $records): void
    {
        $max = (int) config('ledgerleap.hang_monitor.max_bulk_retry', 20);

        if ($records->count() > $max) {
            Notification::make()
                ->title(__('attached_file.hang_monitor.bulk_retry_limit_title'))
                ->body(__('attached_file.hang_monitor.bulk_retry_limit_body', [
                    'selected' => $records->count(),
                    'max' => $max,
                ]))
                ->danger()
                ->send();

            return;
        }

        $skipped = 0;

        $records->groupBy('tenant_id')->each(function (Collection $group, string $tenantId) use (&$skipped): void {
            $tenant = Tenant::find($tenantId);
            if (! $tenant) {
                $skipped += $group->count();

                return;
            }

            $tenant->run(function () use ($group, &$skipped): void {
                $group->each(function (AttachedFile $file) use (&$skipped): void {
                    if (! AttachedFile::query()->whereKey($file->id)->exists()) {
                        $skipped++;

                        return;
                    }

                    $file->retryProcessing();

                    activity()
                        ->performedOn($file)
                        ->withProperties(['retry_count' => $file->retry_count, 'source' => 'admin_screen'])
                        ->log('attached_file_admin_retry');
                });
            });
        });

        if ($skipped > 0) {
            Notification::make()
                ->title($records->count() === $skipped
                    ? __('attached_file.hang_monitor.retried_failed_title')
                    : __('attached_file.hang_monitor.retried_title'))
                ->body(__('attached_file.hang_monitor.retried_skipped_body', ['skipped' => $skipped]))
                ->color($records->count() === $skipped ? 'danger' : 'warning')
                ->send();

            return;
        }

        Notification::make()
            ->title(__('attached_file.hang_monitor.retried_title'))
            ->body(__('attached_file.hang_monitor.retried_body'))
            ->success()
            ->send();
    }

    private static function emptyStateDescription(HasTable $livewire): string
    {
        $minutes = (int) config('ledgerleap.hang_monitor.threshold_minutes', 70);
        $description = __('attached_file.hang_monitor.empty_description', ['minutes' => $minutes]);

        // 表記不整合タブでは、再処理の代替手段である CLI の --fix を案内する。
        if (($livewire->activeTab ?? null) === StuckAttachedFileFinder::CATEGORY_STATUS_INCONSISTENCY) {
            $description .= ' '.__('attached_file.hang_monitor.empty_status_inconsistency');
        }

        return $description;
    }

    private static function thresholdNotice(): string
    {
        $minutes = (int) config('ledgerleap.hang_monitor.threshold_minutes', 70);

        return __('attached_file.hang_monitor.threshold_notice', ['minutes' => $minutes]);
    }
}
