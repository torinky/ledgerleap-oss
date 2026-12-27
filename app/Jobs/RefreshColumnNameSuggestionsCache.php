<?php

namespace App\Jobs;

use App\Services\ColumnNameSuggestionService;
use Illuminate\Bus\Queueable;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * ADD-21: 台帳定義の列名候補の集計キャッシュをバックグラウンドで作り直す。
 *
 * 台帳定義・フォルダの保存/削除のたびに {@see ColumnNameSuggestionService::queueCacheRefresh()}
 * から積まれる。集計は全テナント横断で 1 本しかないため、複数の保存が短時間に重なっても
 * 二重に走らせる必要はない（{@see ShouldBeUnique} で多重投入を抑える）。
 *
 * `new ColumnNameSuggestionService()` で直接生成する（コンテナ経由で解決すると
 * `Illuminate\Contracts\Cache\Repository` の束縛がテナントタグ付きストアを注入してしまう
 * 罠がある。理由は {@see ColumnNameSuggestionService} のクラス docblock）。
 */
class RefreshColumnNameSuggestionsCache implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * 集計は全社で 1 本のため、一意キーは固定文字列でよい。
     */
    public function uniqueId(): string
    {
        return 'column-name-suggestions-refresh';
    }

    /**
     * dispatch からジョブ処理完了までの間、同じジョブの再投入を抑える秒数。
     * 実測の再集計時間（クラス docblock、約2.3秒）に十分な余裕を持たせる。
     */
    public function uniqueFor(): int
    {
        return 60;
    }

    /**
     * 一意ロックは素のストア（`Cache::store()`）で取る。dispatch がテナント文脈の内側から
     * 呼ばれることがあり、既定の `Cache::` ファサードはテナント初期化中はテナントタグ付きの
     * ラッパーに化ける（`ColumnNameSuggestionService` クラス docblock 参照）。
     * ロックがテナントごとに分かれると、複数テナントの保存が同時に来たときにジョブが
     * テナント数ぶん重複投入され、一意化の意味が無くなる。
     */
    public function uniqueVia(): Repository
    {
        return Cache::store();
    }

    public function handle(): void
    {
        (new ColumnNameSuggestionService)->refreshCache();
    }
}
