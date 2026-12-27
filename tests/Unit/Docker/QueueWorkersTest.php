<?php

namespace Tests\Unit\Docker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * redis-long-running の専用キューに載せるジョブを、実際に動かす構成が揃っているかを確かめる（#637）。
 *
 * 本番の queue サービスが `queue:work --tries=3`（既定のキューだけ）で動いていたため、取り込みの確認
 * （import-preflight）、締め（ledger-import）、RAG の索引（rag-index）を誰も処理せず、画面は待ち続けた。
 * ジョブが載せるキューごとに、supervisord.conf にそのキューを見るワーカーがあること、開発用と本番の
 * compose の queue サービスが、その supervisord を動かすことを見る。
 */
class QueueWorkersTest extends TestCase
{
    /** redis-long-running の retry_after より、ワーカーの --timeout が短くなければ、同じジョブが二重に走る。 */
    private const RETRY_AFTER_LONG_RUNNING = 3900;

    /**
     * ワーカーが無いまま、既に載っているキュー。この試験を足した時点で見つかった分で、ここでは直さない。
     * 直したら、この行を消す。新しいキューを足してはならない。
     *
     * @var list<string>
     */
    private const KNOWN_UNCONSUMED = ['vlm-pdf', 'vlm-image'];

    /**
     * @return array<string, list<string>> 接続 => 見ているキューの名前
     */
    private function supervisordConsumers(): array
    {
        $conf = file_get_contents(base_path('docker/app/supervisord.conf'));
        preg_match_all('/^command=php \/var\/www\/html\/artisan queue:work (\S+) (.*)$/m', $conf, $matches, PREG_SET_ORDER);

        $consumers = [];
        foreach ($matches as [, $connection, $options]) {
            $this->assertMatchesRegularExpression('/--queue=(\S+)/', $options, "{$connection} のワーカーにキューの指定が無い");
            preg_match('/--queue=(\S+)/', $options, $queue);
            foreach (explode(',', $queue[1]) as $name) {
                $consumers[$connection][] = $name;
            }
        }

        return $consumers;
    }

    /**
     * redis-long-running に載せるジョブが指定するキューの名前（app/ の onQueue('...') の直書き）。
     *
     * @return list<string>
     */
    private function longRunningQueuesUsedByJobs(): array
    {
        $queues = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app/Jobs')));
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (! str_contains($source, "onConnection('redis-long-running')") && ! str_contains($source, 'preflight_connection')) {
                continue;
            }
            preg_match_all("/onQueue\\('([^']+)'\\)/", $source, $found);
            array_push($queues, ...$found[1]);
        }

