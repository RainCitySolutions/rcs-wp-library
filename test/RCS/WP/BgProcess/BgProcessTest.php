<?php

declare(strict_types=1);

namespace RCS\WP\BgProcess;

use Mockery;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;

#[CoversClass(BgProcess::class)]
final class BgProcessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Brain\Monkey\setUp();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        \Brain\Monkey\tearDown();
        parent::tearDown();
    }

    public function testConstructorSetsPrefixActionLoggerAndParams(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);
        $params = ['foo' => 'bar'];

        $sut = new TestBgProcess($logger, $params);

        $this->assertSame(TestBgProcess::PREFIX, $this->getProp($sut, 'prefix'));
        $this->assertSame(TestBgProcess::ACTION, $this->getProp($sut, 'action'));
        $this->assertSame($logger, $this->getProp($sut, 'logger'));
        $this->assertSame($params, $this->getProp($sut, 'taskParams'));
    }

    public function testConstructorDefaultsParamsToEmptyArray(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);

        $sut = new TestBgProcess($logger);

        $this->assertSame([], $this->getProp($sut, 'taskParams'));
    }

    public function testPushToQueueDelegatesToParent(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);
        /** @var BgTaskInterface|Mockery\MockInterface $task */
        $task = Mockery::mock(BgTaskInterface::class);

        $sut = new TestBgProcess($logger);

        $result = $sut->pushToQueue($task);

        $this->assertTrue($sut->pushToQueueCalled);
        $this->assertSame($task, $sut->passedTask);
        $this->assertSame($sut, $result);
        $this->assertSame([$task], $this->getProp($sut, 'data'));
    }

    public function testPushToQueueCallsParent(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);
        /** @var BgTaskInterface|Mockery\MockInterface $task */
        $task = Mockery::mock(BgTaskInterface::class);

        $sut = new TestBgProcess($logger);

        $result = $sut->push_to_queue($task);

        $this->assertTrue($sut->pushToQueueCalled);
        $this->assertSame($task, $sut->passedTask);
        $this->assertSame($sut, $result);
    }

    public function testPushToQueueCallsDoingItWrongIfNotBgTaskInterface(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);
        $sut = new TestBgProcess($logger);

        \Brain\Monkey\Functions\expect('_doing_it_wrong')
            ->once()
            ->with(
                'push_to_queue',
                Mockery::type('string'),
                '1.0'
            );

        \Brain\Monkey\Functions\expect('__')
            ->once()
            ->andReturn('Translated');

        $result = $sut->push_to_queue('invalid');

        $this->assertSame($sut, $result);
        $this->assertFalse($sut->pushToQueueCalled);
    }

    public function testPushBatchToQueuePushesAllTasksAndSaves(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);
        /** @var BgTaskInterface|Mockery\MockInterface $task1 */
        $task1 = Mockery::mock(BgTaskInterface::class);
        /** @var BgTaskInterface|Mockery\MockInterface $task2 */
        $task2 = Mockery::mock(BgTaskInterface::class);

        $this->stubBatchSaveFunctions();

        // pushBatchToQueue() calls WP_Background_Process::save() directly, so
        // the persisted batch is what proves every task was queued.
        \Brain\Monkey\Functions\expect('update_site_option')
            ->once()
            ->with(Mockery::type('string'), [$task1, $task2])
            ->andReturn(true);

        $sut = new TestBgProcess($logger);

        $result = $sut->pushBatchToQueue([$task1, $task2]);

        $this->assertSame($sut, $result);
        // Queue is cleared once the batch has been saved.
        $this->assertSame([], $this->getProp($sut, 'data'));
    }

    public function testPushBatchToQueueWithEmptyBatchDoesNotPersistAnything(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);

        $this->stubBatchSaveFunctions();

        \Brain\Monkey\Functions\expect('update_site_option')->never();

        $sut = new TestBgProcess($logger);

        $this->assertSame($sut, $sut->pushBatchToQueue([]));
    }

    public function testRunTaskReturnsFalseWhenTaskRunTrue(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);
        /** @var BgTaskInterface|Mockery\MockInterface $task */
        $task = Mockery::mock(BgTaskInterface::class);

        $task->shouldReceive('run')->once()->andReturn(true);

        $sut = new TestBgProcess($logger);

        $this->assertFalse($sut->callRunTask($task, $logger));
    }

    public function testRunTaskReturnsTaskWhenRunFalse(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);
        /** @var BgTaskInterface|Mockery\MockInterface $task */
        $task = Mockery::mock(BgTaskInterface::class);

        $task->shouldReceive('run')->once()->andReturn(false);

        $sut = new TestBgProcess($logger);

        $this->assertSame($task, $sut->callRunTask($task, $logger));
    }

    public function testRunTaskPassesProcessLoggerAndParamsToTask(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);
        /** @var BgTaskInterface|Mockery\MockInterface $task */
        $task = Mockery::mock(BgTaskInterface::class);
        $params = ['foo' => 'bar'];

        $sut = new TestBgProcess($logger, $params);

        $task->shouldReceive('run')
            ->once()
            ->with($sut, $logger, $params)
            ->andReturn(true);

        $this->assertFalse($sut->callRunTask($task, $logger));
    }

    public function testTaskReturnsFalseIfNotInstanceOfBgTaskInterface(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);

        $sut = new TestBgProcess($logger);

        $this->assertFalse($sut->callTask(new \stdClass()));
    }

    public function testTaskCallsRunTaskIfValid(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);
        /** @var BgTaskInterface|Mockery\MockInterface $task */
        $task = Mockery::mock(BgTaskInterface::class);

        $task->shouldReceive('run')->once()->andReturn(false);

        $sut = new TestBgProcess($logger);

        $this->assertSame($task, $sut->callTask($task));
    }

    public function testTaskReturnsFalseWhenValidTaskCompletes(): void
    {
        /** @var LoggerInterface|Mockery\MockInterface $logger */
        $logger = Mockery::mock(LoggerInterface::class);
        /** @var BgTaskInterface|Mockery\MockInterface $task */
        $task = Mockery::mock(BgTaskInterface::class);

        $task->shouldReceive('run')->once()->andReturn(true);

        $sut = new TestBgProcess($logger);

        $this->assertFalse($sut->callTask($task));
    }

    /**
     * Stub the WordPress functions used by WP_Background_Process::save()
     * (key generation) so a batch can be persisted without a WordPress runtime.
     */
    private function stubBatchSaveFunctions(): void
    {
        \Brain\Monkey\Functions\stubs([
            'wp_generate_uuid4' => '12345678-90AB-CDEF-1234-567890ABCDEF',
            'wp_rand'           => 1,
            'wp_doing_ajax'     => false,
        ]);
    }

    /**
     * Helper to read protected/private property.
     */
    private function getProp(object $object, string $name): mixed
    {
        $ref = new \ReflectionProperty($object, $name);

        return $ref->getValue($object);
    }
}

class TestBgProcess extends BgProcess
{
    public const PREFIX = 'tst';
    public const ACTION = 'test_action';

    public bool $pushToQueueCalled = false;
    public bool $saveCalled = false;
    public object $passedTask;

    /**
     * @param array<string, mixed> $params
     */
    public function __construct(LoggerInterface $logger, array $params = [])
    {
        parent::__construct(self::PREFIX, self::ACTION, $logger, $params);
    }

    public function pushToQueue(BgTaskInterface $task): static
    {
        $this->pushToQueueCalled = true;
        $this->passedTask = $task;

        return parent::pushToQueue($task);
    }

    public function save()
    {
        $this->saveCalled = true;

        return $this;
    }

    // unlock_process() is final in BgProcess, so this just exposes it.
    public function callUnlock(): mixed
    {
        return $this->unlock_process();
    }

    public function callRunTask(BgTaskInterface $task, LoggerInterface $logger): BgTaskInterface|bool
    {
        return $this->runTask($task, $logger);
    }

    public function callTask(object $item): BgTaskInterface|bool
    {
        return $this->task($item);
    }
}
