<?php

declare(strict_types=1);

namespace LedgerLeap\Sniffs\Meaning;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;

/**
 * Flags bare `->can('permission')` / `->hasPermissionTo('permission')`
 * calls. LedgerLeap routes permission checks through
 * `UserService::hasPermission($user, 'permission')`, which wraps Spatie and
 * the folder-level ACL consistently.
 *
 * Mirrors 内部の検査.
 */
final class NoBareCanPermissionSniff implements Sniff
{
    public function register(): array
    {
        return [T_STRING];
    }

    public function process(File $phpcsFile, int $stackPtr): void
    {
        $tokens = $phpcsFile->getTokens();

        $name = $tokens[$stackPtr]['content'];
        if ($name !== 'can' && $name !== 'hasPermissionTo') {
            return;
        }

        // Only `->can(` / `->hasPermissionTo(` (instance call). Static
        // `::can(` is not flagged (a policy or role check may be valid).
        $prev = $phpcsFile->findPrevious(T_WHITESPACE, $stackPtr - 1, null, true);
        if ($prev === false || $tokens[$prev]['code'] !== T_OBJECT_OPERATOR) {
            return;
        }

        $openParen = $phpcsFile->findNext(T_OPEN_PARENTHESIS, $stackPtr + 1, $stackPtr + 5);
        if ($openParen === false) {
            return;
        }
        $closeParen = $tokens[$openParen]['parenthesis_closer'] ?? null;
        if ($closeParen === null) {
            return;
        }

        // Only a SINGLE string argument: `->can('permission')`. Policy calls
        // like `->can('update', $model)` are a different mechanism and must
        // not be flagged. Count the top-level commas inside the parens.
        $depth = 0;
        $commas = 0;
        for ($i = $openParen + 1; $i < $closeParen; $i++) {
            if ($tokens[$i]['code'] === T_OPEN_PARENTHESIS || $tokens[$i]['code'] === T_OPEN_SQUARE_BRACKET) {
                $depth++;
            } elseif ($tokens[$i]['code'] === T_CLOSE_PARENTHESIS || $tokens[$i]['code'] === T_CLOSE_SQUARE_BRACKET) {
                $depth--;
            } elseif ($tokens[$i]['code'] === T_COMMA && $depth === 0) {
                $commas++;
            }
        }
        if ($commas > 0) {
            return;
        }

        $segment = $phpcsFile->getTokensAsString($openParen, $closeParen - $openParen + 1);
        if (preg_match('/[\'"]\w+[\'"]/', $segment) !== 1) {
            return;
        }

        $phpcsFile->addError(
            'bare ->'.$name.'(\'permission\') を使うな。UserService::hasPermission($user, \'permission\') を使え。',
            $stackPtr,
            'BareCanPermission',
        );
    }
}
