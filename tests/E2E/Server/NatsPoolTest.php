<?php

declare(strict_types=1);

namespace Utopia\Feed\Tests\E2E\Server;

use Utopia\Feed\Tests\E2E\Support\UsesNatsPool;
use Utopia\Feed\Tests\Server\Base;

class NatsPoolTest extends Base
{
    use UsesNatsPool;
}
