<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Finding\Support;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\DocumentRuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\EnablementOptionsTrait;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Severity;

final readonly class DocumentFixtureOptions implements DocumentRuleOptionsInterface
{
    use EnablementOptionsTrait;

    public function __construct(private bool $enabled, public ?ResolvedValueInterface $project = null, public ?ResolvedValueInterface $effective = null) {}

    public static function sectionKey(): string
    {
        return 'rules';
    }

    public static function fromDocument(ResolvedRuleOptionValues $config, ?ResolvedValueInterface $project, ?ResolvedValueInterface $effective): self
    {
        return new self(self::fromResolved($config)->isEnabled(), $project, $effective);
    }

    public function getSeverity(int|float $value): ?Severity
    {
        return null;
    }
}
