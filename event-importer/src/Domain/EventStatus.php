<?php

declare(strict_types=1);

namespace EventImporter\Domain;

/** Lifecycle of a row in {prefix}eia_events. */
enum EventStatus: string
{
    case New        = 'new';        // collected, waiting for processing
    case Processing = 'processing';
    case Ready      = 'ready';      // normalized and unique, waiting for AI
    case Generated  = 'generated';  // AI texts ready, waiting for publishing
    case Review     = 'review';     // possible duplicate or questionable data: a human decides
    case Duplicate  = 'duplicate';  // confirmed duplicate, not published
    case Rejected   = 'rejected';   // filtered out (past, too long, out of region...), see status_reason
    case Draft      = 'draft';      // MEC posts created as drafts
    case Published  = 'published';
    case Error      = 'error';      // technical failure, may be retried

    /** reason_code of rejected rows whose MEC post an editor trashed. */
    public const REMOVED_BY_EDITOR = 'removed_by_editor';

    public function label(): string
    {
        return match ($this) {
            self::New        => __('New', 'event-importer'),
            self::Processing => __('Processing', 'event-importer'),
            self::Ready      => __('Ready', 'event-importer'),
            self::Generated  => __('Texts generated', 'event-importer'),
            self::Review     => __('Needs review', 'event-importer'),
            self::Duplicate  => __('Duplicate', 'event-importer'),
            self::Rejected   => __('Rejected', 'event-importer'),
            self::Draft      => __('Draft', 'event-importer'),
            self::Published  => __('Published', 'event-importer'),
            self::Error      => __('Error', 'event-importer'),
        };
    }
}
