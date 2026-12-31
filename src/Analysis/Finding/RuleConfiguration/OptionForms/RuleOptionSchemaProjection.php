<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NameVocabulary;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\ScalarForm;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\SchemaWordSet;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\TextRequirement;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionValueForm;

/** Projects an option declaration into the document reader's node language. */
final readonly class RuleOptionSchemaProjection
{
    public function project(RuleOptionShape $shape, ?NodeSchema $block = null): NodeSchema
    {
        $schema = match ($shape->kind) {
            RuleOptionShape::PLAIN => $this->plain($shape, $block),
            RuleOptionShape::WORDS => $this->word($shape),
            RuleOptionShape::LIST => NodeSchema::list($this->project($shape->item())),
            RuleOptionShape::RECORD => NodeSchema::map(array_map($this->project(...), $shape->fields())),
            RuleOptionShape::MAP, RuleOptionShape::REMOVABLE_MAP => $this->namedMap($shape),
            RuleOptionShape::UNION => $this->union($shape),
            default => throw new LogicException('Unknown rule option shape.'),
        };

        return $shape->layerJudge === null ? $schema : $schema->judgedInEachLayer($shape->layerJudge);
    }

    private function namedMap(RuleOptionShape $shape): NodeSchema
    {
        return NodeSchema::namedMap(
            $this->project($shape->item()),
            NameVocabulary::predicate(static fn(string $name) => null),
            removalNotice: $shape->kind === RuleOptionShape::REMOVABLE_MAP ? 'No inherited entry to remove.' : null,
        );
    }

    private function plain(RuleOptionShape $shape, ?NodeSchema $block): NodeSchema
    {
        return match ($shape->plain) {
            RuleOptionValueForm::Boolean => NodeSchema::scalar(ScalarForm::Boolean),
            RuleOptionValueForm::Text => NodeSchema::scalar(ScalarForm::String),
            RuleOptionValueForm::NonEmptyText => NodeSchema::scalar(ScalarForm::String)->nonEmpty(),
            RuleOptionValueForm::Block => $block ?? throw new LogicException('A block needs its declared child schema.'),
            default => $this->numeric($shape),
        };
    }

    private function numeric(RuleOptionShape $shape): NodeSchema
    {
        if (!\in_array($shape->plain, [RuleOptionValueForm::WholeNumber, RuleOptionValueForm::Number, RuleOptionValueForm::SignedNumber], true)) {
            throw new LogicException('Missing plain rule option form.');
        }

        $form = $shape->plain === RuleOptionValueForm::WholeNumber ? ScalarForm::Integer : ScalarForm::Number;
        $schema = NodeSchema::scalar($form);
        $minimum = $shape->plain === RuleOptionValueForm::SignedNumber
            ? $shape->minimum
            : max(0, $shape->minimum ?? 0);

        return $minimum === null ? $schema : $schema->atLeast($minimum);
    }

    private function word(RuleOptionShape $shape): NodeSchema
    {
        $words = $shape->words ?? throw new LogicException('A word set needs at least one word.');
        if ($words->words === []) {
            throw new LogicException('A word set needs at least one word.');
        }

        $schemaWords = $words->foldsCase()
            ? SchemaWordSet::foldingCase(...$words->words)
            : SchemaWordSet::of(...$words->words);

        return NodeSchema::scalar(ScalarForm::String)->words($schemaWords);
    }

    private function union(RuleOptionShape $shape): NodeSchema
    {
        if ($this->admitsBareText($shape)) {
            return $this->project($shape->alternatives[1])->admittingBareElement();
        }

        return $this->scalarUnion($shape);
    }

    private function admitsBareText(RuleOptionShape $shape): bool
    {
        $alternatives = $shape->alternatives;

        return \count($alternatives) === 2
            && $alternatives[0]->kind === RuleOptionShape::PLAIN
            && $alternatives[0]->plain === RuleOptionValueForm::Text
            && $alternatives[1]->kind === RuleOptionShape::LIST
            && $alternatives[1]->item()->kind === RuleOptionShape::PLAIN
            && $alternatives[1]->item()->plain === RuleOptionValueForm::Text;
    }

    private function scalarUnion(RuleOptionShape $shape): NodeSchema
    {
        $forms = [];
        $minimum = null;
        foreach ($shape->alternatives as $alternative) {
            $schema = $this->project($alternative);
            if ($schema->scalar->forms === [] || $schema->scalar->words !== null || $schema->scalar->textRequirement === TextRequirement::NonBlank) {
                throw new LogicException('The declared union has no document form.');
            }
            $forms = [...$forms, ...$schema->scalar->forms];
            $minimum ??= $schema->scalar->minimum;
        }

        $schema = NodeSchema::scalar(...$forms);

        return $minimum === null ? $schema : $schema->atLeast($minimum);
    }
}
