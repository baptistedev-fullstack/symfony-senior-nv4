<?php

namespace App\Infrastructure\Web;

use Twig\Attribute\AsTwigFilter;

final class Formats
{
    /**
     * Sans nombre flottant, comme partout.
     */
    #[AsTwigFilter('euros')]
    public static function euros(int $cents): string
    {
        return \sprintf("%s,%02d\u{00A0}€", number_format(intdiv($cents, 100), 0, ',', "\u{202F}"), $cents % 100);
    }
}
