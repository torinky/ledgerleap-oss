<?php

namespace App\Enums;

use Laravel\Sanctum\Contracts\HasAbilities;

/**
 * API キー（Sanctum のトークン）の能力の 3 段（#654）。
 *
 * 能力は持ち主の権限を狭めるだけで、広げない。フォルダの権限は、能力を通ったあとに今までどおり見る。
 * ETL の口の `etl:*` はこの 3 段に入れない。App\Services\Bi\EtlAccess が別に見る。
 */
enum TokenAbility: string
{
    /** 読むだけ。REST の中身の口と MCP の、状態を変えない呼び出しに使える。 */
    case Read = 'read:*';

    /** MCP の読み書き。REST の中身の口には使えない。 */
    case Mcp = 'mcp:*';

    /** すべて。MCP に加えて、REST を直接呼び出すのにも使える。 */
    case All = '*';

    /** 画面に出す名前。 */
    public function label(): string
    {
        return __('api_key.ability.'.strtolower($this->name));
    }

    /** 選ぶときに添える、できることの説明。 */
    public function description(): string
    {
        return __('api_key.ability_note.'.strtolower($this->name));
    }

    /**
     * MCP の呼び出しをトークンの能力が許すかを返す。stdio と HTTP の両方がここを通る。
     *
     * @param  bool  $writes  状態を変える呼び出しか
     */
    public static function allowsMcp(HasAbilities $token, bool $writes): bool
    {
        // can() は '*' を持つトークンにも真を返すので、All を並べなくてよい。
        return $token->can(self::Mcp->value)
            || (! $writes && $token->can(self::Read->value));
    }
}
