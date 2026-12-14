<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain;

/** Where a consent change came from (kept on every ledger entry). */
enum ConsentSource: string
{
    /** A team member set it on the contact. */
    case Manual = 'manual';
    /** A team member imported a list of phone numbers. */
    case CsvImport = 'csv_import';
    /** The customer wrote a stop word (only ever revokes). */
    case StopWord = 'stop_word';
    /** An integration (the public API, later). */
    case Api = 'api';
}
