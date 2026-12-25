<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\DependencyInjection\ChannelCatalog;

use Qualimetrix\Analysis\Evidence\CircularDependency\Contract\CircularDependencyPreparationInterface;
use Qualimetrix\Analysis\Finding\Contract\Filter\ChannelFileScope;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Baseline\Contract\BaselineAuditChannels;

/**
 * The one place that knows **which capabilities declare project-scoped
 * channels**, assembled into the {@see ChannelFileScope} that the exclusion
 * filters and the configuration load consult: the latter refuses a per-rule
 * `suppress_paths` / `suppress_namespaces` on a producer whose every
 * channel is out of its reach, and a channel declared here is one such reason.
 *
 * Each capability owns the fact itself: the channel keys live on the contract
 * that already publishes that capability's producer rule name, and nothing
 * here restates them. What lives here is only the roll-call — the list of
 * capabilities to ask. That is composition knowledge, and it belongs to the
 * composition root of the projection pipeline rather than to
 * {@see \Qualimetrix\Reporting\FindingProjection\FindingProjector}, which
 * orders policy operations and should not also carry an import per capability.
 *
 * It equally does not belong to `Finding`, where {@see ChannelFileScope}
 * lives: a factory there would make `Finding` depend on the capabilities that
 * depend on it, which is the wrong way round. `Finding` states what file scope
 * *means*; the capabilities state which of their channels have it; this class
 * only puts the two together.
 *
 * A channel no capability declares is file-scoped — the safe default for an
 * open-ended vocabulary such as `computed.*`.
 */
final class DeclaredChannelFileScope
{
    public static function create(): ChannelFileScope
    {
        return new ChannelFileScope([
            ...ArchitectureChannels::PROJECT_SCOPED_CHANNELS,
            ...CircularDependencyPreparationInterface::PROJECT_SCOPED_CHANNELS,
            ...ProjectScopeChannels::PROJECT_SCOPED_CHANNELS,
            ...BaselineAuditChannels::PROJECT_SCOPED_CHANNELS,
        ]);
    }
}
