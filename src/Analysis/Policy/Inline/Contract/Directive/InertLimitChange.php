<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Inline\Contract\Directive;

/** What an inert threshold does to the limit in force without it. */
enum InertLimitChange
{
    /** Every judged subject has the same limit with and without the directive. */
    case Unchanged;

    /** At least one boundary is looser, and none is stricter. */
    case Looser;

    /** One boundary is stricter and another is looser. */
    case Mixed;
}
