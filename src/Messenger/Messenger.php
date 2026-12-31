<?php

declare(strict_types=1);

namespace ByTIC\Queue\Messenger;

use InvalidArgumentException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\AmazonSqs\Transport\AmazonSqsTransportFactory;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpTransportFactory;
use Symfony\Component\Messenger\Bridge\Beanstalkd\Transport\BeanstalkdTransportFactory;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransportFactory;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMemoryLimitListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnTimeLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\RejectRedeliveredMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransportFactory;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Sync\SyncTransportFactory;
use Symfony\Component\Messenger\Transport\TransportFactory;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Messenger\Worker;

/**
 * Symfony Messenger for applications without FrameworkBundle, set up from config/queue.php.
 */
final class Messenger
{
    /**
     * Messages that fail after all retries go to the transport with this name, if there is one.
     */
    public const FAILED = 'failed';

    /** @var array<string, array{dsn: string, options: array}> */
    private array $config = [];

    /** @var array<string, TransportInterface> */
    private array $transports = [];

    private int $retries;

    private MessageBusInterface $bus;

    /**
     * @param array<string, string|array{dsn: string, options?: array}> $transports The first one is the default
     * @param array<string, callable[]> $handlers Handlers of other messages, by the class of the message
     */
    public function __construct(array $transports, int $retries = 3, array $handlers = [])
    {
        foreach ($transports as $name => $transport) {
            $transport = is_array($transport) ? $transport : ['dsn' => $transport];
            if (empty($transport['dsn'])) {
                throw new InvalidArgumentException(sprintf('The transport "%s" has no DSN.', $name));
            }
            $this->config[(string) $name] = ['dsn' => $transport['dsn'], 'options' => $transport['options'] ?? []];
        }
        $this->retries = $retries;

        $senders = new SendersLocator(['*' => [(string) array_key_first($this->config)]], $this->locator());
        $this->bus = new MessageBus([
            new RejectRedeliveredMessageMiddleware(),
            new FailedMessageProcessingMiddleware(),
            new SendMessageMiddleware($senders),
            new HandleMessageMiddleware(new HandlersLocator($handlers + [JobMessage::class => [new JobMessageHandler()]])),
        ]);
    }

    /**
     * Null when the connection has no transports of its own.
     */
    public static function fromConfig(array $config): ?self
    {
        $transports = $config['transports'] ?? [];
        if (!empty($config['dsn'])) {
            $name = $config['queue'] ?? 'default';
            $transports = [$name => ['dsn' => $config['dsn'], 'options' => $config['options'] ?? []]] + $transports;
        }

        return $transports ? new self($transports, (int) ($config['retries'] ?? 3), $config['handlers'] ?? []) : null;
    }

    public function getBus(): MessageBusInterface
    {
        return $this->bus;
    }

    public function getTransport(string $name): TransportInterface
    {
        if (!isset($this->config[$name])) {
            throw new InvalidArgumentException(sprintf(
                'There is no transport "%s". Known ones: "%s".',
                $name,
                implode('", "', array_keys($this->config))
            ));
        }

        return $this->transports[$name] ??= $this->factory()->createTransport(
            $this->config[$name]['dsn'],
            $this->config[$name]['options'] + ['transport_name' => $name],
            new PhpSerializer()
        );
    }

    /**
     * Handles messages until a limit is reached.
     *
     * @param string[] $names
     * @param array{messages?: int, seconds?: int, memory?: int, sleep?: int} $limits Memory in bytes,
     *                                                                              sleep in microseconds
     */
    public function consume(array $names, OutputInterface $output, array $limits = []): void
    {
        $receivers = [];
        foreach ($names as $name) {
            $receivers[$name] = $this->getTransport($name);
        }

        $events = $this->events($output);
        if (!empty($limits['messages'])) {
            $events->addSubscriber(new StopWorkerOnMessageLimitListener($limits['messages']));
        }
        if (!empty($limits['seconds'])) {
            $events->addSubscriber(new StopWorkerOnTimeLimitListener($limits['seconds']));
        }
        if (!empty($limits['memory'])) {
            $events->addSubscriber(new StopWorkerOnMemoryLimitListener($limits['memory']));
        }

        $options = isset($limits['sleep']) ? ['sleep' => $limits['sleep']] : [];
        (new Worker($receivers, $this->bus, $events))->run($options);
    }

    private function events(OutputInterface $output): EventDispatcher
    {
        $events = new EventDispatcher();
        $strategy = new MultiplierRetryStrategy($this->retries);
        $retries = array_map(static fn () => static fn () => $strategy, $this->config);
        // Retrying what is in the failure transport is up to the person who runs it
        unset($retries[self::FAILED]);
        $events->addSubscriber(new SendFailedMessageForRetryListener($this->locator(), new ServiceLocator($retries)));

        if (isset($this->config[self::FAILED])) {
            $failed = array_map(fn () => fn () => $this->getTransport(self::FAILED), $this->config);
            unset($failed[self::FAILED]);
            $events->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator($failed)));
        }

        // Last, when it is known whether there is a retry
        $events->addListener(
            WorkerMessageFailedEvent::class,
            static function (WorkerMessageFailedEvent $event) use ($output) {
                $output->writeln(sprintf(
                    '<error>%s</error>%s',
                    $event->getThrowable()->getMessage(),
                    $event->willRetry() ? ' It will be tried again.' : ''
                ));
            },
            -200
        );

        return $events;
    }

    private function locator(): ServiceLocator
    {
        $factories = [];
        foreach (array_keys($this->config) as $name) {
            $factories[$name] = fn () => $this->getTransport((string) $name);
        }

        return new ServiceLocator($factories);
    }

    private function factory(): TransportFactory
    {
        $factories = [new SyncTransportFactory($this->bus), new InMemoryTransportFactory()];
        foreach (
            [
                RedisTransportFactory::class,
                AmqpTransportFactory::class,
                AmazonSqsTransportFactory::class,
                BeanstalkdTransportFactory::class,
            ] as $class
        ) {
            if (class_exists($class)) {
                $factories[] = new $class();
            }
        }

        return new TransportFactory($factories);
    }
}
