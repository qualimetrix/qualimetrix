<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Graph;

use InvalidArgumentException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Snapshot\Query\Views\ViewQuery;

/** @phpstan-type Membership array{groups:list<string>,uncertain:bool,provisional:bool} */
final class Grouping
{
    /** @var array<string,Membership>|null */
    private ?array $memberships = null;
    private bool $uncertain = false;
    private bool $provisional = false;

    private function __construct(
        private readonly AssignmentEvidence $facts,
        private readonly ?string $view,
        private readonly int $depth,
    ) {}

    public static function resolve(AssignmentEvidence $facts, QuestionNames $names, string $selector): self
    {
        if (str_starts_with($selector, 'view:')) {
            return new self($facts, $names->view($facts, substr($selector, 5)), 0);
        }
        if (preg_match('/\Anamespace:([1-9][0-9]*)\z/', $selector, $parts) === 1) {
            return new self($facts, null, (int) $parts[1]);
        }

        throw new InvalidArgumentException('Expected view:<name> or namespace:<depth>.');
    }

    /** @return list<string> */
    public function names(): array
    {
        if ($this->view !== null) {
            // Declared layers remain valid filters even when no class currently belongs to them.
            return $this->facts->metadata($this->view)['layers'];
        }
        $names = [];
        foreach ($this->facts->observedNames() as $class) {
            $name = $this->prefix($class);
            $names[$name] = $name;
        }

        return array_values($names);
    }

    /** @return Membership */
    public function membership(string $class): array
    {
        if ($this->view === null) {
            return ['groups' => [$this->prefix($class)], 'uncertain' => false, 'provisional' => false];
        }
        $this->memberships ??= iterator_to_array((new ViewQuery())->groupings($this->facts, $this->view));

        return $this->memberships[$class] ?? throw new InvalidArgumentException('Missing endpoint assignment.');
    }

    /** @return list<string> */
    public function reached(string $class): array
    {
        $membership = $this->membership($class);
        $this->uncertain = $this->uncertain || $membership['uncertain'];
        $this->provisional = $this->provisional || $membership['provisional'];

        return $membership['groups'];
    }

    /** @return array{uncertain:bool,provisional:bool} */
    public function coverage(): array
    {
        return ['uncertain' => $this->uncertain, 'provisional' => $this->provisional];
    }

    private function prefix(string $class): string
    {
        $end = strrpos($class, '\\');
        if ($end === false) {
            return '(global)';
        }
        $offset = 0;
        for ($i = 0; $i < $this->depth; ++$i) {
            $separator = strpos($class, '\\', $offset);
            if ($separator === false || $separator === $end) {
                return substr($class, 0, $end);
            }
            $offset = $separator + 1;
        }

        return substr($class, 0, $offset - 1);
    }
}
