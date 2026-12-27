<?php

/**
 * マイポータル（v2）の文言（G3-a R6 の試作）。
 *
 * 画面の部位は承認済みモック `内部の設計メモ`
 * の data-m に対応する。状態の札の文言は WorkflowStatus の既存キー、差し戻しは
 * `ledger.status_chip.returned` を使い、ここには置かない。
 *
 * `lang/ja/ledger/` のファイルは 1 つのグループ `ledger` にまとめて読まれる。
 * ほかのファイルのキーと衝突しないよう、ファイル名と同じ `portal_v2` で包む。
 */
return [
    'portal_v2' => [
        'profile' => 'プロフィール',
        'notifications' => '通知設定',

        // 列の見出し。いつ見るかで分ける。
        'columns' => [
            'today' => '今日の作業',
            'open' => '台帳を開く',
            'duties' => '担当と権限',
        ],

        'intro' => [
            'title' => 'はじめに',
            'progress_label' => 'はじめにの進み具合',
            'close' => '表示しない',
            'close_tip' => 'プロフィールの「はじめに」で、また出せます',
            'done' => '完了',
            'step_role' => '権限を確かめる',
            'step_role_hint' => '使えるフォルダーを見る',
            'step_ask' => '管理者に連絡する',
            'step_ask_hint' => '問い合わせ先: :name',
            'step_star' => 'フォルダーに星を付ける',
            'step_star_hint' => 'よく使うものを上に出す',
            'step_record' => 'レコードを1件開く',
            'step_record_hint' => '中身の見方を知る',
            'step_notification' => '通知の受け取り方',
            'step_notification_hint' => 'メールで届くものを選ぶ',
            'step_contact' => '問い合わせ先を見る',
            'step_contact_hint' => '困ったときに相談する人',
        ],

        'waiting' => [
            'title' => '未処理の申請',
            'none' => '未処理の申請はありません。',
            'inspection' => '点検待ち',
            'inspection_tip' => 'あなたが点検者の申請',
            'approval' => '承認待ち',
            'approval_tip' => 'あなたが承認者の申請',
            'returned' => '差し戻し',
            'returned_tip' => 'あなたに戻ってきた申請',
            'go_inspection' => '点検へ進む',
            'go_approval' => '承認へ進む',
            'go_returned' => '修正',
            'reason' => '理由: :reason',
            'requested' => ':age前に依頼',
        ],

        'continue' => [
            'title' => '続きから',
            'tab_work' => '最近編集',
            'tab_recent' => '最近見たフォルダー',
            'column_name' => '名前',
            'column_status' => '状態',
            'column_date' => '日付',
            'column_folder' => 'フォルダー',
            'column_records' => 'レコード',
            'empty_work' => '作成中のレコードはありません。',
            'empty_recent' => '最近見たフォルダーはありません。',
            'import' => '取り込み',
            'import_done' => ':count件を取り込み',
        ],

        'team' => [
            'title' => 'ほかの人の点検待ち、承認待ち',
            'stale' => '2週間以上滞留',
            'stale_tip' => '2週間以上、点検か承認がされていない申請',
            'list' => '一覧を見る',
            'column_name' => '名前',
            'column_status' => '状態',
            'column_holder' => '担当',
            'column_date' => '日付',
            'all' => ':count件をすべて見る',
            'unassigned' => '未定',
        ],

        'favorites' => [
            'title' => 'お気に入りのフォルダー',
            'column_folder' => 'フォルダー',
            'column_new' => '新着',
            'column_last' => '最終更新',
            'new_label' => '前に開いてから更新されたレコード',
            'no_change' => 'なし',
            'more' => 'あと:count件を表示',
            'empty' => 'よく使うフォルダーの星を押すと、ここに並びます。',
        ],

        'folders' => [
            'title' => 'フォルダーから探す',
            'filter' => '名前で絞り込み',
            'scope' => '表示するフォルダー',
            'scope_all' => 'すべて',
            'scope_managed' => '管理するもの',
            'column_folder' => 'フォルダー',
            'column_records' => 'レコード',
            'column_last' => '最終更新',
            'column_permission' => '権限',
            'toggle' => ':nameの中を開閉',
            'open_access' => 'アクセスと権限を開きます',
            'empty' => 'フォルダーがありません。',
        ],

        'roles' => [
            'title' => 'あなたのロールと権限',
            'affiliation' => '所属',
            'primary' => '主所属',
            'personal' => '個人',
            'source_user' => 'あなた個人に付いたロール',
            'source_organization' => 'この組織に所属すると付くロール',
            'source_ancestor' => '上位の組織から引き継いだロール',
            'all_folders' => 'すべてのフォルダー',
            'more_folders' => 'ほか:count件',
            'no_grant' => 'フォルダーの権限はありません。',
            'other_roles' => 'ほかのロール',
            'can' => 'フォルダー以外でできること',
            'no_role' => 'ロールがまだ付いていません。',
            'ask' => '権限を依頼',
            'ask_tip' => ':nameにメールを書きます',
            'ask_subject' => '【LedgerLeap】権限の依頼',
            'ask_none' => '権限を変えたいときは、管理者に依頼してください。',
            'administered' => 'ロールの参加者',
            'administered_all' => ':count件をすべて見る',
            'column_role' => 'ロール',
            'column_description' => '説明',
            'column_people' => '人数',
            'people' => ':count名',
        ],

        // 問い合わせへの対応（#662、2026-12-26 に作り直し）。
        'owner' => [
            'title' => '問い合わせへの対応',
            'lead' => '次の範囲の問い合わせ先として、あなたの名前とメールが表示されます。',
            'step_open' => 'リンクを開く',
            'step_open_tip' => 'メールの中のリンクを開きます',
            'step_decide' => '見せるか決める',
            'step_decide_tip' => '相手と、知りたい内容を確かめます',
            'step_reply' => '返信か転送',
            'step_reply_tip' => '内容を返信するか、フォルダーの管理者へ転送します',
            'column_scope' => '範囲',
            'column_count' => '件数',
            'folders' => '管理するフォルダー',
            'defines' => '作った、変えた台帳',
            'records' => '作った、変えたレコード',
            'records_open' => '台帳リストで見る',
            'marks' => '権限が無い人にも見せる列',
            'mark_name' => ':defineの:column',
            'unreadable' => '読めなくなったレコード',
            'unreadable_tip' => 'フォルダーを管理する人を見ます',
            'others' => 'ほかの管理者',
            'others_title' => 'フォルダー「:name」を一緒に管理する人を見る',
            'access' => 'アクセスと権限',
            'access_title' => 'フォルダー「:name」のアクセスと権限を開く',
            'list_filter' => '名前かフォルダーで絞り込む',
            'list_sort' => '並び',
            'list_sort_recent' => '最近の動きの順',
            'list_sort_name' => '名前の順',
            'list_empty' => '条件に合うものはありません。',
            'list_shown' => ':shown/:total件を表示',
            'list_more' => 'さらに50件を表示',
            'people_folder' => '「:name」を一緒に管理する人',
            'people_unreadable' => '読めなくなったレコードのフォルダーを管理する人',
            'people_none' => 'ほかに管理する人はいません。',
            'people_unreadable_none' => '管理する人は、まだ決まっていません。システム管理者に問い合わせてください。',
        ],

        // 全体のマイポータル（スペースを選ぶ画面、#648）。モック 内部の設計メモ。
        'global' => [
            'hint' => '入るスペースを選びます。',
            'spaces' => 'スペース',
            'waiting' => '未処理の申請',
            'waiting_title' => '点検待ちと承認待ちの件数',
            'ask_admin' => 'スペースの管理者に、所属とロールを付けてもらってください。',
        ],
    ],
];
