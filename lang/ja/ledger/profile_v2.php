<?php

/**
 * プロフィール（v2）の文言（#671）。承認済みモック `内部の設計メモ`（v6）に合わせる。
 * `lang/ja/ledger/` は 1 つのグループにまとめて読まれるので、ファイル名と同じ `profile_v2` で包む。
 */
return [
    'profile_v2' => [
        'toc' => 'このページの節',
        'toc_expiring' => '期限が近い API キー',
        'account' => [
            'title' => 'アカウント',
            'name' => '氏名',
            'email' => 'メール',
            'name_required' => '氏名を入力してください。',
            'email_required' => 'メールを入力してください。',
            'email_invalid' => 'メールの形が正しくありません。',
            'ad_note' => '氏名とメールを変えたいときは、AD の担当者に依頼してください。',
            'landing' => 'ログインの後の行き先',
            'landing_hint' => 'ログインしたあと、最初に開く画面です。',
        ],
        'org' => [
            'title' => '所属とロール',
            'organizations' => '所属組織',
            'empty' => '所属している組織は、まだありません。',
            'primary' => '主所属',
            'detail' => '詳細',
            'detail_label' => ':name の詳細（管理画面を新しいタブで開く）',
            'roles' => 'ロール',
            'roles_empty' => 'ロールは、まだ付いていません。',
            'unplaced' => '所属とロールが付くまで、台帳は開けません。',
            'contact_lead' => '所属やロールを変えたいときは',
            'contact_holder' => '変更の権限を持つ人',
            'contact_super' => 'システム管理者',
            'contact_none' => '所属やロールを変えたいときは、管理者に問い合わせてください。',
            'contact_ask' => ':nameに相談',
            'ad_synced' => 'AD 連携の最終同期',
            'ad_auto' => '自動同期中',
            'ad_manual' => '手動管理中',
            'ad_until' => '期限 :date',
            'owner' => '問い合わせ先',
            'owner_link' => 'あなたの名前が出る範囲を見る',
        ],
        'password' => [
            'title' => 'パスワード',
            'ad_note' => 'パスワードを変えたいときは、AD の担当者に依頼してください。',
        ],
        'intro' => [
            'title' => 'はじめに',
            'show' => 'はじめにを表示',
            'shown' => '次にマイポータルを開くと、案内が出ます。',
            'open_portal' => 'マイポータルを開く',
        ],
        'display' => [
            'title' => '表示の設定',
            'saved_device' => 'この端末に保存します。',
            'saved_account' => 'あなたの設定として保存します。',
        ],
        'notify' => [
            'title' => '通知設定',
            'open' => 'メールで受け取る通知を選ぶ',
        ],
        'delete' => [
            'title' => 'アカウントの削除',
            'lead' => '削除すると、ログインできなくなります。作ったレコードは残ります。',
            'open' => 'アカウントを削除',
            'confirm' => '削除すると、ログインできなくなります。あなたが作ったレコードと活動履歴は消えません。削除は、活動履歴に載ります。続けるには、パスワードを入力してください。',
            'submit' => '削除',
            'cancel' => 'キャンセル',
            'ad_note' => 'アカウントは AD で管理されているため、ここでは削除できません。削除したいときは、AD の担当者を通して、:contactに伝えてください。',
            'ad_contact' => ':role :name（:email）',
            'ad_contact_none' => '管理者',
        ],
    ],
];
