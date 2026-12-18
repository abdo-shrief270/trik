<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Contracts;

enum GatewayCapability: string
{
    case Refunds = 'refunds';
    case PartialRefunds = 'partial_refunds';
}
