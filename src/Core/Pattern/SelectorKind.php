<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Pattern;

/**
 * The three explicit ways a selector can address an open string universe.
 */
enum SelectorKind: string
{
    case Exact = 'exact';
    case Subtree = 'subtree';
    case Regex = 'regex';

    /** How a configuration author writes one selector, for a refusal of another form. */
    public static function writtenForms(): string
    {
        $forms = array_map(static fn(self $kind): string => \sprintf('{%s: value}', $kind->value), self::cases());
        $last = array_pop($forms);

        return \sprintf('A selector names its kind: %s, or %s.', implode(', ', $forms), $last);
    }
}
