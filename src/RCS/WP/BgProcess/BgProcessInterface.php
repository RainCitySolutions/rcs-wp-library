<?php

declare(strict_types=1);

namespace RCS\WP\BgProcess;

interface BgProcessInterface
{
    /**
     * Add a task to the queue.
     *
     * Note, save must be called in order to persist queued items to a batch for processing.
     *
     * @param BgTaskInterface $task
     *
     * @return static

     * @see \WP_Background_Process::push_to_queue()
     */
    public function pushToQueue(BgTaskInterface $task): static;

    /**
     * Add batch of tasks to the queue. 
     * 
     * Note, save must be called in order to persist queued items to a batch for processing.
     *
     * @param BgTaskInterface[] $tasks
     *
     * @return static
     */
    public function pushBatchToQueue(array $tasks): static;

    /**
     * 
     * Save the queued items for future processing.
     * 
     * @return static
     * 
     * @see \WP_Background_Process::save()
     */
    public function save();

    /**
     * Schedule the cron healthcheck and dispatch an async request to start processing the queue.
     *
     * @return array<mixed>|WP_Error|false HTTP Response array, WP_Error on failure, or false if not attempted.
     * 
     * @see \WP_Background_Process::dispatch()
     */
    public function dispatch();
}
