<?php

namespace App\Livewire\Notifications;

use App\Livewire\BaseLivewireComponent;
use App\Models\Permission;
use App\Models\User;
use App\Services\PortalIntroProgress;
use App\Services\UserService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Mary\Traits\Toast;

// Filament 通知を use

class Settings extends BaseLivewireComponent
{
    use Toast;

    #[Locked] // ユーザーIDは変更不可にする
    public User $user;

    #[Locked] // 対象とするPermission名リストは変更不可
    public array $targetPermissionNames = [
        'receive_workflow_summary_email',
        'receive_workflow_action_email',
        // 今後、ユーザーが設定可能な他のPermissionがあればここに追加
    ];

    public array $notificationSettings = []; // ビューで使う設定データ配列

    // 保存ボタンを有効にするかどうかの Computed プロパティ
    #[Computed]
    public function canSaveChanges(): bool
    {
        // notificationSettings 配列が存在し、かつ disabled が false の項目が1つでもあれば true
        // collect を使って判定
        return ! empty($this->notificationSettings) && collect($this->notificationSettings)->contains(fn ($setting) => ! $setting['disabled']);
    }

    /** v2 の見た目（G2-b2、#635）。v2 の画面（枠の中）に載せるとき true。既定は今の見た目。 */
    #[Locked]
    public bool $v2 = false;

    public function mount(bool $v2 = false)
    {
        $this->v2 = $v2;
        $this->user = Auth::user();
        $this->loadSettings(); // 初期設定読み込み

        // 選べる項目が無い人（すべてロールで決まっているなど）は保存できない。開いて見れば、「はじめに」の手順は済みにする。
        if (! $this->canSaveChanges()) {
            app(PortalIntroProgress::class)->complete($this->user, PortalIntroProgress::NOTIFICATION);
        }
    }

    protected function loadSettings(): void
    {
        $this->notificationSettings = [];
        $permissions = Permission::whereIn('name', $this->targetPermissionNames)->get();

        foreach ($permissions as $permission) {
            $permissionName = $permission->name;
            $hasDirectPermission = $this->user->hasDirectPermission($permissionName);
            $hasPermission = app(UserService::class)->hasPermission($this->user, $permissionName);
            // 直付けではないが組織・ロール経由で持っている場合
            $hasPermissionViaRole = $hasPermission && ! $hasDirectPermission;

            // description は lang ファイルから取得 (キー名を descriptions に変更)
            $descriptionKey = 'permission.descriptions.'.$permissionName; // descriptions を使用
            // Lang::has() でキーの存在を確認してから __() を使う
            $description = Lang::has($descriptionKey) ? __($descriptionKey) : ($permission->description ?? '');

            $this->notificationSettings[$permissionName] = [
                'name' => $permissionName,
                'label' => __('permission.name.'.$permissionName),
                'description' => $description, // 修正した description を格納
                'enabled' => $hasPermission,
                'is_direct' => $hasDirectPermission,
                'via_role' => $hasPermissionViaRole,
                'disabled' => $hasPermissionViaRole,
            ];
        }
    }

    public function render()
    {
        if ($this->v2) {
            return view('livewire.notifications.settings-v2');
        }

        return view('livewire.notifications.settings')
            ->layout('layouts.app', ['title' => __('ledger.notification.settings.title')]);
    }

    public function save(): void
    {
        // 保存ボタンが非活性なら処理しない
        if (! $this->canSaveChanges()) {
            return;
        }

        $this->validate([
            'notificationSettings.*.enabled' => 'required|boolean',
        ]);

        try {
            // 設定の配列は画面から書き換えられる。対象の権限だけを、ここで決めた名前で扱う
            foreach (array_intersect_key($this->notificationSettings, array_flip($this->targetPermissionNames)) as $permissionName => $setting) {
                // ロール経由で無効化されている場合はスキップ
                if ($setting['disabled']) {
                    continue;
                }

                $hasDirectPermissionCurrently = $this->user->hasDirectPermission($permissionName);
                $shouldHavePermission = $setting['enabled']; // トグルの状態

                // 状態が変更された場合のみ処理
                if ($shouldHavePermission && ! $hasDirectPermissionCurrently) {
                    $this->user->givePermissionTo($permissionName);
                } elseif (! $shouldHavePermission && $hasDirectPermissionCurrently) {
                    $this->user->revokePermissionTo($permissionName);
                }
            }

            app(PortalIntroProgress::class)->complete($this->user, PortalIntroProgress::NOTIFICATION);

            // 保存成功のトースト通知
            $this->success(__('ledger.stored.success')); // MaryUI の toastSuccess を使用

            // 設定を再読み込みしてビューに反映
            $this->loadSettings();
        } catch (\Exception $e) {
            // エラーのトースト通知
            $this->error(__('ledger.stored.failed'), $e->getMessage()); // MaryUI の toastError を使用

            // 必要であればログに記録
            Log::error("Failed to save notification settings for user {$this->user->id}: ".$e->getMessage());
        }
    }
}
