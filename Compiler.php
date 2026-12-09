<?php

declare(strict_types=1);

namespace CodeX\View;

use CodeX\Exception\Template;
use JsonException;
use Random\RandomException;

final class Compiler
{
    private const int MAX_INCLUDE_DEPTH = 20;
    private int $loopCounter = 0;
    private int $includeCounter = 0;
    private string $currentFilePrefix = '';

    public function __construct(
        private readonly FileResolver $files,
        private readonly Lexer $lexer,
        private readonly Runtime $runtime
    ) {
    }

    /**
     * @throws RandomException
     * @throws JsonException
     */
    public function compile(string $templateFile, string $cacheFile, int $depth = 0): void
    {
        if ($depth === 0) {
            $this->loopCounter = 0;
            $this->includeCounter = 0;
        }
        $this->files->assertSafePath($templateFile);

        $content = file_get_contents($templateFile);
        if ($content === false) {
            throw Template::ioError('Не удалось прочитать шаблон: ' . $templateFile);
        }

        $mtime = filemtime($templateFile);
        if ($mtime === false) {
            throw Template::ioError('Не удалось получить mtime шаблона: ' . $templateFile);
        }

        $dependencies = [$templateFile => $mtime];

        // Уникальный префикс на файл — чтобы переменные циклов/include
        // не сталкивались между разными файлами в одном PHP-scope.
        $prevPrefix = $this->currentFilePrefix;
        $prevLoop   = $this->loopCounter;
        $prevInclude = $this->includeCounter;
        $this->currentFilePrefix = 'f' . substr(hash('crc32b', $templateFile), 0, 6);
        $this->loopCounter    = 0;
        $this->includeCounter = 0;

        try {
            $tokens = $this->lexer->tokenizeTemplate($content);
            $ast = $this->lexer->parseTemplate($tokens);
            $ast = $this->resolveExtends($ast, $templateFile, $dependencies, $depth);
            $phpCode = $this->compileAstToPhp($ast, $dependencies, $depth);

            $this->files->atomicWrite($cacheFile, $phpCode);

            $metaContent = json_encode(
                $dependencies,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
            );
            $this->files->atomicWrite($this->files->metaFile($cacheFile), $metaContent);
        } finally {
            $this->currentFilePrefix = $prevPrefix;
            $this->loopCounter       = $prevLoop;
            $this->includeCounter    = $prevInclude;
        }
    }

    /**
     * Компилирует выражение вывода с автоэкранированием.
     */
    private function compileOutput(string $expr): string
    {
        if ($expr === '') {
            return '';
        }

        $result = $this->compilePipeline($expr);

        return '<?php echo \\CodeX\\View\\Runtime::escape(' . $result . '); ?>';
    }

    /**
     * Оборачивает выражение в цепочку вызовов фильтров.
     */

    private function compileFilterChain(string $baseExpr, array $filterParts): string
    {
        foreach ($filterParts as $filterPart) {
            $filterPart = trim($filterPart);

            if ($filterPart === '') {
                continue;
            }

            if (preg_match('/^(\w+)(?:\((.*?)\))?$/s', $filterPart, $m)) {
                $compiledArgs = '';

                if (($m[2] ?? '') !== '') {
                    $safeParts = array_map(
                        fn ($arg) => $this->compileExpression($arg),
                        $this->lexer->splitArguments($m[2])
                    );

                    $compiledArgs = implode(', ', $safeParts);
                }

                $baseExpr = '$_CODEX_RUNTIME_->callFilter(\'' . $m[1] . '\', ' . $baseExpr . ', [' . $compiledArgs . '])';
            } else {
                throw Template::syntaxError('Некорректный синтаксис фильтра: ' . $filterPart);
            }
        }

        return $baseExpr;
    }

