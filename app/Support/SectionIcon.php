<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * 画面の節（列、カード、目次の項目）の頭に置くアイコンの辞書。
 *
 * 同じ意味の節には、どの画面でも同じアイコンを出す。
 * 節の見出しは x-v2.section を通し、アイコンの名前を画面に直接書かない。
 * 新しい節を作るときは、ここに 1 行を足す。
 * 決まりは 開発規約 の「節の見出しのアイコン」。
 */
final class SectionIcon
{
    /** @var array<string, string> 節の種類 => Heroicons の名前 */
    private const ICONS = [
        // マイポータル
        'today' => 'o-clipboard-document-check',
        'open' => 'o-book-open',
        'duties' => 'o-identification',
        'intro' => 'o-sparkles',
        'tasks' => 'o-inbox',
        'others-tasks' => 'o-users',
        'submissions' => 'o-paper-airplane',
        'continue' => 'o-arrow-path',
        'inquiry' => 'o-chat-bubble-left-right',
        'favorites' => 'o-star',
        'folders' => 'o-folder',
        'permissions' => 'o-shield-check',
        'participants' => 'o-user-group',
        'spaces' => 'o-building-office-2',
        // 台帳とその設定
        'define' => 'o-book-open',
        'column' => 'o-view-columns',
        'list-description' => 'o-table-cells',
        'detail-description' => 'o-document-text',
        'import' => 'o-arrow-down-tray',
        // 検索
        'search-method' => 'o-magnifying-glass',
        'search-filter' => 'o-funnel',
        'search-sort' => 'o-bars-arrow-down',
        'results' => 'o-document-text',
        // プロフィール
        'account' => 'o-user-circle',
        'affiliation' => 'o-identification',
        'password' => 'o-lock-closed',
        'display' => 'o-adjustments-horizontal',
        'notifications' => 'o-bell',
        'api-keys' => 'o-key',
        'delete' => 'o-trash',
        'help' => 'o-lifebuoy',
        // API キーの設定の手順
        'prepare' => 'o-clipboard-document-list',
        'connect' => 'o-link',
        'connect-http' => 'o-globe-alt',
        'connect-stdio' => 'o-command-line',
        'safety' => 'o-shield-exclamation',
        'stop' => 'o-no-symbol',
        'trouble' => 'o-wrench-screwdriver',
    ];

    public static function of(string $kind): string
    {
        return self::ICONS[$kind] ?? throw new InvalidArgumentException("節のアイコンの辞書に無い種類です: {$kind}");
    }
}
