<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Finding\Unit\Contract\Threshold;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdBoundary;
use Qualimetrix\Analysis\Finding\Contract\Threshold\LimitWatch;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(LimitWatch::class)]
final class LimitWatchTest extends TestCase
{
    private const string RULE = 'coupling.cbo';

    #[Test]
    public function itDropsASubjectNotAdmittedWhateverTheOrder(): void
    {
        $subject = self::subject('render');
        $limit = ThresholdBoundary::whereHigherIsWorse(10);
        $before = new LimitWatch([self::RULE => [$subject]]);
        $before->recordNotAdmitted(self::RULE, PopulationIdentity::subject($subject, 'callable'));
        $before->recordLimit(self::RULE, $subject, $limit);
        $after = new LimitWatch([self::RULE => [$subject]]);
        $after->recordLimit(self::RULE, $subject, $limit);
        $after->recordNotAdmitted(self::RULE, PopulationIdentity::subject($subject, 'callable'));

        self::assertNull($before->limitOf(self::RULE, $subject));
        self::assertNull($after->limitOf(self::RULE, $subject));
    }

    #[Test]
    public function itKeepsProducersApartAndIgnoresSubjectsNobodyWatches(): void
    {
        $subject = self::subject('render');
        $other = self::subject('mount');
        $watch = new LimitWatch([self::RULE => [$subject], 'coupling.ce' => [$subject]]);
        $watch->recordLimit(self::RULE, $subject, ThresholdBoundary::whereHigherIsWorse(10));
        $watch->recordLimit(self::RULE, $other, ThresholdBoundary::whereHigherIsWorse(10));
        $watch->recordNotAdmitted('coupling.ce', PopulationIdentity::subject($subject));

        self::assertSame(10, $watch->limitOf(self::RULE, $subject)['warning']->value ?? null);
        self::assertNull($watch->limitOf('coupling.ce', $subject));
        self::assertNull($watch->limitOf(self::RULE, $other));
    }

    #[Test]
    public function itRequiresComparisonOnlyAfterPositiveAdmissionOnTheExactCell(): void
    {
        $watch = LimitWatch::forSubject('ns:App', static fn(string $key): null => null)->observation;
        self::assertNotNull($watch);
        $channel = new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel(self::RULE);
        $level = \Qualimetrix\Core\Symbol\SymbolLevel::Namespace_;
        $subject = PopulationIdentity::aggregate(SymbolPath::forNamespace('App'));
        $watch->admission($channel, $level, PopulationIdentity::aggregate(SymbolPath::forNamespace('Other')), null);
        self::assertNull($watch->evaluationFor(self::RULE));
        $watch->admission($channel, $level, $subject, null);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Missing comparison for admitted control coupling.cbo on ns:App');
        $watch->evaluationFor(self::RULE);
    }

    private static function subject(string $method): MetricSubject
    {
        return MetricSubject::declaration(DeclarationPath::of(
            SymbolPath::forMethod('App', 'Widget', $method),
            RelativePath::fromString('src/Sample.php'),
            DeclarationOrdinal::fromRank(0),
        ));
    }
}
