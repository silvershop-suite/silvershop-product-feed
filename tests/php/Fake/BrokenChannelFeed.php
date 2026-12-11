<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Tests\Fake;

use SilverShop\ProductFeed\Format\FeedFormat;
use SilverStripe\Dev\TestOnly;

/**
 * A channel that can't be written: its format fails on the header.
 */
class BrokenChannelFeed extends FakeChannelFeed implements TestOnly
{
    public function getChannelKey(): string
    {
        return 'broken';
    }

    public function getFormat(): FeedFormat
    {
        return new BrokenFeedFormat();
    }
}
