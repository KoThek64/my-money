<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Recurrence;
use App\Entity\Transaction;
use App\Service\Transaction\TrashService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Uid\Uuid;

#[Route('/trash', name: 'app_trash_')]
final class TrashController extends AbstractController
{
    public function __construct(
        private readonly TrashService $service,
    ) {
    }

    /**
     * @throws \DateMalformedStringException
     */
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('trash/index.html.twig', [
            'trashed' => $this->service->list(),
        ]);
    }

    /**
     * @throws \DateMalformedStringException
     */
    #[Route('/restore/{id}', name: 'restore', methods: ['POST'])]
    #[IsCsrfTokenValid('restore-transaction')]
    public function restore(Request $request, Uuid $id): RedirectResponse
    {
        $reactivate = $request->request->getBoolean('reactivate');

        $trashed = $this->service->findTrashed($id);
        if (!$trashed instanceof Transaction) {
            throw $this->createNotFoundException();
        }

        $this->service->restore($trashed, $reactivate);
        if ($reactivate && $trashed->getRecurrence() instanceof Recurrence) {
            $this->addFlash('success', 'trash.restore.flash.reactivated');
        } else {
            $this->addFlash('success', 'trash.restore.flash.success');
        }

        return $this->redirectToRoute('app_trash_index');
    }
}
