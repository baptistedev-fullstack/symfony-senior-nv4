<?php

namespace App\Web;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Uri\WhatWg\Url;

/**
 * L'adresse de retour vient de la barre d'adresse : n'importe qui peut l'écrire. Elle n'est suivie que vers l'origine
 * exacte de la boutique, sans quoi la banque enverrait le client n'importe où.
 */
final readonly class ShopAddress
{
    private const LENGTH = 1000;

    private Url $shop;

    public function __construct(#[Autowire(env: 'SHOP_PUBLIC_URL')] string $shopUrl)
    {
        $this->shop = new Url($shopUrl);
    }

    /** « http://hôte:port », pour « form-action ». */
    public function origin(): string
    {
        $port = $this->shop->getPort();

        return $this->shop->getScheme().'://'.$this->shop->getAsciiHost().(null === $port ? '' : ':'.$port);
    }

    /**
     * @return ?string l'adresse à suivre, réécrite telle qu'un navigateur la lit ; rien si elle ne mène pas à la boutique
     */
    public function follow(mixed $address): ?string
    {
        // Les navigateurs ignorent les retours à la ligne et les tabulations : on les refuse avant de lire l'adresse.
        if (!\is_string($address) || \strlen($address) > self::LENGTH || 1 === preg_match('/[\x00-\x20\x7F]/', $address)) {
            return null;
        }
        // La lecture des navigateurs (WHATWG), et non parse_url(), qui comprend autrement « \ » ou « @ ».
        $url = Url::parse($address);
        if (null === $url
            || $url->getScheme() !== $this->shop->getScheme()
            || $url->getAsciiHost() !== $this->shop->getAsciiHost()
            || $url->getPort() !== $this->shop->getPort()
            || null !== $url->getUsername()
            || null !== $url->getPassword()
        ) {
            return null;
        }

        return $url->toAsciiString();
    }
}