    /**
     * Рекурсивный парсер выражений (Recursive Descent Parser).
     * Превращает строку шаблона в валидный PHP-код.
     */
    private function compileExpression(string $expr): string
    {
        $expr = trim($expr);

        if ($expr === '') {
            throw Template::syntaxError('Пустое выражение.');
        }

        // Строковые литералы обрабатываем до поиска операторов.
        if ($this->lexer->isStringLiteral($expr)) {
            return var_export($this->unquoteString($expr), true);
        }

        if (in_array(strtolower($expr), ['true', 'false', 'null'], true)) {
            return strtolower($expr);
        }

        if (is_numeric($expr)) {
            if (preg_match('/^[+-]?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?$/', $expr)) {
                return $expr;
            }
            throw Template::syntaxError('Недопустимый числовой литерал: ' . $expr);
        }

        // Раскрытие скобок.
        if (str_starts_with($expr, '(') && str_ends_with($expr, ')')
            && $this->lexer->isEnclosedIn($expr, '(', ')')) {
            return '(' . $this->compileExpression(substr($expr, 1, -1)) . ')';
        }

        if (str_starts_with($expr, '[') && str_ends_with($expr, ']')
            && $this->lexer->isEnclosedIn($expr, '[', ']')) {
            return $this->compileArrayLiteral(substr($expr, 1, -1));
        }

        if (str_starts_with($expr, '{') && str_ends_with($expr, '}')
            && $this->lexer->isEnclosedIn($expr, '{', '}')) {
            return $this->compileObjectLiteral(substr($expr, 1, -1));
        }
        // Тернарный оператор.
        if (($ternary = $this->lexer->splitTernary($expr)) !== null) {
            return '(' . $this->compileExpression($ternary[0])
                . ' ? ' . $this->compilePipeline($ternary[1])
                . ' : ' . $this->compilePipeline($ternary[2]) . ')';
        }
        // Диапазоны (1..10).
        if (str_contains($expr, '..') && ($range = $this->lexer->splitByRange($expr)) !== null) {
            return '\\CodeX\\View\\Runtime::range('
                . $this->compileExpression($range[0])
                . ', '
                . $this->compileExpression($range[1])
                . ')';
        }

        // Логические операторы and / or / xor.
        foreach (['or', 'xor', 'and'] as $logicalOp) {
            $logicalMatch = $this->findLogicalOperator($expr, [$logicalOp]);

            if ($logicalMatch !== null) {
                return '(' . $this->compileExpression(trim($logicalMatch[0]))
                    . ' ' . strtolower($logicalMatch[1]) . ' '
                    . $this->compileExpression(trim($logicalMatch[2])) . ')';
            }
        }

        // Логические || и && — с правильным приоритетом.
        // || ниже по приоритету, поэтому разбиваем сначала по нему.
        if (($m = $this->lexer->splitByBooleanOperator($expr, '||')) !== null) {
            return '(' . $this->compileExpression(trim($m[0]))
                . ' || ' . $this->compileExpression(trim($m[1])) . ')';
        }

        if (($m = $this->lexer->splitByBooleanOperator($expr, '&&')) !== null) {
            return '(' . $this->compileExpression(trim($m[0]))
                . ' && ' . $this->compileExpression(trim($m[1])) . ')';
        }

        if (preg_match('/^(.*?)\s*(===|!==|==|!=|>=|<=|>|<)\s*(.*)$/s', $expr, $opMatch)) {
            return '(' . $this->compileExpression($opMatch[1])
                . ' ' . $opMatch[2] . ' '
                . $this->compileExpression($opMatch[3]) . ')';
        }

        // Операторы вхождения.
        if (preg_match('/^(.*?)\s+not\s+in\s+(.*)$/is', $expr, $m)) {
            return '(!\\CodeX\\View\\Runtime::contains('
                . $this->compileExpression(trim($m[2]))
                . ', '
                . $this->compileExpression(trim($m[1]))
                . '))';
        }

        if (preg_match('/^(.*?)\s+in\s+(.*)$/is', $expr, $m)) {
            return '\\CodeX\\View\\Runtime::contains('
                . $this->compileExpression(trim($m[2]))
                . ', '
                . $this->compileExpression(trim($m[1]))
                . ')';
        }

        // is not null / is null.
        if (preg_match('/^(.*?)\s+is\s+not\s+null$/is', $expr, $m)) {
            return '(' . $this->compileExpression(trim($m[1])) . ' !== null)';
        }

        if (preg_match('/^(.*?)\s+is\s+null$/is', $expr, $m)) {
            return '(' . $this->compileExpression(trim($m[1])) . ' === null)';
        }

        // is not empty / is empty.
        if (preg_match('/^(.*?)\s+is\s+not\s+empty$/is', $expr, $m)) {
            return '(!\\CodeX\\View\\Runtime::isEmpty(' . $this->compileExpression(trim($m[1])) . '))';
        }

        if (preg_match('/^(.*?)\s+is\s+empty$/is', $expr, $m)) {
            return '\\CodeX\\View\\Runtime::isEmpty(' . $this->compileExpression(trim($m[1])) . ')';
        }

        if (preg_match('/^!(.+)$/s', $expr, $unary)) {
            return '(!' . $this->compileExpression(trim($unary[1])) . ')';
        }
        if (preg_match('/^not\s+(.+)$/is', $expr, $unary)) {
            return '(!' . $this->compileExpression($unary[1]) . ')';
        }
        // Оператор null coalescing: ??
        if (($nullCoalesce = $this->lexer->splitByNullCoalescing($expr)) !== null) {
            return '(' . $this->compileExpression($nullCoalesce[0])
                . ' ?? ' . $this->compileExpression($nullCoalesce[1]) . ')';
        }
        // Арифметика и конкатенация.
        if (($arith = $this->lexer->splitByArithmetic($expr)) !== null) {
            return '(' . $this->compileExpression($arith[0])
                . ' ' . $arith[1] . ' '
                . $this->compileExpression($arith[2]) . ')';
        }

        if (preg_match('/^-\s*(.+)$/', $expr, $m)) {
            return '(-' . $this->compileExpression($m[1]) . ')';
        }

        // Вызов функций.
        if (preg_match('/^([a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)\s*\((.*)\)$/s', $expr, $func)) {
            if ($func[1] === 'isset' || $func[1] === 'empty') {
                throw Template::syntaxError('Используйте is defined и is empty.');
            }

            $allowed = [
                'in_array',
                'strpos',
                'count',
                'array_key_exists',
                'is_array',
                'is_string',
                'is_int',
                'is_numeric',
                'strlen',
                'substr',
                'date',
                'time',
                'str_contains',
                'str_starts_with',
                'str_ends_with',
                'trim',
                'ltrim',
                'rtrim',
                'strtolower',
                'strtoupper',
                'mb_strtolower',
                'mb_strtoupper',
                'abs',
                'round',
                'ceil',
                'floor',
                'min',
                'max',
                'intval',
                'floatval',
                'strval',
                'array_merge',
            ];

            if (!$this->runtime->hasFunction($func[1]) && !in_array($func[1], $allowed, true)) {
                throw Template::syntaxError('Вызов функции \'' . $func[1] . '\' запрещён.');
            }

            $args = trim($func[2]) !== ''
                ? array_map(
                    fn ($a) => $this->compileExpression($a),
                    $this->lexer->splitArguments($func[2])
                )
                : [];

            return $this->runtime->hasFunction($func[1])
                ? '$_CODEX_RUNTIME_->callFunction(\'' . $func[1] . '\', [' . implode(',', $args) . '])'
                : $func[1] . '(' . implode(',', $args) . ')';
        }

        // Фильтры внутри выражений.
        $pipeParts = $this->lexer->splitByPipe($expr);

        if (count($pipeParts) > 1) {
            $baseExpr = array_shift($pipeParts) |> $this->compileExpression(...);

            return $this->compileFilterChain($baseExpr, $pipeParts);
        }

        // Простая переменная.
        if (preg_match('/^([a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)$/', $expr, $var)) {
            self::assertSafeVariableName($var[1]);
            return '($' . $var[1] . ' ?? null)';
        }

        // Dot-обращение.
        if (preg_match(
                '/^([a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*(?:\.[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*)+)$/',
                $expr, $dot
            ) === 1) {
            $parts = explode('.', $dot[1]);
            $varName = array_shift($parts);
            self::assertSafeVariableName($varName);

            $path = array_map(static fn(string $i): string => var_export($i, true), $parts);

            return '\\CodeX\\View\\Runtime::resolve($' . $varName . ' ?? null, [' . implode(',', $path) . '])';
        }
        // is defined / is not defined
        if (preg_match('/^(.*?)\s+is\s+not\s+defined$/is', $expr, $m)) {
            $inner = trim($m[1]);
            if (preg_match('/^[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*$/', $inner)) {
                self::assertSafeVariableName($inner);
                return '(array_key_exists(' . var_export($inner, true) . ', get_defined_vars()))';
            }
            return '(' . $this->compileExpression($inner) . ' === null)';
        }

        if (preg_match('/^(.*?)\s+is\s+defined$/is', $expr, $m)) {
            $inner = trim($m[1]);
            if (preg_match('/^[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*$/', $inner)) {
                self::assertSafeVariableName($inner);
                return '(array_key_exists(' . var_export($inner, true) . ', get_defined_vars()))';
            }
            return '(' . $this->compileExpression($inner) . ' !== null)';
        }

        throw Template::syntaxError('Недопустимое выражение: ' . $expr);
    }

