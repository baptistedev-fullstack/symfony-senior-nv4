<?php

namespace App\Infrastructure\Web;

use App\Application\CancelOrder;
use App\Application\Refusal\OrderNotFound;
use App\Application\ViewOrder;
use App\Domain\Order;
use App\Domain\Refusal\Refusal;
use App\Infrastructure\RandomOrderReferences;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * La page d'une commande : connaître sa référence suffit pour la voir et l'annuler.
 */
final class OrderController extends AbstractController
{
    private const UNVERIFIED = 'Cet envoi n’a pas pu être vérifié : la commande n’est pas annulée. Recommencez depuis cette page.';

    public function __construct(
        private readonly ViewOrder $viewOrder,
        private readonly CancelOrder $cancelOrder,
        private readonly BankLink $bank,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/commande/{reference}', name: 'app_order', requirements: ['reference' => RandomOrderReferences::PATTERN], methods: ['GET'])]
    public function show(string $reference): Response
    {
        return $this->page($this->find($reference));
    }

    /** Un second clic sur « Annuler » trouve la commande annulée : même redirection, et rien de publié. */
    #[Route('/commande/{reference}/annuler', name: 'app_order_cancel', requirements: ['reference' => RandomOrderReferences::PATTERN], methods: ['POST'])]
    public function cancel(Request $request, string $reference): Response
    {
        $order = $this->find($reference);
        if (!$this->isCsrfTokenValid('submit', PostedForm::field($request, '_token'))) {
            return $this->page($order, self::UNVERIFIED, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            ($this->cancelOrder)($reference);
        } catch (Refusal $refusal) {
            // Relue : elle a pu changer entre-temps.
            return $this->page($this->find($reference), RefusalMessages::for($refusal), Response::HTTP_CONFLICT);
        }

        return $this->redirectToRoute('app_order', ['reference' => $reference], Response::HTTP_SEE_OTHER);
    }

    private function find(string $reference): Order
    {
        try {
            return ($this->viewOrder)($reference);
        } catch (OrderNotFound $notFound) {
            throw $this->createNotFoundException(previous: $notFound);
        }
    }

    private function page(Order $order, ?string $error = null, int $status = Response::HTTP_OK): Response
    {
        $now = $this->clock->now();
        $payment = $order->paymentRequest();
        // La limite comprise. Au-delà, l'échec n'est pas encore annoncé : plus de lien, mais pas encore de refus.
        $expired = null !== $payment && $now > $payment->deadline;
        $returnUrl = $this->generateUrl('app_order', ['reference' => $order->reference], UrlGeneratorInterface::ABSOLUTE_URL);

        $response = $this->render('order.html.twig', [
            'order' => $order,
            'expired' => $expired,
            'pay_url' => null === $payment || $expired ? null : $this->bank->to($payment->url, $returnUrl),
            'cancellable' => $order->canBeCancelled($now),
            'error' => $error,
        ], new Response(status: $status));
        // La référence ne doit rester ni dans un cache, ni dans un moteur de recherche, ni dans le « Referer » envoyé
        // ailleurs.
        $response->headers->add([
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
            // Et non « no-referrer » : l'en-tête Origin serait nul, et la protection CSRF refuserait « Annuler ».
            'Referrer-Policy' => 'same-origin',
        ]);

        return $response;
    }
}
