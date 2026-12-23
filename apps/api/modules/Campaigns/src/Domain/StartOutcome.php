<?php

declare(strict_types=1);

namespace Modules\Campaigns\Domain;

/** What a start attempt did. */
enum StartOutcome: string
{
    case Started = 'started';
    /** Not due, or started, cancelled or moved by someone else. */
    case Skipped = 'skipped';
    /** Moved out of quiet hours. */
    case Deferred = 'deferred';
    case Failed = 'failed';
    /** The provider couldn't say whether the template is approved: try again. */
    case Retry = 'retry';
    /** A big audience is being written in steps (#554): run again to go on. */
    case Preparing = 'preparing';
    /** The day's part is queued a chunk per transaction and more of it is due now: run again at once. */
    case Filling = 'filling';
}