    /**
     * Компилирует цепочку «выражение | фильтр1 | фильтр2».
     * Также корректно обрабатывает тернарный оператор.
     */
    private function compilePipeline(string $expr): string
    {
        if (($ternary = $this->lexer->splitTernary($expr)) !== null) {
            return '(' . $this->compileExpression($ternary[0])
                . ' ? ' . $this->compilePipeline($ternary[1])
                . ' : ' . $this->compilePipeline($ternary[2]) . ')';
        }

        $parts = $this->lexer->splitByPipe($expr);
        $baseExpr = array_shift($parts) |> $this->compileExpression(...);

        return $this->compileFilterChain($baseExpr, $parts);
    }

    private function resolveExtends(
        array $ast,
        string $currentFile,
        array &$dependencies,
        int $depth,
        array $chain = []
    ): array {
        if ($depth >= self::MAX_INCLUDE_DEPTH) {
            throw Template::syntaxError('Превышена максимальная глубина наследования.');
        }

        $extendsNode = null;
        $childBlocks = [];

        foreach ($ast as $node) {
            if ($node['type'] === 'extends') {
                $extendsNode = $node;
            } elseif ($node['type'] === 'block') {
                $childBlocks[$node['name']] = $node;
            }
        }

        if ($extendsNode === null) {
            return $ast;
        }

        $parentFile = $this->files->templateDir() . ltrim($extendsNode['template'], '/\\');
        $this->files->assertSafePath($parentFile);

        if (!is_file($parentFile)) {
            throw Template::notFound($parentFile);
        }

        // --- детект цикла ---
        if (in_array($parentFile, $chain, true) || $parentFile === $currentFile) {
            $cyclePath = implode(' -> ', [...$chain, $currentFile, $parentFile]);
            throw Template::syntaxError('Циклическое наследование шаблонов: ' . $cyclePath);
        }

        $parentMtime = filemtime($parentFile);
        if ($parentMtime === false) {
            throw Template::ioError('Не удалось получить mtime шаблона: ' . $parentFile);
        }
        $dependencies[$parentFile] = $parentMtime;

        $parentContent = file_get_contents($parentFile);
        if ($parentContent === false) {
            throw Template::ioError('Не удалось прочитать шаблон: ' . $parentFile);
        }

        $parentTokens = $this->lexer->tokenizeTemplate($parentContent);
        $parentAst    = $this->lexer->parseTemplate($parentTokens);
        $parentAst    = $this->resolveExtends(
            $parentAst,
            $parentFile,
            $dependencies,
            $depth + 1,
            [...$chain, $currentFile]
        );

        $this->replaceBlocks($parentAst, $childBlocks);

        return $parentAst;
    }
    private function replaceBlocks(array &$ast, array $childBlocks): void
    {
        foreach ($ast as &$node) {
            if ($node['type'] === 'block' && isset($childBlocks[$node['name']])) {
                $node['body'] = $childBlocks[$node['name']]['body'];
                $this->replaceBlocks($node['body'], $childBlocks);
            } elseif (isset($node['body']) && is_array($node['body'])) {
                $this->replaceBlocks($node['body'], $childBlocks);
            } elseif ($node['type'] === 'if') {
                foreach ($node['branches'] as &$branch) {
                    $this->replaceBlocks($branch['body'], $childBlocks);
                }
            }
        }
    }

