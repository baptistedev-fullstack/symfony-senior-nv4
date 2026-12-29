<?php

namespace App\Domain;

/**
 * Un produit en vente. La Commande possède son nom et son prix ; le Stock n'en connaît que la référence.
 */
final readonly class Product
{
    public function __construct(
        public string $ref,
        public string $name,
        public int $priceCents,
    ) {
    }
}
