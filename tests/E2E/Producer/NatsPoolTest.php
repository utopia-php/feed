<?php

declare(strict_types=1);

namespace Utopia\Feed\Tests\E2E\Producer;

use Utopia\Feed\Tests\E2E\Support\UsesNatsPool;
use Utopia\Feed\Tests\Producer\Base;

class NatsPoolTest extends Base
{
    use UsesNatsPool;
}
