<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Observation;

use RuntimeException;

/** The reference reader cannot establish an answer, even a negative one. */
final class ExternalAnswerUnavailable extends RuntimeException {}
