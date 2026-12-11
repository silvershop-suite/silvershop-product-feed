<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Tests\Support;

use PHPUnit\Framework\Assert;
use Psr\Log\LoggerInterface;
use SilverShop\Extension\ShopConfigExtension;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\ProductFeed\Registry\ChannelFeedRegistry;
use SilverShop\ProductFeed\Service\ProductFeedGenerator;
use SilverShop\ProductFeed\Tests\Fake\FakeChannelFeed;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Versioned\Versioned;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * Published products, the feed in a folder of its own, and the queue the way a cron job runs it.
 */
trait FeedFixtures
{
    protected TestLogger $log;

    protected string $feedDir = '';

    protected function setUpFeed(): void
    {
        $this->log = new TestLogger();
        Injector::inst()->registerService($this->log, LoggerInterface::class);

        Config::modify()->set(Product::class, 'global_allow_purchase', true);
        Config::modify()->set(ShopConfigExtension::class, 'base_currency', 'EUR');
        Config::modify()->set(ChannelFeedRegistry::class, 'channels', ['fake' => FakeChannelFeed::class]);
        Config::modify()->set(ChannelFeedRegistry::class, 'enabled_channels', ['fake']);

        $this->feedDir = sys_get_temp_dir() . '/pf-' . bin2hex(random_bytes(6));
        Config::modify()->set(ProductFeedGenerator::class, 'output_dir', $this->feedDir);
    }

    protected function tearDownFeed(): void
    {
        if ($this->feedDir !== '' && is_dir($this->feedDir)) {
            foreach (scandir($this->feedDir) ?: [] as $file) {
                if ($file !== '.' && $file !== '..') {
                    unlink($this->feedDir . '/' . $file);
                }
            }
            rmdir($this->feedDir);
        }
    }

    protected function feed(string $file = 'fake.txt'): string
    {
        $path = $this->feedDir . '/' . $file;

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * The files in the feed folder, the hidden ones included.
     *
     * @return list<string>
     */
    protected function filesInFeedDir(): array
    {
        return array_values(array_diff(scandir($this->feedDir) ?: [], ['.', '..']));
    }

    /**
     * A product the way the CMS makes one: saved as a draft, then published.
     *
     * @param array<string, mixed> $fields
     */
    protected function product(string $sku, float $price = 50.0, array $fields = [], bool $publish = true): Product
    {
        return $this->onDraft(static function () use ($sku, $price, $fields, $publish): Product {
            $product = Product::create();
            $product->Title = 'Product ' . $sku;
            $product->InternalItemID = $sku;
            $product->BasePrice = $price;
            $product->AllowPurchase = true;
            foreach ($fields as $name => $value) {
                $product->setField($name, $value);
            }
            $product->write();
            if ($publish) {
                $product->publishSingle();
            }

            return $product;
        });
    }

    protected function variation(Product $product, string $sku, float $price): Variation
    {
        return $this->onDraft(static function () use ($product, $sku, $price): Variation {
            $variation = Variation::create();
            $variation->ProductID = $product->ID;
            $variation->InternalItemID = $sku;
            $variation->Price = $price;
            $variation->write();

            return $variation;
        });
    }

    /**
     * Change a product in the CMS: on the draft, and published when asked.
     *
     * @param array<string, mixed> $fields
     */
    protected function edit(Product $product, array $fields, bool $publish = true): void
    {
        $this->onDraft(static function () use ($product, $fields, $publish): void {
            $draft = Versioned::get_by_stage(Product::class, Versioned::DRAFT)->byID($product->ID);
            foreach ($fields as $name => $value) {
                $draft->setField($name, $value);
            }
            $draft->write();
            if ($publish) {
                $draft->publishSingle();
            }
        });
    }

    protected function onDraft(callable $callback): mixed
    {
        return Versioned::withVersionedMode(static function () use ($callback): mixed {
            Versioned::set_stage(Versioned::DRAFT);

            return $callback();
        });
    }

    /**
     * Every job that is due, the way `sake tasks:ProcessJobQueueTask` runs them from cron.
     */
    protected function runQueue(): void
    {
        $this->onCommandLine(static function (): void {
            $service = QueuedJobService::singleton();
            while ($job = $service->getNextPendingJob(QueuedJob::QUEUED)) {
                ob_start();
                $service->runJob($job->ID);
                ob_end_clean();
            }
        });
    }

    /**
     * Without the controller and the request that a test always has, and a cron job never. On the draft site, the
     * way a task started at dev/tasks works: what is fed must still be what is live.
     */
    protected function onCommandLine(callable $callback): mixed
    {
        $injector = Injector::inst();
        $controllers = [];
        while ($controller = Controller::curr()) {
            $controllers[] = $controller;
            $controller->popCurrent();
        }
        $request = $injector->has(HTTPRequest::class) ? $injector->get(HTTPRequest::class) : null;
        $injector->unregisterNamedObject(HTTPRequest::class);

        try {
            $result = $this->onDraft($callback);
        } finally {
            $isLeftBehind = $injector->has(HTTPRequest::class) || Controller::curr() !== null;
            if ($request) {
                $injector->registerService($request, HTTPRequest::class);
            }
            foreach (array_reverse($controllers) as $controller) {
                $controller->pushCurrent();
            }
        }
        Assert::assertFalse($isLeftBehind, 'No request or controller is left behind for the other jobs.');

        return $result;
    }

    /**
     * @return list<QueuedJobDescriptor>
     */
    protected function jobs(string $class, string $status = QueuedJob::STATUS_NEW): array
    {
        return QueuedJobDescriptor::get()
            ->filter(['Implementation' => $class, 'JobStatus' => $status])
            ->sort('ID')
            ->toArray();
    }
}
