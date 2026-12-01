<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Transaction\TrashService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand('app:trash:purge', description: 'Permet la purge des éléments mis en corbeille depuis plus de 30 jours')]
final readonly class TrashPurgeCommand
{
    public function __construct(
        private TrashService $service,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws \DateMalformedStringException
     */
    public function __invoke(SymfonyStyle $io): int
    {
        $count = $this->service->purge();
        $io->success($this->translator->trans('trash.purge.result', ['%count%' => $count]));

        return Command::SUCCESS;
    }
}
