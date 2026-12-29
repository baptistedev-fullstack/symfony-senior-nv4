<?php

namespace App\Controller;

use App\Bank;
use App\Decision;
use App\Entity\BankPayment;
use App\Web\ShopAddress;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * La page de paiement. L'adresse de retour (« retour ») porte la référence de la commande : elle passe par le
 * formulaire et la redirection, sans être enregistrée nulle part.
 */
final class PayController extends AbstractController
{
    private const UNVERIFIED = 'Cet envoi n’a pas pu être vérifié : rien n’est décidé. Recommencez depuis cette page.';
    private const UNKNOWN_ACTION = 'Choisissez l’un des boutons.';

    public function __construct(
        private readonly Bank $bank,
        private readonly EntityManagerInterface $entityManager,
        private readonly ShopAddress $shop,
    ) {
    }

    #[Route('/payer/{id}', name: 'app_pay', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(Request $request, string $id): Response
    {
        return $this->page($this->find($id), $this->shop->follow($request->query->all()['retour'] ?? null));
    }

    #[Route('/payer/{id}', name: 'app_pay_decide', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function decide(Request $request, string $id): Response
    {
        $fields = $request->request->all();
        // Rien d'un envoi non vérifié n'est repris, adresse de retour comprise.
        if (!\is_string($fields['_token'] ?? null) || !$this->isCsrfTokenValid('submit', $fields['_token'])) {
            return $this->page($this->find($id), null, self::UNVERIFIED);
        }
        $retour = $this->shop->follow($fields['retour'] ?? null);
        $decision = \is_string($fields['action'] ?? null) ? Decision::tryFrom($fields['action']) : null;
        if (null === $decision) {
            return $this->page($this->find($id), $retour, self::UNKNOWN_ACTION);
        }

        if (null === $this->bank->decide($id, $decision)) {
            throw $this->createNotFoundException();
        }

        return null === $retour
            ? $this->redirectToRoute('app_pay', ['id' => $id], Response::HTTP_SEE_OTHER)
            : $this->redirect($retour, Response::HTTP_SEE_OTHER);
    }

    private function find(string $id): BankPayment
    {
        return $this->entityManager->find(BankPayment::class, $id) ?? throw $this->createNotFoundException();
    }

    private function page(BankPayment $payment, ?string $retour, ?string $error = null): Response
    {
        $response = $this->render('pay.html.twig', [
            'payment' => $payment,
            'retour' => $retour,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
        $response->headers->add([
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
            // Et non « no-referrer » : l'en-tête Origin serait nul, et la protection CSRF refuserait les boutons.
            'Referrer-Policy' => 'same-origin',
            // Celle du Caddyfile, plus la boutique : « form-action » vaut aussi pour la redirection qui suit l'envoi.
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; img-src data:; form-action 'self' {$this->shop->origin()}; base-uri 'none'; frame-ancestors 'none'",
        ]);

        return $response;
    }
}
