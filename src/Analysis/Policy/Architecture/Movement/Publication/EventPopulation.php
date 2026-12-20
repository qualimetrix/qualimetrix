<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Publication;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Population\ContextGuard;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationGate;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\ComparisonResult;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\MoveObservation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\NewObservation;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingEntry;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * @qmx-threshold coupling.instability 0.857144 -- Both event rules share the same admission gates and identity inputs. Keep their declaration and evaluation together; review any additional dependency.
 */
final readonly class EventPopulation
{
    private FindingChannel $channel;

    private ChannelDeclaration $declaration;

    public function __construct(private AnalysisContext $context, string $producer)
    {
        $this->channel = new FindingChannel($producer);
        $this->declaration = self::declare($producer);
    }

    public static function declare(string $producer): ChannelDeclaration
    {
        $channel = new FindingChannel($producer);
        return ChannelDeclaration::changeEvent()->withGates(
            new PopulationGate('comparison-available', $channel, SymbolLevel::Class_, 'declaration', new ContextGuard('preparedEvidenceAvailable'), 'The Git comparison is unavailable.', 'invocation'),
            new PopulationGate('pairing-certain', $channel, SymbolLevel::Class_, 'declaration', new ContextGuard('movementPairingCertain'), 'The previous declaration cannot be established.'),
            new PopulationGate('assignments-certain', $channel, SymbolLevel::Class_, 'declaration', new ContextGuard('movementAssignmentsCertain'), 'Layer membership is uncertain.'),
        );
    }

    public function available(ComparisonResult $result): bool
    {
        if (!$this->context->requiresEvidence($this->channel->code, $this->channel, SymbolLevel::Class_)) {
            return false;
        }
        if ($result->status->status === 'unavailable') {
            $this->record(PopulationIdentity::invocation($this->channel->code), GateInput::context('preparedEvidenceAvailable', false));

            return false;
        }
        foreach ($result->ambiguous as $entry) {
            $this->record(self::identity($entry), GateInput::context('preparedEvidenceAvailable', true), GateInput::context('movementPairingCertain', false));
        }

        return true;
    }

    public function judge(MoveObservation|NewObservation $observation): bool
    {
        $identity = self::identity($observation->entry, $observation instanceof MoveObservation ? $observation->view : null);
        $certain = $observation instanceof MoveObservation
            ? !$observation->uncertain
            : !\in_array(false, $observation->assignments, true);

        return $this->record(
            $identity,
            GateInput::context('preparedEvidenceAvailable', true),
            GateInput::context('movementPairingCertain', true),
            GateInput::context('movementAssignmentsCertain', $certain),
        );
    }

    private static function identity(PairingEntry $entry, ?string $view = null): PopulationIdentity
    {
        return PopulationIdentity::selector(json_encode([$entry->head->declaration->toCanonical(), $view], \JSON_THROW_ON_ERROR), 'declaration');
    }

    private function record(PopulationIdentity $identity, GateInput ...$inputs): bool
    {
        return $this->context->admit($this->channel->code, $this->channel, SymbolLevel::Class_, $identity, $this->declaration, $inputs);
    }
}
