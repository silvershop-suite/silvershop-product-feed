<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Tests\Service;

use SilverShop\Currency\SimpleCurrencyService;
use SilverShop\Page\Product;
use SilverShop\ProductFeed\Service\ProductFeedGenerator;
use SilverShop\ProductFeed\Tests\Support\FeedFixtures;
use SilverShop\ProductFeed\Tests\Support\MemberPricesExtension;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;

/**
 * A feed is what any visitor sees: published products with their live prices, not a draft, not the price of the
 * customer group of whoever made it, not their currency, nothing that can't be bought or seen. From the command line
 * as well as from the browser.
 */
class PublicFeedTest extends SapphireTest
{
    use FeedFixtures;

    protected $usesDatabase = true;

    protected static $required_extensions = [
        Product::class => [MemberPricesExtension::class],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFeed();
    }

    protected function tearDown(): void
    {
        $this->tearDownFeed();
        parent::tearDown();
    }

    public function testFromTheCommandLine(): void
    {
        $this->product('MUG', 12.5);

        $results = $this->onCommandLine(static fn (): array => ProductFeedGenerator::create()->generateAll());

        $this->assertSame(1, $results['fake']['items']);
        $this->assertStringContainsString('ITEM id=MUG price=12.50 EUR avail=in_stock', $this->feed());
        $this->assertSame([], $this->log->errors);
    }

    public function testOnlyWhatIsLive(): void
    {
        $product = $this->product('MUG', 12.5, ['Title' => 'Mug']);
        $this->edit($product, ['BasePrice' => 9.0, 'Title' => 'Mug (new)'], false);
        $this->product('DRAFT', 20.0, [], false);
        $gone = $this->product('GONE', 20.0);
        $gone->doUnpublish();

        $this->onCommandLine(static fn (): array => ProductFeedGenerator::create()->generateAll());

        $feed = $this->feed();
        $this->assertStringContainsString('ITEM id=MUG price=12.50 EUR avail=in_stock sale= title=Mug link=', $feed);
        $this->assertStringNotContainsString('9.00', $feed);
        $this->assertStringNotContainsString('(new)', $feed);
        $this->assertStringNotContainsString('DRAFT', $feed);
        $this->assertStringNotContainsString('GONE', $feed);
    }

    public function testNotThePriceOfWhoeverMakesIt(): void
    {
        $this->product('MUG', 20.0);
        $this->product('MEMBERS-ONLY', 20.0);
        $this->logInAs($this->wholesaler());
        $this->assertEqualsWithDelta(10.0, Product::get()->filter('InternalItemID', 'MUG')->first()->sellingPrice(), 0.001);

        ProductFeedGenerator::create()->generateAll();

        $feed = $this->feed();
        $this->assertStringContainsString('ITEM id=MUG price=20.00 EUR avail=in_stock sale= ', $feed, 'Not the wholesale price.');
        $this->assertStringNotContainsString('MEMBERS-ONLY', $feed, 'A visitor can\'t buy it.');
        $this->assertSame('wholesale@example.com', Security::getCurrentUser()?->Email, 'Still logged in afterwards.');
    }

    public function testNotTheCurrencyOfWhoeverMakesIt(): void
    {
        Config::modify()->set(SimpleCurrencyService::class, 'exchange_rates', ['USD' => 2.0]);
        $this->product('MUG', 20.0);

        // The task started in the browser by somebody who looked at the shop in dollars.
        $request = new HTTPRequest('GET', '/dev/tasks/ProductFeed-Generate');
        $request->setSession(new Session(['SilverShop' => ['activeCurrency' => 'USD']]));
        $controller = Controller::create();
        $controller->setRequest($request);
        $controller->pushCurrent();
        Injector::inst()->registerService($request, HTTPRequest::class);
        try {
            $this->assertEqualsWithDelta(40.0, Product::get()->first()->sellingPrice(), 0.001, 'They see dollars.');
            ProductFeedGenerator::create()->generateAll();
            $this->assertSame($request, Injector::inst()->get(HTTPRequest::class), 'Their request is back.');
        } finally {
            $controller->popCurrent();
        }

        $this->assertStringContainsString('ITEM id=MUG price=20.00 EUR avail=in_stock sale= ', $this->feed());
    }

    public function testNotWhatOnlyMembersMaySee(): void
    {
        $this->product('MUG', 20.0);
        $this->product('SECRET', 20.0, ['CanViewType' => 'LoggedInUsers']);
        $this->logInWithPermission('ADMIN');

        ProductFeedGenerator::create()->generateAll();

        $this->assertStringContainsString('MUG', $this->feed());
        $this->assertStringNotContainsString('SECRET', $this->feed());
    }

    public function testLinksKeepTheAddressOfTheSite(): void
    {
        Config::modify()->set(Director::class, 'alternate_base_url', null);
        Config::modify()->set(Director::class, 'default_base_url', 'https://shop.example/');
        $this->product('MUG', 20.0, ['URLSegment' => 'mug']);

        // From cron: no host from a web server, the address comes from SS_BASE_URL.
        $host = $_SERVER['HTTP_HOST'] ?? null;
        unset($_SERVER['HTTP_HOST']);
        try {
            $this->onCommandLine(static fn (): array => ProductFeedGenerator::create()->generateAll());
        } finally {
            if ($host !== null) {
                $_SERVER['HTTP_HOST'] = $host;
            }
        }

        $this->assertStringContainsString('link=https://shop.example/mug', $this->feed());
    }

    public function testVariationsWithTheirLivePrices(): void
    {
        $product = $this->product('TEE', 20.0);
        $this->variation($product, 'TEE-S', 21.0);
        $this->variation($product, 'TEE-L', 23.0);

        $this->onCommandLine(static fn (): array => ProductFeedGenerator::create()->generateAll());

        $feed = $this->feed();
        $this->assertStringContainsString('ITEM id=TEE-S price=21.00 EUR', $feed);
        $this->assertStringContainsString('ITEM id=TEE-L price=23.00 EUR', $feed);
        $this->assertStringNotContainsString('id=TEE ', $feed);
    }

    private function wholesaler(): Member
    {
        $group = Group::create(['Title' => 'Wholesale', 'Code' => 'wholesale']);
        $group->write();
        $member = Member::create(['FirstName' => 'Wholesale', 'Email' => 'wholesale@example.com']);
        $member->write();
        $member->Groups()->add($group);

        return $member;
    }
}
