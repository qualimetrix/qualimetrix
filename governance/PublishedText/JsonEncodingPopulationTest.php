<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\PublishedText;

use FilesystemIterator;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A new encoder can abort an analysis before its publication regression runs.
 * This census requires a decision for a new direct encoder owner. It does not
 * infer dataflow, inspect dynamic function calls, or judge another call added
 * to an owner already listed here. PHP syntax belongs to the native parser.
 */
final class JsonEncodingPopulationTest extends TestCase
{
    /** @var array<class-string, string> */
    private const array OWNERS = [
        \Qualimetrix\Infrastructure\Console\Baseline\Explanation\ControlExplanation::class => 'Only numeric metric values are encoded for round-trip text.',
        \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Configuration\HealthFormulaExcluder::class => 'Only finite positive float weights from native ConstantNode values checked by WeightedHealthFormula::weightOf are encoded, preserving the JSON fraction.',
        \Qualimetrix\Analysis\Configuration\EditorSchema\DefinitionPool::class => 'Encodes declaration-derived schema subtrees only to fingerprint them; no analysed source reaches it and invalid bytes throw.',
        \Qualimetrix\Analysis\Configuration\EditorSchema\EditorSchemaJson::class => 'Encodes the editor schema from section declarations at generation time, never during an analysis; invalid bytes throw.',
        \Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationRule::class => 'Native copy ordinals and content hashes identify the copy; its existing canonical file subject escapes invalid source bytes.',
        \Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity::class => 'Source authority, cycle member and edge endpoint strings are framed; symbol canonicals already escape invalid source bytes.',
        \Qualimetrix\Analysis\Finding\SuppressionBinding\UnboundSuppressionPopulation::class => 'Source selector displays are byte-framed before the inner JSON tuple; rule, option and channel names are validated vocabulary, and native ordinals preserve duplicate positions.',
        \Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationRule::class => 'Layer names originate in parsed UTF-8 architecture configuration; the pair records native precedence.',
        \Qualimetrix\Analysis\Policy\Architecture\Movement\Publication\EventPopulation::class => 'DeclarationPath escapes arbitrary source bytes. The view is a parsed UTF-8 configuration name or null.',
        \Qualimetrix\Analysis\Policy\Architecture\Observation\EdgeEvidenceWalk::class => 'Dependency endpoints are byte-safe canonical SymbolPath identities; the dependency type is closed vocabulary.',
        \Qualimetrix\Analysis\Policy\Inline\Directive\Audit\DirectiveUsagePopulation::class => 'Authored file, form and target strings are byte-framed; native line and position are numeric.',
        \Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateContentMerger::class => 'Source strings are framed before hashing.',
        \Qualimetrix\Analysis\Finding\Contract\OccurrenceKey::class => 'Source kind, evidence names and values are framed before hashing.',
        \Qualimetrix\Analysis\Policy\Architecture\Layer\UnmatchedTypeOccurrence::class => 'Named types and provenance come from parsed UTF-8 configuration.',
        \Qualimetrix\Analysis\Policy\Baseline\Document\BaselineDocumentLayout::class => 'Source identity keys are already escaped; raw scope is validated before publication.',
        \Qualimetrix\Analysis\Policy\Baseline\ChannelRename\BaselineEntryPayload::class => 'Input was already accepted by json_decode.',
        \Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertBaselineEntry::class => 'Input was already accepted by json_decode.',
        \Qualimetrix\Analysis\Snapshot\Format\RecordLine::class => 'Binary strings and leading NUL are escaped reversibly before the positional record is encoded.',
        \Qualimetrix\Infrastructure\Console\Snapshot\Export\Document\ExportDocument::class => 'Preview labels quote byte-escaped source text and diagnostics.',
        \Qualimetrix\Infrastructure\Console\Snapshot\Export\Document\ExportJson::class => 'The streaming encoder frames invalid source bytes and checks each token before publication.',
        \Qualimetrix\Infrastructure\Console\Snapshot\History\BatchAnswers::class => 'The header encodes only product metadata, the validated snapshot ID and a completeness flag. Each item retains its standalone encoding.',
        \Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotPresenter::class => 'View names and failure paths use SourceBytes. Pin labels are validated UTF-8.',
        \Qualimetrix\Infrastructure\Console\Snapshot\Query\QueryAnswer::class => 'Query and diff keys are fixed; PlainText frames every string value reversibly.',
        \Qualimetrix\Infrastructure\Console\Snapshot\Query\PlainText::class => 'Names are framed by SourceBytes before the quoted form is encoded.',
        \Qualimetrix\Infrastructure\Console\Snapshot\Query\DiffText::class => 'Only booleans, counts and null are encoded; PlainText prints string values.',
        \Qualimetrix\Infrastructure\Console\Snapshot\Query\MetricOutput::class => 'QueryAnswer frames strings before encoding fixed-key metric documents. Text uses PlainText for strings and encodes only non-string scalars and null.',
        \Qualimetrix\Infrastructure\Console\Snapshot\SnapshotSession::class => 'Build identity uses tool and runtime versions and package references only.',
        \Qualimetrix\Infrastructure\Console\Baseline\ChannelRename\ChannelRenameReporter::class => 'Renamed channels come from parsed baseline documents.',
        \Qualimetrix\Infrastructure\Logging\LoggerHelperTrait::class => 'Invalid strings are escaped after the native UTF-8 refusal.',
        \Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerFatalNotes::class => 'Worker diagnostics and fatal notes carry untrusted PHP messages and source paths; JSON_INVALID_UTF8_SUBSTITUTE repairs those bytes before the nonce-framed base64 transport.',
        \Qualimetrix\Infrastructure\Profiler\Export\ChromeTracingExporter::class => 'Span names are product vocabulary.',
        \Qualimetrix\Infrastructure\Profiler\Export\JsonExporter::class => 'Span names are product vocabulary.',
        \Qualimetrix\Reporting\DrillDown\OutOfScopeFindings::class => 'Occurrence-preserving multiset keys contain canonical published identities.',
        \Qualimetrix\Reporting\Publication\PublishedUtf8::class => 'Shared publication repair boundary.',
        \Qualimetrix\Reporting\Contract\Report\ReportProjectScope::class => 'Scope reasons are configuration facts; prose encoding has no throw flag.',
    ];

    #[Test]
    public function itRequiresAnExaminedOwnerForEveryDirectJsonEncoder(): void
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $finder = new NodeFinder();
        $owners = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertIsString($source, $file->getPathname());
            if (!str_contains(strtolower($source), 'json_encode')) {
                continue;
            }
            $nodes = $parser->parse($source) ?? [];
            $nodes = (new NodeTraverser(new NameResolver()))->traverse($nodes);
            foreach ($finder->findInstanceOf($nodes, Node\Stmt\ClassLike::class) as $class) {
                $calls = $finder->find($class->stmts, static fn(Node $node): bool => $node instanceof Node\Expr\FuncCall
                    && $node->name instanceof Node\Name
                    && strtolower($node->name->toString()) === 'json_encode');
                if ($calls !== []) {
                    self::assertNotNull($class->namespacedName, $file->getPathname());
                    $owners[] = $class->namespacedName->toString();
                }
            }
        }
        $owners = array_values(array_unique($owners));
        $examined = array_keys(self::OWNERS);
        sort($owners);
        sort($examined);
        self::assertSame($examined, $owners, 'Examine a new direct encoder owner for source-byte input; remove a stale owner when its encoder disappears.');
    }
}
