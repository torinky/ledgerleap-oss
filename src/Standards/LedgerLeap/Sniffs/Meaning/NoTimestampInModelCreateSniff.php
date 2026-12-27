<?php

declare(strict_types=1);

namespace LedgerLeap\Sniffs\Meaning;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;

/**
 * Flags `Model::create([...])` calls whose argument array sets `created_at`
 * or `updated_at`. Eloquent overwrites both timestamps on insert, so passing
 * them is dead code — the only reliable way to set them is
 * `DB::table()->insertGetId()` and re-fetch by the qualified column.
 */
final class NoTimestampInModelCreateSniff implements Sniff
{
    public function register(): array
    {
        return [T_STRING];
    }

    public function process(File $phpcsFile, int $stackPtr): void
    {
        $tokens = $phpcsFile->getTokens();

        if (strtolower($tokens[$stackPtr]['content']) !== 'create') {
            return;
        }

        // Only `->create(` / `::create(` (Eloquent static / instance call).
        $prev = $phpcsFile->findPrevious(T_WHITESPACE, $stackPtr - 1, null, true);
        if ($prev === false) {
            return;
        }
        if (! in_array($tokens[$prev]['code'], [T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
            return;
        }

        // If the enclosing scope sets `$x->timestamps = false;` (or
        // `$x::$timestamps = false`), Eloquent does NOT overwrite timestamps
        // and passing them is legitimate. Scan the current scope (up to the
        // enclosing brace) for a timestamps=false assignment on any object.
        if ($this->scopeDisablesTimestamps($phpcsFile, $stackPtr, $tokens)) {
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

        $segment = $phpcsFile->getTokensAsString($openParen, $closeParen - $openParen + 1);
        if (preg_match('/[\'"]created_at[\'"]\s*=>|[\'"]updated_at[\'"]\s*=>/', $segment) !== 1) {
            return;
        }

        $phpcsFile->addError(
            'Model::create() の引数配列に created_at / updated_at を渡しても Eloquent が上書きする。DB::table()->insertGetId() で挿入し、qualified column で再取得せよ。',
            $stackPtr,
            'TimestampInModelCreate',
        );
    }

    /**
     * Returns true when the create() call runs in a scope where Eloquent
     * timestamps are disabled, so passing created_at/updated_at is legitimate.
     *
     * Two shapes:
     *   1. `$obj->timestamps = false;` (or `$obj::$timestamps = false`)
     *      assigned before the create() call in the same scope.
     *   2. `Model::withoutTimestamps(fn () => ...create([...]))` — Eloquent's
     *      helper disables timestamps for the callback.
     */
    private function scopeDisablesTimestamps(File $phpcsFile, int $stackPtr, array $tokens): bool
    {
        // Shape 1: a timestamps=false assignment in the enclosing scope.
        $scopeOpener = null;
        for ($i = $stackPtr; $i >= 0; $i--) {
            if (isset($tokens[$i]['scope_opener']) && $tokens[$i]['scope_opener'] < $stackPtr) {
                $scopeOpener = $tokens[$i]['scope_opener'];
                break;
            }
        }
        if ($scopeOpener !== null) {
            for ($i = $scopeOpener; $i < $stackPtr; $i++) {
                $code = $tokens[$i]['code'];
                if (! in_array($code, [T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                    continue;
                }
                $namePtr = $phpcsFile->findNext(T_WHITESPACE, $i + 1, $i + 4, true);
                if ($namePtr === false || $tokens[$namePtr]['content'] !== 'timestamps') {
                    continue;
                }
                $assignPtr = $phpcsFile->findNext(T_WHITESPACE, $namePtr + 1, $namePtr + 5, true);
                if ($assignPtr === false || $tokens[$assignPtr]['code'] !== T_EQUAL) {
                    continue;
                }
                $valPtr = $phpcsFile->findNext(T_WHITESPACE, $assignPtr + 1, $assignPtr + 5, true);
                if ($valPtr === false) {
                    continue;
                }
                if (strtolower($tokens[$valPtr]['content']) === 'false') {
                    return true;
                }
            }
        }

        // Shape 2: this create() sits inside a withoutTimestamps() callback.
        // Walk back from the create() call and find every `withoutTimestamps(`
        // call; if the create() pointer lies between that call's opening and
        // closing paren, timestamps are preserved and the trap does not apply.
        for ($i = $stackPtr - 1; $i >= 0; $i--) {
            if ($tokens[$i]['code'] !== T_STRING) {
                continue;
            }
            if (strtolower($tokens[$i]['content']) !== 'withouttimestamps') {
                continue;
            }
            // Confirm the `(` follows immediately (a method/static call).
            $paren = $phpcsFile->findNext(T_WHITESPACE, $i + 1, $i + 4, true);
            if ($paren === false || $tokens[$paren]['code'] !== T_OPEN_PARENTHESIS) {
                continue;
            }
            $close = $tokens[$paren]['parenthesis_closer'] ?? null;
            if ($close === null || $close <= $stackPtr) {
                continue;
            }

            return true;
        }

        return false;
    }
}
