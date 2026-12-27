<?php

namespace App\Services;

use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\User;

/**
 * 秘密区分を下げる保存を見分け、注意の行を残す（#562、personas-and-scenarios.md §11、Q9）。
 *
 * 書き込みの段の人も区分を下げてよい。下げる前に画面で確認を求め、保存したら活動履歴に
 * `confidentiality_lowered`（`severity: warning`）を残して、あとからたどれるようにする。
 * 判定は継承を含む実効の区分で行う。定義やフォルダ自身の値が空でも、親の区分が効いている。
 */
class ConfidentialityLoweringService
{
    public const EVENT = 'confidentiality_lowered';

    /**
     * 区分の重さ。config の並び順（軽い順）で決める。
     */
    public static function rank(string $level): int
    {
        $index = array_search($level, array_keys(ConfidentialityLevelService::allLevels()), true);

        return $index === false ? 0 : $index;
    }

    /**
     * 保存の前の実効の区分。作るときは、置き場所の親の実効の区分を前とみなす。
     *
     * @return array{level: string, source: ?array}
     */
    public static function effectiveBefore(Folder|LedgerDefine|null $existing, ?Folder $parent): array
    {
        if ($existing?->exists) {
            return self::summarize(ConfidentialityLevelService::getEffectiveLevel($existing->fresh()));
        }
        if ($parent) {
            return self::summarize(ConfidentialityLevelService::getEffectiveLevel($parent));
        }

        return self::summarize(ConfidentialityLevelService::getEffectiveLevel(new Folder));
    }

    /**
     * 保存したあとの実効の区分を、書き込まずに求める。
     *
     * @param  string|null  $level  空なら親から継承する
     * @return array{level: string, source: ?array}
     */
    public static function effectiveAfter(Folder|LedgerDefine $model, ?string $level, ?Folder $parent): array
    {
        // 保存しない写し。replicate() は戻りが Model 型になり、実効の区分の判定へ渡せない。
        // 判定は属性とリレーションだけを見るので、複製でも同じ結果になる。
        $probe = clone $model;
        $probe->confidentiality_level = $level ?: null;
        if ($probe instanceof LedgerDefine) {
            $probe->setRelation('folder', $parent);
        } else {
            $probe->setRelation('parent', $parent);
        }

        return self::summarize(ConfidentialityLevelService::getEffectiveLevel($probe));
    }

    public static function isLowering(array $before, array $after): bool
    {
        return self::rank($after['level']) < self::rank($before['level']);
    }

    /**
     * 下げた保存を、変更の行とは別の注意の行として残す。
     */
    public static function record(Folder|LedgerDefine $subject, User $causer, array $before, array $after, ?array $scopesBefore, ?array $scopesAfter): void
    {
        activity($subject instanceof LedgerDefine ? 'ledger_define' : 'folder')
            ->performedOn($subject)
            ->causedBy($causer)
            ->event(self::EVENT)
            ->withProperties([
                'severity' => 'warning',
                'before' => $before,
                'after' => $after,
                'scopes_before' => $scopesBefore,
                'scopes_after' => $scopesAfter,
            ])
            ->log(__('ledger.activity.event.confidentiality_lowered', [
                'before' => ConfidentialityLevelService::label($before['level']),
                'after' => ConfidentialityLevelService::label($after['level']),
            ]));
    }

    /**
     * @return array{level: string, source: ?array}
     */
    private static function summarize(array $effective): array
    {
        return [
            'level' => $effective['level'],
            'source' => $effective['source'] ?? null,
        ];
    }
}
