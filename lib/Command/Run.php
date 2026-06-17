<?php

declare(strict_types=1);

namespace OCA\PhotoSort\Command;

use OCA\PhotoSort\Service\SortService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Run extends Command {
    public function __construct(private SortService $service) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('photosort:run')
            ->setDescription('Process all queued PhotoSort jobs (serialized)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $this->service->drain();
        return 0;
    }
}
