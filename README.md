# queue

Jobs that run later, for ByTIC applications.

```php
use ByTIC\Queue\JobQueue\Jobs\Job;

$job = new Job([ReportMailer::class, 'send']); // a static method
$job->argument($report);
dispatch($job);
```

The connections are in `config/queue.php`. By default they use [Enqueue](https://php-enqueue.github.io/), and
`vendor/bin/bytic queue:consume <queue>` runs the jobs.

## Symfony Messenger

A connection with the driver `messenger` sends its jobs through Symfony Messenger. The code that creates and
dispatches jobs stays the same.

```
composer require symfony/messenger
```

### With FrameworkBundle

Set up `framework.messenger` as in a Symfony application, and leave the DSN out of `config/queue.php`:

```php
// config/queue.php
return [
    'default' => 'messenger',
    'connections' => [
        'messenger' => ['driver' => 'messenger'],
    ],
];
```

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        transports:
            async: '%env(MESSENGER_TRANSPORT_DSN)%'
        routing:
            ByTIC\Queue\Messenger\JobMessage: async
```

Run the jobs with `vendor/bin/bytic messenger:consume async`. This needs `bytic/application` 2.2, which registers the
handler of the jobs. Without the `routing` lines a job runs at once.

### Without FrameworkBundle

Give the connection a DSN, or several transports:

```php
'messenger' => [
    'driver' => 'messenger',
    'transports' => [
        'default' => env('MESSENGER_TRANSPORT_DSN'), // the first one gets jobs without a queue name
        'mails' => 'redis://localhost:6379/mails',
        'failed' => 'redis://localhost:6379/failed',  // optional: jobs that failed after all retries
    ],
    'retries' => 3,
],
```

Run the jobs with `vendor/bin/bytic queue:consume default mails --connection=messenger`. The options `--time-limit`,
`--message-limit` and `--memory-limit` work as before. Transports for Redis, AMQP, Amazon SQS and Beanstalkd are used
when their package, such as `symfony/redis-messenger`, is installed.

### Things to know

- The queue name of a job is the name of a transport.
- A job that throws is tried again, up to `retries` times.
- `queue('messenger')->getBus()` gives the message bus, for other messages than jobs. Without FrameworkBundle, list
  their handlers under `handlers`: `[MyMessage::class => [new MyHandler()]]`.
- `getContext()` and `getConsumer()` belong to Enqueue and throw an exception on such a connection.
