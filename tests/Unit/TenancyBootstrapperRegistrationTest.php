<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Stancl\Tenancy\Events\TenancyInitialized;
use Tests\TestCase;

/**
 * tenancy の bootstrapper が動いていないことを固定する（#624）。
 *
 * `config/tenancy.php` に bootstrapper を並べても、`TenancyInitialized` を購読する
 * listener が無ければ実行されない。以前は設定だけが残り、効いているように読めていた。
 * 有効にする判断をしたときは、この試験を直すのではなく、キャッシュのタグ、ファイルの
 * 保存先、キューの文脈が変わることを確かめたうえで設定と購読をそろえること。
 */
final class TenancyBootstrapperRegistrationTest extends TestCase
{
    #[Test]
    public function bootstrapperが設定されていない(): void
    {
        $this->assertSame([], config('tenancy.bootstrappers'));
    }

    #[Test]
    public function tenancy初期化を購読しているlistenerが無い(): void
    {
        $this->assertFalse(
            $this->app['events']->hasListeners(TenancyInitialized::class),
            'TenancyInitialized の購読を足すなら、config/tenancy.php の bootstrappers と'.
            '影響（キャッシュのタグ、ファイルの保存先、キューの文脈）を同じ変更で決めること（#624）。'
        );
    }
}
