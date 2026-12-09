<?php

declare(strict_types=1);

namespace CodeX\View;

use ArrayAccess;
use CodeX\Exception\Template;
use Countable;
use DateInvalidTimeZoneException;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use JsonException;
use ReflectionMethod;
use ReflectionProperty;
use stdClass;
use Stringable;
use Traversable;

final class Runtime
{
    private const int RESOLVE_NONE = 0;
    private const int RESOLVE_PUBLIC = 1;
    private const int RESOLVE_GETTER = 2;
    private const int RESOLVE_ISSER = 3;
    private const int RESOLVE_HASSER = 4;
    private const int RESOLVE_ATTRIBUTE = 5;
    private const int RESOLVE_MAGIC = 6;
    private const int RESOLVE_CACHE_LIMIT = 2000;
    /**
     * @var array<string, array{0:int,1:string}>
     */
    private static array $resolveCache = [];
    /**
     * @var array<string, callable>
     */
    private array $filters = [];
    /**
     * @var array<string, callable>
     */
    private array $functions = [];
    private DateTimeZone $timezone;

    /**
     * @throws DateInvalidTimeZoneException
     */
    public function __construct(?DateTimeZone $timezone = null)
    {
        $this->timezone = $timezone ?? new DateTimeZone(date_default_timezone_get());
    }

    /**
     * Разрешает цепочку свойств/геттеров вида tool.responsibleEmployee.department.name.
     */
    public static function resolve(mixed $root, array $path): mixed
    {
        if ($root === null || $path === []) {
            return $root;
        }

        $current = $root;

        foreach ($path as $key) {
            if (!is_string($key)) {
                return null;
            }

            if ($current === null) {
                return null;
            }

            if (is_array($current)) {
                if (!array_key_exists($key, $current)) {
                    return null;
                }

                $current = $current[$key];

                continue;
            }

            if ($current instanceof ArrayAccess && $current->offsetExists($key)) {
                $current = $current[$key];

                continue;
            }

            if (is_object($current)) {
                $current = self::resolveObjectValue($current, $key);

                continue;
            }

            return null;
        }

        return $current;
    }

    private static function resolveObjectValue(object $object, string $key): mixed
    {
        if ($object instanceof stdClass) {
            return property_exists($object, $key) ? $object->$key : null;
        }

        $cacheKey = $object::class . '::' . $key;
        $resolution = self::$resolveCache[$cacheKey] ?? null;

        if ($resolution === null) {
            $resolution = self::buildResolution($object, $key);
            self::rememberResolution($cacheKey, $resolution);
        }

        [$strategy, $name] = $resolution;
        return match ($strategy) {
            self::RESOLVE_PUBLIC => $object->$name,
            self::RESOLVE_GETTER,
            self::RESOLVE_ISSER,
            self::RESOLVE_HASSER,
            self::RESOLVE_ATTRIBUTE => $object->$name(),
            self::RESOLVE_MAGIC => $object->$key,
            default => null,
        };
    }

