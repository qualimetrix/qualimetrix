<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Channel;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;

/**
 * What a producer's {@see Finding::$metricValue} means for baseline purposes,
 * across its independent channels.
 *
 * The baseline uses the validated channel direction. A project magnitude
 * can have associated dependency sites, which carry no direction and are
 * compared by occurrence count.
 * The computed-metric family is why the two are not one type — its direction is
 * per-channel runtime data (`inverted` per metric definition), while its
 * shape is uniformly `magnitude` for every dimension.
 *
 * A rule declares its shape via {@see \Qualimetrix\Analysis\Finding\Rule\RuleInterface::shape()};
 * a validator via {@see ConfigurationValidatorInterface::shape()}. Registry
 * assembly refuses a producer whose declared shape disagrees with whether its
 * independent channels carry a direction, and refuses two classes sharing one
 * producer name that declare different shapes.
 */
enum ChannelShape: string
{
    /**
     * The reported value is a real measured magnitude — a boundary a
     * ceiling can compare a later run's value against.
     */
    case Magnitude = 'magnitude';

    /**
     * The reported value, if any, is not a magnitude on this channel's own
     * terms (a fixed marker such as `1.0`, or absent entirely). Only the
     * number of findings sharing one identity is meaningful.
     */
    case Occurrence = 'occurrence';

    public function assertSite(string $site, string $producer, bool $hasProjectMagnitude, bool $isProducer): void
    {
        if ($isProducer || $this !== self::Magnitude || !$hasProjectMagnitude) {
            throw new LogicException(\sprintf(
                'Aggregate site "%s" must have a distinct non-producer name and a project magnitude on primary channel "%s".',
                $site,
                $producer,
            ));
        }
    }

    public function assertIndependent(string $key, string $class, string $producer, bool $hasDirection): void
    {
        if ($hasDirection !== ($this === self::Magnitude)) {
            throw new LogicException(\sprintf(
                'Channel "%s" declared by %s carries %s, but producer "%s" declares shape "%s". A magnitude'
                . ' producer\'s independent channels must carry a WorseDirection, and an occurrence producer\'s must'
                . ' carry none.',
                $key,
                $class,
                $hasDirection ? 'a direction' : 'no direction',
                $producer,
                $this->value,
            ));
        }
    }
}
