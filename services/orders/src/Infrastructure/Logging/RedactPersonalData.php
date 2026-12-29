<?php

namespace App\Infrastructure\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * La référence d'une commande donne accès à la commande, et l'email désigne une personne : ils ne vont dans aucun
 * journal. Symfony écrit pourtant l'adresse demandée, et PostgreSQL recopie dans ses erreurs la ligne refusée.
 */
#[AsMonologProcessor]
final readonly class RedactPersonalData
{
    private const MASKS = [
        // La suite d'une erreur de PostgreSQL recopie des lignes, parfois coupées : ce qui reste d'un email ou d'une
        // référence ne se reconnaît plus. Tout est ôté.
        '/DETAIL:.*/s' => 'DETAIL: …',
        '/C-[0-9A-Z]{16}/i' => 'C-…',
        // Ce qui suit « commande/ », quelle qu'en soit l'écriture.
        '#(commande/)[^/\s"\'?\#]+#i' => '$1…',
        '/[^\s"\'<>(){}\[\],;:=\/\\\\?&]+@[\w-]+(\.[\w-]+)+/u' => '(email)',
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
        // Le routeur décode l'adresse : « C%2D… » ouvre la commande comme « C-… ». On masque donc le texte décodé,
        // autant de fois qu'il peut l'être.
        $decoded = $text;
        do {
            $previous = $decoded;
            $decoded = rawurldecode($previous);
        } while ($decoded !== $previous);

        $masked = mb_scrub($decoded);
        $total = 0;
        foreach (self::MASKS as $pattern => $replacement) {
            $masked = (string) preg_replace($pattern, $replacement, $masked, -1, $count);
            $total += $count;
        }

        return 0 === $total ? $text : $masked;
    }
}
