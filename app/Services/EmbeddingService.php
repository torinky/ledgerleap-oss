<?php

namespace App\Services;

use App\Enums\EmbeddingPurpose;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Python の埋め込みサービスとの HTTP クライアントを担当する。
 *
 * テキストをベクトル化する `embed()` と、サービスの到達性と準備状態を確かめる `healthCheck()` を持つ。
 * 設定は `config/rag.php` から読み、ログは `config/rag.php` の `log_channel` を使う。
 *
 * @see EmbeddingService::embed()
 * @see EmbeddingService::healthCheck()
 */
class EmbeddingService
{
    private string $embeddingServiceUrl;

    private int $timeout;

    private string $logChannel;

    public function __construct()
    {
        $this->embeddingServiceUrl = config('rag.embedding_service.url', 'http://embedding:8000');
        $this->timeout = config('rag.embedding_service.timeout', 60);
        $this->logChannel = config('rag.log_channel', 'stack');
    }

    /**
     * テキストを埋め込みサービスへ渡し、ベクトル配列を返す。
     *
     * 単一の文字列を渡すと 1 次元配列、配列を渡すと 2 次元配列を返す。
     * 呼び出しは先にサービスが healthy になるまで待機し、待機に成功した後にリクエストを発行する。
     * 文字列が空のとき、またはテキストリストが空のときは空配列を返す。
     *
     * @param  string|array<int, string>  $texts  埋め込みに渡すテキスト。単体またはリスト
     * @param  EmbeddingPurpose  $purpose  埋め込みの使い道。接頭辞は使い道の役割から、有効なモデルの設定で決まる
     * @param  int|null  $waitSeconds  サービスが healthy になるまで待機する上限秒数。null のときは `config('rag.embedding_service.timeout')` を使う
     * @return array<int, float>|array<int, array<int, float>> ベクトル配列
     *
     * @throws \Exception 埋め込みが失敗したとき、またはサービスが待機上限までに healthy にならなかったとき
     * @throws \RuntimeException 有効なモデルが設定に無い、または接頭辞の役割が定義されていないとき
     */
    public function embed(string|array $texts, EmbeddingPurpose $purpose, ?int $waitSeconds = null): array
    {
        // Wait for the service to become ready before proceeding.
        $this->waitUntilReady($waitSeconds ?? $this->timeout);

        $isSingleText = is_string($texts);
        $textsToEmbed = $isSingleText ? [$texts] : $texts;

        if (empty($textsToEmbed)) {
            return [];
        }

        $prefix = $this->resolvePrefix($purpose);

        if ($prefix !== '') {
            $textsToEmbed = array_map(fn ($text) => $prefix.$text, $textsToEmbed);
        }

        $startTime = microtime(true);

        try {
            $response = Http::timeout($this->timeout)
                ->post("{$this->embeddingServiceUrl}/embed", [
                    'texts' => $textsToEmbed,
                    'normalize' => true,
                ]);

            if (! $response->successful()) {
                Log::channel($this->logChannel)->error('Embedding service returned an error.', [
                    'status' => $response->status(),
                    'response' => $response->body(),
                ]);
                throw new \RuntimeException(
                    "Embedding service returned status {$response->status()}: {$response->body()}"
                );
            }

            $data = $response->json();
            $duration = microtime(true) - $startTime;

            Log::channel($this->logChannel)->info('Embedding completed successfully.', [
                'text_count' => count($textsToEmbed),
                'duration_ms' => round($duration * 1000, 2),
                'dimension' => $data['dimension'] ?? 'N/A',
                'model' => $data['model'] ?? 'N/A',
            ]);

            return $isSingleText ? $data['embeddings'][0] : $data['embeddings'];
        } catch (\Exception $e) {
            Log::channel($this->logChannel)->error('Failed to call embedding service.', [
                'error' => $e->getMessage(),
                'text_count' => count($textsToEmbed),
            ]);
            throw $e;
        }
    }

    /**
     * 関連レコードの発見で、意味の近さの点数がこの値未満の候補を捨てる足切り。
     *
     * `rag.related_min_score_override` があればそれを使う。
     * 無ければ有効なモデルの `related_min_score` を使う。測っていないモデルは null を返す。
     * null のとき、呼び出し側は意味の近さの候補を使わない。
     */
    public function relatedMinScore(): ?float
    {
        $override = config('rag.related_min_score_override');
        if ($override !== null) {
            return (float) $override;
        }

        $value = $this->resolveActiveModel()['related_min_score'] ?? null;

        return $value === null ? null : (float) $value;
    }

