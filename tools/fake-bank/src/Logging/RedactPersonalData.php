<?php

namespace App\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * L'adresse de retour vers la boutique porte la référence d'une commande, qui permet de la voir et de l'annuler : elle
 * ne va dans aucun journal. Symfony écrit pourtant l'adresse demandée. Le reste est recopié de Commande.
 */
#[AsMonologProcessor]
final readonly class RedactPersonalData
{
    /** Un texte plus long est coupé, puis masqué. */
    private const LIMIT = 8192;

    /** Une adresse peut être encodée plusieurs fois ; au-delà, on renonce à la lire. */
    private const DECODINGS = 5;

    /** Ce qui ne peut pas être masqué à coup sûr n'est pas écrit. */
    private const MASKED = '(masqué)';

    private const MASKS = [
        // Tout ce qui suit, quel que soit le site visé.
        '/retour(?:\[[^\]\s]*\])?=[^\s"]*/i' => 'retour=…',
        // La suite d'une erreur de PostgreSQL recopie des lignes, parfois coupées : ce qui reste d'un email ou d'une
        // référence ne se reconnaît plus. Tout est ôté.
        '/DETAIL:.*/s' => 'DETAIL: …',
        '/C-[0-9A-Z]{16}/i' => 'C-…',
        // Ce qui suit « commande/ », quelle qu'en soit l'écriture.
        '#(commande/)[^/\s"\'?\#]+#i' => '$1…',
        // Avant l'arobase, tous les caractères que la page accepte ; après, un nom de domaine ou une adresse IP.
        '/[\p{L}\p{N}!#$%&\'*+\/=?^_`{|}~.-]++@(?:[\p{L}\p{N}_-]++(?:\.[\p{L}\p{N}_-]++)+|\[[^\]\s]*\])/u' => '(email)',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        $context = [];
        foreach ($record->context as $key => $value) {
            if ($value instanceof HttpExceptionInterface) {
                // Monolog reconnaît les 404 et 405 à la classe de l'exception : un double sans données la garde.
                // La cause et la pile vont à côté.
                $context[$key] = new HttpException($value->getStatusCode(), self::redact($value->getMessage()));
                $key .= '_detail';
            }
            $context[$key] = self::clean($value);
        }

        return $record->with(message: self::redact($record->message), context: $context);
    }

    private static function clean(mixed $value): mixed
    {
        return match (true) {
            \is_string($value), $value instanceof \Stringable && !$value instanceof \Throwable => self::redact((string) $value),
            \is_array($value) => array_map(self::clean(...), $value),
            $value instanceof \Throwable => [
                'class' => $value::class,
                'message' => self::redact($value->getMessage()),
                'file' => $value->getFile().':'.$value->getLine(),
                // Sans les arguments : la référence peut en être un.
                'trace' => array_map(
                    static fn (array $frame): array => array_intersect_key($frame, ['file' => 0, 'line' => 0, 'class' => 0, 'function' => 0]),
                    $value->getTrace(),
                ),
                'previous' => self::clean($value->getPrevious()),
            ],
            default => $value,
        };
    }

    private static function redact(string $text): string
    {
        $cut = self::cut($text);
        if (null === $cut) {
            return self::MASKED;
        }

        // Le routeur décode l'adresse : « C%2D… » ouvre la commande comme « C-… ». On masque donc le texte décodé.
        $decoded = $cut;
        for ($i = 0; $i < self::DECODINGS; ++$i) {
            $decoded = rawurldecode($decoded);
        }
        if (rawurldecode($decoded) !== $decoded) {
            return self::MASKED;
        }

        $masked = mb_scrub($decoded);
        $total = 0;
        foreach (self::MASKS as $pattern => $replacement) {
            $masked = preg_replace($pattern, $replacement, $masked, -1, $count);
            // PCRE a abandonné : ce qui reste n'est pas sûr.
            if (null === $masked) {
                return self::MASKED;
            }
            $total += $count;
        }

        return 0 === $total ? $cut : $masked;
    }

    /**
     * Coupe entre deux mots : la moitié d'un email ou d'une référence ne serait plus reconnue.
     *
     * @return ?string rien si le premier mot dépasse déjà la limite
     */
    private static function cut(string $text): ?string
    {
        if (\strlen($text) <= self::LIMIT) {
            return $text;
        }

        $end = self::LIMIT;
        while ($end > 0 && !ctype_space($text[$end - 1])) {
            --$end;
        }

        return 0 === $end ? null : substr($text, 0, $end).'… (coupé)';
    }
}
