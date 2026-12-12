<?php

namespace KimaiPlugin\AuditTrailBundle;

use App\Plugin\PluginInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * A local, open audit trail for the Job4Online Kimai instance.
 *
 * This is an independent implementation and does not contain code from the
 * commercial Audit Trail bundle.
 */
final class AuditTrailBundle extends Bundle implements PluginInterface
{
}
