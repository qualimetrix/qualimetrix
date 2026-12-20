<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Sarif;

use Qualimetrix\Analysis\Finding\Contract\Finding;

use Qualimetrix\Analysis\Finding\Contract\Location;

use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\SourceText\SourceBytes;
use Qualimetrix\Core\Version;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\FormatterInterface;
use Qualimetrix\Reporting\Contract\Formatting\GroupBy;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\FindingPublication\PublishedFinding;
use Qualimetrix\Reporting\Formatter\Prose\RuleAbstentionNarrator;
use Qualimetrix\Reporting\Publication\FormattedReport;
use Qualimetrix\Reporting\Publication\PublicationKind;
use Qualimetrix\Reporting\Publication\PublishedUtf8;

/**
 * Formats report as SARIF (Static Analysis Results Interchange Format) JSON.
 *
 * SARIF 2.1.0 spec: https://docs.oasis-open.org/sarif/sarif/v2.1.0/sarif-v2.1.0.html
 * Supported by GitHub Security, VS Code SARIF Viewer, Azure DevOps, JetBrains IDEs.
 */
final class SarifFormatter implements FormatterInterface
{
    private const SCHEMA = 'https://raw.githubusercontent.com/oasis-tcs/sarif-spec/main/sarif-2.1/schema/sarif-schema-2.1.0.json';

    public function __construct(
        private readonly SarifRuleCollector $ruleCollector,
    ) {}

    public function format(Report $report, FormatterContext $context): FormattedReport
    {
        $rules = $this->ruleCollector->collectRules($report->findings);
        $repairs = 0;

        // Build ruleIndex map: code -> index in rules array
        $ruleIndexMap = [];
        foreach ($rules as $index => $rule) {
            $ruleIndexMap[$rule['id']] = $index;
        }

        $run = [
            'tool' => [
                'driver' => [
                    'name' => 'Qualimetrix',
                    'version' => Version::get(),
                    'informationUri' => ProductIdentity::docsUrl(),
                    // `properties` is SARIF's extension point: a bare key on
                    // `driver` would be refused by schema-strict consumers.
                    'properties' => [
                        'llmsTxt' => ProductIdentity::llmsTxtUrl(),
                    ],
                    'rules' => $rules,
                ],
            ],
            'results' => $this->formatResults($report->findings, $context, $ruleIndexMap, $repairs),
        ];

        $run = $this->withReportNotifications($run, $report);

        // Add originalUriBaseIds when basePath is provided
        if ($context->basePath !== '') {
            $run['originalUriBaseIds'] = [
                '%SRCROOT%' => [
                    'uri' => self::pathToFileUri($context->basePath, $repairs),
                ],
            ];
        }

        $sarif = [
            '$schema' => self::SCHEMA,
            'version' => '2.1.0',
            'runs' => [$run],
        ];

        $body = PublishedUtf8::encodeJson(
            $sarif,
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES,
            static function (array $sarif, int $count) use (&$repairs): array {
                $repairs = $count;
                $sarif['runs'][0] = self::withNotification(
                    $sarif['runs'][0],
                    'warning',
                    PublishedUtf8::describe($repairs),
                    'QMX-PUBLICATION-INVALID-UTF8',
                );

                return $sarif;
            },
            $repairs,
        );

        return new FormattedReport($body, $repairs);
    }

