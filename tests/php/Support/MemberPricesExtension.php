<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Tests\Support;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Security\Security;

/**
 * What a shop with customer groups does (silvershop/discounts' specific prices, a B2B module): a lower price for
 * the members of a group, and products that only members may buy.
 *
 * @extends Extension<\SilverShop\Page\Product>
 */
class MemberPricesExtension extends Extension implements TestOnly
{
    public function updateSellingPrice(int|float &$price): void
    {
        $member = Security::getCurrentUser();
        if ($member && $member->inGroup('wholesale')) {
            $price = $price / 2;
        }
    }

    public function canPurchase($member = null, int $quantity = 1): bool
    {
        // Core takes the lowest answer, so "no opinion" is true.
        return !str_starts_with((string) $this->getOwner()->InternalItemID, 'MEMBERS-')
            || Security::getCurrentUser() !== null;
    }
}
