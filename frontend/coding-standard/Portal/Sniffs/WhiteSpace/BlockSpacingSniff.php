<?php

declare(strict_types=1);

namespace Portal\Sniffs\WhiteSpace;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;

/** Separa estruturas, chamadas PHP e retornos sem dividir if/else ou try/catch. */
final class BlockSpacingSniff implements Sniff
{
    public function register(): array
    {
        return [
            T_RETURN,
            T_CLOSE_CURLY_BRACKET,
            T_IF,
            T_FOREACH,
            T_FOR,
            T_WHILE,
            T_SWITCH,
            T_DO,
            T_TRY,
            T_STRING,
            T_ECHO,
            T_PRINT,
            T_EXIT,
            T_REQUIRE,
            T_REQUIRE_ONCE,
            T_INCLUDE,
            T_INCLUDE_ONCE,
        ];
    }

    public function process(File $phpcsFile, $stackPtr): void
    {
        $tokens = $phpcsFile->getTokens();

        if (!in_array($tokens[$stackPtr]['code'], [T_RETURN, T_CLOSE_CURLY_BRACKET], true)) {
            $previous = $phpcsFile->findPrevious(T_WHITESPACE, $stackPtr - 1, null, true);

            if (
                in_array($tokens[$stackPtr]['code'], [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)
                && $previous !== false
                && !in_array($tokens[$previous]['content'], [';', '}'], true)
            ) {
                return;
            }

            if ($tokens[$stackPtr]['code'] === T_WHILE && $previous !== false) {
                if ($tokens[$previous]['code'] === T_CLOSE_CURLY_BRACKET) {
                    $opener = $tokens[$previous]['scope_opener'] ?? null;
                    $condition = $opener !== null ? ($tokens[$opener]['scope_condition'] ?? null) : null;

                    if ($condition !== null && $tokens[$condition]['code'] === T_DO) {
                        return;
                    }
                }
            }

            // Chamadas globais isoladas; argumentos e chamadas de métodos continuam juntos.

            if ($tokens[$stackPtr]['code'] === T_STRING) {
                $next = $phpcsFile->findNext(T_WHITESPACE, $stackPtr + 1, null, true);

                if (
                    $next === false
                    || $tokens[$next]['content'] !== '('
                    || $previous === false
                    || !in_array($tokens[$previous]['content'], [';', '}'], true)
                ) {
                    return;
                }
            }

            if (
                $previous === false
                || in_array($tokens[$previous]['code'], [
                    T_OPEN_CURLY_BRACKET,
                    T_OPEN_TAG,
                    T_DOC_COMMENT_CLOSE_TAG,
                    T_COMMENT,
                ], true)
            ) {
                return;
            }

            if ($tokens[$stackPtr]['line'] - $tokens[$previous]['line'] < 2) {
                $fix = $phpcsFile->addFixableError(
                    'Deve haver uma linha em branco antes da estrutura ou chamada PHP.',
                    $stackPtr,
                    'BeforeStatement'
                );

                if ($fix) {
                    $phpcsFile->fixer->addContent($previous, $phpcsFile->eolChar);
                }
            }

            return;
        }

        if ($tokens[$stackPtr]['code'] === T_RETURN) {
            $previous = $phpcsFile->findPrevious(T_WHITESPACE, $stackPtr - 1, null, true);

            if ($previous === false || $tokens[$previous]['code'] === T_OPEN_CURLY_BRACKET) {
                return;
            }

            if ($tokens[$stackPtr]['line'] - $tokens[$previous]['line'] < 2) {
                $fix = $phpcsFile->addFixableError(
                    'Deve haver uma linha em branco antes do retorno.',
                    $stackPtr,
                    'BeforeReturn'
                );

                if ($fix) {
                    $phpcsFile->fixer->addContent($previous, $phpcsFile->eolChar);
                }
            }

            return;
        }

        $line = $tokens[$stackPtr]['line'];
        $end = $stackPtr;

        while (isset($tokens[$end + 1]) && $tokens[$end + 1]['line'] === $line) {
            ++$end;
        }

        $next = $phpcsFile->findNext(T_WHITESPACE, $stackPtr + 1, null, true);

        if ($next === false || in_array($tokens[$next]['code'], [T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY], true)) {
            return;
        }

        $nextLine = $phpcsFile->findNext(T_WHITESPACE, $end + 1, null, true);

        if (
            $nextLine === false
            || $tokens[$nextLine]['code'] === T_CLOSE_CURLY_BRACKET
            || in_array($tokens[$nextLine]['content'], [')', ']', ',', ';'], true)
        ) {
            return;
        }

        if ($tokens[$nextLine]['line'] - $line < 2) {
            $fix = $phpcsFile->addFixableError(
                'Deve haver uma linha em branco após o fechamento do bloco.',
                $stackPtr,
                'AfterBlock'
            );

            if ($fix) {
                $last = $phpcsFile->findPrevious(T_WHITESPACE, $end, $stackPtr - 1, true);
                $phpcsFile->fixer->addContent($last, $phpcsFile->eolChar);
            }
        }
    }
}
