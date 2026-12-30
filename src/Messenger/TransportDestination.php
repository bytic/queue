<?php

declare(strict_types=1);

namespace ByTIC\Queue\Messenger;

use Interop\Queue\Queue;
use Interop\Queue\Topic;

/**
 * The name of a Messenger transport, where the rest of the package uses a queue or a topic.
 */
final class TransportDestination implements Queue, Topic
{
    private string $name;

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    public function getQueueName(): string
    {
        return $this->name;
    }

    public function getTopicName(): string
    {
        return $this->name;
    }
}
