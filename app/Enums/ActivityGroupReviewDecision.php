<?php

namespace App\Enums;

/**
 * ADD-11: AI 操作系列に対する人間の判定。
 */
enum ActivityGroupReviewDecision: string
{
    case Accepted = 'accepted';
    case Rejected = 'rejected';
}
