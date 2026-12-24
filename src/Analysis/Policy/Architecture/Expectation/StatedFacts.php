<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Closure;

/** What `given` says about one class: its kind and everything its header names. */
final readonly class StatedFacts
{
    private const array TYPES = ['implements', 'extends', 'attributes', 'member_attributes'];

    /** @param array<string, list<string>> $types fact => types, only the facts with types */
    private function __construct(public bool $isInterface, public array $types) {}

    /** @return array<string, self> class => facts */
    public static function read(mixed $written, EntrySpot $spot): array
    {
        if (!\is_array($written) || $written === [] || array_is_list($written)) {
            throw $spot->refusal('given', "write a map of classes to their facts, as in {'App\\A': {implements: 'App\\B'}}; {} states that a class has none.");
        }
        $given = [];
        foreach ($written as $class => $facts) {
            // PHP turns a numeric key into a number, and no class has such a name.
            if (!\is_string($class)) {
                throw $spot->refusal('given', \sprintf('"%s" is not a class name.', $class));
            }
            $given[$class] = self::ofClass($facts, 'given.' . $class, $spot);
        }

        return $given;
    }

    /** @param Closure(string): string $change */
    public function map(Closure $change): self
    {
        return new self($this->isInterface, array_map(static fn(array $types): array => array_map($change, $types), $this->types));
    }

    /** @return list<string> */
    public function of(string $fact): array
    {
        return $this->types[$fact] ?? [];
    }

    /** @return list<array{string, bool}> every parent and interface, and whether an interface fits its place */
    public function above(): array
    {
        return [
            ...array_map(fn(string $type): array => [$type, $this->isInterface], $this->of('extends')),
            ...array_map(static fn(string $type): array => [$type, true], $this->of('implements')),
        ];
    }

    /** What no declaration of PHP could say. */
    public function problem(): ?string
    {
        return match (true) {
            $this->isInterface && $this->of('implements') !== [] => 'an interface implements nothing; write "extends".',
            !$this->isInterface && \count($this->of('extends')) > 1 => 'a class has one parent. If it is an interface, add interface: true.',
            default => null,
        };
    }

    public function problemInPackage(): ?string
    {
        return $this->isInterface || $this->above() !== []
            ? 'an installed package declares its kind, parents and interfaces, and they are read there. Only "attributes" and "member_attributes" can be stated, or {} for none.'
            : null;
    }

    private static function ofClass(mixed $written, string $key, EntrySpot $spot): self
    {
        if (!\is_array($written) || $written !== [] && array_is_list($written)) {
            throw $spot->refusal($key, 'write a map of facts, or {} when the class has none.');
        }
        $isInterface = \array_key_exists('interface', $written);
        if ($isInterface && $written['interface'] !== true) {
            throw $spot->refusal($key . '.interface', 'write true, or leave it out for a class.');
        }
        unset($written['interface']);
        $facts = [];
        foreach ($written as $fact => $types) {
            if (!\in_array($fact, self::TYPES, true)) {
                throw $spot->refusal($key, \sprintf('unknown fact "%s". Accepted: %s, interface.', $fact, implode(', ', self::TYPES)));
            }
            $facts[$fact] = self::types($types, $fact, $key . '.' . $fact, $spot);
        }

        return new self($isInterface, $facts);
    }

    /**
     * PHP reads two spellings as one class, and the facts of one would silently replace those of the other.
     *
     * @param list<string> $names
     */
    public static function judgeSpelling(array $names, EntrySpot $spot): void
    {
        $spellings = [];
        foreach ($names as $name) {
            $known = $spellings[strtolower($name)] ??= $name;
            if ($known !== $name) {
                throw $spot->refusal(null, \sprintf('"%s" and "%s" are one class. Write it one way.', $known, $name));
            }
        }
    }

    /** @return list<string> */
    private static function types(mixed $written, string $fact, string $key, EntrySpot $spot): array
    {
        if ($written === null || $written === []) {
            throw $spot->refusal($key, \sprintf('names no type. Leave "%s" out, or write {} for a class without any facts.', $fact));
        }

        return array_map(static fn(mixed $type): string => $spot->text($type, $key), array_values((array) $written));
    }

    /**
     * @param array<string, self> $given
     *
     * @return list<string>
     */
    public static function texts(array $given): array
    {
        return array_merge(array_keys($given), ...array_map(
            static fn(self $facts): array => array_merge(...array_values($facts->types)),
            array_values($given),
        ));
    }
}
