<?php

declare(strict_types=1);

namespace App\Enums;

enum WebhookEventStatus: string
{
    /** Persisted, signature verified, not yet handed to the queue. */
    case Received = 'received';
    case Queued = 'queued';
    case Processing = 'processing';
    case Processed = 'processed';

    /** Same provider_event_id arrived again — stored, never re-applied. */
    case Duplicate = 'duplicate';

    /** Valid event, but it describes a state we have already moved past. */
    case Superseded = 'superseded';

    /** Event type we knowingly do not handle. */
    case Ignored = 'ignored';

    case Failed = 'failed';
}
