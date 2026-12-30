<?php

declare(strict_types=1);

namespace ByTIC\Queue\Messenger;

use ByTIC\Queue\Connections\Connection;
use ByTIC\Queue\JobQueue\Worker;
use ByTIC\Queue\Messages\Message;
use Enqueue\Client\Config as EnqueueConfig;
use Interop\Queue\Consumer;
use Interop\Queue\Context;
use Interop\Queue\Destination;
use Interop\Queue\Queue;
use Interop\Queue\Topic;
use LogicException;
use Nip\Container\Container;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Sends jobs through Symfony Messenger instead of Enqueue. The queues are the transports of Messenger.
 */
class MessengerConnection extends Connection
{
    private MessageBusInterface $bus;

    private ?Messenger $messenger;

    private ?string $defaultTransport = null;

    /**
     * @param Messenger|null $messenger Null when the bus and its transports belong to FrameworkBundle
     */
    public function __construct(MessageBusInterface $bus, ?Messenger $messenger = null)
    {
        $this->bus = $bus;
        $this->messenger = $messenger;
    }

    /**
     * @param array $config The connection in config/queue.php
     */
    public static function fromConfig(array $config): self
    {
        if (!interface_exists(MessageBusInterface::class)) {
            throw new LogicException('The queue driver "messenger" needs symfony/messenger. Run "composer require symfony/messenger".');
        }

        $messenger = Messenger::fromConfig($config);
        $bus = $messenger !== null ? $messenger->getBus() : self::applicationBus($config['bus'] ?? null);

        $connection = new static($bus, $messenger);
        if (!empty($config['queue'])) {
            $connection->setDefaultQueue($config['queue']);
        }

        return $connection;
    }

    /**
     * The bus also takes other messages than jobs.
     */
    public function getBus(): MessageBusInterface
    {
        return $this->bus;
    }

    public function getMessenger(): ?Messenger
    {
        return $this->messenger;
    }

    public function setDefaultQueue(string $defaultQueue): void
    {
        parent::setDefaultQueue($defaultQueue);
        $this->defaultTransport = $defaultQueue;
    }

    public function send(Message $message, ?Destination $destination = null)
    {
        if ($message->getProperty(EnqueueConfig::PROCESSOR) !== Worker::class) {
            throw new LogicException('Only jobs can be sent here. Give other messages to getBus()->dispatch().');
        }

        $stamps = [];
        if ($message->getDelay()) {
            $stamps[] = new DelayStamp($message->getDelay() * 1000);
        }
        $destination = $destination ?? $this->destination;
        $transport = $destination !== null ? queueDestinationName($destination) : $this->defaultTransport;
        if ($transport !== null) {
            $stamps[] = new TransportNamesStamp([$transport]);
        }

        $this->bus->dispatch(new Envelope(new JobMessage((string) $message->getBody()), $stamps));
    }

    public function createDestinationQueue($name = null): Queue
    {
        return new TransportDestination($name ?: $this->defaultDestinationName);
    }

    public function createDestinationTopic($name = null): Topic
    {
        return new TransportDestination($name ?: $this->defaultDestinationName);
    }

    public function getContext(): Context
    {
        throw new LogicException('A Messenger connection has no Enqueue context. Use getBus().');
    }

    public function getConsumer(?Destination $destination = null): ?Consumer
    {
        throw new LogicException('A Messenger connection has no Enqueue consumer. Run "queue:consume" or "messenger:consume".');
    }

    private static function applicationBus(?string $id): MessageBusInterface
    {
        // bytic/application gives the services of bundles the prefix "bundles."
        $ids = $id !== null ? [$id, 'bundles.' . $id] : ['messenger.default_bus', 'bundles.messenger.default_bus'];
        $container = Container::getInstance();
        foreach ($ids as $name) {
            $bus = $container->has($name) ? $container->get($name) : null;
            if ($bus instanceof MessageBusInterface) {
                return $bus;
            }
        }

        throw new LogicException(
            'No message bus found. Set "dsn" or "transports" for this connection in config/queue.php, '
            . 'or configure framework.messenger.'
        );
    }
}
