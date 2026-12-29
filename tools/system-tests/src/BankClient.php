<?php

namespace App;

use Symfony\Component\HttpClient\HttpClient;

/**
 * La banque simulée : les boutons de sa page, et le relevé de ses paiements.
 */
final class BankClient
{
    public function __construct(private readonly Databases $databases)
    {
    }

    /**
     * Le client choisit sur la page de la banque.
     *
     * @param 'pay'|'decline'|'late' $action
     */
    public function act(string $orderId, string $action): void
    {
        $id = $this->databases->rows('payment', 'SELECT bank_id FROM payment WHERE order_id = ?', [$orderId])[0]['bank_id']
            ?? throw new \RuntimeException('La banque ne connaît pas encore cette commande.');
        $origin = (string) getenv('BANK_PUBLIC_URL');
        $status = HttpClient::create(['max_redirects' => 0, 'timeout' => 10])->request('POST', "http://bank:8080/payer/$id", [
            'headers' => ['Host' => Shop::host($origin), 'Origin' => $origin],
            'body' => ['_token' => 'csrf-token', 'action' => $action],
        ])->getStatusCode();
        if (303 !== $status) {
            throw new \RuntimeException("La banque refuse le choix « $action » : réponse $status.");
        }
    }

    /**
     * @return list<array{reference: string, status: string, paidCents: int, refundedCents: int}>
     */
    public function payments(): array
    {
        /** @var list<array{reference: string, status: string, paidCents: int, refundedCents: int}> $payments */
        $payments = HttpClient::create(['timeout' => 30])
            ->request('GET', 'http://bank:8080/api/payments', ['auth_bearer' => (string) getenv('BANK_API_TOKEN')])
            ->toArray();

        return $payments;
    }
}
