<?php

declare(strict_types=1);

namespace CodeX;

use CodeX\Exception\Template;
use CodeX\View\Compiler;
use CodeX\View\FileResolver;
use CodeX\View\Lexer;
use CodeX\View\Runtime;
use DateInvalidTimeZoneException;
use Random\RandomException;
use Throwable;

final class View
{
    private FileResolver $files;
    private Runtime $runtime;
    private Compiler $compiler;

    private array $variables = [];

    /**
     * @throws DateInvalidTimeZoneException
     */
    public function __construct(string $templateDir, string $cacheDir, ?\DateTimeZone $timezone = null)
    {
        $this->files = new FileResolver($templateDir, $cacheDir);
        $this->runtime = new Runtime($timezone);
        $this->runtime->registerDefaultFilters();

        $this->compiler = new Compiler(
            $this->files,
            new Lexer(),
            $this->runtime
        );
    }

    public function assign(string $key, mixed $value): void
    {
        $this->variables[$key] = $value;
    }

    public function addFilter(string $name, callable $callback): void
    {
        $this->runtime->addFilter($name, $callback);
    }

    public function addFunction(string $name, callable $callback): void
    {
        $this->runtime->addFunction($name, $callback);
    }
    /**
     * Рендерит шаблон.
     *
     * @param array<string, mixed> $data
     *
     * @throws RandomException
     * @throws Throwable
     */
    public function render(string $template, array $data = []): string
    {
        $variables = $this->variables;

        foreach ($data as $key => $value) {
            $variables[$key] = $value;
        }

        $templateFile = $this->files->templatePath($template);
        $cacheFile = $this->files->cacheFile($templateFile);
        $metaFile = $this->files->metaFile($cacheFile);

        if (
            !is_file($cacheFile)
            || !$this->files->isFresh($cacheFile, $metaFile)
        ) {
            $this->compiler->compile($templateFile, $cacheFile);
        }

        try {
            return self::renderCompiledFile($this->runtime, $variables, $cacheFile);
        } catch (Throwable $e) {
            if (!is_file($cacheFile)) {
                $this->compiler->compile($templateFile, $cacheFile);

                return self::renderCompiledFile($this->runtime, $variables, $cacheFile);
            }

            throw $e;
        }
    }
    /**
     * Изолированно рендерит скомпилированный файл шаблона.
     * @throws Throwable
     */
    private static function renderCompiledFile(
        Runtime $_CODEX_RUNTIME_INPUT_,
        array $_CODEX_VARIABLES_INPUT_,
        string $_CODEX_COMPILED_FILE_INPUT_
    ): string {
        foreach ($_CODEX_VARIABLES_INPUT_ as $variableName => $variableValue) {
            if (
                is_string($variableName)
                && str_starts_with($variableName, '_CODEX_')
            ) {
                throw Template::invalidVariable($variableName);
            }
        }

        $_CODEX_OB_LEVEL_ = ob_get_level();

        ob_start();

        try {
            extract($_CODEX_VARIABLES_INPUT_, EXTR_SKIP);

            $_CODEX_RUNTIME_ = $_CODEX_RUNTIME_INPUT_;

            include $_CODEX_COMPILED_FILE_INPUT_;

            $content = ob_get_clean();

            return is_string($content) ? $content : '';
        } catch (Throwable $_CODEX_EXCEPTION_) {
            while (ob_get_level() > $_CODEX_OB_LEVEL_) {
                ob_end_clean();
            }

            throw $_CODEX_EXCEPTION_;
        }
    }
}