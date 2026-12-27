<?php

namespace Tests\Support;

/**
 * gzwrite() の書き込み失敗を、実際の呼び出し経路を変えずに再現するためのスイッチ。
 *
 * @see tests/Support/gzwrite_override.php
 */
class ForcedGzipFailure
{
    public static bool $active = false;
}
