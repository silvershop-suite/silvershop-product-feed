<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Tests\Service;

use SilverShop\ProductFeed\Registry\ChannelFeedRegistry;
use SilverShop\ProductFeed\Service\ProductFeedGenerator;
use SilverShop\ProductFeed\Tests\Fake\BrokenChannelFeed;
use SilverShop\ProductFeed\Tests\Fake\FakeChannelFeed;
use SilverShop\ProductFeed\Tests\Fake\WhileWritingChannelFeed;
use SilverShop\ProductFeed\Tests\Support\FeedFixtures;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

/**
 * Something that goes wrong is logged and doesn't take the rest with it, and a reader of a feed file always gets a
 * complete one.
 */
class FeedFileTest extends SapphireTest
{
    use FeedFixtures;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFeed();
    }

    protected function tearDown(): void
    {
        WhileWritingChannelFeed::$whileWriting = null;
        $this->tearDownFeed();
        parent::tearDown();
    }

    public function testOneBadProductDoesNotStopTheRest(): void
    {
        $this->product('A-1');
        $bad = $this->product('BAD-1');
        $this->product('C-1');

        $results = ProductFeedGenerator::create()->generateAll();

        $feed = $this->feed();
        $this->assertStringContainsString('id=A-1 ', $feed);
        $this->assertStringContainsString('id=C-1 ', $feed);
        $this->assertStringNotContainsString('BAD-1', $feed);
        $this->assertStringEndsWith("<<FOOT>>\n", $feed);
        $this->assertSame(2, $results['fake']['items']);
        $this->assertSame(1, $results['fake']['skipped']);
        $this->assertCount(1, $this->log->errors);
        $this->assertStringContainsString(sprintf('product #%d was left out of the "fake" feed', $bad->ID), $this->log->errors[0]);
    }

    public function testOneBadChannelDoesNotStopTheOthers(): void
    {
        Config::modify()->set(ChannelFeedRegistry::class, 'channels', [
            'broken' => BrokenChannelFeed::class,
            'fake' => FakeChannelFeed::class,
        ]);
        Config::modify()->set(ChannelFeedRegistry::class, 'enabled_channels', ['broken', 'fake']);
        mkdir($this->feedDir);
        file_put_contents($this->feedDir . '/broken.txt', "yesterday's complete feed\n");
        $this->product('A-1');

        $generator = ProductFeedGenerator::create();
        $results = $generator->generateAll();

        $this->assertSame(['fake'], array_keys($results));
        $this->assertStringContainsString('id=A-1 ', $this->feed());
        $this->assertSame("yesterday's complete feed\n", $this->feed('broken.txt'), 'The previous file stays.');
        $this->assertSame(['broken'], array_keys($generator->getErrors()));
        $this->assertCount(1, $this->log->errors);
        $this->assertSame(['broken.txt', 'fake.txt'], $this->sortedFiles(), 'Nothing half-written is left.');
    }

    public function testAReaderAlwaysGetsACompleteFile(): void
    {
        mkdir($this->feedDir);
        file_put_contents($this->feedDir . '/fake.txt', "<<HEAD>>\nyesterday\n<<FOOT>>\n");
        $this->useWhileWritingChannel();
        $this->product('A-1');
        $this->product('B-1');
        $seen = [];
        WhileWritingChannelFeed::$whileWriting = function () use (&$seen): void {
            $seen[] = $this->feed();
        };

        ProductFeedGenerator::create()->generateAll();

        $this->assertSame(["<<HEAD>>\nyesterday\n<<FOOT>>\n", "<<HEAD>>\nyesterday\n<<FOOT>>\n"], $seen);
        $this->assertStringContainsString('id=B-1 ', $this->feed());
        $this->assertSame(['fake.txt'], $this->sortedFiles());
    }

    public function testTwoAtTheSameMomentEachWriteAWholeFile(): void
    {
        $this->useWhileWritingChannel();
        $this->product('A-1');
        $this->product('B-1');
        // The nightly job starts while somebody runs the task.
        WhileWritingChannelFeed::$whileWriting = static function (): void {
            WhileWritingChannelFeed::$whileWriting = null;
            ProductFeedGenerator::create()->generateAll();
        };

        $generator = ProductFeedGenerator::create();
        $results = $generator->generateAll();

        $this->assertSame([], $generator->getErrors());
        $this->assertSame(2, $results['fake']['items']);
        $feed = $this->feed();
        $this->assertSame(1, substr_count($feed, '<<HEAD'));
        $this->assertSame(1, substr_count($feed, '<<FOOT>>'));
        $this->assertSame(1, substr_count($feed, 'id=A-1 '));
        $this->assertSame(1, substr_count($feed, 'id=B-1 '));
        $this->assertStringEndsWith("<<FOOT>>\n", $feed);
        $this->assertSame(['fake.txt'], $this->sortedFiles());
    }

    public function testTheFileCanBeReadByTheWebServer(): void
    {
        $this->product('A-1');
        ProductFeedGenerator::create()->generateAll();

        $this->assertSame(0o644 & ~umask(), fileperms($this->feedDir . '/fake.txt') & 0o644);
    }

    private function useWhileWritingChannel(): void
    {
        Config::modify()->set(ChannelFeedRegistry::class, 'channels', ['fake' => WhileWritingChannelFeed::class]);
    }

    /**
     * @return list<string>
     */
    private function sortedFiles(): array
    {
        $files = $this->filesInFeedDir();
        sort($files);

        return $files;
    }
}
