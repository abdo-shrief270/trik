<?php

declare(strict_types=1);

namespace Modules\Platform\Domain;

enum LabRunStatus: string
{
    case Queued = 'queued';
    /** Delivered and answered; the trace is following it through the pipeline. */
    case Sent = 'sent';
    case Passed = 'passed';
    case Failed = 'failed';

    public function finished(): bool
    {
        return $this === self::Passed || $this === self::Failed;
    }
}
