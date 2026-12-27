<?php

namespace App\Services;

use App\Models\LedgerDefine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * auto_number カラムのパターン生成・収集サービス
 *
 * AutoLinkService と RelatedLedgers の両方から共用される。
 * 現在のテナントの auto_number カラム定義からパターンを収集しキャッシュする。
 */
class AutoNumberPatternService
{
    /**
     * auto_number カラムの設定から、パターンマッチング用の正規表現を生成する
     *
     * @param  object  $options  auto_number カラムの options (prefix, digits, revision)
     * @param  bool  $isUnique  unique フラグ
     * @return string 正規表現パターン
     */
    public function generatePattern(object $options, bool $isUnique): string
    {
        $prefix = preg_quote($options->prefix ?? '', '/');
        $digits = max(1, (int) ($options->digits ?? 3));
        $revision = preg_quote($options->revision ?? '', '/');

        // 数字部分: 指定桁数以上の数字にマッチ
        $numberPattern = '\d{'.$digits.',}';

        if ($isUnique) {
            // unique の場合、版記号は無視（任意の文字が続いても可）
            return '/('.$prefix.$numberPattern.'.*?)/u';
        } else {
            // unique でない場合、版記号まで厳密にマッチ
            if (! empty($revision)) {
                return '/('.$prefix.$numberPattern.$revision.')/u';
            } else {
                return '/('.$prefix.$numberPattern.')(?![0-9])/u'; // 後ろに数字が続かない
            }
        }
    }

    /**
     * 現在のテナントの auto_number カラム定義からパターン情報のコレクションを返す
     *
     * 60分キャッシュ済み。RelatedLedgers のパターンBマッチングで利用する。
     * テナント文脈外（tenancy 未初期化）では空コレクションを返す。
     *
     * @return Collection<int, array{pattern: string, column_name: string, define_id: int, define_title: string}>
     */
    public function getPatterns(): Collection
    {
        // LedgerDefine の BelongsToTenant グローバルスコープ（TenantScope）は
        // tenancy()->initialized のときだけ tenant_id で絞り込む。
        // 未初期化のまま実行すると全テナントの auto_number 書式が正規表現として返り、
        // RelatedLedgerService::extractAutoNumberValues() が他テナントの採番書式に
        // 一致した自由記述をそのまま識別子として抽出してしまう。
        if (! tenancy()->initialized) {
            return collect();
        }

        // Cache::tags() はテナント初期化中なら stancl の CacheManager が
        // tenant{id} タグを自動付与するが、キーにもテナントIDを含めて二重に分離する
        $cacheKey = 'auto_number_patterns:'.tenant()->getTenantKey();

        return Cache::tags(['auto_links'])->remember($cacheKey, now()->addMinutes(60), function () {
            $patterns = collect();

            // 現在のテナントの台帳定義のみ取得（TenantScope が tenant_id で絞り込む）
            $ledgerDefines = LedgerDefine::with('folder')->get();

            foreach ($ledgerDefines as $define) {
                foreach ($define->column_define as $column) {
                    if ($column->type !== 'auto_number') {
                        continue;
                    }

                    $pattern = $this->generatePattern(
                        (object) $column->options,
                        $column->unique ?? false
                    );

                    $patterns->push([
                        'pattern' => $pattern,
                        'column_name' => $column->name,
                        'define_id' => $define->id,
                        'define_title' => $define->title,
                    ]);
                }
            }

            return $patterns;
        });
    }
}
