<?php

namespace App\Providers;

use App\Database\MySqlConnection;
use App\Imports\Readers\ChunkedCsvReader;
use App\Models\ApiKey;
use App\Models\AutoLink;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\LedgerDiff;
use App\Models\Organization;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\User;
use App\Modules\ImageUpload\ImageManagerInterface;
use App\Modules\ImageUpload\LocalImageManager;
use App\Notifications\Channels\TenantAwareDatabaseChannel;
use App\Observers\AutoLinkObserver;
use App\Observers\FolderObserver;
use App\Observers\LedgerDefineObserver;
use App\Observers\LedgerDiffObserver;
use App\Observers\LedgerObserver;
use App\Observers\RoleFolderPermissionObserver;
use App\Observers\UserPermissionsObserver;
use App\Services\Activity\ActivityContentVisibility;
use App\Services\ActivityChannelContext;
use App\Services\ActivityGroupContext;
use App\Services\EmbeddingService;
use App\Services\Ledger\RelatedLedgerService;
use App\Services\TenantAccessService;
use App\Services\UserService;
use Barryvdh\LaravelIdeHelper\IdeHelperServiceProvider;
use Illuminate\Database\Connection;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Stancl\Tenancy\Database\Models\Domain;
use Stancl\Tenancy\Middleware\InitializeTenancyByRequestData;
use Vaites\ApacheTika\Client;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->bind(ImageManagerInterface::class, LocalImageManager::class);
        $this->app->register(IdeHelperServiceProvider::class);

        // 活動履歴の内容層の判定器は 1 リクエスト（キューでは 1 ジョブ）の中で共有する。
        // 画面は 1 行につき複数回判定するため、呼ぶたびに作り直すと内部の記録が効かず
        // 台帳定義と墓標の問い合わせが行数の数倍になる（Issue #470）。
        $this->app->scoped(ActivityContentVisibility::class);
        // 読めない定義の下見を、1 回のリクエストの間だけ覚える（#661）
        $this->app->scoped(RelatedLedgerService::class);

        // TenantAccessServiceをシングルトンとして登録
        $this->app->singleton(TenantAccessService::class, function ($app) {
            return new TenantAccessService($app->make(UserService::class));
        });

        $this->app->singleton(EmbeddingService::class, function ($app) {
            return new EmbeddingService;
        });

        $this->app->singleton(Client::class, function ($app) {
            return Client::make('tika', 9998);
        });

        // ADD-10: activity 経路をリクエストスコープで保持するコンテキスト
        $this->app->singleton(ActivityChannelContext::class);

        // ADD-11: AI 操作系列（グループ UUID）をリクエストスコープで保持するコンテキスト
        $this->app->singleton(ActivityGroupContext::class);

        // NAV-16: notifications.tenant_id を書き込むため DatabaseChannel を差し替える
        $this->app->bind(DatabaseChannel::class, TenantAwareDatabaseChannel::class);

        $this->setCustomResolverForMySql();
    }

    /**
     * @return void
     */
    private function setCustomResolverForMySql()
    {
        Connection::resolverFor('mysql', function ($connection, $database, $prefix, $config) {
            return new MySqlConnection($connection, $database, $prefix, $config);
        });
    }

    public function boot(): void
    {
        Log::info('AppServiceProvider booting...');
        // CSV のチャンク読みが毎回ファイル全体を走査する費用をなくす（取り込み前の確認と取り込みの本体）。
        IOFactory::registerReader(IOFactory::READER_CSV, ChunkedCsvReader::class);
        // 識別の行の「読めない定義の下見」を、定義が変わったら捨てる（#661）
        $flushDefineMemo = function (): void {
            if ($this->app->resolved(RelatedLedgerService::class)) {
                $this->app->make(RelatedLedgerService::class)->flushDefineMemo();
            }
        };
        LedgerDefine::saved($flushDefineMemo);
        LedgerDefine::deleted($flushDefineMemo);
        // API キーの停止（#672）。Sanctum のガードがキーを受け入れる所に 1 つだけ条件を足す。
        // REST、MCP の HTTP、stdio（StdioTokenGuard）の 3 つの口は、どれもこのガードを通る。
        Sanctum::usePersonalAccessTokenModel(ApiKey::class);
        Sanctum::authenticateAccessTokensUsing(fn (ApiKey $key, bool $isValid): bool => $isValid && $key->isUsable());

        AutoLink::observe(AutoLinkObserver::class);
        Folder::observe(FolderObserver::class);
        LedgerDiff::observe(LedgerDiffObserver::class);
        Ledger::observe(LedgerObserver::class);
        LedgerDefine::observe(LedgerDefineObserver::class);

        User::observe(UserPermissionsObserver::class);
        Role::observe(UserPermissionsObserver::class);
        Organization::observe(UserPermissionsObserver::class);
        RoleFolderPermission::observe(RoleFolderPermissionObserver::class);

        // Domain モデルが作成される際にUUIDを自動生成
        Domain::creating(function (Domain $domain) {
            $domain->id = $domain->id ?? (string) Str::uuid();
        });

        /*        Livewire::listen('component.hydrate', function ($component) {
                    dd($component);
                    if (tenancy()->initialized) {
                        $component->snapshot['memo']['tenant_id'] = tenant('id');
                    }
                });*/

        // InitializeTenancyByRequestData の設定を変更
        InitializeTenancyByRequestData::$header = null;
        InitializeTenancyByRequestData::$queryParameter = 'snapshot.memo.tenant_id';
    }
}
