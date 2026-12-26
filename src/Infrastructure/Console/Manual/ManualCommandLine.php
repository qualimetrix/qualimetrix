<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Manual;

use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Manual\Address\ManualIndex;
use Qualimetrix\Manual\Contract\Catalog;
use Qualimetrix\Manual\Contract\ManualAddress;
use Qualimetrix\Manual\Rendering\LinkTarget;
use Qualimetrix\Manual\Rendering\PageLink;

/** Spells the command that opens an entry of the manual, also in place of a link to it. */
final readonly class ManualCommandLine implements LinkTarget
{
    public const string NAME = 'man';

    public function __construct(private ManualIndex $index) {}

    public static function to(ManualAddress $address, ?string $section = null): string
    {
        return self::ofWords($address->catalog->value, $address->name, $section);
    }

    public static function ofWords(?string ...$words): string
    {
        return implode(' ', ['qmx', self::NAME, ...array_filter($words, is_string(...))]);
    }

    public static function ofCommand(string $command): string
    {
        return self::ofWords(Catalog::Command->value, $command);
    }

    public function addressOf(PageLink $link): string
    {
        $place = $this->index->placeOf($link->page, $link->anchor);
        if ($place === null) {
            return ProductIdentity::docsPageUrl($link->page->value()) . ($link->anchor === null ? '' : '#' . $link->anchor);
        }

        return self::to($place->article->addresses[0], $place->section?->name);
    }

    public function usesAnchors(): bool
    {
        return false;
    }
}
