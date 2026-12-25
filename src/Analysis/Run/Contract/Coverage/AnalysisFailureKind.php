<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Coverage;

/**
 * A terminal failure category for one discovered file.
 *
 * {@see self::Parse} and {@see self::Processing} are failures on content that
 * was read. Every other kind says why the run could not read or did not follow
 * an entry it was pointed at. {@see self::UnreadableFile} also covers a file
 * that was measured and could not be read again unchanged later. All of them are
 * failures rather than a separate bucket because the consequence is the same
 * one every reader already knows how to act on — the run does not cover
 * everything it was asked to cover.
 */
enum AnalysisFailureKind: string
{
    case Parse = 'parse';
    case Processing = 'processing';

    /** A symbolic link to a directory: its subtree is not traversed. */
    case DirectorySymlink = 'directory-symlink';

    /** A candidate that is not a regular file: FIFO, socket, dangling link. */
    case NotRegularFile = 'not-regular-file';

    /** A directory the run could not look inside. */
    case UnreadableDirectory = 'unreadable-directory';
    case FileSymlink = 'file-symlink';
    case UnreadableFile = 'unreadable-file';
    case UnreadableEntry = 'unreadable-entry';

    public function isUnreadableFile(): bool
    {
        return $this === self::UnreadableFile;
    }

    /**
     * Whether the failed entry may be a directory whose contents the run never
     * saw. An unreadable entry is of unknown type, so it counts as one.
     */
    public function hidesEntriesBeneath(): bool
    {
        return match ($this) {
            self::DirectorySymlink, self::UnreadableDirectory, self::UnreadableEntry => true,
            self::Parse, self::Processing, self::NotRegularFile, self::FileSymlink, self::UnreadableFile => false,
        };
    }
}
