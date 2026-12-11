<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Job;

use SilverShop\ProductFeed\Registry\ChannelFeedRegistry;
use SilverShop\ProductFeed\Service\ProductFeedGenerator;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;
use Throwable;

/**
 * Recurring feed regeneration: writes every enabled channel's static file. One run is planned at a time,
 * {@code regenerate_interval_mins} after the last one started. This is the scheduling answer: the job owns feed
 * freshness so serving stays a zero-cost static-file read.
 *
 * It keeps itself going: each run plans the next one before it does its work, so the next one is there whatever
 * happens to this one. A database build starts it again when it is gone (never started, stopped by an error, or the
 * 1.0 job that only ran once), unless somebody paused it in the CMS. Only the queue has to be run from cron.
 *
 * Mirrors {@code silvershop-suite/stock-alerts}' {@code ScanStockAlertsJob}.
 */
class GenerateProductFeedJob extends AbstractQueuedJob
{
    use Configurable;

    /**
     * Minutes between regenerations. Default: nightly. 0 = never on its own (only when the task is run).
     */
    private static int $regenerate_interval_mins = 1440;

    /**
     * Finished runs are kept this long in the list of jobs, then removed.
     */
    private static int $keep_finished_days = 7;

    public function getTitle(): string
    {
        return _t(self::class . '.TITLE', 'Regenerate product feeds');
    }

    public function getJobType(): string
    {
        return QueuedJob::QUEUED;
    }

    public function process(): void
    {
        $this->currentStep++;

        // The next one first: then it is there whatever happens to this one. While this one runs it doesn't count.
        if (self::isEnabled() && !self::isWaiting()) {
            self::queueNext(self::minutesFromNow(self::interval()));
        }

        $generator = ProductFeedGenerator::create();
        $results = $generator->generateAll();

        if ($results === [] && $generator->getErrors() === []) {
            $this->addMessage('No channels enabled — nothing to generate.');
        }
        foreach ($results as $key => $result) {
            $this->addMessage(sprintf(
                'Generated "%s": %d item(s), %d left out because of an error → %s',
                $key,
                (int) $result['items'],
                (int) $result['skipped'],
                (string) $result['path']
            ), $result['skipped'] > 0 ? 'WARNING' : 'INFO');
        }
        foreach ($generator->getErrors() as $key => $error) {
            $this->addMessage(sprintf('"%s" could not be written, the previous file stays: %s', $key, $error), 'ERROR');
        }

        $this->cleanUp();
        $this->isComplete = true;
    }

    /**
     * Plan the next regeneration, unless one is already waiting (also when somebody paused it in the CMS), no channel
     * is enabled, or the interval is 0. With {@code $soon} it is due on the next run of the queue (a database build,
     * after a deploy); otherwise {@code regenerate_interval_mins} from now. Returns whether it planned one.
     */
    public static function scheduleNext(bool $soon = false): bool
    {
        if (!self::isEnabled() || self::isWaiting(QueuedJob::STATUS_PAUSED)) {
            return false;
        }
        self::queueNext($soon ? self::minutesFromNow(0) : self::minutesFromNow(self::interval()));

        return true;
    }

    /**
     * Whether a regeneration job is already queued or running.
     */
    public static function isScheduled(): bool
    {
        return QueuedJobDescriptor::get()
            ->filter([
                'Implementation' => self::class,
                'JobStatus' => [
                    QueuedJob::STATUS_NEW,
                    QueuedJob::STATUS_INIT,
                    QueuedJob::STATUS_RUN,
                    QueuedJob::STATUS_WAIT,
                    QueuedJob::STATUS_PAUSED,
                ],
            ])
            ->exists();
    }

    /**
     * Whether a run is still to come. One that is running doesn't count: it has planned the next one itself, and
     * while it does that it would only see itself.
     */
    private static function isWaiting(string ...$orStatus): bool
    {
        return QueuedJobDescriptor::get()
            ->filter([
                'Implementation' => self::class,
                'JobStatus' => [QueuedJob::STATUS_NEW, QueuedJob::STATUS_INIT, QueuedJob::STATUS_WAIT, ...$orStatus],
            ])
            ->exists();
    }

    private static function isEnabled(): bool
    {
        if (self::interval() < 1) {
            return false;
        }
        try {
            return ChannelFeedRegistry::create()->enabled() !== [];
        } catch (Throwable) {
            // A channel that can't be built is reported when the feeds are generated, not here.
            return true;
        }
    }

    private static function interval(): int
    {
        return max(0, (int) static::config()->get('regenerate_interval_mins'));
    }

    private static function queueNext(string $startAfter): void
    {
        // As nobody: the feed is for everybody, not for the one who planned it (a job runs as that person).
        QueuedJobService::singleton()->queueJob(new GenerateProductFeedJob(), $startAfter, 0);
    }

    private static function minutesFromNow(int $minutes): string
    {
        return date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() + $minutes * 60);
    }

    private function cleanUp(): void
    {
        $days = max(1, (int) static::config()->get('keep_finished_days'));
        $finished = QueuedJobDescriptor::get()->filter([
            'Implementation' => self::class,
            'JobStatus' => QueuedJob::STATUS_COMPLETE,
            'JobFinished:LessThan' => self::minutesFromNow(-$days * 24 * 60),
        ]);
        foreach ($finished->limit(100)->toArray() as $job) {
            $job->delete();
        }
    }
}
