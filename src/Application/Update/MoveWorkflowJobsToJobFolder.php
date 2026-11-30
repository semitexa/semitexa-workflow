<?php

declare(strict_types=1);

namespace Semitexa\Workflow\Application\Update;

use Semitexa\Update\Attribute\AsDataPatch;
use Semitexa\Update\Context\DataPatchContext;
use Semitexa\Update\Domain\Contract\DataPatchInterface;
use Semitexa\Update\Domain\Enum\UpdatePhase;
use Semitexa\Workflow\Application\Job\Workflow\WorkflowSideEffectRetryJob;
use Semitexa\Workflow\Application\Job\Workflow\WorkflowTimeoutJob;

/**
 * The workflow's two jobs moved from Application/Service/ to Application/Job/Workflow/.
 *
 * The scheduler runs a job by the class name stored in its row. A timeout or a
 * side-effect retry queued before the move holds the old name, which no class
 * answers to any more, so the patch writes the new one into those rows. Runs
 * that already ended keep their names: scheduler_run_history is a record, and
 * nothing runs from it. Idempotent: only rows with an old name change.
 */
#[AsDataPatch(
    id: 'workflow-jobs-move-to-job-folder',
    module: 'semitexa/workflow',
    phase: UpdatePhase::Post,
    requiresColumns: ['scheduler_runs' => ['job_class']],
    description: 'Rename the workflow jobs queued before they moved to Application/Job/Workflow/.',
)]
final class MoveWorkflowJobsToJobFolder implements DataPatchInterface
{
    /** The old class name => the class that now runs it. */
    public const MOVED = [
        'Semitexa\\Workflow\\Application\\Service\\WorkflowTimeoutJob' => WorkflowTimeoutJob::class,
        'Semitexa\\Workflow\\Application\\Service\\WorkflowSideEffectRetryJob' => WorkflowSideEffectRetryJob::class,
    ];

    public function apply(DataPatchContext $ctx): void
    {
        foreach (self::MOVED as $old => $new) {
            $ctx->execute('UPDATE `scheduler_runs` SET `job_class` = :new WHERE `job_class` = :old', ['new' => $new, 'old' => $old]);
        }
    }
}
