<?php

namespace App\Messaging;

use Closure;
use InvalidArgumentException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The long-running process of a service. In one loop it publishes the outbox and
 * consumes the service's queue, reconnecting with a growing delay after errors.
 */
final class Worker
{
    private const MAX_ATTEMPTS = 5;
    private const POLL_SECONDS = 0.2;
    private const OUTBOX_BATCH = 50;
    private const MAX_BACKOFF_SECONDS = 30;

    /** @param Closure(): void|null $resetState Called after an error, e.g. to drop a broken database connection. */
    public function __construct(
        private readonly string $service,
        private readonly string $rabbitMqUrl,
        private readonly Outbox $outbox,
        private readonly EventHandler $handler,
        private readonly LoggerInterface $logger,
        private readonly ?Closure $resetState = null,
    ) {
    }

    public function run(): never
    {
        $failures = 0;

        while (true) {
            try {
                $this->session($failures);
            } catch (Throwable $e) {
                $delay = min(2 ** $failures, self::MAX_BACKOFF_SECONDS);
                $failures = min($failures + 1, 10);
                $this->logger->error("Worker error, reconnecting in {$delay}s: {$e->getMessage()}", ['exception' => $e::class]);
                $this->reset();
                sleep($delay);
            }
        }
    }

    private function session(int &$failures): void
    {
        $connection = RabbitMq::connect($this->rabbitMqUrl);

        try {
            $consumeChannel = $connection->channel();
            Topology::declare($consumeChannel);
            $publisher = new Publisher($connection->channel());

            $consumeChannel->basic_qos(0, 1, false);
            $consumeChannel->basic_consume(
                Topology::queue($this->service),
                callback: fn (AMQPMessage $message) => $this->process($message, $publisher),
            );
            $this->logger->info('Connected to RabbitMQ, consuming '.Topology::queue($this->service));

            while ($consumeChannel->is_consuming()) {
                $this->relayOutbox($publisher);
                $failures = 0;

                try {
                    $consumeChannel->wait(timeout: self::POLL_SECONDS);
                } catch (AMQPTimeoutException) {
                    // Nothing arrived; go back to the outbox. Heartbeats are handled inside wait().
                    $connection->checkHeartBeat();
                }
            }
        } finally {
            try {
                $connection->close();
            } catch (Throwable) {
                // The connection is already unusable.
            }
        }
    }

    private function relayOutbox(Publisher $publisher): void
    {
        foreach ($this->outbox->pending(self::OUTBOX_BATCH) as $id => $event) {
            $publisher->publish($event);
            // A crash here publishes the event again later; consumers deduplicate by event_id.
            $this->outbox->markPublished($id);
            $this->logger->info("--> published {$event->eventType}", $event->logContext());
        }
    }

    private function process(AMQPMessage $message, Publisher $publisher): void
    {
        try {
            $event = EventEnvelope::fromJson($message->getBody());
        } catch (InvalidArgumentException $e) {
            $this->logger->error("Dead-lettering a malformed message: {$e->getMessage()}");
            $message->reject(false);

            return;
        }

        $headers = $message->has('application_headers') ? $message->get('application_headers') : new AMQPTable();
        $attempt = (int) ($headers->getNativeData()['x-attempts'] ?? 0) + 1;

        $this->logger->info("<-- received {$event->eventType} from {$event->producer}", $event->logContext());

        try {
            $this->handler->handle($event);
            $message->ack();
        } catch (Throwable $e) {
            $this->reset();
            $context = $event->logContext() + ['attempt' => $attempt, 'error' => $e->getMessage()];

            if ($attempt < self::MAX_ATTEMPTS) {
                $this->logger->warning("Handling {$event->eventType} failed, will retry", $context);
                // Acknowledge only after the retry copy is safely stored.
                $publisher->send($message->getBody(), '', Topology::retryQueue($this->service), attempts: $attempt);
                $message->ack();

                return;
            }

            $this->logger->error("Handling {$event->eventType} failed, dead-lettering", $context);

            try {
                $this->handler->giveUp($event, $e);
            } catch (Throwable $giveUpError) {
                $this->logger->error("Compensation failed: {$giveUpError->getMessage()}", $event->logContext());
                $this->reset();
            }

            $message->reject(false);
        }
    }

    private function reset(): void
    {
        if ($this->resetState !== null) {
            ($this->resetState)();
        }
    }
}
