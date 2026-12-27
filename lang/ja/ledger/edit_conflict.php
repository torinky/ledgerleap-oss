<?php

/**
 * #501 編集画面の保存が別の経路の変更を黙って上書きしないようにする。
 * #502 同じ照合を MCP と REST の更新にも広げたときの文言を含む。
 */
return [
    'edit_conflict' => [
        'title' => 'この台帳は、画面を開いたあとに更新されています',
        'summary' => ':name さんが :at に更新しました（:source）。',
        'unknown_user' => '不明な利用者',
        'source_unknown' => '更新の経路は不明です',
        'via_import' => ':label（CSV 取り込み #:id）',
        'columns_heading' => '内容が違う項目',
        'kind_theirs' => '相手が変更',
        'kind_mine' => '自分が変更',
        'kind_both' => '両方が変更',
        'no_columns' => '内容が違う項目はありません。ワークフローの操作などで状態だけが進んでいます。',
        'overwrite_warning' => '「上書きして保存」を選ぶと、相手の変更のうち、画面の値と違う項目は元に戻ります。履歴には残ります。',
        'compare' => '履歴で今のバージョンを確認する',
        'reload' => '読み直す',
        'reload_hint' => '自分の変更を捨てて、今の内容で開き直します。',
        'override' => '上書きして保存',
        'close' => '閉じる',
        // #502 REST（PATCH /api/v1/ledgers/{ledger}）の 409 の本文
        'api_message' => 'この台帳は読んだ後に更新されています。読み直してから再試行してください。',
        // #502 MCP のエラー文。機械可読な値を運べないため、1 つの文に値を埋める
        'mcp' => '台帳 :id は読んだ後に更新されています（期待 :expected、現在 :actual。:source、:at）。GetLedgerDetailTool で読み直し、変わった列（:columns）を確認してから再試行してください。',
        'mcp_without_columns' => '台帳 :id は読んだ後に更新されています（期待 :expected、現在 :actual。:source、:at）。GetLedgerDetailTool で読み直し、内容を確認してから再試行してください。',
        'unknown_time' => '日時不明',
    ],
    'import_edit' => [
        'banner' => 'CSV 取り込み #:id の実行中です。この間に保存すると、取り込みが届いていない行は、あとから取り込みで上書きされることがあります。',
        'confirm_title' => 'CSV 取り込みの実行中です',
        'confirm_text' => 'CSV 取り込み #:id が実行中です。この台帳の行は、取り込みが終わるまでに上書きされることがあります。それでも保存しますか。',
        'confirm_save' => 'それでも保存する',
        'running_tip' => 'CSV 取り込み #:id の実行中です。終わってから編集するのが安全です',
        'edit_confirm_text' => 'CSV 取り込み #:id が実行中です。この間に保存すると、取り込みが届いていない行は、あとから取り込みで上書きされることがあります。それでも編集しますか。',
        'edit_anyway' => 'それでも編集する',
        'list_notice' => 'CSV 取り込み #:id の実行中です。終わるまで、この台帳の編集は止めてください。',
        'list_notice_detail' => '編集ボタンは警告の色になります。急ぎの場合は、確認のうえで編集できます。',
        'import_page_notice' => '取り込みの実行中は、この台帳の編集が止まります。あなたの編集も止まります。',
    ],
];
