<?php

namespace ByTIC\Queue\Tests\Messenger;

use ByTIC\Queue\Connections\ConnectionFactory;
use ByTIC\Queue\Console\ConsumeCommand;
use ByTIC\Queue\JobQueue\Jobs\Job;
use ByTIC\Queue\Messages\Message;
use ByTIC\Queue\Messenger\JobMessage;
use ByTIC\Queue\Messenger\Messenger;
use ByTIC\Queue\Messenger\MessengerConnection;
use ByTIC\Queue\Tests\AbstractTest;
use ByTIC\Queue\Tests\Fixtures\Commands\RecordingCommand;
use Nip\Config\Config;
use Nip\Container\Container;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

class MessengerConnectionTest extends AbstractTest
{
    public function setUp(): void
    {
        parent::setUp();
        RecordingCommand::$calls = [];
        RecordingCommand::$failures = 0;
    }

    public function test_factory_builds_it_from_array_and_config()
    {
        $config = ['driver' => 'messenger', 'dsn' => 'in-memory://'];

        self::assertInstanceOf(MessengerConnection::class, ConnectionFactory::build($config));
        self::assertInstanceOf(MessengerConnection::class, ConnectionFactory::build(new Config($config)));
    }

    public function test_sync_transport_runs_the_job_at_once()
    {
        $this->connection(['dsn' => 'sync://'])->send($this->job('a', 2)->createMessage());

        self::assertSame([['a', 2]], RecordingCommand::$calls);
    }

    public function test_job_without_arguments()
    {
        $this->connection(['dsn' => 'sync://'])->send($this->job()->createMessage());

        self::assertSame([[]], RecordingCommand::$calls);
    }

    public function test_job_waits_in_the_transport_until_consumed()
    {
        $connection = $this->connection(['dsn' => 'in-memory://']);
        $connection->send($this->job('a')->createMessage());

        self::assertSame([], RecordingCommand::$calls);
        $sent = $connection->getMessenger()->getTransport('default')->getSent();
        self::assertCount(1, $sent);
        self::assertInstanceOf(JobMessage::class, $sent[0]->getMessage());

        $connection->getMessenger()->consume(['default'], new BufferedOutput(), ['messages' => 1]);
        self::assertSame([['a']], RecordingCommand::$calls);
    }

    public function test_queue_name_selects_the_transport()
    {
        $connection = $this->connection(['transports' => ['default' => 'in-memory://', 'mails' => 'in-memory://']]);
        $connection->sendOn($this->job('a')->createMessage(), 'mails');

        self::assertCount(0, $connection->getMessenger()->getTransport('default')->getSent());
        $sent = $connection->getMessenger()->getTransport('mails')->getSent();
        self::assertSame(['mails'], $sent[0]->last(TransportNamesStamp::class)->getTransportNames());
    }

    public function test_unknown_queue_is_an_error()
    {
        $this->expectException(\Throwable::class);
        $this->connection(['dsn' => 'in-memory://'])->sendOn($this->job('a')->createMessage(), 'nope');
    }

    public function test_delay_in_seconds_becomes_milliseconds()
    {
        $connection = $this->connection(['dsn' => 'in-memory://']);
        $connection->laterOn($this->job('a')->createMessage(), 'default', 5);

        $sent = $connection->getMessenger()->getTransport('default')->getSent();
        self::assertSame(5000, $sent[0]->last(DelayStamp::class)->getDelay());
    }

    public function test_failed_job_is_sent_again()
    {
        RecordingCommand::$failures = 1;
        $connection = $this->connection(['dsn' => 'in-memory://']);
        $connection->send($this->job('a')->createMessage());

        $output = new BufferedOutput();
        $connection->getMessenger()->consume(['default'], $output, ['messages' => 1]);

        $sent = $connection->getMessenger()->getTransport('default')->getSent();
        self::assertCount(2, $sent);
        self::assertSame(1, $sent[1]->last(RedeliveryStamp::class)->getRetryCount());
        self::assertStringContainsString('Not this time', $output->fetch());
    }

    public function test_job_without_retries_goes_to_the_failure_transport()
    {
        RecordingCommand::$failures = 1;
        $connection = $this->connection([
            'transports' => ['default' => 'in-memory://', Messenger::FAILED => 'in-memory://'],
            'retries' => 0,
        ]);
        $connection->send($this->job('a')->createMessage());
        $connection->getMessenger()->consume(['default'], new BufferedOutput(), ['messages' => 1]);

        self::assertCount(1, $connection->getMessenger()->getTransport('default')->getSent());
        self::assertCount(1, $connection->getMessenger()->getTransport(Messenger::FAILED)->getSent());
    }

    public function test_only_jobs_are_sent()
    {
        $this->expectException(\LogicException::class);
        $this->connection(['dsn' => 'in-memory://'])->send(new Message('text'));
    }

    public function test_uses_the_bus_of_the_application()
    {
        $bus = new MessageBus();
        $previous = Container::getInstance();
        $container = new Container();
        $container->set('messenger.default_bus', $bus);
        Container::setInstance($container);

        try {
            $connection = $this->connection([]);
        } finally {
            Container::setInstance($previous);
        }

        self::assertSame($bus, $connection->getBus());
        self::assertNull($connection->getMessenger());
    }

    public function test_command_consumes_the_transport()
    {
        $connection = $this->connection(['dsn' => 'in-memory://']);
        $connection->send($this->job('a')->createMessage());

        $tester = new CommandTester($this->command($connection));
        $status = $tester->execute(['queue-names' => ['default'], '--message-limit' => '1']);

        self::assertSame(0, $status);
        self::assertSame([['a']], RecordingCommand::$calls);
    }

    public function test_command_stops_at_the_time_limit()
    {
        $tester = new CommandTester($this->command($this->connection(['dsn' => 'in-memory://'])));

        self::assertSame(0, $tester->execute(['queue-names' => ['default'], '--time-limit' => '+1 second']));
    }

    public function test_command_points_to_messenger_consume_for_the_bus_of_the_application()
    {
        $tester = new CommandTester($this->command(new MessengerConnection(new MessageBus())));

        self::assertSame(1, $tester->execute(['queue-names' => ['async']]));
        self::assertStringContainsString('messenger:consume async', $tester->getDisplay());
    }

    public function test_command_reads_the_connection_option()
    {
        $command = new class () extends ConsumeCommand {
            public $asked;

            protected function getConnection($input)
            {
                $this->asked = $input->getOption('connection');

                return new MessengerConnection(new MessageBus());
            }
        };
        (new CommandTester($command))->execute(['queue-names' => ['a'], '--connection' => 'other']);

        self::assertSame('other', $command->asked);
    }

    private function connection(array $config): MessengerConnection
    {
        return MessengerConnection::fromConfig($config);
    }

    private function job(...$arguments): Job
    {
        $job = new Job([RecordingCommand::class, 'handle']);
        foreach ($arguments as $argument) {
            $job->argument($argument);
        }

        return $job;
    }

    private function command(MessengerConnection $connection): ConsumeCommand
    {
        $command = new class () extends ConsumeCommand {
            public $connection;

            protected function getConnection($input)
            {
                return $this->connection;
            }
        };
        $command->connection = $connection;

        return $command;
    }
}
