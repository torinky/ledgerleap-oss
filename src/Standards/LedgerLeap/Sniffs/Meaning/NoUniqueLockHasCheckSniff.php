<?php

declare(strict_types=1);

namespace LedgerLeap\Sniffs\Meaning;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;

/**
 * Flags `Cache::has(UniqueLock::getKey(...))` guards. `Cache::lock()` and
 * `Cache::has()` are different Redis connections (`lock_connection` vs
 * `connection`), so the check always misses and silently reports "unlocked"
 * in production (Issue #283).
 *
 * Mirrors 内部の検査.
 */
final class NoUniqueLockHasCheckSniff implements Sniff
{
    public function register(): array
    {
        return [T_STRING];
    }

    public function process(File $phpcsFile, int $stackPtr): void
    {
        $tokens = $phpcsFile->getTokens();

        if ($tokens[$stackPtr]['content'] !== 'has') {
            return;
        }

        // Only `Cache::has(`.
        $prev = $phpcsFile->findPrevious(T_WHITESPACE, $stackPtr - 1, null, true);
        if ($prev === false || $tokens[$prev]['code'] !== T_DOUBLE_COLON) {
            return;
        }
        $classPtr = $phpcsFile->findPrevious(T_WHITESPACE, $prev - 1, null, true);
        if ($classPtr === false || $tokens[$classPtr]['content'] !== 'Cache') {
            return;
        }

        // The open paren after `has`.
        $openParen = $phpcsFile->findNext(T_OPEN_PARENTHESIS, $stackPtr + 1, $stackPtr + 5);
        if ($openParen === false) {
            return;
        }
        $closeParen = $tokens[$openParen]['parenthesis_closer'] ?? null;
        if ($closeParen === null) {
            return;
        }

        $segment = $phpcsFile->getTokensAsString($openParen, $closeParen - $openParen + 1);
        if (preg_match('/UniqueLock::getKey|uniqueFor/i', $segment) !== 1) {
            return;
        }

        $phpcsFile->addError(
            'Cache::has(UniqueLock::getKey(...)) は常に miss する。Cache::lock() と Cache::has() は別の Redis 接続（lock_connection vs connection）のため。Remove the guard; rely on an invariant (threshold > uniqueFor) fixed by a test.',
            $stackPtr,
            'UniqueLockHasCheck',
        );
    }
}
