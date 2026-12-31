<?php

namespace App\Controller;

use App\Bank;
use App\Entity\BankPayment;
use App\Refused;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * L'API de la banque, pour le service Paiement et pour le bilan des essais.
 */
final readonly class ApiController
{
    private const MAX_CENTS = 100_000_000;

    /** Au-delà de ces années, SQLite, qui compare les dates comme du texte, se tromperait ou ne saurait les relire. */
    private const FIRST_YEAR = 2000;
    private const LAST_YEAR = 2100;

    /** Une date ISO 8601 complète, avec son fuseau. */
    private const INSTANT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D';

    public function __construct(
        private Bank $bank,
        #[\SensitiveParameter] #[Autowire(env: 'BANK_API_TOKEN')] private string $token,
        #[Autowire(env: 'BANK_PUBLIC_URL')] private string $publicUrl,
    ) {
    }

    #[Route('/api/payments', name: 'app_api_payment', methods: ['POST'])]
    public function pay(Request $request): JsonResponse
    {
        return $this->answer($request, function () use ($request): JsonResponse {
            $key = self::key($request);
            $body = self::body($request);
            $reference = $body['reference'] ?? null;
            if (!\is_string($reference) || 1 !== preg_match('/^[^\p{Cc}]{1,100}$/Du', $reference)) {
                throw new Refused(422, '« reference » : un texte de 1 à 100 caractères.');
            }

            [$payment, $created] = $this->bank->openPayment($key, $reference, self::cents($body), self::expiresAt($body));

            // Jamais l'hôte de la requête : Paiement appelle la banque par son adresse interne, inconnue du navigateur.
            return new JsonResponse(['id' => $payment->id, 'url' => rtrim($this->publicUrl, '/').'/payer/'.$payment->id], $created ? 201 : 200);
        });
    }

    #[Route('/api/refunds', name: 'app_api_refund', methods: ['POST'])]
    public function refund(Request $request): JsonResponse
    {
        return $this->answer($request, function () use ($request): JsonResponse {
            $key = self::key($request);
            $body = self::body($request);
            $paymentId = $body['paymentId'] ?? null;
            if (!\is_string($paymentId)) {
                throw new Refused(422, '« paymentId » : l’identifiant d’un paiement.');
            }

            [$refund, $created] = $this->bank->refund($key, $paymentId, self::cents($body));

            return new JsonResponse(['id' => $refund->id], $created ? 201 : 200);
        });
    }

    #[Route('/api/payments', name: 'app_api_payments', methods: ['GET'])]
    public function list(Request $request, EntityManagerInterface $entityManager): JsonResponse
    {
        return $this->answer($request, static fn (): JsonResponse => new JsonResponse(array_map(
            static fn (BankPayment $payment): array => [
                'reference' => $payment->reference,
                'status' => $payment->status->value,
                'paidCents' => $payment->paidCents(),
                'refundedCents' => $payment->refundedCents,
            ],
            $entityManager->getRepository(BankPayment::class)->findAll(),
        )));
    }

    /**
     * @param \Closure(): JsonResponse $action
     */
    private function answer(Request $request, \Closure $action): JsonResponse
    {
        // Un jeton vide refuse tout : « Bearer » seul ne doit pas suffire.
        $authorization = (string) $request->headers->get('Authorization');
        if ('' === $this->token || !hash_equals('Bearer '.$this->token, $authorization)) {
            return new JsonResponse(['error' => 'Jeton absent ou faux.'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        try {
            return $action();
        } catch (Refused $refused) {
            return new JsonResponse(['error' => $refused->getMessage()], $refused->status);
        }
    }

    private static function key(Request $request): string
    {
        $key = (string) $request->headers->get('Idempotency-Key');
        if (1 !== preg_match('/^[\x21-\x7E]{1,190}$/D', $key)) {
            throw new Refused(400, 'En-tête « Idempotency-Key » absent ou invalide : de 1 à 190 caractères ASCII visibles.');
        }

        return $key;
    }

    /**
     * @return array<mixed>
     */
    private static function body(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (JsonException) {
            throw new Refused(400, 'Le corps doit être un objet JSON.');
        }
    }

    /**
     * @param array<mixed> $body
     */
    private static function cents(array $body): int
    {
        $cents = $body['amountCents'] ?? null;
        if (!\is_int($cents) || $cents < 1 || $cents > self::MAX_CENTS) {
            throw new Refused(422, '« amountCents » : un nombre entier de centimes, strictement positif.');
        }

        return $cents;
    }

    /**
     * @param array<mixed> $body
     */
    private static function expiresAt(array $body): \DateTimeImmutable
    {
        $text = $body['expiresAt'] ?? null;
        if (\is_string($text) && 1 === preg_match(self::INSTANT, $text)) {
            try {
                $instant = new \DateTimeImmutable($text);
                // Un 30 février serait accepté, reporté au 2 mars.
                $exact = false === \DateTimeImmutable::getLastErrors();
            } catch (\DateMalformedStringException) {
                $exact = false;
            }
            if ($exact) {
                // L'année en UTC, telle qu'elle sera enregistrée : le fuseau peut la faire changer.
                $year = (int) $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y');
                if ($year >= self::FIRST_YEAR && $year <= self::LAST_YEAR) {
                    return $instant;
                }
            }
        }

        throw new Refused(422, \sprintf('« expiresAt » : une date ISO 8601 avec son fuseau, de %d à %d.', self::FIRST_YEAR, self::LAST_YEAR));
    }
}
