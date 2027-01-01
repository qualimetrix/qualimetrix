<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Population\ContextGuard;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationGate;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * One budget across all views in this execution of the declaration rule.
 *
 * @phpstan-type ExceptionSite array{view:string, root:string, file:string, option:string, reason:string, source:string}
 */
final class StaleRootException
{
    private const string PRODUCER = ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME;
    private const string CODE = ArchitectureChannels::STALE_ROOT_EXCEPTION;
    private const string UNIT = 'configured-root-exception';

    private bool $stopped = false;

    public function __construct(
        private readonly ChannelDeclaration $declaration,
        private int $remaining = 10_000,
        private int $bytes = 8_388_608,
    ) {}

    public static function declaration(): ChannelDeclaration
    {
        $channel = new FindingChannel(self::CODE);
        return ChannelDeclaration::occurrence(SymbolLevel::Project)
            ->describedAs('Reports required root exceptions for files that are absent or already analysed.')
            ->withGates(
                new PopulationGate('exception-roster', $channel, SymbolLevel::Project, self::UNIT, new ContextGuard('preparedEvidenceAvailable'), 'The exception roster could not be enumerated within the reporting budget.', 'invocation'),
                new PopulationGate('exception-status', $channel, SymbolLevel::Project, self::UNIT, new ContextGuard('rootExceptionObserved'), 'The project run could not establish the status of this file.'),
            );
    }

    public function requested(AnalysisContext $context): bool
    {
        return !$this->stopped && $context->requiresEvidence(self::PRODUCER, new FindingChannel(self::CODE), SymbolLevel::Project);
    }

    /**
     * @param iterable<ExceptionSite> $exceptions
     *
     * @return list<Finding>
     */
    public function findings(AnalysisContext $context, iterable $exceptions, ?RequiredRootEvidence $evidence): array
    {
        $channel = new FindingChannel(self::CODE);
        $findings = [];
        foreach ($exceptions as $site) {
            if (!$this->reserve($site)) {
                $this->stopped = true;
                $context->admit(self::PRODUCER, $channel, SymbolLevel::Project, PopulationIdentity::invocation(self::PRODUCER), $this->declaration, [GateInput::context('preparedEvidenceAvailable', false)]);
                break;
            }

            $file = $site['file'];
            $key = OccurrenceKey::semantic('stale-root-exception', ['view' => $site['view'], 'root' => $site['root'], 'file' => $file]);
            $identity = PopulationIdentity::rootException($file, $site['option'], $key->value);
            $admitted = $context->admit(self::PRODUCER, $channel, SymbolLevel::Project, $identity, $this->declaration, [
                GateInput::context('preparedEvidenceAvailable', true),
                GateInput::context('rootExceptionObserved', self::observed($context, $evidence, $file)),
            ]);
            $status = $evidence->files[$file] ?? null;
            if ($admitted && ($status === null || $status === 'analyzed')) {
                $findings[] = self::warning($key, $site, $status === null ? 'absent' : 'already analysed');
            }
        }

        return $findings;
    }

    private static function observed(AnalysisContext $context, ?RequiredRootEvidence $evidence, string $file): bool
    {
        if (!$context->collectionComplete || $context->projectScope->projectSourcesChanged()
            || !isset($evidence->directories['.']) || isset($evidence->gaps['.'])) {
            return false;
        }
        while (!isset($evidence->gaps[$file])) {
            $slash = strrpos($file, '/');
            if ($slash === false) {
                return true;
            }
            $file = substr($file, 0, $slash);
        }

        return false;
    }

    /** @param ExceptionSite $fields */
    private function reserve(array $fields): bool
    {
        $size = 512 + array_sum(array_map(strlen(...), $fields));
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        $this->bytes -= $size;

        return --$this->remaining >= 0 && $this->bytes >= 0
            && ($limit < 0 || memory_get_usage(true) + 8 * $size + 8_388_608 < $limit);
    }

    /** @param ExceptionSite $site */
    private static function warning(OccurrenceKey $key, array $site, string $status): Finding
    {
        return new Finding(
            location: Location::none(),
            subject: MetricSubject::aggregate(SymbolPath::forProject()),
            symbolPath: SymbolPath::forProject(),
            ruleName: self::CODE,
            code: self::CODE,
            message: \sprintf('View "%s": "%s" under required root "%s" is %s. Exception at %s: %s', $key->view, $site['file'], $site['root'], $status, $site['source'], $site['reason']),
            severity: Severity::Warning,
            recommendation: 'Remove the unused required root exception.',
            occurrenceKey: $key,
        );
    }
}
