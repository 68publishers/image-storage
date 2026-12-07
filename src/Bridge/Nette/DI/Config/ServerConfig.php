<?php

declare(strict_types=1);

namespace SixtyEightPublishers\ImageStorage\Bridge\Nette\DI\Config;

use Nette\DI\Definitions\Statement;

/**
 * The options except "type" apply to the local image server only, null or an empty string means the default of LocalImageServerFactory.
 */
final class ServerConfig
{
    public string $type;

    public int|string|Statement|null $failed_variant_ttl = null;

    public int|string|Statement|null $lock_wait = null;

    public string|Statement|null $lock_factory = null;
}
