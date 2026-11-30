<?php

declare(strict_types=1);

namespace Semitexa\Workflow\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\OrmManager;
use Semitexa\Update\Context\DataPatchContext;
use Semitexa\Workflow\Application\Job\Workflow\WorkflowSideEffectRetryJob;
use Semitexa\Workflow\Application\Job\Workflow\WorkflowTimeoutJob;
use Semitexa\Workflow\Application\Update\MoveWorkflowJobsToJobFolder;

/**
 * A run queued before the jobs moved holds a class name that no longer exists;
 * after the patch it names the class that runs it. On the orm:sync'ed MySQL
 * table, inside a transaction rolled back at the end.
 */
final class MoveWorkflowJobsToJobFolderTest extends TestCase
{
    private OrmManager $orm;

    protected function setUp(): void
    {
        $this->orm = new OrmManager();
        self::assertSame('mysql', $this->orm->getDriver(), 'bin/semitexa test:run runs on MySQL');
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function a_run_queued_under_an_old_name_gets_the_new_one_and_others_stay(): void
    {
        $other = 'App\\Job\\Report\\NightlyReportJob';
        $rows = [
            'timeout' => 'Semitexa\\Workflow\\Application\\Service\\WorkflowTimeoutJob',
            'retry' => 'Semitexa\\Workflow\\Application\\Service\\WorkflowSideEffectRetryJob',
            'other' => $other,
        ];

        self::assertSame(
            ['timeout' => WorkflowTimeoutJob::class, 'retry' => WorkflowSideEffectRetryJob::class, 'other' => $other],
            $this->patched($rows, 1),
        );
        self::assertSame(
            ['timeout' => WorkflowTimeoutJob::class, 'retry' => WorkflowSideEffectRetryJob::class, 'other' => $other],
            $this->patched($rows, 2),
            'a second run of the patch changes nothing more',
        );
    }

    #[Test]
    public function every_old_name_is_a_class_that_no_longer_exists_and_every_new_one_is_a_job(): void
    {
        foreach (MoveWorkflowJobsToJobFolder::MOVED as $old => $new) {
            self::assertFalse(class_exists($old), "{$old} still exists, so nothing moved");
            self::assertTrue(class_exists($new), "{$new} does not exist");
        }
    }

    /**
     * @param array<string, string> $rows label => job_class
     * @return array<string, string> label => job_class after the patch ran $times times
     */
    private function patched(array $rows, int $times): array
    {
        $db = $this->orm->getQueryAdapter();
        $after = [];
        try {
            $this->orm->getTransactionManager()->run(function () use ($db, $rows, $times, &$after): void {
                $ids = [];
                foreach ($rows as $label => $class) {
                    $ids[$label] = random_bytes(16);
                    $db->execute(
                        'INSERT INTO scheduler_runs (id, source_type, job_class, pool, status, attempt_count, max_attempts, retry_backoff_seconds) VALUES (:id, :s, :c, :p, :st, 0, 1, 0)',
                        ['id' => $ids[$label], 's' => 'delayed', 'c' => $class, 'p' => 'default', 'st' => 'pending'],
                    );
                }
                for ($i = 0; $i < $times; $i++) {
                    (new MoveWorkflowJobsToJobFolder())->apply(new DataPatchContext($db));
                }
                foreach ($ids as $label => $id) {
                    $after[$label] = (string) $db->execute('SELECT job_class FROM scheduler_runs WHERE id = :id', ['id' => $id])->rows[0]['job_class'];
                }
                throw new MoveWorkflowJobsRollback();
            });
        } catch (MoveWorkflowJobsRollback) {
        }

        return $after;
    }
}

final class MoveWorkflowJobsRollback extends \RuntimeException
{
}
