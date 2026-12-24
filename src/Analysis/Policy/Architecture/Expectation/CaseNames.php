<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ClassOriginInterface;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;

/** Fills in the class names of one row and judges whether a policy can be asked about them. */
final readonly class CaseNames
{
    private const string CLASS_NAME = '/\A[A-Za-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*\z/';

    public function __construct(private ClassOriginInterface $origin) {}

    /** Classes of PHP and of packages are never analysed, whatever a case says about them. */
    public function areAnalysed(string $class): bool
    {
        return !PhpBuiltinClassRegistry::isBuiltin($class) && $this->origin->belongsToProject($class);
    }

    /** A package class with stated facts is still nobody's to analyse, unless the case has something leave it. */
    public function isExternal(string $class, bool $isSource): bool
    {
        return !$isSource && $this->origin->belongsToPackage($class);
    }

    /**
     * @param array<string, string> $row
     * @param array<string, array<string, list<string>>> $facts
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
            if (!isset($facts[$class]) && !$this->origin->belongsToProject($class)) {
                throw self::packageClass($class, $key, $entry->spot);
            }
        }

        return $classes;
    }

    private static function packageClass(string $class, string $key, EntrySpot $spot): ConfigurationRefusal
    {
        return $spot->refusal($key, \sprintf(
            '"%s" belongs to a package, and "check" reads no code of packages. Only the last class of an edge can be one. '
            . 'If it is a class of this project, say so: given: {\'%s\': {}}.',
            $class,
            $class,
        ));
    }

    /**
     * @param array<string, string> $row
     *
     * @return array<string, array<string, list<string>>> class => fact => types
     */
    public function facts(AuthoredExpectation $entry, array $row): array
    {
        $facts = [];
        foreach ($entry->given as $written => $stated) {
            $class = self::name($written, $row, 'given', $entry->spot);
            if (isset($facts[$class])) {
                throw $entry->spot->refusal('given', \sprintf('"%s" is stated twice.', $class));
            }
            $facts[$class] = array_map(static fn(array $types): array => array_map(
                static fn(string $type): string => self::filled($type, $row, 'given.' . $class, $entry->spot),
                $types,
            ), $stated);
        }

        return $facts;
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
