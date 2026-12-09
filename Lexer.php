<?php

declare(strict_types=1);

namespace CodeX\View;

use CodeX\Exception\Template;

final class Lexer
{
    public const array FORBIDDEN_VARIABLES = [
        'this', 'GLOBALS',
        '_SERVER', '_GET', '_POST', '_COOKIE', '_ENV', '_REQUEST',
        '_SESSION', '_FILES',
    ];
    // ---------------------------------------------------------------------
    // Утилиты обхода строк
    // ---------------------------------------------------------------------

    public function iterateString(string $str, callable $callback): void
    {
        $inString = false;
        $stringChar = '';
        $length = strlen($str);

        for ($i = 0; $i < $length; $i++) {
            $ch = $str[$i];

            if ($inString) {
                if ($ch === $stringChar && $this->countPrecedingBackslashes($str, $i) % 2 === 0) {
                    $inString = false;
                }
            } elseif ($ch === chr(39) || $ch === chr(34)) {
                $inString = true;
                $stringChar = $ch;
            }

            if ($callback($ch, $i, $inString) === true) {
                break;
            }
        }
    }

    public function countPrecedingBackslashes(string $str, int $pos): int
    {
        $count = 0;
        $i = $pos - 1;

        while ($i >= 0 && $str[$i] === chr(92)) {
            $count++;
            $i--;
        }

        return $count;
    }

    // ---------------------------------------------------------------------
    // Разбиение на части по разделителю/контексту
    // ---------------------------------------------------------------------

    public function splitByContext(string $str, callable $shouldSplit): array
    {
        $parts = [];
        $buffer = '';
        $depth = 0;

        $this->iterateString(
            $str,
            function ($ch, $i, $inString) use ($shouldSplit, &$parts, &$buffer, &$depth) {
                if (!$inString) {
                    if ($ch === '(' || $ch === '[' || $ch === '{') {
                        $depth++;
                    } elseif ($ch === ')' || $ch === ']' || $ch === '}') {
                        $depth--;
                    }
                }

                if ($shouldSplit($ch, $depth, $inString)) {
                    $parts[] = $buffer;
                    $buffer = '';
                } else {
                    $buffer .= $ch;
                }

                return false;
            }
        );

        if ($buffer !== '') {
            $parts[] = $buffer;
        }

        return $parts;
    }

    /**
     * Режет по одиночному `|` вне строк и скобок. `||` не режется.
     */
    public function splitByPipe(string $str): array
    {
        $parts = [];
        $buffer = '';
        $depth = 0;
        $length = strlen($str);
        $i = 0;
        $inString = false;
        $stringChar = '';

        while ($i < $length) {
            $ch = $str[$i];

            if ($inString) {
                if ($ch === $stringChar && $this->countPrecedingBackslashes($str, $i) % 2 === 0) {
                    $inString = false;
                }
                $buffer .= $ch;
                $i++;
                continue;
            }

            if ($ch === "'" || $ch === '"') {
                $inString = true;
                $stringChar = $ch;
                $buffer .= $ch;
                $i++;
                continue;
            }

            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;
            } elseif ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth--;
            }

            // `||` — это один логический оператор, не режем.
            if ($depth === 0 && $ch === '|' && $i + 1 < $length && $str[$i + 1] === '|') {
                $buffer .= '||';
                $i += 2;
                continue;
            }

            if ($depth === 0 && $ch === '|') {
                $parts[] = $buffer;
                $buffer = '';
                $i++;
                continue;
            }

