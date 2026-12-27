<?php

namespace Tests\Browser\Support;

/**
 * v2 の 3 群の主な画面。ブラウザ試験のデータセットの元。
 *
 * `id` は機能対応表（各 Epic の parity-matrix）の行の ID。試験名の先頭に出る。
 * 対応する行が決まっていない画面は、群の略号（LIST / FORM / DEFINE）を仮に置く。行が決まったらここだけ直す。
 */
final class V2Screens
{
    /**
     * @return array<string, array{id: string, group: string, path: callable(V2World): string}>
     */
    public static function all(): array
    {
        $t = fn (V2World $w): string => $w->tenant->id;

        return [
            '台帳リスト（フォルダー）' => [
                'id' => 'LIST-folder', 'group' => '台帳リスト',
                'path' => fn (V2World $w) => route('ledgerV2.byFolder', ['tenant' => $t($w), 'folderId' => $w->folder->id], false),
            ],
            '台帳リスト（台帳定義）' => [
                'id' => 'LIST-define', 'group' => '台帳リスト',
                'path' => fn (V2World $w) => route('ledgerV2.byDefine', ['tenant' => $t($w), 'defineId' => $w->define->id], false),
            ],
            '台帳フォーム（新規）' => [
                'id' => 'FORM-create', 'group' => '台帳フォーム',
                'path' => fn (V2World $w) => route('ledger.create', ['tenant' => $t($w), 'ledgerDefineId' => $w->define->id], false),
            ],
            '台帳フォーム（編集）' => [
                'id' => 'FORM-edit', 'group' => '台帳フォーム',
                'path' => fn (V2World $w) => route('ledger.edit', ['tenant' => $t($w), 'ledgerId' => $w->ledger->id], false),
            ],
            '台帳定義（編集）' => [
                'id' => 'DEFINE-edit', 'group' => '台帳定義とフォルダ',
                'path' => fn (V2World $w) => route('ledgerDefine.edit', ['tenant' => $t($w), 'ledgerDefineId' => $w->define->id], false),
            ],
            '台帳定義（新規）' => [
                'id' => 'DEFINE-create', 'group' => '台帳定義とフォルダ',
                'path' => fn (V2World $w) => route('ledgerDefine.create', ['tenant' => $t($w)], false),
            ],
            'フォルダー（編集）' => [
                'id' => 'FOLDER-edit', 'group' => '台帳定義とフォルダ',
                'path' => fn (V2World $w) => route('folder.edit', ['tenant' => $t($w), 'folder' => $w->folder->id], false),
            ],
            '記録の全画面' => [
                'id' => 'AP-D01', 'group' => '記録の詳細',
                'path' => fn (V2World $w) => route('ledger.show', ['tenant' => $t($w), 'ledgerId' => $w->ledger->id], false),
            ],
            '記録の履歴（タブ）' => [
                'id' => 'AP-D05', 'group' => '記録の詳細',
                'path' => fn (V2World $w) => route('ledger.show', ['tenant' => $t($w), 'ledgerId' => $w->ledger->id, 'tab' => 'history'], false),
            ],
            '通知（一覧）' => [
                'id' => 'AP-N01', 'group' => '通知とタスク',
                'path' => fn (V2World $w) => route('notifications.index', [], false),
            ],
            'タスク（未処理）' => [
                'id' => 'AP-N02', 'group' => '通知とタスク',
                'path' => fn (V2World $w) => route('notifications.index', ['tab' => 'tasks'], false),
            ],
            '通知の設定' => [
                'id' => 'AP-N03', 'group' => '通知とタスク',
                'path' => fn (V2World $w) => route('notifications.settings', [], false),
            ],
            '取り込みのドロワー' => [
                'id' => 'IM-A02', 'group' => '取り込み',
                'path' => fn (V2World $w) => route('ledgerV2.byDefine', ['tenant' => $t($w), 'defineId' => $w->define->id], false).'?openImport='.$w->define->id,
            ],
            'マイポータル' => [
                'id' => 'MP-A01', 'group' => 'マイポータル',
                'path' => fn (V2World $w) => route('my-portal', ['tenant' => $t($w)], false),
            ],
            'v2 部品集の見本' => [
                'id' => 'PARTS-v2', 'group' => '部品集',
                'path' => fn (V2World $w) => route('preview.v2-parts', [], false),
            ],
        ];
    }

    /** Pest のデータセット用。キーが試験名に出る。 */
    public static function dataset(): array
    {
        $out = [];
        foreach (self::all() as $name => $screen) {
            $out["{$screen['id']} {$name}"] = [$name];
        }

        return $out;
    }
}
