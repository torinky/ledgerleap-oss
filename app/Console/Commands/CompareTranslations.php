<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;

class CompareTranslations extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'translations:compare {--dry-run} {--force} {--output= : Write diff result as JSON to the given path}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Compile ledger translations from PHP to JSON (One-Way)';

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $ledgerPhpPath = lang_path('ja/ledger.php');
        $ledgerJsonPath = lang_path('ja.json');

        if (! file_exists($ledgerPhpPath) || ! file_exists($ledgerJsonPath)) {
            $this->error('Translation files missing.');

            return;
        }

        $ledgerPhpArray = require $ledgerPhpPath;
        $ledgerJsonArray = json_decode(file_get_contents($ledgerJsonPath), true);

        // Flatten PHP array and prefix with 'ledger.'
        $flatPhpArray = Arr::dot($ledgerPhpArray);
        $newLedgerJsonKeys = [];
        foreach ($flatPhpArray as $key => $value) {
            $newLedgerJsonKeys["ledger.{$key}"] = $value;
        }

        // Gather existing non-ledger JSON keys
        $cleanedJsonArray = [];
        $existingLedgerKeys = [];
        foreach ($ledgerJsonArray as $key => $value) {
            if (str_starts_with($key, 'ledger.')) {
                $existingLedgerKeys[$key] = $value;
            } else {
                $cleanedJsonArray[$key] = $value;
            }
        }

        // Compare to see if there are changes
        $added = array_diff_key($newLedgerJsonKeys, $existingLedgerKeys);
        $removed = array_diff_key($existingLedgerKeys, $newLedgerJsonKeys);
        $modified = [];
        foreach (array_intersect_key($newLedgerJsonKeys, $existingLedgerKeys) as $k => $v) {
            if ($existingLedgerKeys[$k] !== $v) {
                $modified[$k] = ['old' => $existingLedgerKeys[$k], 'new' => $v];
            }
        }

        if (empty($added) && empty($removed) && empty($modified)) {
            $this->info('No changes detected. ja.json is up to date.');
            $this->writeOutputFile([]);

            return;
        }

        // Print differences
        $this->info('Changes to be applied (PHP -> JSON):');
        foreach ($added as $k => $v) {
            $this->line("<info>+ Added:</info> $k = $v");
        }
        foreach ($removed as $k => $v) {
            $this->line("<error>- Removed:</error> $k = $v");
        }
        foreach ($modified as $k => $v) {
            $this->line("<comment>~ Modified:</comment> $k ({$v['old']} -> {$v['new']})");
        }

        $this->writeOutputFile(array_keys($added + $removed + $modified));

        if ($this->option('dry-run')) {
            $this->info('Dry run completed. No files modified.');

            return;
        }

        if (! $this->option('force')) {
            if (! $this->confirm('Apply changes to ja.json?')) {
                return;
            }
        }

        // 既存の並びを保ち、足したキーだけを並びの位置へ入れる（全体を並べ替えると、足していない行まで差分に出る）。
        $finalJsonArray = self::mergePreservingOrder($ledgerJsonArray, $newLedgerJsonKeys);

        // Update JSON
        $json = json_encode($finalJsonArray, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        file_put_contents($ledgerJsonPath, $json);

        $this->info('lang/ja.json successfully updated with One-Way Sync from PHP!');
    }

    /**
     * 既存の JSON の並びを保ったまま、PHP 由来の ledger.* を反映する。
     *
     * 非 ledger キーは値も位置も変えない。ledger.* は、PHP に無くなったキーを除き、値を PHP の値にする。
     * PHP にだけあるキーは、大文字小文字を区別しない並びで、最初に大きくなる既存キーの前へ入れる。
     *
     * @param  array<string, mixed>  $existing  読み込んだ ja.json
     * @param  array<string, string>  $newLedgerKeys  'ledger.' を付けて平らにした PHP のキーと値
     * @return array<string, mixed>
     */
    public static function mergePreservingOrder(array $existing, array $newLedgerKeys): array
    {
        $pending = array_diff_key($newLedgerKeys, $existing);
        uksort($pending, fn ($a, $b) => strcasecmp((string) $a, (string) $b));

        $result = [];
        foreach ($existing as $key => $value) {
            $isLedger = str_starts_with((string) $key, 'ledger.');
            if ($isLedger && ! array_key_exists($key, $newLedgerKeys)) {
                continue;
            }

            foreach ($pending as $pendingKey => $pendingValue) {
                if (strcasecmp((string) $pendingKey, (string) $key) >= 0) {
                    break;
                }
                $result[$pendingKey] = $pendingValue;
                unset($pending[$pendingKey]);
            }

            $result[$key] = $isLedger ? $newLedgerKeys[$key] : $value;
        }

        return $result + $pending;
    }

    private function writeOutputFile(array $missingKeys): void
    {
        $outputPath = $this->option('output');
        if (! $outputPath) {
            return;
        }

        $diff = [
            'up_to_date' => count($missingKeys) === 0,
            'missing_keys' => $missingKeys,
            'timestamp' => now()->toIso8601String(),
        ];

        $dir = dirname($outputPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents($outputPath, json_encode($diff, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
    }
}
