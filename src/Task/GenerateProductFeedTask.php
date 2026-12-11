<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Task;

use SilverShop\ProductFeed\Job\GenerateProductFeedJob;
use SilverShop\ProductFeed\Registry\ChannelFeedRegistry;
use SilverShop\ProductFeed\Service\ProductFeedGenerator;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * CLI / HTTP runner for feed generation — the same work the recurring {@link GenerateProductFeedJob} does, runnable
 * on demand. With no options it regenerates every enabled channel; {@code --channel=<key>} targets one registered
 * channel (enabled or not); {@code --schedule} (re-)arms the recurring job.
 *
 * It works the same from the command line and in the browser: the feed is always made the way a visitor who is not
 * logged in sees the shop ({@link \SilverShop\ProductFeed\Service\PublicView}). Exits with an error code when a
 * channel could not be written, so cron can report it.
 */
class GenerateProductFeedTask extends BuildTask
{
    protected static string $commandName = 'ProductFeed-Generate';

    protected string $title = 'Generate product feeds';

    protected static string $description =
        'Writes the static product-feed file(s). No options = all enabled channels; --channel=<key> targets one.';

    public function getOptions(): array
    {
        return [
            new InputOption('channel', null, InputOption::VALUE_REQUIRED, 'Generate only this channel key (e.g. google).'),
            new InputOption('schedule', null, InputOption::VALUE_NONE, 'Queue the recurring regeneration job if not already scheduled.'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        if ($input->getOption('schedule')) {
            $output->writeln(GenerateProductFeedJob::scheduleNext()
                ? 'Recurring regeneration job scheduled.'
                : 'Recurring regeneration job not scheduled: one is already waiting or paused, no channel is enabled, '
                    . 'or regenerate_interval_mins is 0.');
        }

        $generator = ProductFeedGenerator::create();
        $channelKey = (string) ($input->getOption('channel') ?? '');

        if ($channelKey !== '') {
            if (!ChannelFeedRegistry::create()->has($channelKey)) {
                $output->writeln(sprintf('Unknown channel "%s". Registered: %s', $channelKey, $this->registeredList()));
                return Command::FAILURE;
            }
            try {
                $result = $generator->generateChannel($channelKey);
            } catch (\Throwable $e) {
                $output->writeln(sprintf('"%s" could not be written, the previous file stays: %s', $channelKey, $e->getMessage()));
                return Command::FAILURE;
            }
            if ($result === null) {
                $output->writeln(sprintf('Channel "%s" could not be generated.', $channelKey));
                return Command::FAILURE;
            }
            $this->report($output, $channelKey, $result);
            return Command::SUCCESS;
        }

        $results = $generator->generateAll();
        $errors = $generator->getErrors();
        if ($results === [] && $errors === []) {
            $output->writeln('No channels enabled. Enable one in ChannelFeedRegistry.enabled_channels, or pass --channel=<key>.');
            return Command::SUCCESS;
        }
        foreach ($results as $key => $result) {
            $this->report($output, $key, $result);
        }
        foreach ($errors as $key => $error) {
            $output->writeln(sprintf('"%s" could not be written, the previous file stays: %s', $key, $error));
        }

        return $errors === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param array{channel: string, path: string, items: int, skipped: int} $result
     */
    private function report(PolyOutput $output, string $key, array $result): void
    {
        $output->writeln(sprintf('Generated "%s": %d item(s) → %s', $key, (int) $result['items'], (string) $result['path']));
        if ($result['skipped'] > 0) {
            $output->writeln(sprintf(
                '%d left out of "%s" because of an error, see the log.',
                (int) $result['skipped'],
                $key
            ));
        }
    }

    private function registeredList(): string
    {
        $keys = array_keys(ChannelFeedRegistry::create()->all());

        return $keys === [] ? '(none)' : implode(', ', $keys);
    }
}
