<?php

declare(strict_types=1);

namespace RCS\WP\BgProcess;

use Psr\Log\LoggerInterface;

/**
 * Base class for running background tasks.
 *
 * An instance of this class can be used as is if no additional handling
 * is necessary before running a task.
 * <p>
 * One example of when it might be necessary to inherit this class instead
 * would be if there needs to some type of throttling implemented around the
 * running of each task such as when the task makes calls to an API.
 */

abstract class BgProcess extends \WP_Background_Process implements BgProcessInterface
{
    /** @var array<mixed> */
    protected array $taskParams;

    /**
     * Initialize the instance.
     *
     * @param string $prefix A short string, five characters or less, used in
     *      part to distinguish processes and tasks associated with an
     *      instance of the background process. Sharing a prefix accross
     *      background processing within a component can help identify the
     *      processing and tasks associated with that component.
     * @param string $action A string used in part to distinguish processes
     *      and tasks associated with an instance of the background process.
     * @param LoggerInterface $logger A logger to be used by the background
     *      process and any tasks executed by the process.
     * @param array<string, mixed> $params A set of parameters that will be
     *      provided to each task when it is run.
     */
    protected function __construct(
        string $prefix,
        string $action,
        protected LoggerInterface $logger,
        array $params = []
    ) {
        $this->prefix = $prefix;
        $this->action = $action;

        parent::__construct();

        $this->taskParams = $params;
    }

    /**
     * Add a batch of tasks to the queue
     *
     * @param BgTaskInterface[] $tasks
     *
     * @return static
     */
    public function pushBatchToQueue(array $tasks): static
    {
        // Reset data array in WP_Async_Request in case the A5hleyrich
        // version is being used which doesn't reset the data array on
        // save.
        $this->data([]);

        foreach ($tasks as $task) {
            parent::push_to_queue($task);
        }

        return parent::save();
    }

    /**
     * Add a task to the queue
     *
     * @param BgTaskInterface $task
     *
     * @return static
     */
    public function pushToQueue(BgTaskInterface $task): static
    {
        return parent::push_to_queue($task);
    }

    /**
     * {@inheritDoc}
     */
    final public function push_to_queue($data): static
    {
        if ($data instanceof BgTaskInterface) {
            $this->pushToQueue($data);
        } else {
            _doing_it_wrong(__FUNCTION__, __('$data parameter is not an instance of BgTaskInterface.', 'raincity'), '1.0');
        }

        return $this;
    }

    /**
     * Run the task.
     *
     * If necessary, this would be the method to overload in a derived class
     * to wrap the running of a task with additional code such as throttling.
     *
     * @param BgTaskInterface $task The background task to be run.
     * @param LoggerInterface $logger
     *
     * @return bool|BgTaskInterface Returns false if the task is complete, otherwise
     *      the task is returned.
     */
    protected function runTask(BgTaskInterface $task, LoggerInterface $logger): BgTaskInterface|bool
    {
        $result = $task;

        if ($task->run($this, $logger, $this->taskParams)) {
            $result = false;
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    final protected function unlock_process()
    {
        // if the tasks generated any new tasks, save them
        $this->save();

        return parent::unlock_process();
    }

    /**
     *
     * {@inheritDoc}
     */
    final protected function task($item)
    {
        if ($item instanceof BgTaskInterface) {
            $result = $this->runTask($item, $this->logger);
        } else {
            $result = false;
        }

        return $result;
    }
}