            $buffer .= $ch;
            $i++;
        }

        if ($buffer !== '') {
            $parts[] = $buffer;
        }

        return $parts;
    }

    /**
     * Режет по запятой верхнего уровня. Используется для аргументов функций,
     * элементов массивов/объектов и пар в with-блоках.
     *
     * @return array<int, string>
     */
    public function splitByComma(string $str): array
    {
        return $this->splitByContext(
            $str,
            static fn($ch, $depth, $inString): bool => !$inString && $ch === ',' && $depth === 0
        );
    }

    /**
     * Разбивает аргументы функции по запятой и убирает пустые.
     *
     * @return array<int, string>
     */
    public function splitArguments(string $argsString): array
    {
        $parts = $this->splitByComma($argsString);

        return array_filter(
            array_map('trim', $parts),
            static fn(string $arg): bool => $arg !== ''
        );
    }

    /**
     * @deprecated Используйте splitByComma(). Оставлено для обратной совместимости.
     */
    public function splitArrayPairs(string $str): array
    {
        return $this->splitByComma($str);
    }

    /**
     * @deprecated Используйте splitByComma(). Оставлено для обратной совместимости.
     */
    public function splitWithPairs(string $str): array
    {
        return $this->splitByComma($str);
    }

    // ---------------------------------------------------------------------
    // Поиск операторов и разделителей верхнего уровня
    // ---------------------------------------------------------------------

    public function findColonPosition(string $str): int|false
    {
        $depth = 0;
        $result = false;

        $this->iterateString(
            $str,
            function ($ch, $i, $inString) use (&$depth, &$result) {
                if ($inString) {
                    return false;
                }

                if ($ch === '(' || $ch === '[' || $ch === '{') {
                    $depth++;
                } elseif ($ch === ')' || $ch === ']' || $ch === '}') {
                    $depth--;
                } elseif ($ch === ':' && $depth === 0) {
                    $result = $i;

                    return true;
                }

                return false;
            }
        );

        return $result;
    }

    public function isEnclosedIn(string $expr, string $open, string $close): bool
    {
        $depth = 0;
        $length = strlen($expr);
        $valid = true;

        $this->iterateString(
            $expr,
            function ($ch, $i, $inString) use ($open, $close, $length, &$depth, &$valid) {
                if ($inString) {
                    return false;
                }

                if ($ch === $open) {
                    $depth++;
                } elseif ($ch === $close) {
                    $depth--;

                    if ($depth === 0 && $i < $length - 1) {
                        $valid = false;

                        return true;
                    }
                }

                return false;
            }
        );

        return $valid && $depth === 0;
    }

    public function splitByArithmetic(string $expr): ?array
    {
        $depth = 0;
        $lastPlusMinusPos = -1;
        $lastMulDivPos = -1;
        $lastConcatPos = -1;

        $this->iterateString(
            $expr,
            function ($ch, $i, $inString) use ($expr, &$depth, &$lastPlusMinusPos, &$lastMulDivPos, &$lastConcatPos) {
                if ($inString) {
                    return false;
                }

                if ($ch === '(' || $ch === '[' || $ch === '{') {
                    $depth++;
                } elseif ($ch === ')' || $ch === ']' || $ch === '}') {
                    $depth--;
                }

                if ($depth > 0 || ($i === 0 && ($ch === '-' || $ch === '+'))) {
                    return false;
                }

                if ($i > 0) {
                    $prevNonSpace = '';

                    for ($j = $i - 1; $j >= 0; $j--) {
                        if ($expr[$j] !== ' ' && $expr[$j] !== chr(9)) {
                            $prevNonSpace = $expr[$j];

                            break;
                        }
                    }

                    if (in_array($prevNonSpace, ['(', ',', '+', '-', '*', '/', '%', '=', '>', '<', '!', '~'], true)) {
                        return false;
                    }
                }

                if ($ch === '+' || $ch === '-') {
                    $lastPlusMinusPos = $i;
                } elseif ($ch === '*' || $ch === '/' || $ch === '%') {
                    $lastMulDivPos = $i;
                } elseif ($ch === '~') {
                    $lastConcatPos = $i;
                }

                return false;
            }
        );

        $lastPos = -1;
        $lastOp = '';

        if ($lastConcatPos > $lastPos) {
            $lastPos = $lastConcatPos;
            $lastOp = '.';
        }

        if ($lastPlusMinusPos > $lastPos) {
            $lastPos = $lastPlusMinusPos;
            $lastOp = $expr[$lastPlusMinusPos];
        }

        if ($lastPos > 0) {
            return [
                trim(substr($expr, 0, $lastPos)),
                $lastOp,
                trim(substr($expr, $lastPos + 1)),
            ];
        }

        if ($lastMulDivPos > 0) {
            return [
                trim(substr($expr, 0, $lastMulDivPos)),
                $expr[$lastMulDivPos],
                trim(substr($expr, $lastMulDivPos + 1)),
            ];
        }

        return null;
    }

    public function splitByRange(string $expr): ?array
    {
        $depth = 0;
        $length = strlen($expr);
        $result = null;

        $this->iterateString(
            $expr,
            function ($ch, $i, $inString) use ($expr, $length, &$depth, &$result) {
                if ($inString) {
                    return false;
                }

                if ($ch === '(' || $ch === '[' || $ch === '{') {
                    $depth++;
                } elseif ($ch === ')' || $ch === ']' || $ch === '}') {
                    $depth--;
                }

                if ($depth === 0 && $ch === '.' && $i < $length - 1 && $expr[$i + 1] === '.') {
                    $left = substr($expr, 0, $i);
                    $right = substr($expr, $i + 2);

                    if (trim($left) !== '' && trim($right) !== '') {
                        $result = [trim($left), trim($right)];

                        return true;
                    }
                }

                return false;
            }
        );

        return $result;
    }

    /**
     * Разбирает тернарный оператор `cond ? then : else`.
     * Поддерживает `a ?: b` (Elvis) и вложенные `a ? b ? c : d : e`.
     * `??` не путается с тернарником.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    public function splitTernary(string $expr): ?array
    {
        $inString = false;
        $stringChar = '';
        $depth = 0;
        $questionPos = null;
        $nestedQuestions = 0;
        $length = strlen($expr);
        $i = 0;

        while ($i < $length) {
            $ch = $expr[$i];

            if ($inString) {
                if ($ch === $stringChar && $this->countPrecedingBackslashes($expr, $i) % 2 === 0) {
                    $inString = false;
                }
                $i++;
                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $inString = true;
                $stringChar = $ch;
                $i++;
                continue;
            }

            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;
                $i++;
                continue;
            }
            if ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth--;
                $i++;
                continue;
            }

            if ($depth === 0) {
                // ?? — это один оператор, пропускаем оба '?'
                if ($ch === '?' && $i + 1 < $length && $expr[$i + 1] === '?') {
                    $i += 2;
                    continue;
                }

                if ($ch === '?') {
                    if ($questionPos === null) {
                        $questionPos = $i;
                    } else {
                        $nestedQuestions++;
                    }
                } elseif ($ch === ':' && $questionPos !== null) {
                    if ($nestedQuestions > 0) {
                        $nestedQuestions--;
                    } else {
                        $condition = trim(substr($expr, 0, $questionPos));
                        $trueBranch = trim(substr($expr, $questionPos + 1, $i - $questionPos - 1));
                        $falseBranch = trim(substr($expr, $i + 1));

                        // Elvis: a ?: b  ==  a ? a : b
                        if ($trueBranch === '') {
                            $trueBranch = $condition;
                        }

                        if ($condition === '' || $falseBranch === '') {
                            return null;
                        }

                        return [$condition, $trueBranch, $falseBranch];
                    }
                }
            }

            $i++;
        }

        return null;
    }

    /**
     * Разбивает выражение по оператору `&&` или `||` на верхнем уровне.
     * Возвращает `[left, right]` или `null`, если оператора нет.
     *
     * @return array{0: string, 1: string}|null
     */
    public function splitByBooleanOperator(string $expr, string $operator): ?array
    {
        $depth = 0;
        $inString = false;
        $stringChar = '';
        $length = strlen($expr);
        $opLen = strlen($operator);
        $lastPos = -1;
        $i = 0;

        while ($i < $length) {
            $ch = $expr[$i];

            if ($inString) {
                if ($ch === $stringChar && $this->countPrecedingBackslashes($expr, $i) % 2 === 0) {
                    $inString = false;
                }
                $i++;
                continue;
            }

            if ($ch === "'" || $ch === '"') {
                $inString = true;
                $stringChar = $ch;
                $i++;
                continue;
            }

            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;
                $i++;
                continue;
            }
            if ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth--;
                $i++;
                continue;
            }

            if ($depth === 0 && substr($expr, $i, $opLen) === $operator) {
                $lastPos = $i;
                $i += $opLen;
                continue;
            }

            $i++;
        }

        if ($lastPos <= 0 || $lastPos >= $length - $opLen) {
            return null;
        }

        return [
            substr($expr, 0, $lastPos),
            substr($expr, $lastPos + $opLen),
        ];
    }

    /**
     * Разбивает выражение по оператору `??` на верхнем уровне.
     * Возвращает `[left, right]` или `null`.
     *
     * @return array{0: string, 1: string}|null
     */
    public function splitByNullCoalescing(string $expr): ?array
    {
        $inString = false;
        $stringChar = '';
        $depth = 0;
        $length = strlen($expr);

        for ($i = 0; $i < $length - 1; $i++) {
            $ch = $expr[$i];

            if ($inString) {
                if ($ch === $stringChar && $this->countPrecedingBackslashes($expr, $i) % 2 === 0) {
                    $inString = false;
                }

                continue;
            }

            if ($ch === chr(39) || $ch === chr(34)) {
                $inString = true;
                $stringChar = $ch;

                continue;
            }

            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;

                continue;
            }

            if ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth--;

                continue;
            }

            if ($depth === 0 && $ch === '?' && $expr[$i + 1] === '?') {
                $left = trim(substr($expr, 0, $i));
                $right = trim(substr($expr, $i + 2));

                if ($left !== '' && $right !== '') {
                    return [$left, $right];
                }
            }
        }

        return null;
    }

    public function isStringLiteral(string $expr): bool
    {
        $length = strlen($expr);

        if ($length < 2) {
            return false;
        }

        $quote = $expr[0];

        if ($quote !== chr(39) && $quote !== chr(34)) {
            return false;
        }

        if ($expr[$length - 1] !== $quote) {
            return false;
        }

        for ($i = 1; $i < $length - 1; $i++) {
            if ($expr[$i] === $quote && $this->countPrecedingBackslashes($expr, $i) % 2 === 0) {
                return false;
            }
        }

        return true;
    }

    // ---------------------------------------------------------------------
    // Токенизация
    // ---------------------------------------------------------------------

    /**
     * Токенизирует исходный код шаблона.
     *
     * @return array<int, array{type: string, value: string, line: int}>
     */
    public function tokenizeTemplate(string $source): array
    {
        $tokens = [];
        $length = strlen($source);
        $i = 0;
        $buffer = '';
        $line = 1;

        while ($i < $length) {
            if ($i < $length - 1 && $source[$i] === '{') {
                $next = $source[$i + 1];

                if ($next === '%' || $next === '{' || $next === '#') {
                    if ($buffer !== '') {
                        $tokens[] = ['type' => 'text', 'value' => $buffer, 'line' => $line];
                        $buffer = '';
                    }

                    $tagType = $next;
                    $i += 2;
                    $tagContent = '';
                    $tagStartLine = $line;

                    $closing = $tagType === '%' ? '%}' : ($tagType === '{' ? '}}' : '#}');

                    $closed = false;
                    $inString = false;
                    $stringChar = '';

                    while ($i < $length) {
                        $ch = $source[$i];

                        if ($inString) {
                            if ($ch === chr(10)) {
                                $line++;
                            }

                            if ($ch === $stringChar && $this->countPrecedingBackslashes($source, $i) % 2 === 0) {
                                $inString = false;
                            }

                            $tagContent .= $ch;
                            $i++;

                            continue;
                        }

                        if ($ch === chr(39) || $ch === chr(34)) {
                            $inString = true;
                            $stringChar = $ch;
                            $tagContent .= $ch;
                            $i++;

                            continue;
                        }

                        if ($i < $length - 1 && $ch === $closing[0] && $source[$i + 1] === $closing[1]) {
                            $i += 2;
                            $closed = true;
                            break;
                        }

                        if ($ch === chr(10)) {
                            $line++;
                        }

                        $tagContent .= $ch;
                        $i++;
                    }

                    if (!$closed) {
                        throw Template::syntaxError('Незакрытый тег шаблона.');
                    }

                    $tagContent = trim($tagContent);

                    if ($tagType === '#') {
                        // Комментарий игнорируется.
                    } elseif ($tagType === '{') {
                        $tokens[] = ['type' => 'output', 'value' => $tagContent, 'line' => $tagStartLine];
                    } elseif ($tagType === '%') {
                        $tokens[] = ['type' => 'statement', 'value' => $tagContent, 'line' => $tagStartLine];
                    }

                    continue;
                }
            }

            if ($source[$i] === chr(10)) {
                $line++;
            }

            $buffer .= $source[$i];
            $i++;
        }

        if ($buffer !== '') {
            $tokens[] = ['type' => 'text', 'value' => $buffer, 'line' => $line];
        }

        return $tokens;
    }

    // ---------------------------------------------------------------------
    // Парсинг AST
    // ---------------------------------------------------------------------

    public function parseTemplate(array $tokens): array
    {
        $ast = [];
        $i = 0;
        $this->parseNodes($tokens, $i, $ast);
        return $ast;
    }

    private function parseNodes(array $tokens, int &$i, array &$nodes): void
    {
        while ($i < count($tokens)) {
            $this->parseSingleNode($tokens, $i, $nodes);
        }
    }

    private function parseSingleNode(array $tokens, int &$i, array &$nodes): void
    {
        if (!isset($tokens[$i])) {
            return;
        }
        $token = $tokens[$i];

        if ($token['type'] === 'text') {
            $nodes[] = ['type' => 'text', 'value' => $token['value']];
            $i++;
        } elseif ($token['type'] === 'output') {
            $nodes[] = ['type' => 'output', 'expr' => $token['value']];
            $i++;
        } elseif ($token['type'] === 'statement') {
            $content = $token['value'];

            if (preg_match('/^if\s+(.+)$/s', $content, $m)) {
                $i++;
                $nodes[] = $this->parseIf($tokens, $i, $m[1]);
            } elseif (preg_match('/^for\s+(.+?)\s+in\s+(.+)$/s', $content, $m)) {
                $i++;
                $keys = array_map('trim', explode(',', $m[1]));

                if (count($keys) > 2) {
                    throw Template::syntaxError('for поддерживает не более двух переменных.');
                }

                foreach ($keys as $key) {
                    $this->assertUsableVariableName($key);
                }

                $body = [];
                $this->parseBlock($tokens, $i, $body, 'endfor');
                $nodes[] = ['type' => 'for', 'keys' => $keys, 'collection' => $m[2], 'body' => $body];
            } elseif (preg_match('/^set\s+([a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)\s*=\s*(.+)$/s', $content, $m)) {
                $i++;
                $this->assertUsableVariableName($m[1]);
                $nodes[] = ['type' => 'set', 'var' => $m[1], 'expr' => $m[2]];
            } elseif (preg_match('/^block\s+(\w+)$/', $content, $m)) {
                $i++;
                $body = [];
                $this->parseBlock($tokens, $i, $body, 'endblock');
                $nodes[] = ['type' => 'block', 'name' => $m[1], 'body' => $body];
            } elseif (preg_match('/^extends\s+[\'"](.+?)[\'"]$/s', $content, $m)) {
                $i++;
                $nodes[] = ['type' => 'extends', 'template' => $m[1]];
            } elseif (preg_match('/^include\s+[\'"](.+?)[\'"](?:\s+with\s+(\{.*}))?$/s', $content, $m)) {
                $i++;
                $with = isset($m[2]) ? $this->parseWithBlockRaw($m[2]) : [];
                $nodes[] = ['type' => 'include', 'template' => $m[1], 'with' => $with];
            } elseif (in_array($content, ['else', 'endif', 'endfor', 'endblock']) || preg_match('/^elseif\s+/', $content)) {
                throw Template::syntaxError('Неожиданный тег ' . $content);
            } else {
                throw Template::syntaxError('Неизвестный тег: ' . $content);
            }
        } else {
            $i++;
        }
    }

    private function parseIf(array $tokens, int &$i, string $condition): array
    {
        $branches = [];
        $currentCondition = $condition;
        $body = [];
        $seenElse = false;

        while ($i < count($tokens)) {
            $token = $tokens[$i];

            if ($token['type'] === 'statement') {
                $content = $token['value'];

                if ($content === 'endif') {
                    $branches[] = ['condition' => $currentCondition, 'body' => $body];
                    $i++;
                    return ['type' => 'if', 'branches' => $branches];
                }

                if (preg_match('/^elseif\s+(.+)$/s', $content, $m)) {
                    if ($seenElse) {
                        throw Template::syntaxError('elseif после else недопустим.');
                    }
                    $branches[] = ['condition' => $currentCondition, 'body' => $body];
                    $currentCondition = $m[1];
                    $body = [];
                    $i++;
                    continue;
                }

                if ($content === 'else') {
                    if ($seenElse) {
                        throw Template::syntaxError('Повторный else недопустим.');
                    }
                    $branches[] = ['condition' => $currentCondition, 'body' => $body];
                    $currentCondition = null;
                    $seenElse = true;
                    $body = [];
                    $i++;
                    continue;
                }
            }

            $this->parseSingleNode($tokens, $i, $body);
        }

        throw Template::syntaxError('Не закрыт тег if (ожидается endif)');
    }

    private function parseBlock(array $tokens, int &$i, array &$nodes, string $stopTag): void
    {
        while ($i < count($tokens)) {
            $token = $tokens[$i];
            if ($token['type'] === 'statement' && $token['value'] === $stopTag) {
                $i++;
                return;
            }
            $this->parseSingleNode($tokens, $i, $nodes);
        }
        throw Template::syntaxError('Не закрыт тег ' . $stopTag);
    }

    /**
     * Парсит блок `with {key: val}` для include в сырые выражения.
     */
    public function parseWithBlockRaw(string $block): array
    {
        $block = trim(trim($block, '{}'));
        if ($block === '') {
            return [];
        }
        $result = [];
        foreach ($this->splitByComma($block) as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }
            $colonPos = $this->findColonPosition($pair);
            if ($colonPos === false) {
                throw Template::syntaxError('Некорректный синтаксис в with-блоке.');
            }
            $key = trim(substr($pair, 0, $colonPos));

            if ($this->isStringLiteral($key)) {
                $key = substr($key, 1, -1);
            }
            $this->assertUsableVariableName($key);
            $result[$key] = trim(substr($pair, $colonPos + 1));
        }
        return $result;
    }
    private function assertUsableVariableName(string $name): void
    {
        if (!preg_match('/^[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*$/', $name)) {
            throw Template::invalidVariable($name);
        }

        if (in_array($name, self::FORBIDDEN_VARIABLES, true)) {
            throw Template::invalidVariable($name);
        }

        if (str_starts_with($name, '_CODEX_')) {
            throw Template::invalidVariable($name);
        }
    }
    public function findTopLevelPosition(string $str, string $needle): int|false
    {
        $depth = 0;
        $length = strlen($str);
        $needleLen = strlen($needle);
        $inString = false;
        $stringChar = '';
        $lastPos = false;

        for ($i = 0; $i <= $length - $needleLen; $i++) {
            $ch = $str[$i];

            if ($inString) {
                if ($ch === $stringChar && $this->countPrecedingBackslashes($str, $i) % 2 === 0) {
                    $inString = false;
                }
                continue;
            }

            if ($ch === "'" || $ch === '"') {
                $inString = true;
                $stringChar = $ch;
                continue;
            }

            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth++;
                continue;
            }
            if ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth--;
                continue;
            }

            if ($depth === 0 && substr($str, $i, $needleLen) === $needle) {
                return $i;
            }
        }

        return $lastPos;
    }
}