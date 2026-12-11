<?php

declare(strict_types=1);

namespace Elx\Chatbot\Cron;

use Elx\Chatbot\Model\FeedGenerator;
use Psr\Log\LoggerInterface;

class GenerateFeed
{
    /**
     * @param FeedGenerator $feedGenerator
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly FeedGenerator $feedGenerator,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Execute feed generation cron job.
     *
     * @return void
     */
    public function execute(): void
    {
        try {
            $this->feedGenerator->generate();
        } catch (\Throwable $e) {
            $this->logger->error('ELX Chatbot feed cron failed: ' . $e->getMessage(), ['exception' => $e]);
        }
    }
}
