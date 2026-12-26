<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use Closure;
use LogicException;

/**
 * One signed line per removed or added fact. Every column that tells two facts apart stays on
 * the line, otherwise a change would read as the same line removed and added.
 */
final class DiffText
{
    private const array CONTEXT = ['before' => true, 'after' => true, 'scopeChanged' => true, 'configurationChanged' => true];

    /**
     * @param array<string,mixed> $answer
     *
     * @return iterable<string>
     */
    public static function answer(array $answer): iterable
    {
        yield 'Before: ' . self::side($answer['before']);
        yield 'After: ' . self::side($answer['after']);
        // The scope key contains the configuration fingerprint, and the fingerprint covers where a value is
        // written: neither flag proves more than its line says.
        if ($answer['configurationChanged'] === true) {
            yield 'Configuration changed: recorded values or the places that write them differ, so the scope may differ too.';
        } elseif ($answer['scopeChanged'] === true) {
            yield 'Scope changed: the analysed paths, exclusions or suppressions differ.';
        }
        $unchanged = true;
        $sections = self::sections();
        foreach (array_diff_key($answer, self::CONTEXT) as $section => $changes) {
            [$label, $fact] = $sections[$section] ?? throw new LogicException("The comparison section $section has no text form.");
            foreach (self::changes($changes, $label, $fact) as $line) {
                $unchanged = false;
                yield $line;
            }
        }
        if ($unchanged) {
            yield 'No changes in recorded facts.';
        }
    }

    /** @param array<string,mixed> $side */
    private static function side(array $side): string
    {
        $line = $side['id'] . '  ' . ($side['clockRegression'] === true ? 'clock regression' : $side['ageSeconds'] . 's ago')
            . '  analyzed files ' . $side['analyzedFiles'];
        foreach (['generatedExcludedFiles' => 'generated files skipped', 'excluded' => 'excluded paths', 'failures' => 'failures'] as $field => $label) {
            $line .= $side[$field] === 0 ? '' : "  $label {$side[$field]}";
        }

        return $line . ($side['complete'] === true ? '' : '  incomplete');
    }

    /** @return array<string, array{string, Closure(array<string,mixed>): string}> */
    private static function sections(): array
    {
        return [
            'dependencies' => ['dependencies', self::dependency(...)],
            'declarations' => ['declarations', self::declaration(...)],
            'nodes' => ['nodes', static fn(array $row): string => 'node ' . PlainText::name($row['name']) . '  ' . $row['status']],
            'coverage' => ['files', static fn(array $row): string => 'file ' . PlainText::name($row['file']) . '  ' . $row['status']
                . ($row['failure'] === null ? '' : '  ' . PlainText::name($row['failure']))],
            'policy' => ['policy fields', static fn(array $row): string => 'policy ' . self::field($row)],
            'expansion' => ['expansion fields', static fn(array $row): string => 'expansion ' . self::field($row)],
            'membership' => ['assignments', static fn(array $row): string => 'assignment ' . self::member($row)
                . ($row['contender'] === null ? '' : '  possible owner ' . PlainText::name($row['contender']))],
            'exposes' => ['exposed classes', static fn(array $row): string => 'exposed ' . self::member($row)],
            'entryCriteria' => ['entry criteria', static fn(array $row): string => "entry criterion [{$row['position']}]  " . self::assigned($row)],
            'entryOutcomes' => ['entry outcomes', static fn(array $row): string => 'entry outcome ' . PlainText::name($row['name']) . '  ' . $row['outcomes']],
            'maxReachWork' => ['reach limits', static fn(array $row): string => 'max reach work ' . $row['value']],
        ];
    }

    /**
     * @param array<string,mixed> $changes
     * @param Closure(array<string,mixed>): string $fact
     *
     * @return iterable<string>
     */
    private static function changes(array $changes, string $label, Closure $fact): iterable
    {
        foreach (['removed' => '- ', 'added' => '+ '] as $side => $sign) {
            foreach ($changes[$side] as $row) {
                yield $sign . $fact($row);
            }
            yield from PlainText::truncated("$side $label", \count($changes[$side]), $changes['omitted'][$side]);
        }
    }

    /** @param array<string,mixed> $row */
    private static function dependency(array $row): string
    {
        return LinkText::endpoints(['from' => $row['source'], 'to' => $row['target']])
            . '  ' . PlainText::name($row['file']) . ($row['line'] === null ? '' : ':' . $row['line']) . ' ' . $row['kind']
            // Only a type position has a shape, so its kind already says that an unnamed one is single.
            . (\in_array($row['shape'], [null, 'single'], true) ? '' : '  shape ' . $row['shape'])
            . ($row['attributeSite'] === null ? '' : '  attribute on ' . $row['attributeSite'])
            . ($row['nestedAnonymous'] === true ? '  in anonymous class' : '')
            . ($row['interfaceExtends'] === true ? '  between interfaces' : '')
            . self::ordinal($row);
    }

    /** @param array<string,mixed> $row */
    private static function declaration(array $row): string
    {
        return $row['kind'] . ' ' . PlainText::name($row['name']) . '  ' . PlainText::name($row['file']) . ':' . $row['line']
            . ($row['declaresToString'] === true ? '  declares __toString' : '')
            . ($row['aliasesTraitMethodAsToString'] === true ? '  aliases __toString' : '')
            . self::ordinal($row);
    }

    /**
     * Declarations sharing a name in one file are told apart by position.
     *
     * @param array<string,mixed> $row
     */
    private static function ordinal(array $row): string
    {
        return $row['ordinal'] === 0 ? '' : '  declaration #' . $row['ordinal'];
    }

    /** @param array<string,mixed> $row */
    private static function member(array $row): string
    {
        return PlainText::name($row['view']) . '  ' . PlainText::name($row['name']) . '  ' . PlainText::layer($row['layer'])
            . ($row['edgeEndOnly'] === true ? '  edge end only' : '')
            . LinkText::notes($row);
    }

    /** @param array<string,mixed> $row */
    private static function field(array $row): string
    {
        return PlainText::name($row['view']) . '  ' . ($row['layer'] === null ? '' : 'layer ' . PlainText::name($row['layer']) . '  ') . self::assigned($row);
    }

    /** @param array<string,mixed> $row */
    private static function assigned(array $row): string
    {
        $value = $row['value'];

        return PlainText::name($row['field']) . ' = ' . match (true) {
            !\is_string($value) => json_encode($value, \JSON_THROW_ON_ERROR),
            // Quotes keep a written "true" or "0" apart from the boolean and the count.
            \in_array($value, ['true', 'false', 'null'], true) || ctype_digit($value) => '"' . $value . '"',
            default => PlainText::name($value),
        };
    }
}
