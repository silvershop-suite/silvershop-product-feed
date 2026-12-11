<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Service;

use Psr\Log\LoggerInterface;
use RuntimeException;
use SilverShop\CatalogData\CatalogProductDataFactory;
use SilverShop\Model\Buyable;
use SilverShop\Page\Product;
use SilverShop\ProductFeed\Format\ChannelFeed;
use SilverShop\ProductFeed\Format\FeedFormat;
use SilverShop\ProductFeed\Registry\ChannelFeedRegistry;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The feed engine: iterate the selected buyables → normalise each through {@link CatalogProductDataFactory} → map
 * via the channel → serialise via its {@link \SilverShop\ProductFeed\Format\FeedFormat} → stream to a static file
 * written in one go (a temporary file of its own, renamed into place when it is complete). This is the
 * {@code viva-shopping-feeds} generator re-grounded on the suite: the connector supplies the field map + format, the
 * core owns selection, iteration, memory discipline, file IO and scheduling.
 *
 * Memory discipline for large catalogues: products are processed in ID chunks and {@link DataObject::reset()} is
 * called after each chunk so the ORM's identity/field caches don't grow unbounded. The whole run happens the way a
 * visitor sees the shop ({@link PublicView}): on the configured reading stage (Live by default), with a request of its
 * own and nobody logged in, from the command line as well as from the browser.
 *
 * Something that goes wrong is logged and doesn't stop the rest: a product that can't be added is left out of that
 * feed, a channel that can't be written keeps its previous file and the other channels are still written.
 */
class ProductFeedGenerator
{
    use Injectable;
    use Configurable;

    /**
     * Directory the static feed files are written to, relative to the public web root (falling back to the base
     * folder when there is no {@code public/} web root).
     */
    private static string $output_dir = 'feeds';

    /**
     * How many products to load per chunk before resetting the ORM caches. Bounds peak memory on big catalogues.
     */
    private static int $chunk_size = 100;

    private readonly ChannelFeedRegistry $registry;

    private readonly ProductFeedSelector $selector;

    private readonly CatalogProductDataFactory $factory;

    /**
     * What went wrong in the last {@see self::generateAll()}, by channel key.
     *
     * @var array<string, string>
     */
    private array $errors = [];

    public function __construct(
        ?ChannelFeedRegistry $registry = null,
        ?ProductFeedSelector $selector = null,
        ?CatalogProductDataFactory $factory = null,
    ) {
        $this->registry = $registry ?? ChannelFeedRegistry::create();
        $this->selector = $selector ?? ProductFeedSelector::create();
        $this->factory = $factory ?? CatalogProductDataFactory::create();
    }

    /**
     * Generate one channel's feed to disk and return a result describing the write: how many items are in it and how
     * many were left out because of an error. The file is replaced in one go, so a reader always gets a complete file:
     * the previous one, or the new one. When it can't be written at all this throws, and the previous file stays.
     *
     * @return array{channel: string, path: string, items: int, skipped: int}
     */
    public function generate(ChannelFeed $channel): array
    {
        $this->ensureOutputDir();

        $finalPath = $this->filePathFor($channel);
        $this->removeOldTempFiles($finalPath);
        [$tempPath, $handle] = $this->openTempFile($finalPath);

        try {
            $counts = PublicView::run(
                fn (): array => $this->stream($channel, $handle),
                $this->selector->readingStage()
            );
            if (fflush($handle) === false) {
                throw new RuntimeException(sprintf('product-feed: cannot write "%s".', $tempPath));
            }
            fclose($handle);
            $handle = null;

            if (!rename($tempPath, $finalPath)) {
                throw new RuntimeException(sprintf('product-feed: cannot move the generated feed into "%s".', $finalPath));
            }
        } catch (\Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            @unlink($tempPath);
            throw $e;
        }

        return [
            'channel' => $channel->getChannelKey(),
            'path' => $finalPath,
            'items' => $counts['items'],
            'skipped' => $counts['skipped'],
        ];
    }

    /**
     * Generate a feed for every enabled channel. A channel that can't be written is logged and left out of the result
     * ({@see self::getErrors()}); the others are still written.
     *
     * @return array<string, array{channel: string, path: string, items: int, skipped: int}>
     */
    public function generateAll(): array
    {
        $this->errors = [];
        $results = [];
        foreach ($this->registry->enabled() as $key => $channel) {
            try {
                $results[$key] = $this->generate($channel);
            } catch (\Throwable $e) {
                $this->errors[$key] = $e->getMessage();
                $this->logError(sprintf('the "%s" feed could not be written, the previous file stays', $key), $e);
            }
        }

        return $results;
    }

    /**
     * What went wrong in the last {@see self::generateAll()}: channel key => message. Empty when all went well.
     *
     * @return array<string, string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Generate one named channel (enabled or not — the CLI task can target any registered channel). Returns null
     * when the key is not registered.
     *
     * @return array{channel: string, path: string, items: int, skipped: int}|null
     */
    public function generateChannel(string $key): ?array
    {
        $channel = $this->registry->get($key);

        return $channel ? $this->generate($channel) : null;
    }

