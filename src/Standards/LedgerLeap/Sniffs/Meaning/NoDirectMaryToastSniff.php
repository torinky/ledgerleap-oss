<?php

declare(strict_types=1);

namespace LedgerLeap\Sniffs\Meaning;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;

/**
 * Flags direct `dispatch('mary-toast', ...)` calls. LedgerLeap uses
 * `$this->error() / success() / warning() / info()` from Mary\Traits\Toast
 * instead. A call guarded by a `runningUnitTests()` check immediately above
 * is a deliberate test shim and is not flagged.
 *
 * Mirrors 内部の検査.
 */
final class NoDirectMaryToastSniff implements Sniff
{
    public function register(): array
    {
        return [T_STRING];
    }

    public function process(File $phpcsFile, int $stackPtr): void
    {
        $tokens = $phpcsFile->getTokens();

        if ($tokens[$stackPtr]['content'] !== 'dispatch') {
            return;
        }

        // Only `dispatch('mary-toast'`.
        $openParen = $phpcsFile->findNext(T_OPEN_PARENTHESIS, $stackPtr + 1, $stackPtr + 5);
        if ($openParen === false) {
            return;
        }
        $firstArg = $phpcsFile->findNext(T_WHITESPACE, $openParen + 1, $openParen + 5, true);
        if ($firstArg === false || $tokens[$firstArg]['code'] !== T_CONSTANT_ENCAPSED_STRING) {
            return;
        }
        $argValue = str_replace(['\'', '"'], '', $tokens[$firstArg]['content']);
        if ($argValue !== 'mary-toast') {
            return;
        }

        // Skip if the line(s) immediately above mention `runningUnitTests`
        // (a deliberate test shim). Mirrors the bin/checks logic that
        // inspects the previous two lines.
        $dispatchLine = $tokens[$stackPtr]['line'];
        $lineText = '';
        foreach ($tokens as $t) {
            if ($t['line'] >= $dispatchLine - 2 && $t['line'] < $dispatchLine) {
                $lineText .= $t['content'];
            }
        }
        if (str_contains($lineText, 'runningUnitTests')) {
            return;
        }

        $phpcsFile->addError(
            '直接 dispatch(\'mary-toast\', ...) を使うな。Mary\Traits\Toast の $this->error() / success() / warning() / info() を使え。',
            $stackPtr,
            'DirectMaryToast',
        );
    }
}
