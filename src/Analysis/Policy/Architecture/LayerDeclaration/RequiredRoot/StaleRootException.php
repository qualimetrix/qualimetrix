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
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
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
                new PopulationGate('exception-roster', $channel, SymbolLevel::Project, self::UNIT, new ContextGuard('preparedEvidenceAvailable'), 'The exception roster could not be fully judged within the available budget.', 'invocation'),
                new PopulationGate('exception-status', $channel, SymbolLevel::Project, self::UNIT, new ContextGuard('rootExceptionObserved'), 'The project run could not establish the status of this file.'),
            );
    }

    public function requested(AnalysisContext $context): bool
    {
        return !$this->stopped && $context->requiresEvidence(self::PRODUCER, new FindingChannel(self::CODE), SymbolLevel::Project);
    }

    /**
     * @param iterable<ExceptionSite> $exceptions
     * @param RequiredRoots|null $policy Displaced project occurrences have no current observation.
     *
     * @return list<Finding>
     */
    public function findings(AnalysisContext $context, iterable $exceptions, ?RequiredRootEvidence $evidence, ?RequiredRoots $policy = null): array
    {
        // The validator needs the same answer even if the warning is disabled.
        $statuses = $policy === null ? [] : RootExceptionStatus::forView($context, $evidence, $policy);
        if (!$this->requested($context)) {
            return [];
        }
        $channel = new FindingChannel(self::CODE);
        $findings = [];
        foreach ($exceptions as $site) {
            if ($statuses === false || !$this->reserve($site)) {
                $this->stopped = true;
                $context->admit(self::PRODUCER, $channel, SymbolLevel::Project, PopulationIdentity::invocation(self::PRODUCER), $this->declaration, [GateInput::context('preparedEvidenceAvailable', false)]);
                break;
            }

            $file = $site['file'];
            $key = OccurrenceKey::semantic('stale-root-exception', ['view' => $site['view'], 'root' => $site['root'], 'file' => $file]);
            if ($this->reportable($context, $channel, $site, $key, $statuses[$file] ?? 'unknown')) {
                $findings[] = self::warning($key, $site, isset($evidence->files[$file]) ? 'already analysed' : 'absent');
            }
        }

        return $findings;
    }

    /** @param ExceptionSite $site */
    private function reportable(AnalysisContext $context, FindingChannel $channel, array $site, OccurrenceKey $key, string $status): bool
    {
        $identity = PopulationIdentity::rootException($site['file'], $site['option'], $key->value);
        $admitted = $context->admit(self::PRODUCER, $channel, SymbolLevel::Project, $identity, $this->declaration, [
            GateInput::context('preparedEvidenceAvailable', true),
            GateInput::context('rootExceptionObserved', $status !== 'unknown'),
        ]);
        return $admitted && $status === 'stale';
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
        $message = \sprintf('View "%s": "%s" under required root "%s" is %s. Exception at %s: %s', $key->view, $site['file'], $site['root'], $status, $site['source'], $site['reason']);
        return new Finding(
            location: Location::none(),
            subject: MetricSubject::aggregate(SymbolPath::forProject()),
            symbolPath: SymbolPath::forProject(),
            ruleName: self::CODE,
            code: self::CODE,
            message: preg_replace_callback('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', static fn(array $match): string => rawurlencode($match[0]), $message) ?? rawurlencode($message),
            severity: Severity::Warning,
            recommendation: 'Remove the unused required root exception.',
            occurrenceKey: $key,
        );
    }
}
