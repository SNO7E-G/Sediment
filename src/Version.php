<?php

declare(strict_types=1);

namespace Sediment;

/**
 * The release this code belongs to. It stands apart from {@see Application} so
 * the engine can stamp its manifests where the command line is not installed,
 * as inside the WordPress plugin.
 */
final class Version
{
    public const CURRENT = '0.17.0';
}
