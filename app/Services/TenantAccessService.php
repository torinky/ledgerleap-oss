<?php

namespace App\Services;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * ユーザーのテナントアクセス権限を管理するサービス。
 *
 * ユーザーがアクセス可能なテナントの一覧をロールとフォルダ権限から
 * 導出し、キャッシュを通じて効率的に提供する。
 */
class TenantAccessService
{
    public function __construct(private readonly UserService $userService) {}

    /**
     * ユーザーがアクセス可能なテナントのリストを取得します。
     * ユーザーが直接割り当てられたロールだけでなく、所属組織（祖先組織を含む）を
     * 経由して実効的に持つロールも含めて、紐づくフォルダ権限をすべて確認し、
     * 関連するテナントを重複なく返します。
     * 結果は24時間キャッシュされます。
     *
     * @param  User  $user  対象ユーザー
     * @return Collection<int, Tenant> アクセス可能なテナントのコレクション
     */
    public function getAccessibleTenants(User $user): Collection
    {
        $cacheKey = $this->getCacheKey($user);
        $cacheDuration = now()->addHours(24);

        // キャッシュタグを利用して、関連キャッシュをまとめて削除できるようにする
        return Cache::tags(['tenant_access'])->remember($cacheKey, $cacheDuration, function () use ($user) {
            // Folder モデルは BelongsToTenant トレイトの TenantScope により、
            // テナントコンテキスト初期化中は現在のテナントのレコードしか見えない。
            // このキャッシュはコンテキストを問わず同一の結果を返す必要があるため、
            // 呼び出し元のコンテキストに関わらず常にセントラルコンテキストで導出する。
            return tenancy()->central(function () use ($user) {
                // ユーザーが実効的に持つロール（直接割当 + 組織経由）を洗い出す
                $roleIds = $this->userService->getAllUniqueRolesForUser($user)->pluck('id');

                // 各ロールが権限を持つフォルダ（と、そのフォルダが属するテナント）をEager Loadする
                $roles = Role::whereIn('id', $roleIds)->with('folderPermissions.tenant')->get();

                // ロール -> フォルダ権限 -> テナント へと辿り、テナントのコレクションを生成する
                return $roles->pluck('folderPermissions')
                    ->flatten() // 全ロールのフォルダ権限を一つのコレクションにまとめる
                    ->pluck('tenant') // 各フォルダからテナントモデルを取得
                    ->filter()      // null（テナントがない等のエッジケース）を除外
                    ->unique('id')  // テナントIDで重複をなくす
                    ->values();     // キーをリセットして返す
            });
        });
    }

    /**
     * 特定のユーザーのテナントリストキャッシュをクリアします。
     *
     * @param  User  $user  キャッシュをクリアする対象ユーザー
     */
    public function clearUserCache(User $user): void
    {
        Cache::tags(['tenant_access'])->forget($this->getCacheKey($user));
    }

    /**
     * 全てのテナントアクセス関連キャッシュをクリアします。
     */
    public function clearAllCache(): void
    {
        Cache::tags(['tenant_access'])->flush();
    }

    /**
     * キャッシュキーを生成します。
     *
     * @param  User  $user  対象ユーザー
     * @return string ユーザー単位のキャッシュキー
     */
    protected function getCacheKey(User $user): string
    {
        return "user.{$user->id}.accessible_tenants";
    }
}
