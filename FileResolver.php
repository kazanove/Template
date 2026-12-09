<?php

declare(strict_types=1);

namespace CodeX\View;

use CodeX\Exception\Template;
use JsonException;
use Random\RandomException;

final class FileResolver
{
    private const int REALPATH_CACHE_LIMIT = 5000;

    private readonly string $templateDir;
    private readonly string $cacheDir;

    /**
     * @var array<string, string|false>
     */
    private static array $realpathCache = [];

    public function __construct(string $templateDir, string $cacheDir)
    {
        $this->templateDir = $this->ensureDirectory($templateDir);
        $this->cacheDir = $this->ensureDirectory($cacheDir);
    }

    public function templateDir(): string
    {
        return $this->templateDir;
    }

    public function cacheDir(): string
    {
        return $this->cacheDir;
    }

    public function templatePath(string $template): string
    {
        $path = $this->templateDir . ltrim($template, '/' . chr(92));

        if (!is_file($path)) {
            throw Template::notFound($path);
        }

        $this->assertSafePath($path);

        return $path;
    }

    public function cacheFile(string $templateFile): string
    {
        return $this->cacheDir . hash('sha256', $templateFile) . '.php';
    }

    public function metaFile(string $cacheFile): string
    {
        return $cacheFile . '.meta.json';
    }

    public function isFresh(string $cacheFile, string $metaFile): bool
    {
        if (!is_file($cacheFile) || !is_file($metaFile)) {
            return false;
        }

        $cacheMtime = filemtime($cacheFile);
        if ($cacheMtime === false) {
            return false;
        }

        $content = file_get_contents($metaFile);
        if ($content === false) {
            return false;
        }

        try {
            $dependencies = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }
        if (!is_array($dependencies)) {
            return false;
        }

        return array_all(
            $dependencies,
            static function (mixed $storedMtime, mixed $file) use ($cacheMtime): bool {
                if (!is_string($file) || !is_file($file)) {
                    return false;
                }
                $currentMtime = filemtime($file);
                if ($currentMtime === false) {
                    return false;
                }
                return $currentMtime === (int)$storedMtime && $currentMtime <= $cacheMtime;
            }
        );
    }

    /**
     * @throws RandomException
     */
    public function atomicWrite(string $path, string $content): void
    {
        $dir = dirname($path);

        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw Template::ioError('Не удалось создать директорию: ' . $dir);
        }

        $tmpFile = $path . '.' . (random_bytes(8) |> bin2hex(...)) . '.tmp';

        if (file_put_contents($tmpFile, $content) === false) {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }

            throw Template::ioError('Не удалось записать временный файл.');
        }

        if (!rename($tmpFile, $path)) {
            if (is_file($path)) {
                @unlink($path);
                if (rename($tmpFile, $path)) {
                    return;
                }
            }
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
            throw Template::ioError('Не удалось переименовать временный файл.');
        }
    }

    public function assertSafePath(string $path): void
    {
        if (str_contains($path, '..')) {
            throw Template::unsafePath($path);
        }
        if (!isset(self::$realpathCache[$this->templateDir])) {
            $realBase = realpath($this->templateDir);

            if ($realBase === false) {
                throw Template::unsafePath($this->templateDir);
            }

            self::rememberRealpath(
                $this->templateDir,
                rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            );
        }

        $realBase = self::$realpathCache[$this->templateDir];

        if ($realBase === false) {
            throw Template::unsafePath($this->templateDir);
        }

        if (file_exists($path)) {
            if (!isset(self::$realpathCache[$path])) {
                self::rememberRealpath($path, realpath($path));
            }

            $realPath = self::$realpathCache[$path];

            if ($realPath === false || !str_starts_with($realPath, $realBase)) {
                throw Template::unsafePath($path);
            }

            return;
        }

        $normalized = str_replace(chr(92), '/', $path);
        $normalizedBase = str_replace(chr(92), '/', $realBase);

        if (!str_starts_with($normalized, $normalizedBase)) {
            throw Template::unsafePath($path);
        }
    }

    private function ensureDirectory(string $path): string
    {
        $normalizedPath = rtrim($path, '/' . chr(92)) . DIRECTORY_SEPARATOR;

        if (!is_dir($normalizedPath) && !mkdir($normalizedPath, 0750, true) && !is_dir($normalizedPath)) {
            throw Template::ioError('Не удалось создать каталог: ' . $normalizedPath);
        }

        return $normalizedPath;
    }
    private static function rememberRealpath(string $path, string|false $real): void
    {
        if (count(self::$realpathCache) >= self::REALPATH_CACHE_LIMIT) {
            self::$realpathCache = array_slice(
                self::$realpathCache,
                (self::REALPATH_CACHE_LIMIT / 2),
                null,
                true
            );
        }
        self::$realpathCache[$path] = $real;
    }
}