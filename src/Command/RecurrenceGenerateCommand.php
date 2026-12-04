<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Recurrence\RecurrenceGeneratorService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LockableTrait;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand('app:recurrence:generate', description: 'Génère les transactions des récurrences arrivées à échéance')]
final class RecurrenceGenerateCommand
{
    use LockableTrait;

    public function __construct(
        private readonly RecurrenceGeneratorService $generatorService,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if ($this->lock()) {
            $count = $this->generatorService->generate();
            $io->success($this->translator->trans('recurrence.generate.result', ['%count%' => $count]));
            $this->release();

            return Command::SUCCESS;
        }

        $io->warning($this->translator->trans('recurrence.generate.locked'));

        return Command::SUCCESS;
    }
}
