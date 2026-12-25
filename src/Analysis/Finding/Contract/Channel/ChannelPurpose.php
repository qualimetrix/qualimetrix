<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Channel;

/** @internal A site details the repair already estimated by its aggregate. */
enum ChannelPurpose
{
    case Independent;
    case AggregateSite;
    case ChangeEvent;
    case ConfigurationError;
    /** Judges the run's own controls, outside rule execution. */
    case RunAudit;
}
