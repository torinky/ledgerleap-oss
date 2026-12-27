<?php

namespace App\Services\Activity;

/**
 * 活動履歴の内容層に掛ける関門を表す値オブジェクト。
 *
 * ADD-11b の 2 層可視性では、行の存在（誰が、いつ、何を、どこで、経路）と
 * 具体的な内容を分けて判定する。行の範囲は ActivityRowScope（ADR 5）が絞り、
 * 内容はこの関門で絞る。
 * その「別の条件」を種別ごとに差し替えられる形で表現する。
 *
 * 現時点で使うのは open、folders、closed の 3 つである。
 * permission は将来それぞれの種別の閲覧権限へ紐づけるための受け口として置く
 * （2026-08-01 のユーザー合意）。判定側は未知の種別を安全側に倒さず open として扱う。
 * 活動履歴以外に変更内容を確認できる画面が無い種別が多く、伏せると組織から
 * 確認手段が消えるためである。
 * ただし台帳レコードと添付ファイルの行でフォルダを辿れないときは closed で閉じる（Issue #470）。
 */
final class ContentGate
{
    private function __construct(
        public readonly string $type,
        public readonly array $folderIds = [],
        public readonly array $permissions = [],
    ) {}

    /**
     * 関門を設けない。内容層をそのまま見せる。
     */
    public static function open(): self
    {
        return new self('open');
    }

    /**
     * 誰にも内容を見せない。
     *
     * 台帳レコードの行で、対象のフォルダを辿れないときに使う（Issue #470）。
     * 辿れないまま open に倒すと、削除された台帳の変更内容が誰にでも見えてしまう。
     */
    public static function closed(): self
    {
        return new self('closed');
    }

    /**
     * 指定フォルダすべてへの READ 権限を要求する。
     *
     * @param  array<int, int>  $folderIds  空配列の場合は open と同じ扱いになる
     */
    public static function folders(array $folderIds): self
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($folderIds))));

        return $ids === [] ? self::open() : new self('folders', $ids);
    }

    /**
     * 指定権限のいずれかを要求する。
     *
     * 現時点で生成する箇所は無い。種別ごとの閲覧権限へ紐づける拡張点として用意する。
     *
     * @param  array<int, string>  $permissions
     */
    public static function permissions(array $permissions): self
    {
        return $permissions === [] ? self::open() : new self('permissions', [], $permissions);
    }

    public function isOpen(): bool
    {
        return $this->type === 'open';
    }
}