    /**
     * @param array<string, mixed> $run
     *
     * @return array<string, mixed>
     */
    private function withReportNotifications(array $run, Report $report): array
    {
        if ($report->coverage !== null) {
            $run['invocations'] = [[
                'executionSuccessful' => $report->coverage->executionComplete,
                'toolExecutionNotifications' => array_map(
                    static fn($failure): array => [
                        'level' => 'error',
                        'message' => ['text' => \sprintf('%s: %s', $failure->path, $failure->message)],
                        'descriptor' => ['id' => 'QMX-ANALYSIS-' . strtoupper($failure->kind)],
                    ],
                    $report->coverage->failures,
                ),
            ]];
            $movement = $report->coverage->incompleteMovementNote();
            if ($movement !== null) {
                $run = self::withNotification($run, 'error', $movement, 'QMX-MOVEMENT-INCOMPLETE', $report->coverage->movementFields());
            }
        }

        foreach ($this->populationNotifications($report->population) as $notification) {
            $run = self::withNotification($run, 'note', $notification['message']['text'], 'QMX-RULE-POPULATION-INCOMPLETE');
        }

        if ($report->inheritanceDepth->outcomes !== []) {
            $run = self::withNotification($run, 'note', implode('; ', $report->inheritanceDepth->lines()), 'QMX-INHERITANCE-DEPTH-INCOMPLETE', ['inheritanceDepthOutcomes' => $report->inheritanceDepth->outcomes]);
        }

        if ($report->selection->outOfScope !== null && $report->selection->outOfScope->total() > 0) {
            $run = self::withNotification($run, 'note', $report->selection->outOfScope->describe(), 'QMX-DRILL-DOWN-OUT-OF-SCOPE', ['identities' => $report->selection->outOfScope->published()['identities']]);
        }

        $projectScope = $report->projectScope?->describe();
        if ($projectScope !== null) {
            $run = self::withNotification($run, 'note', $projectScope, 'QMX-RUN-PROJECT-SCOPE');
        }

        return $run;
    }

    /** @return list<array{message: array{text: string}}> */
    private function populationNotifications(JudgedPopulation $population): array
    {
        return array_map(static fn($absence): array => ['message' => ['text' => \sprintf(
            'Selected judgement incomplete: %s (%s), %d unjudged %s; %s',
            $absence->channel->code,
            $absence->level->value,
            $absence->count,
            $absence->unit,
            $absence->reason,
        )]], RuleAbstentionNarrator::dataGaps($population));
    }

    public function needsMetrics(): bool
    {
        return true;
    }

    public function publicationKind(): PublicationKind
    {
        return PublicationKind::JsonDocument;
    }

    public function getName(): string
    {
        return 'sarif';
    }

    public function getDefaultGroupBy(): GroupBy
    {
        return GroupBy::None;
    }

    /**
     * Adds a tool notification about the document itself, opening the
     * invocation when coverage did not.
     *
     * @param array<string, mixed> $run
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>
     */
    private static function withNotification(array $run, string $level, string $text, string $descriptor, array $properties = []): array
    {
        $run['invocations'] ??= [['executionSuccessful' => true, 'toolExecutionNotifications' => []]];
        $run['invocations'][0]['toolExecutionNotifications'][] = [
            'level' => $level,
            'message' => ['text' => $text],
            'descriptor' => ['id' => $descriptor],
            ...($properties === [] ? [] : ['properties' => $properties]),
        ];

        return $run;
    }

    /**
     * Formats findings as SARIF results.
     *
     * @param list<Finding> $findings
     * @param array<string, int> $ruleIndexMap
     *
     * @return list<array<string, mixed>>
     */
    private function formatResults(array $findings, FormatterContext $context, array $ruleIndexMap, int &$repairs): array
    {
        return array_map(
            function (Finding $v) use ($context, $ruleIndexMap, &$repairs): array {
                // 'level' derives from Finding::severity, which a measured
                // breach already promoted to Error via reportedAsBreach()
                // (ADR 0017) — no extra mapping needed here for promotion to
                // propagate. The accepted level itself has no dedicated SARIF
                // field, so it rides along in the free-text message, same as
                // checkstyle/gitlab/github (ADR 0017).
                $result = [
                    'ruleId' => $v->code,
                    'ruleIndex' => $ruleIndexMap[$v->code] ?? 0,
                    'level' => $this->ruleCollector->mapLevel($v->severity),
                    'message' => ['text' => PublishedFinding::locatedMessage($v)],
                    'properties' => ['view' => $v->view()],
                    'partialFingerprints' => [
                        'primaryLocationLineHash' => $v->getFingerprint(),
                    ],
                ];

                if ($v->location->file === null) {
                    // Omit locations for project-level findings (valid per SARIF 2.1.0)
                } else {
                    $result['locations'] = [
                        [
                            'physicalLocation' => [
                                'artifactLocation' => $this->buildArtifactLocation(
                                    $context->relativizePath($v->location->file),
                                    $context->basePath !== '',
                                    $repairs,
                                ),
                                'region' => [
                                    'startLine' => $v->location->line ?? 1,
                                    'startColumn' => 1,
                                ],
                            ],
                        ],
                    ];
                }

                if ($v->relatedLocations !== []) {
                    $result['relatedLocations'] = array_values(array_map(
                        // Not an arrow function: it would capture the repair count by value and lose this location's repairs.
                        function (int $index, Location $loc) use ($context, &$repairs): array {
                            return $this->buildRelatedLocation($index, $loc, $context, $repairs);
                        },
                        array_keys($v->relatedLocations),
                        $v->relatedLocations,
                    ));
                }

                return $result;
            },
            $findings,
        );
    }