    /**
     * @return array{0:int,1:string}
     */
    private static function buildResolution(object $object, string $key): array
    {
        $camelKey = self::toCamelCase($key);

        if (property_exists($object, $key)) {
            $property = new ReflectionProperty($object, $key);

            if ($property->isPublic()) {
                return [self::RESOLVE_PUBLIC, $key];
            }
        }

        $candidates = [
            [self::RESOLVE_GETTER, 'get' . ucfirst($key)],
            [self::RESOLVE_GETTER, 'get' . ucfirst($camelKey)],
            [self::RESOLVE_ISSER, 'is' . ucfirst($key)],
            [self::RESOLVE_ISSER, 'is' . ucfirst($camelKey)],
            [self::RESOLVE_HASSER, 'has' . ucfirst($key)],
            [self::RESOLVE_HASSER, 'has' . ucfirst($camelKey)],
            [self::RESOLVE_ATTRIBUTE, 'get' . ucfirst($camelKey) . 'Attribute'],
            [self::RESOLVE_ATTRIBUTE, 'get' . ucfirst($key) . 'Attribute'],
        ];

        foreach ($candidates as [$strategy, $method]) {
            if (!method_exists($object, $method)) {
                continue;
            }

            $ref = new ReflectionMethod($object, $method);
            if (!$ref->isPublic() || $ref->isStatic() || $ref->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            return [$strategy, $method];
        }

        if (method_exists($object, '__get')) {
            return [self::RESOLVE_MAGIC, $key];
        }

        return [self::RESOLVE_NONE, ''];
    }

    private static function toCamelCase(string $key): string
    {
        if (!str_contains($key, '_')) {
            return $key;
        }

        return str_replace('_', ' ', $key)
                |> ucwords(...)
                |> (static fn($x) => str_replace(' ', '', $x))
                |> lcfirst(...);
    }

    private static function rememberResolution(string $cacheKey, array $resolution): void
    {
        if (count(self::$resolveCache) >= self::RESOLVE_CACHE_LIMIT) {
            // Удаляем половину кэша (простая стратегия — первые записи)
            self::$resolveCache = array_slice(
                self::$resolveCache,
                (self::RESOLVE_CACHE_LIMIT / 2),
                null,
                true
            );
        }
        self::$resolveCache[$cacheKey] = $resolution;
    }

    /**
     * Корректная проверка пустоты.
     */

    public static function isEmpty(mixed $value): bool
    {
        if ($value === null || $value === false || $value === '' || $value === 0 || $value === 0.0 || $value === '0') {
            return true;
        }

        if (is_array($value)) {
            return $value === [];
        }

        // Countable проверяем ДО Traversable — Countable может не реализовывать Traversable.
        if ($value instanceof Countable) {
            return count($value) === 0;
        }

        return false;

    }

    /**
     * @throws JsonException
     */
    public static function contains(mixed $haystack, mixed $needle): bool
    {
        if (is_string($haystack)) {
            return str_contains($haystack, self::stringify($needle));
        }

        if (is_array($haystack)) {
            return in_array($needle, $haystack, true);
        }

        if ($haystack instanceof Traversable) {
            foreach ($haystack as $item) {
                if ($item === $needle) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }

    /**
     * Безопасное приведение значения к строке.
     * @throws JsonException
     */
    private static function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if ($value instanceof SafeString) {
            return (string)$value;
        }

        if ($value instanceof Stringable) {
            return (string)$value;
        }

        if ($value === null) {
            return '';
        }

        if (is_scalar($value)) {
            return (string)$value;
        }

        if (is_array($value)) {
            $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

            return $json === false ? '' : $json;
        }

        return '';
    }

    public static function range(int|float|string $start, int|float|string $end): array
    {
        if (is_string($start) && is_string($end) && strlen($start) === 1 && strlen($end) === 1) {
            return range($start, $end);
        }

        return range((int)$start, (int)$end);
    }

    /**
     * Сбрасывает кэш резолвинга.
     * Вызывается между запросами в долгоживущих процессах.
     */
    public static function flushResolveCache(): void
    {
        self::$resolveCache = [];
    }

    public function addFilter(string $name, callable $callback): void
    {
        $this->filters[$name] = $callback;
    }

    public function addFunction(string $name, callable $callback): void
    {
        $this->functions[$name] = $callback;
    }

    public function hasFunction(string $name): bool
    {
        return isset($this->functions[$name]);
    }

    public function callFilter(string $name, mixed $value, array $args = []): mixed
    {
        if (!isset($this->filters[$name])) {
            throw Template::filterNotFound($name);
        }

        return ($this->filters[$name])($value, ...$args);
    }

    public function callFunction(string $name, array $args = []): mixed
    {
        if (!isset($this->functions[$name])) {
            throw Template::functionNotFound($name);
        }

        return ($this->functions[$name])(...$args);
    }

    public function registerDefaultFilters(): void
    {
        $this->filters['raw'] = static fn(mixed $value): SafeString => new SafeString(self::stringify($value));

        $this->filters['escape'] = static fn(mixed $value): SafeString => new SafeString(self::escape($value));
        $this->filters['e'] = $this->filters['escape'];

        $this->filters['upper'] = static fn(mixed $value): string => mb_strtoupper(self::stringify($value), 'UTF-8');
        $this->filters['lower'] = static fn(mixed $value): string => mb_strtolower(self::stringify($value), 'UTF-8');
        $this->filters['trim'] = static fn(mixed $value): string => trim(self::stringify($value));
        $this->filters['ltrim'] = static fn(mixed $value): string => ltrim(self::stringify($value));
        $this->filters['rtrim'] = static fn(mixed $value): string => rtrim(self::stringify($value));
        $this->filters['striptags'] = static fn(mixed $value): string => strip_tags(self::stringify($value));
        $this->filters['urlencode'] = static fn(mixed $value): string => urlencode(self::stringify($value));
        $this->filters['urldecode'] = static fn(mixed $value): string => urldecode(self::stringify($value));
        $this->filters['basename'] = static fn(mixed $value): string => basename(self::stringify($value));
        $this->filters['dirname'] = static fn(mixed $value): string => dirname(self::stringify($value));
        $this->filters['extension'] = static fn(mixed $value): string => pathinfo(self::stringify($value), PATHINFO_EXTENSION);
        $this->filters['nl2br'] = static fn(mixed $value): SafeString => new SafeString(
            nl2br(htmlspecialchars(
                self::stringify($value),
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            ))
        );
        $this->filters['json_encode'] = static fn(mixed $value): string => json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        $this->filters['default'] = static fn(mixed $value, mixed $default = ''): mixed => ($value === null || $value === '') ? $default : $value;

        $this->filters['replace'] = static fn(mixed $value, mixed $search, mixed $replace): string => str_replace(self::stringify($search), self::stringify($replace), self::stringify($value));

        $this->filters['length'] = static fn(mixed $value): int => is_string($value) ? mb_strlen(self::stringify($value), 'UTF-8') : self::countValue($value);

        $this->filters['size'] = $this->filters['length'];

        $this->filters['count'] = static fn(mixed $value): int => self::countValue($value);

        $this->filters['toArray'] = static fn(mixed $value): array => self::toArray($value);

        $this->filters['join'] = static function (mixed $value, string $glue = ', '): string {
            $array = self::toArray($value);

            return implode($glue, array_map(
                static fn(mixed $item): string => self::stringify($item),
                $array
            ));
        };

        $this->filters['split'] = static fn(mixed $value, string $delimiter = ','): array => is_string($value) ? explode($delimiter, self::stringify($value)) : self::toArray($value);

        $this->filters['merge'] = static fn(mixed $value, mixed $other): array => array_merge(self::toArray($value), self::toArray($other));

        $this->filters['keys'] = static fn(mixed $value): array => array_keys(self::toArray($value));
        $this->filters['values'] = static fn(mixed $value): array => array_values(self::toArray($value));

        $this->filters['sort'] = static function (mixed $value): array {
            $array = self::toArray($value);
            sort($array);

            return $array;
        };

        $this->filters['unique'] = static fn(mixed $value): array => array_values(array_unique(self::toArray($value)));

        $this->filters['filter'] = static fn(mixed $value): array => array_values(array_filter(self::toArray($value)));

        $this->filters['column'] = static fn(mixed $value, mixed $key): array => array_column(self::toArray($value), self::stringify($key));

        $this->filters['batch'] = static fn(mixed $value, int $size): array => array_chunk(self::toArray($value), max(1, $size));

        $this->filters['first'] = static function (mixed $value): mixed {
            if (is_string($value)) {
                return mb_substr(self::stringify($value), 0, 1, 'UTF-8');
            }
            $array = self::toArray($value);
            if ($array === []) {
                return null;
            }
            return $array[array_key_first($array)];
        };

        $this->filters['last'] = static function (mixed $value): mixed {
            if (is_string($value)) {
                $string = self::stringify($value);
                return $string === '' ? null : mb_substr($string, -1, 1, 'UTF-8');
            }
            $array = self::toArray($value);
            if ($array === []) {
                return null;
            }
            return $array[array_key_last($array)];
        };

        $this->filters['slice'] = static function (mixed $value, int $start, ?int $length = null): array|string {
            if (is_string($value)) {
                return mb_substr(self::stringify($value), $start, $length, 'UTF-8');
            }

            return array_slice(self::toArray($value), $start, $length);
        };

        $this->filters['reverse'] = static function (mixed $value): mixed {
            if (is_string($value)) {
                $chars = mb_str_split(self::stringify($value), 1, 'UTF-8');
                $chars = array_reverse($chars);

                return implode('', $chars);
            }

            if (is_array($value)) {
                return array_reverse($value);
            }

            if ($value instanceof Traversable) {
                return array_reverse(iterator_to_array($value));
            }

            return $value;
        };

        $this->filters['abs'] = static fn(mixed $value): float => abs((float)self::stringify($value));
        $this->filters['round'] = static fn(mixed $value, int $precision = 0): float => round((float)self::stringify($value), $precision);
        $this->filters['ceil'] = static fn(mixed $value): int => (int)ceil((float)self::stringify($value));
        $this->filters['floor'] = static fn(mixed $value): int => (int)floor((float)self::stringify($value));

        $this->filters['number_format'] = static function (
            mixed  $value,
            int    $decimals = 0,
            string $decimalPoint = '.',
            string $thousandsSeparator = ','
        ): string {
            return number_format(
                (float)self::stringify($value),
                $decimals,
                $decimalPoint,
                $thousandsSeparator
            );
        };

        $this->filters['date'] = function (mixed $value, string $format = 'Y-m-d'): string {
            if ($value instanceof DateTimeInterface) {
                return DateTimeImmutable::createFromInterface($value)
                    ->setTimezone($this->timezone)
                    ->format($format);
            }

            if (is_int($value)) {
                return new DateTimeImmutable('@' . $value)
                    ->setTimezone($this->timezone)
                    ->format($format);
            }

            $string = self::stringify($value);

            if ($string === '') {
                return '';
            }

            if (ctype_digit($string)) {
                return new DateTimeImmutable('@' . (int)$string)
                    ->setTimezone($this->timezone)
                    ->format($format);
            }

            $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $string, $this->timezone);

            if ($date === false) {
                $date = DateTimeImmutable::createFromFormat('Y-m-d', $string, $this->timezone);
            }

            if ($date === false) {
                $time = strtotime($string);

                if ($time !== false) {
                    $date = new DateTimeImmutable('@' . $time)->setTimezone($this->timezone);
                }
            }

            return $date instanceof DateTimeImmutable ? $date->format($format) : $string;
        };

        $this->filters['human_date'] = function (
            mixed  $value,
            string $empty = '—',
            string $format = 'd.m.Y'
        ): string {
            if ($value === null || self::stringify($value) === '') {
                return $empty;
            }

            return (string)($this->filters['date'])($value, $format);
        };
        $this->filters['nice_number'] = static function (mixed $value, int $decimals = 2): string {
            $number = (float)$value;

            $precision = $number === floor($number) ? 0 : $decimals;

            return number_format($number, $precision, ',', ' ');
        };
    }

    /**
     * Экранирует значение для безопасного HTML-вывода.
     *
     * SafeString возвращается как есть.
     */
    public static function escape(mixed $value): string
    {
        if ($value instanceof SafeString) {
            return (string)$value;
        }

        if ($value === null) {
            return '';
        }

        if (is_array($value)) {
            return '';
        }

        if (is_object($value)) {
            if ($value instanceof Stringable) {
                $value = (string)$value;
            } else {
                trigger_error(
                    'Object of class ' . get_class($value) . ' cannot be converted to string',
                    E_USER_WARNING
                );
                return '';
            }
        }

        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function countValue(mixed $value): int
    {
        if (is_array($value)) {
            return count($value);
        }

        if ($value instanceof Countable) {
            return count($value);
        }

        if ($value instanceof Traversable) {
            return iterator_count($value);
        }

        return 0;
    }

    /**
     * Приводит значение к массиву для циклов and фильтров.
     */
    public static function toArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if ($value instanceof Traversable) {
            return iterator_to_array($value);
        }

        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }

        if (is_object($value) && is_callable([$value, 'toArray'])) {
            $result = $value->toArray();
            return is_array($result) ? $result : [];
        }

        if (is_object($value) && is_callable([$value, 'all'])) {
            $result = $value->all();
            return is_array($result) ? $result : [];
        }

        return [];
    }
}