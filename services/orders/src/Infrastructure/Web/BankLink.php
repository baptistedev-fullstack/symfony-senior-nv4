<?php

namespace App\Infrastructure\Web;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Le lien « Payer ». L'adresse vient d'un message : elle n'est suivie que si elle mène à la banque.
 */
final readonly class BankLink
{
    /** « http://hôte:port/ », avec sa barre finale. */
    private string $origin;

    public function __construct(
        #[Autowire(env: 'BANK_PUBLIC_URL')] string $bankUrl,
        // La banque ne renvoie qu'à cette adresse : l'hôte par lequel la personne est entrée peut en différer.
        #[Autowire(env: 'DEFAULT_URI')] private string $shopUrl,
    ) {
        $parts = parse_url($bankUrl);
        if (!isset($parts['scheme'], $parts['host']) || !\in_array($parts['scheme'], ['http', 'https'], true)) {
            throw new \InvalidArgumentException('BANK_PUBLIC_URL doit être une adresse HTTP.');
        }
        $this->origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').'/';
    }

    /**
     * @param string $returnPath la page de la commande, où la banque renvoie la personne
     */
    public function to(string $paymentUrl, string $returnPath): ?string
    {
        // La barre qui suit l'origine ferme le nom d'hôte : sans elle, « …:8085.exemple.fr » et « …:8085@exemple.fr »
        // commenceraient comme l'adresse de la banque.
        if (!str_starts_with($paymentUrl, $this->origin)) {
            return null;
        }

        return $paymentUrl.(str_contains($paymentUrl, '?') ? '&' : '?').'retour='.rawurlencode(rtrim($this->shopUrl, '/').$returnPath);
    }
}
