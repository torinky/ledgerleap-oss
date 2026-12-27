<?php

namespace App\Enums;

enum ActivityChannel: string
{
    case Web = 'web';
    case Api = 'api';
    case Mcp = 'mcp';
    case Console = 'console';
}
