<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;

/** One finding against a hypothetical project, and whether it would fail `check`. */
final readonly class Objection
{
    /**
     * @param list<int> $links the links the finding was reported at, numbered from 1; empty for a finding about classes
     * @param string|null $harmless why `check` stays green in spite of it; null when it fails
     */
    private function __construct(
        public string $view,
        public string $rule,
        public array $links,
        public string $message,
        public ?string $harmless,
    ) {}

    public static function of(Finding $finding, ?string $harmless): self
    {
        $links = [];
        foreach ([...$finding->relatedLocations, $finding->location] as $location) {
            \assert($location instanceof Location);
            if ($location->line !== null) {
                $links[] = $location->line;
            }
        }

        return new self($finding->view() ?? 'default', $finding->channel()->code, $links, $finding->message, $harmless);
    }

    /** The answer this objection gives, in the words of a report. */
    public function answer(): string
    {
        return $this->harmless === null ? $this->rule : \sprintf('%s %s', $this->rule, $this->harmless);
    }
}
