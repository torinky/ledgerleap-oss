<?php

namespace App\Services\Ledger;

use App\Models\User;
use App\Services\UserPreferences;

/**
 * 台帳リスト（新一覧）の利用者設定の読み書き（#513）。
 *
 * 保存先は users.ui_preferences（JSON、テナントに依らない）。クライアントから届く値は信用せず、
 * ここで許す値と範囲に正規化してから保存する。未保存の項目は既定値を返す。
 *
 * 保存は User モデルの save() を通さない。User の saved イベントは権限のキャッシュを破棄するため、
 * 表示の設定を変えるたびに権限のキャッシュが消えてしまう。設定の変更は権限に関係しない。
 */
class LedgerListPreferences
{
    public const DENSITIES = ['tight', 'standard', 'comfortable', 'glove', 'thick'];

    public const TEXT_SIZES = ['standard', 'large'];

    public const SHAPES = ['auto', 'table', 'card'];

    /** 添付の見せ方（#514、モック v15 の data-filemode）。利用者ごとに全体で 1 つ。 */
    public const FILE_MODES = ['icon', 'compact', 'full'];

    public const FILE_MODE_DEFAULT = 'compact';

    /** 列幅の範囲（px）。 */
    public const WIDTH_MIN = 60;

    public const WIDTH_MAX = 800;

    /** 先頭から固定できるデータ列の数。 */
    public const PIN_MAX = 3;

    /** フォルダドロワーの幅（px）。既定は 300。 */
    public const DRAWER_WIDTH_DEFAULT = 300;

    public const DRAWER_WIDTH_MIN = 240;

    public const DRAWER_WIDTH_MAX = 640;

    /** 読むパネルの幅（px）。既定は 560。ドロワーと同じく利用者ごとに 1 つ。 */
    public const READ_WIDTH_DEFAULT = 560;

    public const READ_WIDTH_MIN = 480;

    public const READ_WIDTH_MAX = 960;

    /** 台帳定義の編集 v2 の木の幅（px、#570）。null は表示の設定の既定。右の詳細が読めなくならないよう範囲を持つ。 */
    public const TREE_WIDTH_MIN = 280;

    public const TREE_WIDTH_MAX = 720;

    /** 1 ページの件数の選択肢と既定（#514 §5-18）。検索条件ではなく利用者の好みとして持つ。 */
    public const PER_PAGES = [10, 25, 50, 100];

    public const PER_PAGE_DEFAULT = 100;

    /** 1 つの台帳定義で保存する列の並びの件数の上限。 */
    public const ORDER_MAX = 200;

    /** 保存する台帳定義の数の上限。設定が際限なく増えないようにする。 */
    public const DEFINES_MAX = 200;

    /**
     * @return array{density: string, text_size: string, shape: string, file_mode: string, column_filter: bool, per_page: int, drawer_width: int, read_width: int, define_tree_width: int|null, columns: array<int, array{hidden: array<int, int>, widths: array<int, int>, pin: int, folded: bool, order: array<int, int>}>}
     */
    public function forUser(?User $user): array
    {
        return $this->normalize($user->ui_preferences ?? []);
    }

    /**
     * 設定の一部を更新して保存する。渡した項目だけを差し替え、他は保つ。
     *
     * @param  array<string, mixed>  $patch  density / text_size / shape / file_mode / column_filter / per_page / drawer_width / read_width / columns（台帳定義 ID => 設定）
     * @return array 保存後の設定
     */
    public function save(User $user, array $patch): array
    {
        $current = $this->forUser($user);
        $merged = array_replace($current, array_intersect_key($patch, $current));

        // 台帳定義ごとの列の設定は、渡された台帳定義だけを差し替える。
        if (isset($patch['columns']) && is_array($patch['columns'])) {
            $merged['columns'] = $current['columns'] + [];
            foreach ($patch['columns'] as $defineId => $columns) {
                $merged['columns'][(int) $defineId] = $columns;
            }
        }

        $normalized = $this->normalize($merged);

        // 同じ欄に保存するポータルなどの設定は残す。画面から届いた値は一覧の設定だけを採用する。
        app(UserPreferences::class)->patch($user, $normalized);

        return $normalized;
    }

