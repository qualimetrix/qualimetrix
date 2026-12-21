<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration\Observation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;

/** Private evidence of the bytes returned, without any guarantee of a complete regular file. */
final readonly class DeclarationRead
{
    public ?int $length;
    public ?string $digest;

    public function __construct(
        public string $request,
        public ExternalSupertypes $answer,
        public ?string $path = null,
        string|false $bytes = false,
    ) {
        $this->length = $bytes === false ? null : \strlen($bytes);
        $this->digest = $bytes === false ? null : hash('sha256', $bytes);
    }

    public function agreesWith(self $other): bool
    {
        return $this->path === $other->path
            && $this->digest === $other->digest
            && $this->length === $other->length
            && (array) $this->answer === (array) $other->answer;
    }
}
