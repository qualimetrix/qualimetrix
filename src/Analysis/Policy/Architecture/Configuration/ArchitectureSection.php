<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Configuration;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedOpaqueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\DocumentSectionSchemaInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NameVocabulary;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\RefusedName;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\ScalarForm;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\SchemaWordSet;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\SectionDeclaration;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ViewName;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;

/**
 * The `architecture:` section as the configuration document declares it:
 * which keys exist at each level, the form of each value, and how the layers
 * that wrote it combine.
 *
 * `layers` is replaced whole by the last layer that writes it, and each entry
 * is read from that one layer. `allow` merges by source layer name, and the
 * target list of one name is replaced whole. Scalars go to the last writer.
 *
 * Two kinds of value are carried unread for the validators to judge: a
 * criterion (`patterns`, `suffix`, …), written as one string or a list of
 * them, and an allow target, written as a layer name or a long-form map. The
 * keys of a long-form target are therefore recognised by
 * {@see LongFormAllowEntryNormalizer}, not here. Both are judged in every
 * layer that writes them, before the layers merge, by their shared normalizers,
 * so a malformed value a higher layer replaces is refused all the same.
 *
 * An allow source is judged against the layer names `layers` declares once
 * every layer is merged, so a preset's layer is known to the file that allows
 * it. Only an exact name is checked: it must be declared or be a possible
 * instance of a declared template. A glob or captured selector names layers
 * that exist only after template expansion, and a malformed selector
 * is refused in the layer that wrote it, in the words of the selector grammar.
 */
final readonly class ArchitectureSection implements DocumentSectionSchemaInterface
{
    public const string KEY = 'architecture';
    private const array RETIRED = ['coverage-gap' => 'Use "coverage" instead of "coverage-gap". The channel remains architecture.coverage-gap.'];

    public function declaration(): SectionDeclaration
    {
        $criteria = [
            'patterns' => NodeSchema::opaque(),
            'suffix' => NodeSchema::opaque(),
            'attributes' => NodeSchema::opaque(),
            'member_attributes' => NodeSchema::opaque(),
            'implements' => NodeSchema::opaque(),
            'extends' => NodeSchema::opaque(),
            'match' => NodeSchema::scalar(ScalarForm::String),
        ];

        $membership = [...$criteria, 'exclude' => NodeSchema::map($criteria)];
        $partition = [
            'forbid_reach' => NodeSchema::list(NodeSchema::map([
                'name' => NodeSchema::scalar(ScalarForm::String),
                'from' => NodeSchema::scalar(ScalarForm::String),
                'to' => NodeSchema::scalar(ScalarForm::String),
                'via' => NodeSchema::scalar(ScalarForm::String)->words(SchemaWordSet::of('any', 'unassigned')),
            ]))->judgedInEachLayer(static function (ResolvedValueInterface $value, array $path): void {
                ReachValidator::bans(SectionSpot::node($path, $value));
            }),
            'layers' => NodeSchema::list(NodeSchema::map([
                'name' => NodeSchema::scalar(ScalarForm::String),
                ...$membership,
                'pending' => NodeSchema::scalar(ScalarForm::Boolean),
                'exposes' => NodeSchema::list(NodeSchema::scalar(ScalarForm::String)->nonEmpty()),
                'encapsulation' => NodeSchema::scalar(ScalarForm::String)->words(SchemaWordSet::of(
                    ...LayerCriterionNormalizer::encapsulationModes(),
                )),
            ])->judgedInEachLayer(LayerCriterionNormalizer::ofLayerEntry(...)))->judgedInEachLayer(
                static function (ResolvedValueInterface $layers, array $path): void {
                    (new LayersValidator())->validate(SectionSpot::node($path, $layers));
                },
            ),
            'allow' => NodeSchema::namedMap(
                NodeSchema::list(NodeSchema::opaque()->judgedInEachLayer(
                    static function (ResolvedValueInterface $target, array $path): void {
                        AllowValidator::judgeAuthoredTarget(SectionSpot::node($path, $target));
                    },
                )),
                NameVocabulary::fromSibling('layers', self::layerNames(...), CarriedValueForm::refersToALayer(...)),
            )->judgedInEachLayer(CarriedValueForm::ofAllowMap(...)),
            'coverage' => NodeSchema::scalar(ScalarForm::String)->words(SchemaWordSet::foldingCase(...array_map(
                static fn(CoverageMode $mode): string => $mode->value,
                CoverageMode::cases(),
            ))),
        ];
        $view = NodeSchema::map([
            ...$partition,
            'acyclic' => NodeSchema::scalar(ScalarForm::Boolean),
            'refines' => NodeSchema::scalar(ScalarForm::String)->nonEmpty()->judgedInEachLayer(
                static function (ResolvedValueInterface $value, array $path): void {
                    $spot = SectionSpot::node($path, $value);
                    $error = self::invalidName((string) $spot->value());
                    if ($error !== null) {
                        throw $spot->refusal($error->summary);
                    }
                },
            ),
        ])->retiring(self::RETIRED);

        return new SectionDeclaration(self::KEY, NodeSchema::map([
            ...$partition,
            'views' => NodeSchema::namedMap($view, NameVocabulary::predicate(self::invalidName(...)))->judgedInEachLayer(
                static function (ResolvedValueInterface $value, array $path): void {
                    $spot = SectionSpot::node($path, $value);
                    if ($spot->keys() === []) {
                        throw $spot->refusal('architecture.views requires at least one named view.');
                    }
                },
            ),
            'max_expanded_layers' => NodeSchema::scalar(ScalarForm::Integer)->judgedInEachLayer(CarriedValueForm::ofExpansionCeiling(...)),
            'max_reach_work' => NodeSchema::scalar(ScalarForm::Integer)->judgedInEachLayer(ReachValidator::ceiling(...)),
            'max_reach_output_bytes' => NodeSchema::scalar(ScalarForm::Integer)->judgedInEachLayer(ReachValidator::ceiling(...)),
            'entry_points' => NodeSchema::list(NodeSchema::map($membership))->judgedInEachLayer(
                static function (ResolvedValueInterface $value, array $path): void {
                    (new LayersValidator())->entryPoints(SectionSpot::node($path, $value));
                },
            ),
        ])->retiring(self::RETIRED));
    }

    private static function invalidName(string $name): ?RefusedName
    {
        return ViewName::valid($name)
            ? null
            : RefusedName::open(\sprintf('Invalid architecture view "%s": expected [a-z][a-z0-9-]*.', $name));
    }

    /**
     * The names the merged `layers` declares; an entry without a string name
     * is {@see LayersValidator}'s to refuse.
     *
     * @return list<string>
     */
    private static function layerNames(mixed $layers): array
    {
        $names = [];
        foreach (\is_array($layers) ? $layers : [] as $layer) {
            if (\is_array($layer) && \is_string($layer['name'] ?? null)) {
                $names[] = $layer['name'];
            }
        }

        return $names;
    }

    public static function resolved(?ResolvedValueInterface $node): SectionSpot
    {
        if ($node instanceof ResolvedOpaqueInterface) {
            throw new LogicException(\sprintf(
                'The "%s" section reached the configuration document undeclared; %s must be registered with the configuration pipeline.',
                self::KEY,
                self::class,
            ));
        }

        return SectionSpot::section(self::KEY, $node);
    }
}
