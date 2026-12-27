<?php

namespace App\Services;

use App\Models\AttachedFile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class VlmClientService
{
    private array $backendUrls;

    private array $backendTimeouts;

    private string $logChannel;

    private VlmCircuitBreaker $circuitBreaker;

    private ?float $lastDuration = null;

    public function __construct(?VlmCircuitBreaker $circuitBreaker = null)
    {
        $defaultUrl = config('vlm.url', 'http://vlm:8000');
        $defaultTimeout = config('vlm.timeout', 300);

        $this->backendUrls = [
            'image' => config('vlm.backends.image') ?? $defaultUrl,
            'pdf' => config('vlm.backends.pdf') ?? $defaultUrl,
            'pdf_fallback' => config('vlm.backends.pdf_fallback') ?? $defaultUrl,
            'office' => config('vlm.backends.office') ?? $defaultUrl,
            'fallback' => config('vlm.backends.fallback') ?? $defaultUrl,
        ];

        $this->backendTimeouts = [
            'image' => (int) (config('vlm.backend_timeout.image') ?? $defaultTimeout),
            'pdf' => (int) (config('vlm.backend_timeout.pdf') ?? $defaultTimeout),
            'pdf_fallback' => (int) (config('vlm.backend_timeout.pdf_fallback') ?? $defaultTimeout),
            'office' => (int) (config('vlm.backend_timeout.office') ?? $defaultTimeout),
            'fallback' => (int) (config('vlm.backend_timeout.fallback') ?? $defaultTimeout),
        ];

        $this->logChannel = config('vlm.log_channel', 'stack');
        $this->circuitBreaker = $circuitBreaker ?? new VlmCircuitBreaker;
    }

    public function resolveBackendKey(AttachedFile $file): string
    {
        $originalMime = $file->original_mime_type;

        // When the original was an image but the file has been converted to PDF
        // (e.g. JPEG → PDF via OCR), route to the PDF backend. Marker/MinerU
        // produce significantly better structured output (tables, layout) than
        // PaddleOCR for images.
        if ($originalMime && str_starts_with($originalMime, 'image/')) {
            $ext = $this->getPhysicalExtension($file);
            if ($ext === 'pdf') {
                return 'pdf';
            }

            return 'image';
        }

        if ($originalMime === 'application/pdf') {
            return 'pdf';
        }

        if ($originalMime && $file->isOfficeFile()) {
            return 'office';
        }

        // Priority 2: current mime type (may be overwritten by OCR to application/pdf)
        $currentMime = $file->mime;
        if ($currentMime) {
            if (str_starts_with($currentMime, 'image/')) {
                return 'image';
            }
            if ($currentMime === 'application/pdf') {
                return 'pdf';
            }
        }

        // Priority 3: office file detection (DOCX, XLSX, PPTX, etc.)
        if ($file->isOfficeFile()) {
            return 'office';
        }

        // Fallback: physical path extension
        $ext = $this->getPhysicalExtension($file);
        if ($ext === null) {
            return 'fallback';
        }

        return match (true) {
            in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'], true) => 'image',
            $ext === 'pdf' => 'pdf',
            default => 'fallback',
        };
    }

    private function getPhysicalExtension(AttachedFile $file): ?string
    {
        $filePath = $file->getPhysicalPath();
        if (! $filePath) {
            return null;
        }

        return strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    }

    public function extract(AttachedFile $attachedFile): array
    {
        $backendKey = $this->resolveBackendKey($attachedFile);
        $backendUrl = $this->backendUrls[$backendKey] ?? $this->backendUrls['fallback'];
        $timeout = $this->backendTimeouts[$backendKey] ?? $this->backendTimeouts['fallback'];
        $readyWaitTimeout = (int) config('vlm.ready_wait_timeout', 60);

        $this->waitUntilReady($backendUrl, $readyWaitTimeout);

        $filePath = $attachedFile->getPhysicalPath();
        if (! $filePath) {
            throw new RuntimeException("File path is not available for AttachedFile ID: {$attachedFile->id}");
        }

        $startTime = microtime(true);

        try {
            $realExtension = pathinfo($filePath, PATHINFO_EXTENSION);
            $originalFilename = $attachedFile->getOriginalFilenameAttribute() ?? basename($filePath);
            $filenameToSend = pathinfo($originalFilename, PATHINFO_FILENAME).'.'.$realExtension;

            $response = Http::asMultipart()
                ->timeout($timeout)
                ->attach(
                    'file',
                    file_get_contents($filePath),
                    $filenameToSend
                )
                ->post("{$backendUrl}/extract/structured");

            if (! $response->successful()) {
                Log::channel($this->logChannel)->error('VLM service returned an error.', [
                    'status' => $response->status(),
                    'response' => $response->body(),
                    'file_id' => $attachedFile->id,
                    'backend' => $backendKey,
                ]);
                throw new RuntimeException(
                    "VLM service returned status {$response->status()}: {$response->body()}"
                );
            }

            $data = $response->json();
            $duration = microtime(true) - $startTime;

            Log::channel($this->logChannel)->info('VLM extraction completed successfully.', [
                'file_id' => $attachedFile->id,
                'duration_ms' => round($duration * 1000, 2),
                'model' => $data['model'] ?? 'N/A',
                'backend' => $backendKey,
            ]);

            return $data;
        } catch (ConnectionException $e) {
            Log::channel($this->logChannel)->error('Failed to connect to VLM service.', [
                'error' => $e->getMessage(),
                'file_id' => $attachedFile->id,
                'backend' => $backendKey,
            ]);
            throw $e;
        } catch (RuntimeException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::channel($this->logChannel)->error('An unexpected error occurred during VLM extraction.', [
                'error' => $e->getMessage(),
                'file_id' => $attachedFile->id,
                'backend' => $backendKey,
            ]);
            throw new RuntimeException('An unexpected error occurred during VLM extraction.', 0, $e);
        }
    }

    public function healthCheck(?string $backendKey = null): array
    {
        $url = $backendKey
            ? ($this->backendUrls[$backendKey] ?? $this->backendUrls['fallback'])
            : $this->backendUrls['image'];

        try {
            $response = Http::timeout(5)->get("{$url}/health");

            if ($response->serverError()) {
                return ['status' => 'unhealthy', 'message' => 'Server error'];
            }

            return $response->json() ?? ['status' => 'unhealthy', 'message' => 'Invalid response'];
        } catch (ConnectionException $e) {
            Log::channel($this->logChannel)->warning('VLM service is not reachable yet.', [
                'error' => $e->getMessage(),
                'backend' => $backendKey ?? 'default',
            ]);

            return ['status' => 'unreachable'];
        } catch (\Exception $e) {
            Log::channel($this->logChannel)->error('VLM service health check failed.', [
                'error' => $e->getMessage(),
                'backend' => $backendKey ?? 'default',
            ]);

            return ['status' => 'unhealthy', 'message' => $e->getMessage()];
        }
    }

    public function healthCheckAll(): array
    {
        $results = [];
        $backends = ['image', 'pdf', 'pdf_fallback', 'office'];

        foreach ($backends as $backend) {
            $url = $this->backendUrls[$backend] ?? $this->backendUrls['fallback'];
            $backendLabel = $backend;

            try {
                $response = Http::timeout(5)->get("{$url}/health");

                if ($response->serverError()) {
                    $results[$backendLabel] = ['status' => 'unhealthy', 'message' => 'Server error'];
                } else {
                    $results[$backendLabel] = $response->json() ?? ['status' => 'unhealthy', 'message' => 'Invalid response'];
                }
            } catch (ConnectionException $e) {
                Log::channel($this->logChannel)->warning('VLM service is not reachable.', [
                    'error' => $e->getMessage(),
                    'backend' => $backendLabel,
                ]);
                $results[$backendLabel] = ['status' => 'unreachable'];
            } catch (\Exception $e) {
                Log::channel($this->logChannel)->error('VLM service health check failed.', [
                    'error' => $e->getMessage(),
                    'backend' => $backendLabel,
                ]);
                $results[$backendLabel] = ['status' => 'unhealthy', 'message' => $e->getMessage()];
            }
        }

        return $results;
    }

    protected function waitUntilReady(string $url, int $timeoutSeconds): void
    {
        $startTime = time();
        $sleepBetweenRetries = 10;

        while (true) {
            $elapsed = time() - $startTime;
            if ($elapsed >= $timeoutSeconds) {
                break;
            }

            try {
                $response = Http::timeout(5)->get("{$url}/health");
                $health = $response->json() ?? [];
                $status = $health['status'] ?? 'unhealthy';

                if ($status === 'healthy') {
                    Log::channel($this->logChannel)->info('VLM service is ready.', ['url' => $url]);

                    return;
                }
            } catch (ConnectionException $e) {
                // Service not ready yet
            }

            Log::channel($this->logChannel)->warning('VLM service is not healthy, waiting...', ['url' => $url]);

            $remaining = $timeoutSeconds - (time() - $startTime);
            if ($remaining <= 0) {
                break;
            }
            sleep(min($sleepBetweenRetries, $remaining));
        }

        throw new RuntimeException("VLM service did not become ready within {$timeoutSeconds} seconds.");
    }

    public function extractWithFallback(AttachedFile $file): array
    {
        $backendKey = $this->resolveBackendKey($file);
        $chain = $this->getFallbackChain($backendKey);

        $lastException = null;
        foreach ($chain as $backend) {
            if ($this->circuitBreaker->isOpen($backend)) {
                Log::channel($this->logChannel)->info('[VLM] Circuit open, skipping backend', [
                    'backend' => $backend,
                    'file_id' => $file->id,
                ]);

                continue;
            }

            // 半開: 通行トークンを取得できた 1 プロセスだけ試行する
            if (
                $this->circuitBreaker->isHalfOpen($backend)
                && ! $this->circuitBreaker->tryAcquireHalfOpen($backend)
            ) {
                Log::channel($this->logChannel)->info('[VLM] Circuit half-open, token not acquired, skipping backend', [
                    'backend' => $backend,
                    'file_id' => $file->id,
                ]);

                continue;
            }

            try {
                $result = $this->extractSingle($file, $backend);
                $this->circuitBreaker->recordSuccess($backend);

                Log::channel($this->logChannel)->info('[VLM] Extraction succeeded', [
                    'backend' => $backend,
                    'file_id' => $file->id,
                    'duration_ms' => $this->lastDuration ? round($this->lastDuration * 1000, 2) : null,
                ]);

                return $result;
            } catch (\Exception $e) {
                $this->circuitBreaker->recordFailure($backend);
                $durationMs = $this->lastDuration ? round($this->lastDuration * 1000, 2) : null;

                Log::channel($this->logChannel)->warning('[VLM] Backend failed, trying fallback', [
                    'backend' => $backend,
                    'reason' => $e->getMessage(),
                    'duration_ms' => $durationMs,
                    'file_id' => $file->id,
                    'chain' => $chain,
                    'fallback_to' => $this->resolveNextBackend($backend, $chain),
                ]);

                $lastException = $e;
            }
        }

        throw new RuntimeException('All VLM backends exhausted', 0, $lastException);
    }

    public function extractWithBackend(AttachedFile $file, string $backendKey): array
    {
        return $this->extractSingle($file, $backendKey);
    }

    public function getFallbackChain(string $backendKey): array
    {
        $configKey = match ($backendKey) {
            'image' => 'image',
            'office' => 'office',
            default => 'pdf',
        };

        if ($configKey === 'image') {
            $imageChain = config('vlm.fallback_chain.image');
            if ($imageChain !== null) {
                return $imageChain;
            }

            return ['image'];
        }

        if ($configKey === 'office') {
            $officeChain = config('vlm.fallback_chain.office');
            if ($officeChain !== null) {
                return $officeChain;
            }

            return ['office'];
        }

        $configOrder = config('vlm.fallback_chain.pdf');
        if ($configOrder !== null) {
            return $configOrder;
        }

        if ($this->hasCuda()) {
            return ['pdf', 'pdf_fallback'];
        }

        return ['pdf_fallback', 'pdf'];
    }

    private function extractSingle(AttachedFile $file, string $backendKey): array
    {
        $backendUrl = $this->backendUrls[$backendKey] ?? $this->backendUrls['fallback'];
        $timeout = $this->backendTimeouts[$backendKey] ?? $this->backendTimeouts['fallback'];
        $readyWaitTimeout = (int) config('vlm.ready_wait_timeout', 60);

        $this->waitUntilReady($backendUrl, $readyWaitTimeout);

        $filePath = $file->getPhysicalPath();
        if (! $filePath) {
            throw new RuntimeException("File path is not available for AttachedFile ID: {$file->id}");
        }

        $startTime = microtime(true);

        try {
            $realExtension = pathinfo($filePath, PATHINFO_EXTENSION);
            $filenameToSend = pathinfo($file->getOriginalFilenameAttribute() ?? basename($filePath), PATHINFO_FILENAME).'.'.$realExtension;

            $response = Http::asMultipart()
                ->timeout($timeout)
                ->attach(
                    'file',
                    file_get_contents($filePath),
                    $filenameToSend
                )
                ->post("{$backendUrl}/extract/structured");

            if (! $response->successful()) {
                Log::channel($this->logChannel)->error('VLM service returned an error.', [
                    'status' => $response->status(),
                    'response' => $response->body(),
                    'file_id' => $file->id,
                    'backend' => $backendKey,
                ]);
                throw new RuntimeException(
                    "VLM service returned status {$response->status()}: {$response->body()}"
                );
            }

            return $response->json();
        } catch (ConnectionException $e) {
            Log::channel($this->logChannel)->error('Failed to connect to VLM service.', [
                'error' => $e->getMessage(),
                'file_id' => $file->id,
                'backend' => $backendKey,
            ]);
            throw $e;
        } catch (RuntimeException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::channel($this->logChannel)->error('An unexpected error occurred during VLM extraction.', [
                'error' => $e->getMessage(),
                'file_id' => $file->id,
                'backend' => $backendKey,
            ]);
            throw new RuntimeException('An unexpected error occurred during VLM extraction.', 0, $e);
        } finally {
            $this->lastDuration = microtime(true) - ($startTime ?? microtime(true));
        }
    }

    private function hasCuda(): bool
    {
        return env('VLM_GPU_ENABLED', false) || env('VLM_RUNTIME') === 'nvidia';
    }

    private function resolveNextBackend(string $currentBackend, array $chain): ?string
    {
        $currentIndex = array_search($currentBackend, $chain, true);
        if ($currentIndex === false || $currentIndex >= count($chain) - 1) {
            return null;
        }

        return $chain[$currentIndex + 1];
    }
}
