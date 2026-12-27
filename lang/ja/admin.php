<?php

/**
 * 管理画面の API キー（#672）。能力と状態の語は、プロフィールと同じ `api_key` を使う。
 */
return [
    'api_keys' => 'API キー',
    'api_key_owner' => '持ち主',
    'api_key_owner_deleted' => ':name（アカウント削除済み）',
    'api_key_state' => '状態',
    'api_key_issuer' => '発行した人',
    'api_key_issuer_self' => '本人',
    'api_key_issuer_unknown' => '不明',
    'api_key_issue' => '発行',
    'api_key_issue_title' => ':nameの API キーの発行',
    'api_key_issue_note' => 'キーは、:nameの名前と権限で動きます。発行した人として、あなたの名前が残ります。値は、発行の直後に 1 回だけ表示されます。',
    'api_key_refused' => '発行できませんでした',
    'api_key_stop' => '止める',
    'api_key_stop_title' => 'API キー「:name」の停止',
    'api_key_stop_note' => '止めたキーは元に戻せません。このキーを使っているクライアントは、つながらなくなります。止めたことと理由は、活動履歴に載り、持ち主にも表示されます。',
    'api_key_stop_reason' => '理由',
    'api_key_stopped' => 'API キーを止めました',
    'api_key_stop_all' => 'まとめて停止',
    'api_key_stop_all_title' => ':nameの API キーの停止',
    'api_key_stop_all_note' => '有効な API キー:count本をすべて止めます。止めたキーは元に戻せません。使っているクライアントは、すべてつながらなくなります。',
    'api_key_stop_selected_title' => '選んだ API キーの停止',
    'api_key_stopped_count' => 'API キーを:count本止めました',
    'api_key_filter_near' => '期限が近い（:days日以内）',
    'api_key_filter_unused' => '長く使われていない（:days日以上）',
    'api_key_filter_owner' => '利用者',
];
