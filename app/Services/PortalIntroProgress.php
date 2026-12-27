<?php

namespace App\Services;

use App\Models\User;

/**
 * マイポータルの「はじめに」の進み具合（#643）。済んだ手順と、閉じたことを、利用者ごとに残す。
 *
 * 権限とお気に入りの手順は今のデータから分かるので、ここには残さない。
 * 済んだ手順は 1 度だけ書く。閉じた後は書かない。
 */
class PortalIntroProgress
{
    public const RECORD = 'record';

    public const NOTIFICATION = 'notification';

    public const CONTACT = 'contact';

    private const DISMISSED = 'portal_intro_dismissed';

    private const DONE_PREFIX = 'portal_intro_done_';

    public function __construct(private readonly UserPreferences $preferences) {}

    public function isDismissed(User $user): bool
    {
        return (bool) ($user->ui_preferences[self::DISMISSED] ?? false);
    }

    /** @param  self::RECORD|self::NOTIFICATION|self::CONTACT  $step */
    public function isDone(User $user, string $step): bool
    {
        return (bool) ($user->ui_preferences[self::DONE_PREFIX.$step] ?? false);
    }

    /** @param  self::RECORD|self::NOTIFICATION|self::CONTACT  $step */
    public function complete(?User $user, string $step): void
    {
        if ($user === null || $this->isDismissed($user) || $this->isDone($user, $step)) {
            return;
        }

        $this->preferences->patch($user, [self::DONE_PREFIX.$step => true]);
    }

    public function dismiss(User $user): void
    {
        $this->preferences->patch($user, [self::DISMISSED => true]);
    }

    public function reopen(User $user): void
    {
        $this->preferences->patch($user, [], [self::DISMISSED]);
    }
}
