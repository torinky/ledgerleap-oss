<?php

namespace Tests\Unit\Support\Folder;

use App\Support\Folder\FolderPermissionLevel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * フォルダーの木の権限の印の段階（2026-11-25、マイポータルと台帳リスト v2 のツリーで共通）。
 */
class FolderPermissionLevelTest extends TestCase
{
    #[Test]
    public function the_higher_level_wins_when_a_folder_is_in_several_sets(): void
    {
        // 管理できるフォルダーは、書き込みと閲覧の集合にも入っていることが多い。上の段階を出す。
        $levels = FolderPermissionLevel::fromIds([1], [1, 2], [1, 2, 3]);

        $this->assertSame('manage', $levels->of(1));
        $this->assertSame('write', $levels->of(2));
        $this->assertSame('read', $levels->of(3));
        $this->assertSame('none', $levels->of(4));
    }

    #[Test]
    public function string_ids_from_the_repository_are_compared_as_integers(): void
    {
        $levels = FolderPermissionLevel::fromIds(['5'], [], []);

        $this->assertSame('manage', $levels->of(5));
    }
}
