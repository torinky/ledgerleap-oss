<?php

namespace App\Filament\Pages;

use App\Models\Role;
use App\Models\User;
use App\Services\RoleParticipantService;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\WithPagination;

class RoleParticipants extends Page
{
    use WithPagination;

    public static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.role-participants';

    protected static ?string $slug = 'role-participants';

    public Role $record;

    // #336: 組織経由の参加者を「参加ユーザー」セクションに統合表示するための検索クエリ。
    public ?string $searchUserQuery = null;

    public static function getRoutePath(Panel $panel): string
    {
        return '/'.static::getSlug($panel).'/{role}';
    }

    public function mount(int|string $role): void
    {
        // organizations.ancestors: Organization::getFullNameAttribute()がN+1を避けるために
        // eager loadingを前提としている（app/Models/Organization.php参照）。
        $this->record = Role::with(['organizations.ancestors', 'users'])->findOrFail($role);

        Gate::authorize('viewParticipants', $this->record);
    }

    /**
     * 直接割当ユーザーと組織経由ユーザーを統合したロール参加者一覧（#336）。
     */
    #[Computed]
    public function getParticipantUsersProperty(): LengthAwarePaginator
    {
        return app(RoleParticipantService::class)->getParticipantUsers($this->record, $this->searchUserQuery);
    }

    public function updatedSearchUserQuery(): void
    {
        $this->resetPage('role_participant_page');
    }

    public function getTitle(): string|Htmlable
    {
        return __('role.participants.title', [
            'name' => $this->record->name,
        ]);
    }

    public function canViewEffectivePermissions(User $user): bool
    {
        return Gate::allows('viewEffectivePermissions', $user);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label(__('common.back_to_list'))
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray')
                ->url(fn (): string => url()->previous()),
        ];
    }
}
