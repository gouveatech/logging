<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Multitenant;

use GouveaTech\Logging\Logger;
use GouveaTech\Multitenant\TenantContext;

/**
 * Optional bridge to gouveatech/multitenant: binds a logger to a validated, resolved tenant. It is a plain
 * function over immutable inputs, so the tenant of one request can never leak into another.
 *
 * The logged identifier is the tenant's canonical value (`text:acme`, `integer:42`), which keeps the text
 * tenant "42" and the integer tenant 42 distinguishable in the logs.
 */
final class TenantLogger
{
    private function __construct()
    {
    }

    public static function forContext(Logger $logger, TenantContext $context): Logger
    {
        return $logger->withTenant($context->tenantId()->canonicalValue());
    }
}
