<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Tests\Job;

use SilverShop\ProductFeed\Job\GenerateProductFeedJob;
use SilverShop\ProductFeed\Registry\ChannelFeedRegistry;
use SilverShop\ProductFeed\Service\ProductFeedGenerator;
use SilverShop\ProductFeed\Tests\Fake\BrokenGenerator;
use SilverShop\ProductFeed\Tests\Support\FeedFixtures;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\SiteConfig\SiteConfig;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJob;

/**
 * The feed is renewed again and again from cron, there is never more than one run to come, and a database build
 * starts it again when it is gone. In 1.0 the job planned the next one while it was running itself, saw itself, and
 * planned nothing: the feed was renewed once.
 */
class FeedKeepsRepeatingTest extends SapphireTest
{
    use FeedFixtures;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFeed();
        DBDatetime::set_mock_now('2026-12-11 02:00:00');
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        $this->tearDownFeed();
        parent::tearDown();
    }

    public function testItKeepsRepeating(): void
    {
        GenerateProductFeedJob::scheduleNext();
        // Cron runs the queue every minute: each round a minute after the one before was due.
        foreach (['2026-12-12 02:01', '2026-12-13 02:02', '2026-12-14 02:03', '2026-12-15 02:04'] as $round => $time) {
            $this->assertCount(1, $this->jobs(GenerateProductFeedJob::class), "One to come before round $round.");
            DBDatetime::set_mock_now("$time:00");
            $this->runQueue();
            $this->assertCount($round + 1, $this->jobs(GenerateProductFeedJob::class, QueuedJob::STATUS_COMPLETE));
        }

        $next = $this->jobs(GenerateProductFeedJob::class);
        $this->assertCount(1, $next);
        $this->assertSame('2026-12-16 02:04:00', $next[0]->StartAfter);
    }

    public function testTheFeedIsRenewedEveryRound(): void
    {
        $product = $this->product('MUG', 10.0);
        GenerateProductFeedJob::scheduleNext();

        foreach (['2026-12-12 02:01' => 11.0, '2026-12-13 02:02' => 12.0, '2026-12-14 02:03' => 13.0] as $time => $price) {
            $this->edit($product, ['BasePrice' => $price]);
            DBDatetime::set_mock_now("$time:00");
            $this->runQueue();
            $this->assertStringContainsString(
                sprintf('ITEM id=MUG price=%.2f EUR', $price),
                $this->feed(),
                "The price of $time is in the feed."
            );
        }
        $this->assertSame([], $this->log->errors);
    }

    public function testItGoesOnAfterOneThatBroke(): void
    {
        Injector::inst()->load([ProductFeedGenerator::class => ['class' => BrokenGenerator::class]]);
        GenerateProductFeedJob::scheduleNext();
        $job = $this->jobs(GenerateProductFeedJob::class)[0];
        DBDatetime::set_mock_now('2026-12-12 02:01:00');
        $this->runQueue();

        $this->assertNotSame(QueuedJob::STATUS_COMPLETE, QueuedJobDescriptor::get()->byID($job->ID)->JobStatus);
        $this->assertCount(1, $this->jobs(GenerateProductFeedJob::class), 'The next one is there.');
    }

    public function testTwoAtOnceBecomeOneAgain(): void
    {
        GenerateProductFeedJob::scheduleNext();
        QueuedJobDescriptor::get()->filter('Implementation', GenerateProductFeedJob::class)->first()->duplicate();
        $this->assertCount(2, $this->jobs(GenerateProductFeedJob::class));

        DBDatetime::set_mock_now('2026-12-12 02:01:00');
        $this->runQueue();
        $this->assertCount(1, $this->jobs(GenerateProductFeedJob::class));
    }

    public function testFinishedRunsDoNotPileUp(): void
    {
        GenerateProductFeedJob::scheduleNext();
        foreach (['2026-12-12 02:01', '2026-12-13 02:02', '2026-12-20 02:03', '2027-01-05 02:04'] as $time) {
            DBDatetime::set_mock_now("$time:00");
            $this->runQueue();
        }

        $this->assertCount(1, $this->jobs(GenerateProductFeedJob::class, QueuedJob::STATUS_COMPLETE));
        $this->assertCount(1, $this->jobs(GenerateProductFeedJob::class));
    }

    public function testItStartsOnABuild(): void
    {
        $this->build();
        $this->build();

        $jobs = $this->jobs(GenerateProductFeedJob::class);
        $this->assertCount(1, $jobs);
        $this->assertSame('2026-12-11 02:00:00', $jobs[0]->StartAfter, 'Due on the next run of the queue.');
    }

    public function testAStoppedOneStartsAgainOnABuild(): void
    {
        GenerateProductFeedJob::scheduleNext();
        $job = $this->jobs(GenerateProductFeedJob::class)[0];
        $job->JobStatus = QueuedJob::STATUS_BROKEN;
        $job->write();

        $this->build();
        $this->assertCount(1, $this->jobs(GenerateProductFeedJob::class));
    }

    public function testAPausedOneStaysPaused(): void
    {
        GenerateProductFeedJob::scheduleNext();
        $this->jobs(GenerateProductFeedJob::class)[0]->pause(true);

        $this->build();
        $this->assertFalse(GenerateProductFeedJob::scheduleNext());
        $this->assertCount(0, $this->jobs(GenerateProductFeedJob::class));
        $this->assertCount(1, $this->jobs(GenerateProductFeedJob::class, QueuedJob::STATUS_PAUSED));
    }

    public function testNotWithoutAChannelOrAnInterval(): void
    {
        Config::modify()->set(ChannelFeedRegistry::class, 'enabled_channels', []);
        $this->build();
        $this->assertFalse(GenerateProductFeedJob::scheduleNext());

        Config::modify()->set(ChannelFeedRegistry::class, 'enabled_channels', ['fake']);
        Config::modify()->set(GenerateProductFeedJob::class, 'regenerate_interval_mins', 0);
        $this->assertFalse(GenerateProductFeedJob::scheduleNext());

        $this->assertCount(0, $this->jobs(GenerateProductFeedJob::class));
    }

    public function testItRunsAsNobody(): void
    {
        $this->logInWithPermission('ADMIN');
        GenerateProductFeedJob::scheduleNext();
        $this->assertSame(0, (int) $this->jobs(GenerateProductFeedJob::class)[0]->RunAsID);

        DBDatetime::set_mock_now('2026-12-12 02:01:00');
        $this->runQueue();
        $this->assertSame(0, (int) $this->jobs(GenerateProductFeedJob::class)[0]->RunAsID);
    }

    private function build(): void
    {
        ob_start();
        try {
            SiteConfig::singleton()->requireDefaultRecords();
        } finally {
            ob_end_clean();
        }
    }
}
