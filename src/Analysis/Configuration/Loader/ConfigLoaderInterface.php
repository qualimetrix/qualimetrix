<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Loader;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Core\FileTarget\FileIdentity;

interface ConfigLoaderInterface
{
    /**
     * Read the physical document as written for the declared schema; every
     * refusal names `$origin`, importer chain included.
     *
     * @param (Closure(FileIdentity): void)|null $protect called before reading bytes from an identified regular file
     *
     * @throws ConfigurationRefusal If the document cannot be read as a whole
     */
    public function read(string $physicalPath, ConfigurationOrigin $origin, ?Closure $protect = null): LoadedDocument;
}
