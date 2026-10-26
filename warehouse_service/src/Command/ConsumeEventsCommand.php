<?php

namespace App\Command;

use App\Messaging\Outbox;
use App\Messaging\Worker;
use App\Reservation\SagaEventHandler;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'saga:consume', description: 'Publish outbox events and consume this service\'s RabbitMQ queue')]
final class ConsumeEventsCommand
{
    public function __construct(
        #[Autowire(env: 'RABBITMQ_URL')]
        private readonly string $rabbitMqUrl,
        private readonly Outbox $outbox,
        private readonly SagaEventHandler $handler,
        private readonly LoggerInterface $logger,
        private readonly Connection $db,
    ) {
    }

    public function __invoke(): int
    {
        (new Worker(
            'warehouse_service',
            $this->rabbitMqUrl,
            $this->outbox,
            $this->handler,
            $this->logger,
            fn () => $this->db->close(),
        ))->run();

        return Command::SUCCESS;
    }
}
