<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\View\PolicySource;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

/** @phpstan-import-type Evidence from \Qualimetrix\Analysis\Finding\Contract\Population\PolicyCoverage */
final class RootAnswer
{
    public const string DESCRIPTION = 'Reports missing required directories, omitted PHP files and declarations outside their allowed layers.';

    /** @var list<Finding> */
    public array $breaches = [];
    /** @var list<string> */
    public array $reasons = [];
    /** @var list<Evidence> */
    public array $exceptions = [];
    private readonly string $label;

    public function __construct(
        public readonly string $key,
        private readonly string $view,
        private readonly string $root,
        private readonly RequiredRoots $policy,
        private readonly RootWork $work,
    ) {
        $source = self::source($policy->rootSources[$root] ?? null);
        $this->label = \sprintf('View "%s": required root "%s" (%s), expected layers [%s]', $view, $root, $source, implode(', ', $policy->roots[$root]));
    }

    private static function source(?Provenance $writer): string
    {
        if ($writer === null) {
            return 'architecture';
        }
        $file = PolicySource::label($writer);
        return $file . ': ' . $writer->displayPath();
    }

    public function exception(string $file, string $reason, string $status): void
    {
        $writer = $this->policy->exceptionSources[$file] ?? null;
        $this->exceptions[] = [
            'view' => $this->view, 'root' => $this->root, 'file' => $file,
            'reason' => $reason, 'source' => self::source($writer), 'status' => $status,
        ];
    }

    public function unknown(string $reason): void
    {
        $this->work->report($reason);
        $this->reasons[] = PolicySource::printable($reason);
    }

    /** @param list<string|null> $owners */
    public function placement(string $file, string $declaration, array $owners, ?string $supportProblem = null): void
    {
        $allowed = $this->policy->roots[$this->root];
        $admitted = array_filter($owners, static fn(?string $name): bool => \in_array($name, $allowed, true));
        $actual = implode(', ', array_map(static fn(?string $name): string => $name ?? '(unassigned)', $owners));
        if ($owners === []) {
            $this->unknown($declaration . ': indistinguishable declarations.');
        } elseif ($admitted === []) {
            $this->breach('placement', $file, "forbidden ownership [$actual]", $declaration);
        } elseif (\count($admitted) !== \count($owners)) {
            $this->unknown($this->label . ': ' . $declaration . " has uncertain ownership [$actual]." . ($supportProblem === null ? '' : ' ' . $supportProblem));
        }
    }

    public function breach(string $kind, string $file, string $reason, string $declaration = ''): void
    {
        $this->work->report($this->label, $file, $reason, $declaration);
        $this->breaches[] = self::finding(
            ArchitectureChannels::REQUIRED_ROOT,
            Severity::Error,
            $this->label . ': ' . ($declaration === '' ? $file : $declaration) . " — $reason.",
            OccurrenceKey::semantic(ArchitectureChannels::REQUIRED_ROOT, [
                'view' => $this->view, 'root' => $this->root, 'kind' => $kind, 'file' => $file, 'declaration' => $declaration,
            ]),
        );
    }

    public static function finding(string $channel, Severity $severity, string $message, OccurrenceKey $key, ?string $recommendation = null): Finding
    {
        $subject = SymbolPath::forProject();
        return new Finding(
            location: Location::none(),
            subject: MetricSubject::aggregate($subject),
            symbolPath: $subject,
            ruleName: $channel,
            code: $channel,
            message: PolicySource::printable($message),
            severity: $severity,
            recommendation: $recommendation,
            occurrenceKey: $key,
        );
    }
}
