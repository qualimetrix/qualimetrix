<?php

declare(strict_types=1);

namespace QmxFindingGate;

use stdClass;

/** Both publications must independently describe the same scoped-layers fixture before any exact delta. */
final class ScopedAssignment
{
    public static function verify(string $stdout, string $command, string $subject, string $cache, int $started, int $finished): void
    {
        $document = json_decode($stdout);
        if (!$document instanceof stdClass || !($document->meta ?? null) instanceof stdClass
            || !\is_string($document->meta->timestamp ?? null)) {
            throw new GateError('Missing scoped assignment JSON metadata.');
        }
        $rendered = strtotime($document->meta->timestamp);
        if ($rendered === false || $rendered < $started || $rendered > $finished
            || gmdate('c', $rendered) !== $document->meta->timestamp) {
            throw new GateError('Invalid scoped assignment publication timestamp.');
        }
        unset($document->meta);
        if ($command === 'debug:layer-assignment') {
            $expected = self::legacy($subject);
        } else {
            $id = $document->id ?? null;
            if (!\is_string($id) || !\is_int($document->ageSeconds ?? null)
                || !ColdSnapshot::published($cache, $id, $started, $rendered, $document->ageSeconds)) {
                throw new GateError('Scoped assignment must identify the newly published cold snapshot.');
            }
            unset($document->id, $document->ageSeconds);
            $expected = self::current($subject);
            $expected['reason'] = 'missing';
        }

        $actual = (array) $document;
        ksort($actual);
        ksort($expected);
        if (json_encode($actual) !== json_encode($expected)) {
            throw new GateError('Unexpected scoped assignment evidence from ' . $command . ': ' . $stdout);
        }
    }

    /** @return array<string,mixed> */
    private static function legacy(string $subject): array
    {
        return [
            'fqn' => $subject,
            'policyDisabled' => false,
            'edgeEndOnly' => false,
            'views' => [[
                'view' => 'default',
                'assigned' => ['layer' => 'service-broad', 'criteria' => ['pattern "' . $subject . '*"']],
                'contendingMatches' => [],
                'shadowed' => [['layer' => 'service-shadow', 'criteria' => ['pattern "' . $subject . '"'], 'reported' => true]],
                'shadowedBy' => 'service-broad',
                'undecided' => [],
                'contenders' => [],
                'chainStopsAt' => [],
                'hasLayers' => true,
            ]],
        ];
    }

    /** @return array<string,mixed> */
    private static function current(string $subject): array
    {
        $empty = ['items' => [], 'omitted' => 0];
        $row = [
            'fqn' => $subject,
            'view' => 'default',
            'edgeEndOnly' => false,
            'hasLayers' => true,
            'provisional' => false,
            'assigned' => [
                'layer' => 'service-broad',
                'position' => 0,
                'criteria' => ['items' => [['kind' => 'pattern', 'value' => $subject . '*']], 'omitted' => 0],
            ],
            'firstEstablished' => 'service-broad',
            'contendingMatches' => $empty,
            'shadowed' => ['items' => [[
                'layer' => 'service-shadow',
                'position' => 1,
                'criteria' => ['items' => [['kind' => 'pattern', 'value' => $subject]], 'omitted' => 0],
                'exemption' => null,
            ]], 'omitted' => 0],
            'shadowedBy' => 'service-broad',
            'undecided' => $empty,
            'contenders' => $empty,
            'chainStopsAt' => $empty,
            'unansweredExcludes' => $empty,
            'excluded' => $empty,
        ];

        return [
            'status' => 'refreshed',
            'clockRegression' => false,
            'complete' => true,
            'hasViews' => true,
            'assignments' => ['items' => [$row], 'omitted' => 0],
        ];
    }
}