    /**
     * Absolute path of the static file for a channel (whether or not it has been generated yet).
     */
    public function filePathFor(ChannelFeed $channel): string
    {
        return $this->outputDir() . '/' . $channel->getFileName();
    }

    /**
     * Absolute path of the output directory. {@code output_dir} is normally relative to the public web root; an
     * absolute value (leading {@code /}) is used as-is.
     */
    public function outputDir(): string
    {
        $dir = (string) static::config()->get('output_dir');
        if ($dir !== '' && str_starts_with($dir, '/')) {
            return rtrim($dir, '/');
        }

        $base = Director::publicFolder() ?: Director::baseFolder();
        $dir = trim($dir, '/');

        return rtrim($base, '/') . ($dir !== '' ? '/' . $dir : '');
    }

    /**
     * Stream the whole feed into an open file handle: header, one block per eligible buyable (chunked for memory),
     * footer. A buyable that can't be added is logged and left out; the rest go on. Returns how many items were
     * written and how many were left out.
     *
     * @param resource $handle
     * @return array{items: int, skipped: int}
     */
    private function stream(ChannelFeed $channel, $handle): array
    {
        $format = $channel->getFormat();
        $siteConfig = SiteConfig::current_site_config();

        $this->write($handle, $format->renderHeader($siteConfig, $channel));

        $items = 0;
        $skipped = 0;
        $chunkSize = max(1, (int) static::config()->get('chunk_size'));
        $productIds = $this->selector->eligibleProducts($siteConfig)->sort('ID')->column('ID');

        foreach (array_chunk($productIds, $chunkSize) as $chunk) {
            $products = Product::get()->byIDs($chunk)->sort('ID');
            foreach ($products as $product) {
                try {
                    $buyables = $this->selector->isVisible($product) ? $this->selector->buyablesFor($product) : [];
                } catch (\Throwable $e) {
                    $skipped++;
                    $this->logError($this->describe($channel, $product), $e);
                    continue;
                }
                foreach ($buyables as $buyable) {
                    try {
                        $block = $this->selector->isEligible($buyable, $siteConfig)
                            ? $this->renderItem($channel, $format, $buyable)
                            : '';
                    } catch (\Throwable $e) {
                        $skipped++;
                        $this->logError($this->describe($channel, $buyable), $e);
                        continue;
                    }
                    if ($block !== '') {
                        $this->write($handle, $block);
                        $items++;
                    }
                }
            }
            // Keep ORM caches bounded across a large catalogue.
            DataObject::reset();
        }

        $this->write($handle, $format->renderFooter());

        return ['items' => $items, 'skipped' => $skipped];
    }

    /**
     * @param resource $handle
     */
    private function write($handle, string $text): void
    {
        if ($text !== '' && fwrite($handle, $text) === false) {
            throw new RuntimeException('product-feed: cannot write the feed file (is the disk full?).');
        }
    }

    private function renderItem(ChannelFeed $channel, FeedFormat $format, Buyable $buyable): string
    {
        $data = $this->factory->forBuyable($buyable);
        $mapped = $channel->mapItem($data, $buyable);
        if ($mapped === []) {
            return '';
        }

        return $format->renderItem($mapped);
    }

    private function describe(ChannelFeed $channel, Buyable|Product $record): string
    {
        return sprintf(
            '%s #%d was left out of the "%s" feed',
            $record instanceof Product ? 'product' : 'variation',
            $record instanceof DataObject ? (int) $record->ID : 0,
            $channel->getChannelKey()
        );
    }

    private function logError(string $message, \Throwable $error): void
    {
        Injector::inst()->get(LoggerInterface::class)->error(
            'Product feed: ' . $message . ': ' . $error->getMessage(),
            ['exception' => $error]
        );
    }

    /**
     * A temporary file of its own next to the feed, hidden (a dot file), so two generations at the same moment (the
     * nightly job and somebody running the task) never write into the same file.
     *
     * @return array{0: string, 1: resource}
     */
    private function openTempFile(string $finalPath): array
    {
        $dir = dirname($finalPath);
        $name = basename($finalPath);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $tempPath = $dir . '/.' . $name . '.' . bin2hex(random_bytes(6)) . '.tmp';
            $handle = @fopen($tempPath, 'x');
            if ($handle !== false) {
                return [$tempPath, $handle];
            }
        }

        throw new RuntimeException(sprintf('product-feed: cannot open a file for writing in "%s".', $dir));
    }

    /**
     * Temporary files of this feed that a run left behind when it was stopped hard (out of memory, a deploy). Only
     * ones older than a day, so a generation that is still running keeps its file.
     */
    private function removeOldTempFiles(string $finalPath): void
    {
        $pattern = dirname($finalPath) . '/.' . basename($finalPath) . '.*.tmp';
        foreach (glob($pattern) ?: [] as $file) {
            $modified = @filemtime($file);
            if ($modified !== false && $modified < time() - 86400) {
                @unlink($file);
            }
        }
    }

    private function ensureOutputDir(): void
    {
        $dir = $this->outputDir();
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('product-feed: cannot create the output directory "%s".', $dir));
        }
    }
}
