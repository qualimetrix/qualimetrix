<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Refusal;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Throwable;

final class FileTargetRefusal
{
    public static function classify(Throwable $failure): ?RefusalInterface
    {
        if ($failure instanceof FileTargetFailure) {
            return FileTargetRefusal::from(null, $failure);
        }

        return $failure instanceof EnvironmentFailureInterface ? EnvironmentRefusal::fromFailure($failure) : null;
    }

    public static function forOption(string $subject, FileTargetFailure $failure): RefusalInterface
    {
        $refusal = self::from($subject, $failure);
        if ($refusal instanceof ConfigurationRefusal) {
            return ConfigurationRefusal::aboutCommandLineInput(
                $subject,
                \sprintf('Option %s names "%s": %s', $subject, $failure->spelling, $failure->reason),
                $failure,
            );
        }

        return self::from($subject, new FileTargetFailure(
            $failure->kind,
            $failure->spelling,
            $subject . ': ' . $failure->reason,
            $failure->detail,
        ));
    }

    public static function from(?string $subject, FileTargetFailure $failure): RefusalInterface
    {
        if (\in_array($failure->kind, [
            FileTargetFailureKind::UnsupportedScheme,
            FileTargetFailureKind::Directory,
            FileTargetFailureKind::DirectoryMissing,
            FileTargetFailureKind::ForeignDescriptor,
        ], true)) {
            return $subject === null
                ? ConfigurationRefusal::aboutResolvedInput($failure->getMessage())
                : ConfigurationRefusal::aboutCommandLineInput($subject, $failure->getMessage());
        }

        if (\in_array($failure->kind, [FileTargetFailureKind::IdentityChanged, FileTargetFailureKind::Appeared], true)) {
            $detail = $failure->reason . ($failure->detail === '' ? '' : ' (' . $failure->detail . ')');

            return EnvironmentRefusal::aboutContention($failure->spelling, $detail);
        }

        return EnvironmentRefusal::fromFailure($failure);
    }
}
