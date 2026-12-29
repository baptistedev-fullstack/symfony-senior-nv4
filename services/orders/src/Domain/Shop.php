<?php

namespace App\Domain;

/**
 * La boutique vend quatre produits, toujours les mêmes.
 */
final class Shop
{
    /**
     * @return list<Product> dans l'ordre où ils sont proposés
     */
    public static function products(): array
    {
        return [
            new Product('THEIERE', 'Théière', 3000),
            new Product('TASSE', 'Tasse', 800),
            new Product('BOITE', 'Boîte à thé', 1250),
            new Product('INFUSEUR', 'Infuseur', 690),
        ];
    }
}
