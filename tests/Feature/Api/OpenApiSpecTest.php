<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Route;
use OpenApi\Analysers\AttributeAnnotationFactory;
use OpenApi\Analysers\ReflectionAnalyser;
use OpenApi\Generator;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps

/**
 * docs/api/openapi.json が生成でき、実装の口と食い違わないことを確かめる。
 *
 * 生成器は注釈を読めないとき、コマンドの失敗だけを残して openapi.json を更新しない。
 * そのため手元で生成しない限り、文書が古いままでも気づけない。
 * ここでは l5-swagger と同じ設定で生成し、ルートとコミット済みの文書の両方と突き合わせる。
 */
class OpenApiSpecTest extends TestCase
{
    /**
     * l5-swagger の既定と同じく、PHP 属性だけを読んで生成する。
     * l5-swagger:generate はファイルを書き換えるため、テストでは直接生成器を呼ぶ。
     *
     * @return array<string, mixed>
     */
    private function generate(): array
    {
        $generator = (new Generator)->setAnalyser(new ReflectionAnalyser([
            new AttributeAnnotationFactory,
        ]));

        $openapi = $generator->generate(
            config('l5-swagger.documentations.default.paths.annotations')
        );

        $this->assertNotNull($openapi);

        return json_decode($openapi->toJson(), true);
    }

    /**
     * api/v1 の口を、パス形式の版があるかどうかと組にして集める。
     *
     * パス形式（{tenant}/api/v1/...）は paths に重ねて書かず、Server で表す。
     * そのため同じ口のドメイン形式とパス形式を 1 つの操作として扱う。
     *
     * @return array<string, bool> "GET /api/v1/..." => パス形式の版があるか
     */
    private function apiOperations(): array
    {
        $operations = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $pathBased = str_starts_with($uri, '{tenant}/api/v1/');
            if (! $pathBased && ! str_starts_with($uri, 'api/v1/')) {
                continue;
            }

            $path = '/'.($pathBased ? substr($uri, strlen('{tenant}/')) : $uri);
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $key = "{$method} {$path}";
                $operations[$key] = ($operations[$key] ?? false) || $pathBased;
            }
        }

        return $operations;
    }

    #[Test]
    public function api_v1_の口はすべて_openapi_に載る(): void
    {
        $paths = $this->generate()['paths'];

        $missing = [];
        foreach (array_keys($this->apiOperations()) as $key) {
            [$method, $path] = explode(' ', $key, 2);
            if (! isset($paths[$path][strtolower($method)])) {
                $missing[] = $key;
            }
        }

        $this->assertSame([], $missing, 'OpenAPI の属性が無い口がある');
    }

    /**
     * 文書全体の Server にはパス形式が含まれる。
     * パス形式の版が無い口は、操作単位の servers でドメイン形式だけに絞る。
     */
    #[Test]
    public function パス形式の無い口だけが_servers_を上書きする(): void
    {
        $paths = $this->generate()['paths'];

        $mismatched = [];
        foreach ($this->apiOperations() as $key => $pathBased) {
            [$method, $path] = explode(' ', $key, 2);
            $overridden = isset($paths[$path][strtolower($method)]['servers']);
            if ($overridden === $pathBased) {
                $mismatched[] = $key;
            }
        }

        $this->assertSame([], $mismatched, 'servers の上書きとパス形式ルートの有無が食い違う');
    }

    #[Test]
    public function コミット済みの_openapi_json_は生成結果と一致する(): void
    {
        $committed = json_decode(
            file_get_contents(base_path('docs/api/openapi.json')),
            true
        );

        $this->assertEquals(
            $this->generate(),
            $committed,
            'docs/api/openapi.json が古い。sail artisan l5-swagger:generate で再生成する'
        );
    }
}
