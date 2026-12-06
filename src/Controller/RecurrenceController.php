<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Recurrence;
use App\Enum\MovementKindEnum;
use App\Form\RecurrenceType;
use App\Security\Voter\OwnershipVoter;
use App\Service\Recurrence\CrudRecurrenceService;
use App\Service\Recurrence\RecurrenceListService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/recurrence', name: 'app_recurrence_')]
final class RecurrenceController extends AbstractController
{
    public function __construct(
        private readonly CrudRecurrenceService $crudService,
        private readonly RecurrenceListService $listService,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('recurrence/index.html.twig', [
            'list' => $this->listService->list(),
        ]);
    }

    #[Route('/create/{type}', name: 'create')]
    public function create(Request $request, string $type = 'depense'): Response
    {
        $enumType = MovementKindEnum::tryFrom($type);
        if (!$enumType instanceof MovementKindEnum) {
            throw $this->createNotFoundException();
        }

        $recurrence = new Recurrence();

        $form = $this->createForm(RecurrenceType::class, $recurrence, [
            'type' => $enumType,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->crudService->create($recurrence);

            return $this->redirectToRoute('app_recurrence_index');
        }

        return $this->render('recurrence/create.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/edit/{id}', name: 'edit')]
    #[IsGranted(OwnershipVoter::EDIT, 'recurrence')]
    public function edit(Request $request, Recurrence $recurrence): Response
    {
        $categoryType = $recurrence->getCategory()?->getType();
        if (!$categoryType instanceof MovementKindEnum) {
            throw $this->createNotFoundException();
        }

        $form = $this->createForm(RecurrenceType::class, $recurrence, [
            'type' => $categoryType,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->crudService->edit();

            return $this->redirectToRoute('app_recurrence_index');
        }

        return $this->render('recurrence/edit.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/stop/{id}', name: 'stop', methods: ['POST'])]
    #[IsCsrfTokenValid('stop-recurrence')]
    #[IsGranted(OwnershipVoter::EDIT, 'recurrence')]
    public function stop(Recurrence $recurrence): RedirectResponse
    {
        $this->crudService->stop($recurrence);

        return $this->redirectToRoute('app_recurrence_index');
    }

    #[Route('/reactivate/{id}', name: 'reactivate', methods: ['POST'])]
    #[IsCsrfTokenValid('reactivate-recurrence')]
    #[IsGranted(OwnershipVoter::EDIT, 'recurrence')]
    public function reactivate(Recurrence $recurrence): RedirectResponse
    {
        $this->crudService->reactivate($recurrence);

        return $this->redirectToRoute('app_recurrence_index');
    }
}
