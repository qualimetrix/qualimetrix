<?php

declare(strict_types=1);

namespace Corpus\Efferent\Dispatch;

use Corpus\Efferent\Handler\Alpha;
use Corpus\Efferent\Handler\Beta;
use Corpus\Efferent\Handler\Delta;
use Corpus\Efferent\Handler\Epsilon;
use Corpus\Efferent\Handler\Gamma;

final class Dispatcher
{
    public function first(Alpha $alpha, Beta $beta): void {}

    public function second(Gamma $gamma, Delta $delta, Epsilon $epsilon): void {}
}
