<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use UnexpectedValueException;

/** Only earlier concrete layers can take a template's witnesses. */
final class BindingRecords
{
    /** @var array<string,int> */
    private array $positions = [];
    /** @var array<string,int> */
    private array $starts = [];
    /** @var array<string,int> */
    private array $instances = [];
    /** @var array<string,string> */
    private array $templates = [];

    public function __construct(private readonly AssignmentInput $input) {}

    public function template(string $name, int $count): void
    {
        $this->input->work->growing(\count($this->starts));
        $this->starts[$name] = \count($this->positions);
        $this->input->work->growing(\count($this->instances));
        $this->instances[$name] = $count;
    }

    public function layer(string $name, ?string $template = null): void
    {
        AssignmentInput::fresh($this->positions, $name);
        $this->input->work->growing(\count($this->positions));
        $this->positions[$name] = \count($this->positions);
        if ($template !== null) {
            $this->input->work->growing(\count($this->templates));
            $this->templates[$name] = $template;
        }
    }

    public function hasInstances(): bool
    {
        return $this->templates !== [];
    }

    /** @return list<string> */
    public function emptyTemplates(): array
    {
        $this->input->work->checkMemory(32 * \count($this->instances));

        return array_keys($this->instances, 0, true);
    }

    private function start(string $template): int
    {
        return $this->starts[$template] ?? throw new UnexpectedValueException('Unknown template.');
    }

    /** @return list<array{name:string,template:string,takenBy:list<string>}> */
    public function read(int $declarations): array
    {
        $input = $this->input;
        $count = $input->number($input->read('absorbed', 1)[1]);
        $input->work->checkMemory(112 * \count($this->starts));
        $bindings = $seen = [];
        $previous = null;
        $order = array_flip(array_keys($this->starts));
        for ($i = 0; $i < $count; ++$i) {
            [, $template, $name, $size] = $input->read('binding', 3);
            $template = $input->text($template);
            $name = $input->text($name);
            $start = $this->start($template);
            if ($previous !== $template) {
                AssignmentInput::same($previous === null || $order[$previous] < $order[$template], true);
                $previous = $template;
                $seen = [];
            }
            AssignmentInput::fresh($seen, $name);
            AssignmentInput::same(\count($seen) + $this->instances[$template] < $declarations, true);
            AssignmentInput::same(($this->templates[$name] ?? null) === $template, false);
            $input->work->growing(\count($seen));
            $seen[$name] = true;
            $takenBy = $this->owners($start, $input->positive($size));
            $input->work->appending($i);
            $bindings[] = compact('name', 'template', 'takenBy');
        }

        return $bindings;
    }

    /** @return list<string> */
    private function owners(int $start, int $size): array
    {
        AssignmentInput::same($size <= $start, true);
        $owners = $this->input->strings($size);
        $this->input->work->checkMemory(112 * $size);
        AssignmentInput::same(array_unique($owners), $owners);
        foreach ($owners as $owner) {
            AssignmentInput::same(($this->positions[$owner] ?? $start) < $start, true);
        }

        return $owners;
    }
}
