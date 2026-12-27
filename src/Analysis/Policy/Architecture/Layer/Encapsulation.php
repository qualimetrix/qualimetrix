<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

enum Encapsulation: string
{
    case Default = 'default';
    case Signature = 'signature';
    case Strict = 'strict';

    public function isActive(): bool
    {
        return $this !== self::Default;
    }

    public function checksSignaturesOnly(): bool
    {
        return $this === self::Signature;
    }

    /** @param list<string>|null $patterns */
    public function validateExposure(?array $patterns): void
    {
        if ($this !== self::Default && ($patterns === null || $patterns === [])) {
            throw new InvalidLayerDefinitionException(\sprintf(
                'encapsulation "%s" requires a non-empty exposes list.',
                $this->value,
            ));
        }
    }
}
