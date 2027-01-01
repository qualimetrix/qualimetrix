<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Rule;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;

/** Opt in when the producer also owns policy outside its rules entry. */
interface DocumentRuleOptionsInterface extends RuleOptionsInterface
{
    public static function sectionKey(): string;

    public static function fromDocument(ResolvedRuleOptionValues $config, ?ResolvedValueInterface $project, ?ResolvedValueInterface $effective): self;
}
