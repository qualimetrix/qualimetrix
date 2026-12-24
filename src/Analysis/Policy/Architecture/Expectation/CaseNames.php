<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;

/** Fills in the class names of one row and judges whether a policy can be asked about them. */
final readonly class CaseNames
{
    private const string CLASS_NAME = '/\A[A-Za-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*\z/';

    public function __construct(private PackageTypes $packages) {}

    /** Every other class is one of the project, whoever claims its name. */
    public function areAnalysed(string $class): bool
    {
        return !PhpBuiltinClassRegistry::isBuiltin($class) && !$this->packages->own($class);
    }

    /**
     * @param array<string, string> $row
     * @param array<string, StatedFacts> $facts
     *
     * @return non-empty-list<string>
     */
    public function classes(AuthoredExpectation $entry, array $row, array $facts): array
    {
        $key = \count($entry->classes) === 1 ? 'class' : 'edge';
        $classes = array_map(static fn(string $written): string => self::name($written, $row, $key, $entry->spot), $entry->classes);
        // Only an edge can end outside the project: nothing is known to leave a package.
        foreach ($key === 'class' ? $classes : \array_slice($classes, 0, -1) as $index => $class) {
            if (isset($classes[$index + 1]) && strcasecmp($class, $classes[$index + 1]) === 0) {
                throw $entry->spot->refusal($key, \sprintf('"%s" would depend on itself.', $classes[$index + 1]));
            }
            if ($this->packages->own($class)) {
                throw $entry->spot->refusal($key, \sprintf('"%s" belongs to a package, and "check" reads no code of packages. Only the last class of an edge can be one.', $class));
            }
        }
        StatedFacts::judgeSpelling([...$classes, ...StatedFacts::texts($facts)], $entry->spot);

        return $classes;
    }

    /**
     * @param array<string, string> $row
     *
     * @return array<string, StatedFacts>
     */
    public function facts(AuthoredExpectation $entry, array $row): array
    {
        $facts = [];
        foreach ($entry->given as $written => $stated) {
            $class = self::name($written, $row, 'given', $entry->spot);
            if (isset($facts[$class])) {
                throw $entry->spot->refusal('given', \sprintf('"%s" is stated twice.', $class));
            }
            $facts[$class] = $stated->map(static fn(string $type): string => self::filled($type, $row, 'given.' . $class, $entry->spot));
        }
        foreach ($facts as $class => $stated) {
            $problem = $this->packages->own($class)
                ? 'the facts of this class come from its package, as in "check". State only classes of the project.'
                : $stated->problem() ?? $this->mismatch($stated, $facts);
            if ($problem !== null) {
                throw $entry->spot->refusal('given.' . $class, $problem);
            }
        }

        return $facts;
    }

    /**
     * Compares stated links with the kinds that are known; a kind nobody knows proves nothing.
     *
     * @param array<string, StatedFacts> $facts
     */
    private function mismatch(StatedFacts $stated, array $facts): ?string
    {
        foreach ($stated->above() as [$type, $fits]) {
            $isInterface = $this->packages->isInterface($type) ?? ($facts[$type] ?? null)?->isInterface;
            if ($isInterface !== null && $isInterface !== $fits) {
                return $isInterface
                    ? \sprintf('%s is an interface: add interface: true, or write "implements".', $type)
                    : \sprintf('%s is a class. If it is an interface of this project, add interface: true to it.', $type);
            }
        }

        return null;
    }

    /** @param array<string, string> $row */
    private static function name(string $written, array $row, string $key, EntrySpot $spot): string
    {
        $name = self::filled($written, $row, $key, $spot);

        return !PhpBuiltinClassRegistry::isBuiltin($name)
            ? $name
            : throw $spot->refusal($key, \sprintf('"%s" is declared by PHP itself, and the layer policy never judges it.', $name));
    }

    /** @param array<string, string> $row */
    private static function filled(string $written, array $row, string $key, EntrySpot $spot): string
    {
        $name = ltrim(Placeholders::fill($written, $row), '\\');

        return preg_match(self::CLASS_NAME, $name) === 1 ? $name : throw $spot->refusal($key, \sprintf('"%s" is not a class name.', $name));
    }
}