    /**
     * A related location without a file keeps its id and message and carries
     * no physical location: `"uri": ""` would point at the base itself.
     *
     * @return array<string, mixed>
     */
    private function buildRelatedLocation(int $index, Location $loc, FormatterContext $context, int &$repairs): array
    {
        if ($loc->file === null) {
            return ['id' => $index, 'message' => ['text' => 'Related location']];
        }

        return [
            'id' => $index,
            'physicalLocation' => [
                'artifactLocation' => $this->buildArtifactLocation(
                    $context->relativizePath($loc->file),
                    $context->basePath !== '',
                    $repairs,
                ),
                'region' => [
                    'startLine' => $loc->line ?? 1,
                    'startColumn' => 1,
                ],
            ],
            'message' => ['text' => 'Related location'],
        ];
    }

    /**
     * Builds a SARIF artifactLocation entry.
     *
     * When a base path is configured, adds the uriBaseId reference so SARIF
     * consumers can resolve paths relative to the repository root.
     *
     * @return array<string, string>
     */
    private function buildArtifactLocation(string $relativePath, bool $hasBasePath, int &$repairs): array
    {
        // A URI reference, encoded segment by segment like the base it is
        // resolved against: a raw `#` would end it, a raw `%` would be read as
        // an escape.
        $location = ['uri' => self::encodeSegments($relativePath, $repairs)];

        if ($hasBasePath) {
            $location['uriBaseId'] = '%SRCROOT%';
        }

        return $location;
    }

    /**
     * Percent-encodes raw path bytes while counting invalid input before the
     * URI representation hides it from the document encoder.
     */
    private static function encodeSegments(string $path, int &$repairs): string
    {
        if (!SourceBytes::isUtf8($path)) {
            ++$repairs;
        }

        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * Converts an absolute filesystem path to a file:/// URI (RFC 8089).
     *
     * Path separator handling is POSIX-only per ADR 0015; Windows paths must
     * already be POSIX-normalized at the boundary that produced $context->basePath.
     */
    private static function pathToFileUri(string $path, int &$repairs): string
    {
        // Ensure trailing slash
        $path = rtrim($path, '/') . '/';

        // Percent-encode path segments per RFC 3986 (handles spaces, #, % etc.)
        $encoded = self::encodeSegments($path, $repairs);

        // Restore Windows drive letter colon (e.g., don't encode C:)
        if (preg_match('/^([A-Za-z])%3A/', $encoded, $m) === 1) {
            $encoded = $m[1] . ':' . substr($encoded, \strlen($m[0]));
        }

        // RFC 8089: file:///path on Unix, file:///C:/path on Windows
        // Unix paths start with '/', so 'file://' + '/path' = 'file:///path' (correct)
        // Windows paths start with 'C:/', so 'file:///' + 'C:/path' = 'file:///C:/path' (correct)
        return 'file://' . ($path[0] === '/' ? '' : '/') . $encoded;
    }
}
