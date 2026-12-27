<?php

namespace App\Services;

use App\Enums\ActivityChannel;

/**
 * リクエストスコープで現在の activity 経路を保持するコンテキスト。
 *
 * コンテナのシングルトンとしてバインドされ、HTTP リクエストの開始時に
 * 適切な経路（WebUI / REST API / MCP / コンソール）が設定される。
 * CustomActivity::booted() の creating フックがこの値を読み取り、
 * activity_log の properties に channel を記録する。
 */
class ActivityChannelContext
{
    private ActivityChannel $channel;

    public function __construct()
    {
        $this->channel = app()->runningInConsole()
            ? ActivityChannel::Console
            : ActivityChannel::Web;
    }

    /**
     * 現在の経路を上書きする。
     */
    public function set(ActivityChannel $channel): void
    {
        $this->channel = $channel;
    }

    /**
     * 現在の経路を返す。
     */
    public function get(): ActivityChannel
    {
        return $this->channel;
    }
}
