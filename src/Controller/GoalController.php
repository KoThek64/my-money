<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Goal;
use App\Form\GoalEditType;
use App\Form\GoalType;
use App\Security\Voter\OwnershipVoter;
use App\Service\Goal\CrudGoalService;
use App\Service\Goal\GoalListService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/goal', name: 'app_goal_')]
final class GoalController extends AbstractController
{
    public function __construct(
        private readonly GoalListService $listService,
        private readonly CrudGoalService $goalService,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('goal/index.html.twig', [
            'list' => $this->listService->list(),
        ]);
    }

    #[Route('/create', name: 'create')]
    public function create(Request $request): Response
    {
        $goal = new Goal();
        $form = $this->createForm(GoalType::class, $goal);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->goalService->create($goal);

            return $this->redirectToRoute('app_goal_index');
        }

        return $this->render('goal/create.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/edit/{id}', name: 'edit')]
    #[IsGranted(OwnershipVoter::EDIT, 'goal')]
    public function edit(Request $request, Goal $goal): Response
    {
        $form = $this->createForm(GoalEditType::class, $goal);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->goalService->edit();

            return $this->redirectToRoute('app_goal_index');
        }

        return $this->render('goal/edit.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/delete/{id}', name: 'delete', methods: ['POST'])]
    #[IsCsrfTokenValid('delete-goal')]
    #[IsGranted(OwnershipVoter::EDIT, 'goal')]
    public function delete(Goal $goal): RedirectResponse
    {
        $this->goalService->delete($goal);

        return $this->redirectToRoute('app_goal_index');
    }
}
