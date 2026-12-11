<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Tests\Fake;

use SilverShop\CatalogData\CatalogProductData;
use SilverShop\Model\Buyable;
use SilverStripe\Dev\TestOnly;

/**
 * Lets a test do something while an item is being written: read the file, or start a second generation.
 */
class WhileWritingChannelFeed extends FakeChannelFeed implements TestOnly
{
    /**
     * @var (callable(): void)|null
     */
    public static $whileWriting = null;

    public function mapItem(CatalogProductData $data, ?Buyable $buyable = null): array
    {
        if (self::$whileWriting) {
            (self::$whileWriting)();
        }

        return parent::mapItem($data, $buyable);
    }
}
