<?php

declare(strict_types=1);

namespace ByTIC\Queue\Messenger;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs a job. When it throws, Messenger decides about a retry.
 */
#[AsMessageHandler]
final class JobMessageHandler
{
    public function __invoke(JobMessage $message): void
    {
        $message->toJob()->fire();
    }
}
