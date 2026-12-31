<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Rule;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedDocument;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;

/** Opt in when the producer also owns policy outside its rules entry. */
interface DocumentRuleOptionsInterface extends RuleOptionsInterface
{
    public static function fromDocument(ResolvedRuleOptionValues $config, ResolvedDocument $document): self;
}
