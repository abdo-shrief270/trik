<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;

/**
 * SendOutgoingMessage for a message carrying a secret (a one-time code, #287): the job (with the message in it) is
 * encrypted with APP_KEY on the queue and in failed_jobs. Everything else is the same.
 */
final class SendOutgoingSecretMessage extends SendOutgoingMessage implements ShouldBeEncrypted {}
