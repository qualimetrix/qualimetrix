<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use RuntimeException;

/** An accepted metric path or graph endpoint has no exact reference context. */
final class AssignmentMismatch extends RuntimeException {}