    /**
     * 許す値と範囲へ正規化する。範囲外や未知の値は既定値に戻す。
     *
     * @param  array<string, mixed>  $raw
     */
    public function normalize(array $raw): array
    {
        $columns = [];
        foreach ((array) ($raw['columns'] ?? []) as $defineId => $setting) {
            if (! is_numeric($defineId) || ! is_array($setting)) {
                continue;
            }
            $hidden = array_values(array_unique(array_map('intval', array_filter((array) ($setting['hidden'] ?? []), 'is_numeric'))));
            $widths = [];
            foreach ((array) ($setting['widths'] ?? []) as $columnId => $width) {
                if (is_numeric($columnId) && is_numeric($width)) {
                    $widths[(int) $columnId] = max(self::WIDTH_MIN, min(self::WIDTH_MAX, (int) $width));
                }
            }
            $columns[(int) $defineId] = [
                'hidden' => $hidden,
                'widths' => $widths,
                'pin' => max(0, min(self::PIN_MAX, (int) ($setting['pin'] ?? 0))),
                // 台帳ヘッダの「たたむ」（#514）。行を隠すだけで、件数とページの区切りは変えない。
                'folded' => filter_var($setting['folded'] ?? false, FILTER_VALIDATE_BOOLEAN),
                // 画面の列の並び（列 ID の配列）。空なら定義の order 順。画面だけで、CSV の列順は変えない。
                'order' => array_slice(array_values(array_unique(array_filter(
                    array_map('intval', array_filter((array) ($setting['order'] ?? []), 'is_numeric')),
                    fn (int $id) => $id >= 0,
                ))), 0, self::ORDER_MAX),
            ];
            // 既定のままの台帳定義は持たない。開き直しや列の初期化で残った空の項目が上限を埋め、
            // 新しい台帳定義の設定が保存されなくなるのを防ぐ。
            if ($columns[(int) $defineId] === ['hidden' => [], 'widths' => [], 'pin' => 0, 'folded' => false, 'order' => []]) {
                unset($columns[(int) $defineId]);
            }
        }

        // 上限を超えたら古い台帳定義から捨てる。保存時の追加は末尾に来るので、今変えた設定は残る。
        $columns = array_slice($columns, -self::DEFINES_MAX, null, true);

        return [
            'density' => in_array($raw['density'] ?? null, self::DENSITIES, true) ? $raw['density'] : 'standard',
            'text_size' => in_array($raw['text_size'] ?? null, self::TEXT_SIZES, true) ? $raw['text_size'] : 'standard',
            'shape' => in_array($raw['shape'] ?? null, self::SHAPES, true) ? $raw['shape'] : 'auto',
            // 添付の見せ方（利用者ごと、全体で 1 つ、#514）。
            'file_mode' => in_array($raw['file_mode'] ?? null, self::FILE_MODES, true) ? $raw['file_mode'] : self::FILE_MODE_DEFAULT,
            // 列見出しの下のフィルタ入力を出すか（利用者ごと、全体で 1 つ、#514）。未保存は出す。
            'column_filter' => filter_var($raw['column_filter'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true,
            // 1 ページの件数（利用者ごと、全体で 1 つ、#514 §5-18）。選択肢以外は既定に戻す。
            'per_page' => in_array((int) ($raw['per_page'] ?? 0), self::PER_PAGES, true) ? (int) $raw['per_page'] : self::PER_PAGE_DEFAULT,
            // フォルダドロワーの幅（利用者ごと、全体で 1 つ）。範囲は丸める。
            'drawer_width' => is_numeric($raw['drawer_width'] ?? null)
                ? max(self::DRAWER_WIDTH_MIN, min(self::DRAWER_WIDTH_MAX, (int) $raw['drawer_width']))
                : self::DRAWER_WIDTH_DEFAULT,
            // 読むパネルの幅（利用者ごと、全体で 1 つ）。範囲は丸める。
            'read_width' => is_numeric($raw['read_width'] ?? null)
                ? max(self::READ_WIDTH_MIN, min(self::READ_WIDTH_MAX, (int) $raw['read_width']))
                : self::READ_WIDTH_DEFAULT,
            'define_tree_width' => is_numeric($raw['define_tree_width'] ?? null)
                ? max(self::TREE_WIDTH_MIN, min(self::TREE_WIDTH_MAX, (int) $raw['define_tree_width']))
                : null,
            'columns' => $columns,
        ];
    }
}
