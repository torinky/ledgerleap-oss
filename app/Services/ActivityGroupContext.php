<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * ADD-11: リクエストスコープで現在の AI 操作系列（グループ UUID）を保持するコンテキスト。
 *
 * {@see ActivityChannelContext} と同じ形のコンテナシングルトン。
 * `App\Mcp\Traits\AuthenticatedMcpTool::authenticateUser()` が MCP ツール呼び出しの
 * 開始時点で {@see self::start()} を呼び、新しい系列を発行する。
 * `CustomActivity::booted()` の creating フックがこの値を読み取り、
 * activity_log の properties に group を記録する（1 MCP ツール呼び出し = 1 系列）。
 * MCP 経路以外（Web/API/Console）では start() が呼ばれないため、
 * properties に group は書き込まれない。
 */
class ActivityGroupContext
{
    private ?string $groupUuid = null;

    /**
     * 新しい系列を開始し、発行した UUID を返す。
     */
    public function start(): string
    {
        $this->groupUuid = (string) Str::uuid();

        return $this->groupUuid;
    }

    /**
     * 現在の系列の UUID を返す。未開始なら null。
     */
    public function get(): ?string
    {
        return $this->groupUuid;
    }

    /**
     * 現在の系列を終了する。
     */
    public function clear(): void
    {
        $this->groupUuid = null;
    }
}
