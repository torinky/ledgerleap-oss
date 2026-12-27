<?php

// ADD-11a: 画面（AiActivityReviewList / 4つ目のタブ）は撤去済み。
// App\Services\AiActivityReviewService は ADD-11c/ADD-11d が再利用するため
// 呼び出し元が残っている 2 キーのみを維持する。
return [
    'ai_activity_review' => [
        'unauthorized' => 'この操作系列を判定する権限がありません。',
        'self_review_not_allowed' => '自分のアカウントで実行されたAI操作は、自分自身では判定できません。他の担当者に判定を依頼してください。',
    ],
];
