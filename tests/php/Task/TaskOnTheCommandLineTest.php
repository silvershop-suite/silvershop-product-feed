<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Tests\Task;

use SilverShop\ProductFeed\Job\GenerateProductFeedJob;
use SilverShop\ProductFeed\Registry\ChannelFeedRegistry;
use SilverShop\ProductFeed\Task\GenerateProductFeedTask;
use SilverShop\ProductFeed\Tests\Fake\BrokenChannelFeed;
use SilverShop\ProductFeed\Tests\Fake\FakeChannelFeed;
use SilverShop\ProductFeed\Tests\Support\FeedFixtures;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * `sake tasks:ProductFeed-Generate` from cron: it works without a browser, and says so when a channel failed.
 */
class TaskOnTheCommandLineTest extends SapphireTest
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
        $this->tearDownFeed();
        parent::tearDown();
    }

    public function testItWorksFromCron(): void
    {
        $this->product('MUG', 12.5);

        $output = $this->onCommandLine(fn (): string => $this->runTask([]));

        $this->assertStringContainsString('Generated "fake": 1 item(s)', $output);
        $this->assertStringContainsString('ITEM id=MUG price=12.50 EUR', $this->feed());
    }

    public function testOneChannelFromCron(): void
    {
        $this->product('MUG', 12.5);

        $this->onCommandLine(fn (): string => $this->runTask(['--channel' => 'fake']));

        $this->assertStringContainsString('ITEM id=MUG price=12.50 EUR', $this->feed());
    }

    public function testItSaysWhenAChannelCouldNotBeWritten(): void
    {
        Config::modify()->set(ChannelFeedRegistry::class, 'channels', [
            'broken' => BrokenChannelFeed::class,
            'fake' => FakeChannelFeed::class,
        ]);
        Config::modify()->set(ChannelFeedRegistry::class, 'enabled_channels', ['broken', 'fake']);

        $output = $this->onCommandLine(fn (): string => $this->runTask([], Command::FAILURE));

        $this->assertStringContainsString('"broken" could not be written, the previous file stays', $output);
        $this->assertStringContainsString('Generated "fake"', $output);
    }

    public function testScheduleOnceAsNobody(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->runTask(['--schedule' => true]);
        $this->runTask(['--schedule' => true]);

        $jobs = $this->jobs(GenerateProductFeedJob::class);
        $this->assertCount(1, $jobs);
        $this->assertSame(0, (int) $jobs[0]->RunAsID);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runTask(array $options, int $expected = Command::SUCCESS): string
    {
        $task = GenerateProductFeedTask::create();
        $buffer = new BufferedOutput();
        $output = new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: $buffer);
        $input = new ArrayInput($options, new InputDefinition($task->getOptions()));
        $this->assertSame($expected, $task->run($input, $output));

        return $buffer->fetch();
    }
}