    /**
     * @throws RandomException
     * @throws JsonException
     */
    private function compileAstToPhp(array $ast, array &$dependencies, int $depth): string
    {
        $php = '';
        foreach ($ast as $node) {
            $php .= $this->compileNodeToPhp($node, $dependencies, $depth);
        }
        return $php;
    }

    /**
     * @throws RandomException
     * @throws JsonException
     */
    private function compileNodeToPhp(array $node, array &$dependencies, int $depth): string
    {
        return match ($node['type']) {
            'text' => $node['value'],
            'output' => $this->compileOutput($node['expr']),
            'set' => '<?php $' . $node['var'] . ' = ' . $this->compileExpression(trim($node['expr'])) . '; ?>',
            'for' => $this->compileFor($node, $dependencies, $depth),
            'if' => $this->compileIf($node, $dependencies, $depth),
            'block' => $this->compileAstToPhp($node['body'], $dependencies, $depth),
            'include' => $this->compileInclude($node, $dependencies, $depth),
            default => '',
        };
    }

    /**
     * @throws RandomException
     * @throws JsonException
     */
    private function compileFor(array $node, array &$dependencies, int $depth): string
    {
        $id = ++$this->loopCounter;
        $p  = $this->currentFilePrefix . '_' . $id;   // уникальный суффикс

        $collectionVar = '$__collection_' . $p;
        $indexVar      = '$__loopIndex_'  . $p;
        $lengthVar     = '$__loopLength_' . $p;
        $backupVar     = '$__loopBackup_' . $p;
        $wasSetVar     = '$__loopWasSet_' . $p;

        $phpCollection = '\\CodeX\\View\\Runtime::toArray('
            . $this->compileExpression(trim($node['collection'])) . ')';

        $keys = $node['keys'];

        if (count($keys) === 2) {
            [$keyVar, $valVar] = $keys;
            $foreachStmt = 'foreach (' . $collectionVar . ' as $' . $keyVar . ' => $' . $valVar . ')';
        } else {
            $valVar = $keys[0];
            $foreachStmt = 'foreach (' . $collectionVar . ' as $' . $valVar . ')';
        }

        $body = $this->compileAstToPhp($node['body'], $dependencies, $depth);

        return '<?php '
            . $collectionVar . ' = ' . $phpCollection . '; '
            . $indexVar . ' = 0; '
            . $lengthVar . ' = count(' . $collectionVar . '); '
            . $wasSetVar . ' = array_key_exists(\'loop\', get_defined_vars()); '
            . $backupVar . ' = $loop ?? null; '
            . $foreachStmt . ': '
            . '$loop = (object)['
            . '\'index\' => ' . $indexVar . ', '
            . '\'iteration\' => ' . $indexVar . ' + 1, '
            . '\'remaining\' => ' . $lengthVar . ' - ' . $indexVar . ' - 1, '
            . '\'count\' => ' . $lengthVar . ', '
            . '\'first\' => ' . $indexVar . ' === 0, '
            . '\'last\' => ' . $indexVar . ' === ' . $lengthVar . ' - 1'
            . ']; '
            . $indexVar . '++; ?>'
            . $body
            . '<?php endforeach; '
            . 'if (' . $wasSetVar . ') { $loop = ' . $backupVar . '; } else { unset($loop); } ?>';
    }

