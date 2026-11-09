<?php

declare(strict_types=1);

namespace CodeX\View;

use Stringable;

/**
 * Обёртка для доверенного HTML-содержимого.
 *
 * Такие значения не экранируются повторно через Runtime::escape().
 *
 * @warning Фильтры, возвращающие SafeString (`raw`, `escape`, `nl2br`),
 *          должны идти последними в цепочке — иначе защита снимается
 *          (например, `x | raw | upper` вернёт plain-строку и escape()
 *          её снова экранирует).
 */
final readonly class SafeString implements Stringable
{
    public function __construct(
        private string $value
    ) {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}