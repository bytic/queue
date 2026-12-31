<?php

declare(strict_types=1);

namespace ByTIC\Queue\Messenger;

use ByTIC\Queue\JobQueue\Jobs\Job;

/**
 * A job as a message of Symfony Messenger.
 */
final class JobMessage
{
    private string $payload;

    public function __construct(string $payload)
    {
        $this->payload = $payload;
    }

    public function getPayload(): string
    {
        return $this->payload;
    }

    public function toJob(): Job
    {
        return Job::fromPayload($this->payload);
    }
}
