<?php

return [
    'confidentiality' => [
        'level' => [
            'label' => '秘密区分',
            'public' => '全体開示',
            'internal' => '社内限定',
            'confidential' => '社外秘',
            'secret' => '極秘',
        ],
        'scope' => [
            'label' => '公開範囲',
            'placeholder' => '組織・ロールを選択...',
            // 候補に無い名前も追加できる欄（P7）。検索欄で Enter を押すと追加する
            'placeholder_free' => '組織やロールを選ぶか、名前を入力',
            'no_result_free' => '候補にありません。Enter で追加します',
            'free_hint' => '候補に無い名前（取引先など）は、入力して Enter で追加します',
        ],
        // 空で保存し、置き場所のフォルダーから継承する選択肢（#562）
        'inherit' => [
            'from_folder' => 'フォルダーと同じ',
            'from_parent' => '親フォルダーと同じ',
            'current' => '今は「:level」です',
        ],
        // 実効の区分が下がる保存の前の確認（#562）
        'lowering' => [
            'title' => '秘密区分の引き下げ',
            'body' => '秘密区分が「:before」から「:after」に下がります。',
            'cascades' => '区分を継承している配下のフォルダーと台帳定義も、同じく下がります。',
            'recorded' => '下げたことは、注意として活動履歴に残ります。',
            'back' => 'キャンセル',
            'confirm' => '下げて保存',
        ],
        'stamp' => [
            'tooltip_unset' => '秘密区分が設定されていません',
            'edit_link' => '設定を変更',
        ],
        'tooltip' => [
            'source_label' => '設定元',
            'ledger_define' => '台帳定義「:name」',
            'folder' => 'フォルダー「:name」',
            'inherited' => '（継承）',
            // 1行表示用（ツールチップ簡潔版）
            'ledger_define_short' => '台帳定義「:name」',
            'folder_short' => 'フォルダー「:name」',
            'inherited_from' => '継承元：:name',
            'direct_from' => '設定元：:name',
            'scope_label' => '対象：:scopes',
        ],
    ],
];
