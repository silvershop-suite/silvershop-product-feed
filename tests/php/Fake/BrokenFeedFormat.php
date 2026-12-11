<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Tests\Fake;

use SilverShop\ProductFeed\Format\ChannelFeed;
use SilverStripe\Dev\TestOnly;
use SilverStripe\SiteConfig\SiteConfig;

class BrokenFeedFormat extends FakeFeedFormat implements TestOnly
{
    public function renderHeader(SiteConfig $siteConfig, ChannelFeed $channel): string
    {
        throw new \RuntimeException('This channel is broken');
    }
}