    /**
     * @throws RandomException
     * @throws JsonException
     */
    private function compileIf(array $node, array &$dependencies, int $depth): string
    {
        $php = '';
        $isFirst = true;
        foreach ($node['branches'] as $branch) {
            $body = $this->compileAstToPhp($branch['body'], $dependencies, $depth);
            if ($branch['condition'] !== null) {
                $cond = $this->compileExpression(trim($branch['condition']));
                $keyword = $isFirst ? 'if' : 'elseif';
                $php .= '<?php ' . $keyword . ' (' . $cond . '): ?>' . $body;
            } else {
                $php .= '<?php else: ?>' . $body;
            }
            $isFirst = false;
        }
        $php .= '<?php endif; ?>';
        return $php;
    }

    /**
     * @throws JsonException
     * @throws RandomException
     */
    private function compileInclude(array $node, array &$dependencies, int $depth): string
    {
        if ($depth >= self::MAX_INCLUDE_DEPTH) {
            throw Template::syntaxError('Превышена максимальная глубина вложенности.');
        }

        $incTemplateFile = $this->files->templateDir() . ltrim($node['template'], '/' . chr(92));
        $this->files->assertSafePath($incTemplateFile);

        if (!file_exists($incTemplateFile)) {
            return '<!-- Шаблон ' . htmlspecialchars($node['template'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ' не найден -->';
        }

        $incCacheFile = $this->files->cacheFile($incTemplateFile);
        $incMetaFile  = $this->files->metaFile($incCacheFile);

        // Корректная проверка: учитываются зависимости дочернего шаблона (его meta.json).
        if (!$this->files->isFresh($incCacheFile, $incMetaFile)) {
            $this->compile($incTemplateFile, $incCacheFile, $depth + 1);
        }

        $srcMtime = filemtime($incTemplateFile);
        if ($srcMtime === false) {
            throw Template::ioError('Не удалось получить mtime шаблона: ' . $incTemplateFile);
        }
        $dependencies[$incTemplateFile] = $srcMtime;

        foreach ($this->loadDependencies($incMetaFile) as $depFile => $depMtime) {
            $dependencies[$depFile] = $depMtime;
        }

        $withVars = $node['with'] ?? [];
        if ($withVars === []) {
            return '<?php include ' . var_export($incCacheFile, true) . '; ?>';
        }

        return $this->compileIncludeWith($incCacheFile, $withVars);
    }

    /**
     * Генерация кода для изолированного include с сохранением и восстановлением переменных.
     * Теперь компилирует выражения из with-блока.
     */
    private function compileIncludeWith(string $cacheFile, array $withVars): string
    {
        $id      = ++$this->includeCounter;
        $suffix  = $this->currentFilePrefix . '_' . $id;
        $oldVar  = '$_CODEX_inc_old_' . $suffix;

        $code = '<?php' . PHP_EOL . '    ' . $oldVar . ' = [];' . PHP_EOL;

        foreach ($withVars as $key => $expr) {
            $compiledExpr = $this->compileExpression(trim($expr));
            $hadVar = '$_CODEX_inc_had_' . $suffix . '_' . $key;

            $code .= '    ' . $hadVar . ' = array_key_exists(' . var_export($key, true) . ', get_defined_vars());' . PHP_EOL;
            $code .= '    ' . $oldVar . '[' . var_export($key, true) . '] = $' . $key . ' ?? null;' . PHP_EOL;
            $code .= '    $' . $key . ' = ' . $compiledExpr . ';' . PHP_EOL;
        }

        $code .= '    include ' . var_export($cacheFile, true) . ';' . PHP_EOL;

        foreach (array_keys($withVars) as $key) {
            $hadVar = '$_CODEX_inc_had_' . $suffix . '_' . $key;
            $code  .= '    if (' . $hadVar . ') { $' . $key . ' = ' . $oldVar
                . '[' . var_export($key, true) . ']; } else { unset($' . $key . '); }' . PHP_EOL;
            $code  .= '    unset(' . $hadVar . ');' . PHP_EOL;
        }
        $code .= '    unset(' . $oldVar . ');' . PHP_EOL;

        return $code . '?>';
    }

    /**
     * Читает зависимости скомпилированного шаблона из JSON.
     *
     * @return array<string, int|false>
     * @throws JsonException
     */
    private function loadDependencies(string $metaFile): array
    {
        if (!is_file($metaFile)) {
            return [];
        }

        $content = file_get_contents($metaFile);

        if ($content === false) {
            return [];
        }

        $dependencies = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

        return is_array($dependencies) ? $dependencies : [];
    }
    private static function assertSafeVariableName(string $name): void
    {
        if (in_array($name, Lexer::FORBIDDEN_VARIABLES, true) || str_starts_with($name, '_CODEX_')) {
            throw Template::invalidVariable($name);
        }
    }
    private function compileArrayLiteral(string $inner): string
    {
        $inner = trim($inner);
        if ($inner === '') {
            return '[]';
        }

        $compiled = [];
        foreach ($this->lexer->splitByComma($inner) as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }

            // Сначала ищем `=>`, затем `:` (backwards-compat)
            $sepPos = $this->lexer->findTopLevelPosition($pair, '=>');
            $sepLen = 2;
            if ($sepPos === false) {
                $sepPos = $this->lexer->findColonPosition($pair);
                $sepLen = 1;
            }

            if ($sepPos === false) {
                $compiled[] = $this->compileExpression($pair);
                continue;
            }

            $key = trim(substr($pair, 0, $sepPos));
            $val = trim(substr($pair, $sepPos + $sepLen));
            $compiled[] = $this->compileArrayKey($key) . ' => ' . $this->compileExpression($val);
        }

        return '[' . implode(', ', $compiled) . ']';
    }
    private function compileObjectLiteral(string $inner): string
    {
        $inner = trim($inner);
        if ($inner === '') {
            return '[]';
        }

        $compiled = [];
        foreach ($this->lexer->splitByComma($inner) as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }

            $sepPos = $this->lexer->findTopLevelPosition($pair, ':');
            if ($sepPos === false) {
                throw Template::syntaxError('Некорректный синтаксис объекта.');
            }

            $key = trim(substr($pair, 0, $sepPos));
            $val = trim(substr($pair, $sepPos + 1));
            $compiled[] = $this->compileArrayKey($key) . ' => ' . $this->compileExpression($val);
        }

        return '[' . implode(', ', $compiled) . ']';
    }

