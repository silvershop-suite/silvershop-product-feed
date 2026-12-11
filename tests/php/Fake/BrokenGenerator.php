<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Tests\Fake;

use SilverShop\ProductFeed\Service\ProductFeedGenerator;
use SilverStripe\Dev\TestOnly;

class BrokenGenerator extends ProductFeedGenerator implements TestOnly
{
    public function generateAll(): array
    {
        throw new \LogicException('This generator is broken');
    }
}
