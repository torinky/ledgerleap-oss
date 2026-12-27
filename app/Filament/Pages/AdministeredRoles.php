<?php

namespace App\Filament\Pages;

use App\Models\Role;
use App\Policies\RolePolicy;
use App\Repositories\WritableFolderRepository;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;

class AdministeredRoles extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.administered-roles';

    protected static ?string $slug = 'administered-roles';

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-rectangle-group';

    public static function getNavigationGroup(): ?string
    {
        return __('role.navigation_project_label');
    }

    public static function getNavigationLabel(): string
    {
        return __('role.participants.administered_roles_nav_label');
    }

    public function getTitle(): string|Htmlable
    {
        return __('role.participants.administered_roles_title');
    }

    /**
     * ナビゲーション表示条件はcanAccess()と同一とする（#332フォローアップ）。
     *
     * 当初は view_users/manage_users 保有者（UserResourceで代替可能）を重複回避のため
     * 非表示にしていたが、問い合わせ対応時にシステムオーナー/組織管理者がこの画面を
     * 開けないと状況を確認できないため、冗長でも常に表示する方針に変更した。
     */
    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        if ($user === null) {
            return false;
        }

        return app(WritableFolderRepository::class)->getManageableFolderIds($user) !== []
            || app(RolePolicy::class)->hasUnrestrictedRoleVisibility($user);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(RolePolicy::class)->visibleRolesQuery(Auth::user())->orderBy('name'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('role.participants.role_column'))
                    ->formatStateUsing(fn (Role $record): string => $record->name)
                    ->searchable(),
                TextColumn::make('description')
                    ->label(__('common.description')),
            ])
            ->recordActions([
                Action::make('participants')
                    ->label(__('role.participants.view_action'))
                    ->icon('heroicon-o-users')
                    ->color('gray')
                    ->url(fn (Role $record): string => RoleParticipants::getUrl(['role' => $record->id])),
            ]);
    }
}