        return array_values(array_unique($queues));
    }

    #[Test]
    public function 長い処理用の接続に載せるジョブのキューは_いずれかのワーカーが見ている(): void
    {
        $watched = $this->supervisordConsumers()['redis-long-running'] ?? [];
        $used = $this->longRunningQueuesUsedByJobs();

        // 取り込みの確認と締め、RAG の索引は、この変更の対象。見つけ損ねて通らないよう、名前でも確かめる。
        foreach (['import-preflight', 'ledger-import', 'rag-index'] as $required) {
            $this->assertContains($required, $used, "{$required} を載せるジョブが見つからない（試験の探し方が古い）");
        }

        $unconsumed = array_values(array_diff($used, $watched, self::KNOWN_UNCONSUMED));
        $this->assertSame([], $unconsumed, 'ジョブが載せるキューを見るワーカーが、docker/app/supervisord.conf に無い: '.implode(', ', $unconsumed));

        $stillUnconsumed = array_intersect(self::KNOWN_UNCONSUMED, $watched);
        $this->assertSame([], array_values($stillUnconsumed), '既知の未消費のキューにワーカーができた。KNOWN_UNCONSUMED から外す。');
    }

    #[Test]
    public function 取り込みの確認は_締めと別のキューを見る専用のワーカーが処理する(): void
    {
        $conf = file_get_contents(base_path('docker/app/supervisord.conf'));

        $this->assertMatchesRegularExpression('/queue:work redis-long-running --queue=import-preflight /', $conf);
        // 同じワーカーが両方を見ると、重い締めの間、確認が順番を待たされる。
        $this->assertDoesNotMatchRegularExpression('/--queue=\S*import-preflight\S*ledger-import|--queue=\S*ledger-import\S*import-preflight/', $conf);
        $this->assertMatchesRegularExpression('/\[program:queue-import-preflight\][^\[]*numprocs=([2-9]|\d{2,})/s', $conf, '数人が同時に選ぶ。ワーカーは 2 本以上');
    }

    #[Test]
    public function 長い処理用の接続のワーカーの_timeout_は_retry_after_より短い(): void
    {
        $this->assertSame(self::RETRY_AFTER_LONG_RUNNING, config('queue.connections.redis-long-running.retry_after'));

        $conf = file_get_contents(base_path('docker/app/supervisord.conf'));
        preg_match_all('/queue:work redis-long-running .*--timeout=(\d+)/', $conf, $timeouts);
        $this->assertNotEmpty($timeouts[1]);
        foreach ($timeouts[1] as $timeout) {
            $this->assertLessThan(self::RETRY_AFTER_LONG_RUNNING, (int) $timeout);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function composeFiles(): array
    {
        $files = ['開発用 docker-compose.yml' => ['docker-compose.yml']];

        // 本番の構成は公開リポジトリに含まれない。
        if (file_exists(dirname(__DIR__, 3).'/docker-compose.prod.yml')) {
            $files['本番 docker-compose.prod.yml'] = ['docker-compose.prod.yml'];
        }

        return $files;
    }

    #[Test]
    #[DataProvider('composeFiles')]
    public function queue_サービスは_supervisord_でワーカーを動かす(string $composeFile): void
    {
        $compose = Yaml::parseFile(base_path($composeFile));
        $queue = $compose['services']['queue'] ?? null;
        $this->assertNotNull($queue, "{$composeFile} に queue サービスが無い");

        $command = $queue['command'] ?? [];
        $this->assertSame('/usr/bin/supervisord', $command[0] ?? null, "{$composeFile} の queue が supervisord で動いていない（既定のキューしか見ない）");
        $this->assertSame('/etc/supervisor/conf.d/supervisord.conf', $command[2] ?? null);

        // 画像の中の supervisord.conf は、リポジトリの docker/app/supervisord.conf をコピーしたもの。
        $dockerfile = file_get_contents(base_path('docker/app/'.basename($queue['build']['dockerfile'])));
        $this->assertStringContainsString('COPY supervisord.conf /etc/supervisor/conf.d/supervisord.conf', $dockerfile);

        // DockerfileQueue は `FROM app`。名前付きコンテキストが無いと、build が基底の画像を引けない。
        $this->assertStringStartsWith('FROM app', preg_replace('/^(?:#.*\n|\s*\n)+/', '', $dockerfile));
        $this->assertSame('service:laravel', $queue['build']['additional_contexts']['app'] ?? null, "{$composeFile} の queue の build に additional_contexts.app が無い");
    }

    /**
     * .env.example のままだと DOCKER_GROUP_ID は未設定で、空文字を渡すと画像の作成が止まる。
     */
    #[Test]
    #[DataProvider('composeFiles')]
    public function queue_サービスは_env_が未設定でも作れて_読み取りのコンテナ名を受け取る(string $composeFile): void
    {
        $queue = Yaml::parseFile(base_path($composeFile))['services']['queue'];

        $this->assertSame('${DOCKER_GROUP_ID:-0}', $queue['build']['args']['DOCKER_GROUP_ID']);
        $this->assertSame(['${DOCKER_GROUP_ID:-0}'], $queue['group_add']);
        $this->assertSame('${COMPOSE_PROJECT_NAME:-ledgerleap}-ocrmypdf-1', $queue['environment']['OCRMYPDF_CONTAINER']);
    }
}
