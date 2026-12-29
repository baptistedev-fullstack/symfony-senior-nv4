<?php

/*
 * Refuse de démarrer avec un secret absent, vide ou public : code 1 et une phrase par problème. Aucune valeur n'est
 * répétée, car c'est peut-être un secret. Ni Composer ni Symfony ici : ils ne sont pas encore chargés.
 *
 * php verifier-environnement.php          dans chaque conteneur d'une application : ce qu'elle reçoit ;
 * php verifier-environnement.php secrets  avant toute la pile : chaque secret, ceux de RabbitMQ et de PostgreSQL compris.
 */

/** Les valeurs de développement écrites dans le dépôt, donc publiques. ProductionSetupTest les relit toutes. */
const PUBLIC_VALUES = [
    // compose.yaml
    'orders-amqp-dev', 'stock-amqp-dev', 'payment-amqp-dev', 'notification-amqp-dev', 'essais-amqp-dev',
    'orders-db-dev', 'stock-db-dev', 'payment-db-dev', 'notification-db-dev', 'essais-db-dev',
    'postgres-dev', 'bank-api-token-dev', 'whsec_c2VjcmV0LXdlYmhvb2stZGUtZGV2ZWxvcHBlbWVudA==',
    // Les fichiers .env.dev : orders, stock, payment, notification, banque
    '4cd33c7236bb3534df5f1af110c48c8b', '5c35fa6c963e40d815b4f5426996bdad', 'ad6bce79b0f0eccfd19b8bd5a0ece454',
    '5c35fa6c963e40d815b4f5426996bdad', '59b01f98f19274fba373d39723effe87',
    // Les fichiers .env.test et les réglages des tests
    '$ecretf0rt3st', 'jeton-des-essais', 'whsec_c2VjcmV0LWRlcy1lc3NhaXMtc2VjcmV0LWRlcy1lc3NhaXM=',
];

const DRAW = 'Tirez des valeurs neuves : bash infra/creer-secrets.sh.';

function secretProblem(string $value): ?string
{
    return match (true) {
        '' === $value => 'est absente ou vide. '.DRAW,
        in_array($value, PUBLIC_VALUES, true) => 'vaut une valeur écrite dans le dépôt, donc publique. '.DRAW,
        default => null,
    };
}

function appSecretProblem(string $value): ?string
{
    return secretProblem($value) ?? (strlen(trim($value)) < 32 ? 'fait moins de 32 octets. '.DRAW : null);
}

/** Un mot de passe est recopié dans une adresse : un « @ » ou un « / » la couperait. */
function passwordProblem(string $value): ?string
{
    return secretProblem($value)
        ?? (1 !== preg_match('/^[A-Za-z0-9._~-]+$/D', $value) ? 'contient un caractère qui couperait une adresse : lettres, chiffres, « . _ ~ - » seulement.' : null);
}

/** Le mot de passe d'une adresse « postgresql:// » ou « amqp:// ». */
function addressProblem(string $address): ?string
{
    if ('' === $address) {
        return 'est absente ou vide.';
    }
    $parts = parse_url($address);
    if (false === $parts || !isset($parts['host'])) {
        return 'ne se lit pas.';
    }

    return passwordProblem(rawurldecode($parts['pass'] ?? ''));
}

function presence(string $value): ?string
{
    return '' === $value ? 'est absente ou vide.' : null;
}

/** Seuls les sites sont concernés : ils comparent l'en-tête Origin des formulaires à leur propre adresse. */
function proxyProblem(string $list, string $publicAddress): ?string
{
    $advice = 'Donnez l’adresse ou le sous-réseau exact du proxy, par exemple « 172.18.0.2 » ou « private_ranges ».';
    $proxies = array_filter(array_map(trim(...), explode(',', $list)));
    if ([] !== preg_grep('~/\s*0+\z~', $proxies)) {
        return 'contient un sous-réseau « /0 » : n’importe qui pourrait se faire passer pour le proxy. '.$advice;
    }

    // L'image ne parle que HTTP : un site en https est derrière un proxy. Non déclaré, Symfony se croirait en http et
    // refuserait tous les formulaires.
    return [] === $proxies && 0 === stripos($publicAddress, 'https://')
        ? 'est vide alors que DEFAULT_URI est en https : un proxy est devant le conteneur. '.$advice
        : null;
}

$read = static fn (string $name): string => (string) getenv($name);
$problems = [];

if ('secrets' === ($argv[1] ?? '')) {
    foreach (['ORDERS', 'STOCK', 'PAYMENT', 'NOTIFICATION', 'BANK'] as $app) {
        $problems[$app.'_APP_SECRET'] = appSecretProblem($read($app.'_APP_SECRET'));
        if ('BANK' !== $app) {
            $problems[$app.'_DB_PASSWORD'] = passwordProblem($read($app.'_DB_PASSWORD'));
            $problems[$app.'_AMQP_PASSWORD'] = passwordProblem($read($app.'_AMQP_PASSWORD'));
        }
    }
    foreach (['POSTGRES_PASSWORD', 'BANK_API_TOKEN'] as $name) {
        $problems[$name] = passwordProblem($read($name));
    }
    $problems['BANK_WEBHOOK_SECRET'] = secretProblem($read('BANK_WEBHOOK_SECRET'));
} else {
    // Écrit à la construction de l'image : orders, stock, payment, notification ou fake-bank.
    $application = trim((string) file_get_contents(__DIR__.'/application'));
    $problems['APP_SECRET'] = appSecretProblem($read('APP_SECRET'));
    if ('fake-bank' === $application) {
        $problems['DATABASE_URL'] = presence($read('DATABASE_URL'));
    } else {
        $problems['DATABASE_URL'] = addressProblem($read('DATABASE_URL'));
        $problems['MESSENGER_AMQP_DSN'] = addressProblem($read('MESSENGER_AMQP_DSN'));
    }
    if ('payment' === $application || 'fake-bank' === $application) {
        $problems['BANK_API_TOKEN'] = secretProblem($read('BANK_API_TOKEN'));
        $problems['BANK_WEBHOOK_SECRET'] = secretProblem($read('BANK_WEBHOOK_SECRET'));
    }
    // Les adresses sans lesquelles l'application démarrerait, pour échouer à la première demande.
    $addresses = match ($application) {
        'orders' => ['DEFAULT_URI', 'BANK_PUBLIC_URL'],
        'payment' => ['BANK_INTERNAL_URL', 'BANK_PUBLIC_URL'],
        'notification' => ['MAILER_DSN', 'SHOP_PUBLIC_URL'],
        'fake-bank' => ['DEFAULT_URI', 'BANK_PUBLIC_URL', 'BANK_INTERNAL_URL', 'SHOP_PUBLIC_URL', 'PAYMENT_WEBHOOK_URL'],
        default => [],
    };
    foreach ($addresses as $name) {
        $problems[$name] = presence($read($name));
    }
    if ('orders' === $application || 'fake-bank' === $application) {
        $problems['SYMFONY_TRUSTED_PROXIES'] = proxyProblem($read('SYMFONY_TRUSTED_PROXIES'), $read('DEFAULT_URI'));
    }
}

$problems = array_filter($problems);
if ([] !== $problems) {
    fwrite(STDERR, "Démarrage refusé, l’environnement du conteneur n’est pas bon.\n");
    foreach ($problems as $name => $sentence) {
        fwrite(STDERR, "  - $name : $sentence\n");
    }

    exit(1);
}