    /**
     * 有効なモデルの設定を引く。
     *
     * `rag.model.active` は `available_models` の鍵でも `name` でも解決する。
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException
     */
    private function resolveActiveModel(): array
    {
        $active = (string) config('rag.model.active');
        $models = (array) config('rag.model.available_models', []);

        $model = $models[$active] ?? null;
        if ($model === null) {
            foreach ($models as $candidate) {
                if (($candidate['name'] ?? null) === $active) {
                    $model = $candidate;
                    break;
                }
            }
        }

        if ($model === null) {
            throw new \RuntimeException("Embedding model '{$active}' is not defined in rag.model.available_models.");
        }

        return $model;
    }

    /**
     * 使い道に対応する接頭辞を、有効なモデルの設定から引く。
     *
     * 解決できないとき、または役割が定義されていないときは、黙って空にせず例外にする。
     *
     * @throws \RuntimeException
     */
    private function resolvePrefix(EmbeddingPurpose $purpose): string
    {
        $active = (string) config('rag.model.active');
        $model = $this->resolveActiveModel();

        $role = $purpose->prefixRole();
        $prefixes = $model['prefix'] ?? [];
        if (! is_array($prefixes) || ! array_key_exists($role, $prefixes) || ! is_string($prefixes[$role])) {
            throw new \RuntimeException("Embedding model '{$active}' has no '{$role}' prefix defined.");
        }

        return $prefixes[$role];
    }

    /**
     * 埋め込みサービスのヘルスエンドポイントを叩き、状態配列を返す。
     *
     * 成功するとサービスが返した JSON をそのまま返す（`status` は必ず文字列にする）。
     * サーバーエラーなら `['status' => 'unhealthy', 'message' => 'Server error']` を返す。
     * 接続できなかった場合は `['status' => 'unreachable']` を返す。
     *
     * @param  int  $timeoutSeconds  1 リクエストあたりのタイムアウト秒数
     * @return array{status: string, ...} サービスの状態
     */
    public function healthCheck(int $timeoutSeconds = 5): array
    {
        try {
            $response = Http::timeout($timeoutSeconds)->get("{$this->embeddingServiceUrl}/health");

            if ($response->serverError()) {
                return ['status' => 'unhealthy', 'message' => 'Server error'];
            }

            $json = $response->json();
            if (! is_array($json)) {
                return ['status' => 'unhealthy', 'message' => 'Invalid response'];
            }

            $status = $json['status'] ?? null;
            if (! is_string($status)) {
                return ['status' => 'unhealthy', 'message' => 'Invalid response'];
            }

            // サービスが返した他の項目（モデル名など）は、ログのためにそのまま残す
            return ['status' => $status] + $json;
        } catch (ConnectionException $e) {
            Log::channel($this->logChannel)->warning('Embedding service is not reachable yet.', [
                'error' => $e->getMessage(),
            ]);

            return ['status' => 'unreachable'];
        } catch (\Exception $e) {
            Log::channel($this->logChannel)->error('Embedding service health check failed.', [
                'error' => $e->getMessage(),
            ]);

            return ['status' => 'unhealthy', 'message' => $e->getMessage()];
        }
    }

    /**
     * サービスが healthy になるまでヘルスチェックを繰り返す。
     *
     * 最初のチェックは必ず行い、以降は残り予算が 10 秒を越えない範囲で sleep を挟んで再試行する。
     * 予算を使い切っても healthy にならない場合は `RuntimeException` を投げる。
     *
     * @param  int  $timeoutSeconds  待機する上限秒数
     *
     * @throws \RuntimeException 上限までに healthy にならなかったとき
     */
    private function waitUntilReady(int $timeoutSeconds): void
    {
        $deadline = time() + $timeoutSeconds;

        // The first check always runs. Every wait afterwards is capped by what is left of the budget, so a short
        // budget ends on time: neither a 5 second request nor a 10 second sleep may run past the deadline.
        do {
            $health = $this->healthCheck(max(1, min(5, $deadline - time())));
            $status = $health['status'];

            if ($status === 'healthy') {
                Log::channel($this->logChannel)->info('Embedding service is ready.');

                return;
            }

            if ($status === 'loading') {
                Log::channel($this->logChannel)->info('Embedding service is loading, waiting...');
            } else {
                Log::channel($this->logChannel)->warning('Embedding service is not healthy, waiting...', ['health' => $health]);
            }

            $remaining = $deadline - time();
            if ($remaining <= 0) {
                break;
            }

            sleep(min(10, $remaining)); // Wait before retrying, but never past the deadline
        } while (time() < $deadline);

        throw new \RuntimeException("Embedding service did not become ready within {$timeoutSeconds} seconds.");
    }
}
