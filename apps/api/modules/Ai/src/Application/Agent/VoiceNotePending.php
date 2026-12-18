<?php

declare(strict_types=1);

namespace Modules\Ai\Application\Agent;

use RuntimeException;

/** The customer's voice note is still downloading or being scanned: the turn is tried again shortly. */
final class VoiceNotePending extends RuntimeException {}
