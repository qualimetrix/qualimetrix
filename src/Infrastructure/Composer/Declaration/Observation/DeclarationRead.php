<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration\Observation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Infrastructure\Composer\Observation\InstallBudget;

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
        public bool $graph = false,
    ) {
        $this->length = $bytes === false ? null : \strlen($bytes);
        $this->digest = $bytes === false ? null : hash('sha256', $bytes);
    }

    public function fits(InstallBudget $budget): bool
    {
        $answer = $this->answer;
        $bytes = \strlen($this->request) + \strlen((string) $this->path) + \strlen((string) $this->digest)
            + \strlen((string) $answer->declaredSpelling) + \strlen((string) $answer->parent) + \strlen((string) $answer->unreadable);
        if (!$budget->reserve(1 + \count($answer->interfaces) + \count($answer->traits), $bytes)) {
            return false;
        }
        foreach ([$answer->interfaces, $answer->traits] as $relations) {
            foreach ($relations as $name) {
                if (!$budget->reserve(0, \strlen($name))) {
                    return false;
                }
            }
        }

        return true;
    }

    public function agreesWith(self $other): bool
    {
        return $this->path === $other->path
            && $this->digest === $other->digest
            && $this->length === $other->length
            && (array) $this->answer === (array) $other->answer;
    }

    /** @param list<array{string, ?string}> $questions */
    public function answers(array $questions, int $index): bool
    {
        return ($questions[$index] ?? null) === [$this->request, $this->answer->declaredSpelling];
    }
}