    private function compileArrayKey(string $key): string
    {
        if ($this->lexer->isStringLiteral($key)) {
            return var_export($this->unquoteString($key), true);
        }
        if (preg_match('/^[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*$/', $key)) {
            return var_export($key, true);
        }
        if (preg_match('/^-?\d+(?:\.\d+)?$/', $key)) {
            return $key;
        }
        throw Template::syntaxError('Недопустимый ключ массива/объекта.');
    }
    private function unquoteString(string $expr): string
    {
        $quote = $expr[0];
        $raw   = substr($expr, 1, -1);
        $out   = '';
        $len   = strlen($raw);
        $i = 0;

        while ($i < $len) {
            $ch = $raw[$i];
            if ($ch !== '\\' || $i + 1 >= $len) {
                $out .= $ch;
                $i++;
                continue;
            }

            $next = $raw[$i + 1];
            $i += 2;

            if ($quote === "'") {
                // В одинарных кавычках только \\ и \'
                $out .= ($next === '\\' || $next === "'") ? $next : '\\' . $next;
                continue;
            }

            $out .= match ($next) {
                '\\' => '\\',
                '"'  => '"',
                'n'  => "\n",
                'r'  => "\r",
                't'  => "\t",
                '0'  => "\0",
                '$'  => '$',
                default => '\\' . $next,
            };
        }

        return $out;
    }
    /**
     * Ищет самый правый оператор из $ops на нулевом уровне вложенности
     * (вне скобок и строк) с пробельными разделителями по бокам.
     *
     * @param string[] $ops
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function findLogicalOperator(string $expr, array $ops): ?array
    {
        $len        = strlen($expr);
        $inString   = false;
        $stringChar = '';
        $depth      = 0;

        $isSep = static fn(int $p): bool =>
            $p < 0
            || $p >= $len
            || $expr[$p] === ' '
            || $expr[$p] === "\t"
            || $expr[$p] === "\n"
            || $expr[$p] === "\r";

        for ($i = $len - 1; $i >= 0; $i--) {
            $ch = $expr[$i];

            if ($inString) {
                if ($ch === $stringChar && $this->lexer->countPrecedingBackslashes($expr, $i) % 2 === 0) {
                    $inString = false;
                }
                continue;
            }

            if ($ch === chr(39) || $ch === chr(34)) {
                $inString = true;
                $stringChar = $ch;
                continue;
            }

            if ($ch === ')' || $ch === ']' || $ch === '}') {
                $depth++;
                continue;
            }

            if ($ch === '(' || $ch === '[' || $ch === '{') {
                $depth--;
                continue;
            }

            if ($depth !== 0) {
                continue;
            }

            foreach ($ops as $op) {
                $opLen = strlen($op);
                if ($i < $opLen - 1) {
                    continue;
                }

                $start = $i - $opLen + 1;
                if (strncasecmp(substr($expr, $start, $opLen), $op, $opLen) !== 0) {
                    continue;
                }

                $before = $start - 1;
                $after  = $i + 1;

                if ($isSep($before) && $isSep($after)) {
                    return [
                        substr($expr, 0, $start),
                        $op,
                        substr($expr, $after),
                    ];
                }
            }
        }

        return null;
    }
}