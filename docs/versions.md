# Versions

Les versions de ce niveau. [DocsConsistencyTest](../tools/system-tests/tests/DocsConsistencyTest.php) compare cette page aux fichiers `composer.lock`, au [Dockerfile](../Dockerfile), aux fichiers Compose, aux scripts, à [ci.yml](../.github/workflows/ci.yml) et au journal des changements de Symfony.

**Relevé à la main**, donc à relire à chaque mise à jour : la version de Caddy, celle de RabbitMQ, et le lien entre une étiquette et son empreinte.

## Socle

| Élément | Version | Rôle |
|---|---|---|
| PHP | 8.5.14 | Le langage |
| Symfony | 8.2.* | Le framework |
| FrankenPHP | 1.14.3 | Le serveur web et PHP, dans un seul programme |
| Caddy | 2.11.9 | Le serveur web à l'intérieur de FrankenPHP |
| RabbitMQ | 4.4.2 | Le courtier de messages |
| PostgreSQL | 16 | Les bases |

## Images épinglées par empreinte

Une étiquette comme `postgres:16-alpine` peut être déplacée : le même nom donne alors une autre image. Une **empreinte** (`sha256:…`) désigne une image précise, pour toujours.

| Étiquette d'origine | Début de l'empreinte | Rôle | Où |
|---|---|---|---|
| `dunglas/frankenphp:1.14.3-php8.5-trixie` | `844173728f93` | La base des images | [Dockerfile](../Dockerfile) |
| `rabbitmq:4-management-alpine` | `83234e1db7e6` | Le courtier | [compose.yaml](../compose.yaml), [compose.prod.yaml](../compose.prod.yaml) |
| `postgres:16-alpine` | `e7642ac3e515` | Les bases | [compose.yaml](../compose.yaml), [compose.prod.yaml](../compose.prod.yaml) |
| `axllent/mailpit:v1.35.2` | `6193f8a6c9c0` | Reçoit les emails | [compose.yaml](../compose.yaml), [compose.prod.yaml](../compose.prod.yaml) |
| `grafana/tempo:3.1.2` | `9864b014568a` | Garde les traces | [compose.yaml](../compose.yaml) |
| `grafana/grafana:13.4.1` | `5733544633c2` | Affiche les traces | [compose.yaml](../compose.yaml) |
| `grafana/k6:2.4.0` | `3d8e5c7f1d53` | Les cinquante commandes simultanées | [verifier-charge.sh](../tests/verifier-charge.sh) |
| `aquasec/trivy:0.77.0` | `6c905f47039c` | La recherche de failles | [scanner-images.sh](../tests/scanner-images.sh) |
| `registry:3.1.5` | `b16f50434f3f` | Un registre local, pour essayer l'envoi | [verifier-envoi.sh](../tests/verifier-envoi.sh) |

L'envers de l'épinglage : une correction de sécurité n'arrive pas seule. Il faut changer l'empreinte à la main, puis relancer les vérifications.

**Une exception : `linux-libc-dev`.** Ce paquet de l'image de base est monté à chaque construction, sans version figée ([docker.md](docker.md#les-images)). Des failles y ont été corrigées après la construction de cette base. La ligne du `Dockerfile` est à retirer quand une base plus récente contient la correction.

**Des failles connues restent dans les images de PostgreSQL, RabbitMQ, Grafana et Tempo.** Relevé du 2 janvier 2027, avec Trivy : des failles graves y sont signalées, alors que ce sont les versions les plus récentes de ces images. Pour PostgreSQL, presque toutes viennent de `gosu`, un petit outil qui ne sert qu'au démarrage. Il faut attendre que leurs auteurs publient une image corrigée, puis la mettre à jour ici.

Les actions de la CI sont épinglées par l'empreinte de leur commit : `actions/checkout` v7.0.1, `actions/upload-artifact` v7.0.2, `actions/download-artifact` v8.0.2.

## Ce qui est nouveau, et ce qui ne l'est pas

### Nouveau avec Symfony 8.2

| Nouveauté | Depuis | Dans ce projet |
|---|---|---|
| L'option `outbox` : le message est écrit dans la base, puis relayé | Messenger 8.2 | [messenger.yaml](../services/orders/config/packages/messenger.yaml), [fiche 3](formations/03-outbox.md) |
| L'option `inbox` : un message déjà traité est ignoré | Messenger 8.2 | [messenger.yaml](../services/orders/config/packages/messenger.yaml), [fiche 4](formations/04-inbox-et-idempotence.md) |
| Le `interop_serializer` : du JSON simple, sans nom de classe | Messenger 8.2 | [fiche 7](formations/07-les-contrats.md) |
| L'option `identity_stamps` : un identifiant par message, un par histoire | Messenger 8.2 | [fiche 4](formations/04-inbox-et-idempotence.md) |
| L'option `cooldown_strategy` : un worker patiente après un échec | Messenger 8.2 | [fiche 9](formations/09-les-pannes.md) |
| `DispatchOnFailureStamp` : un message à envoyer si tout échoue | Messenger 8.2 | [fiche 8](formations/08-le-webhook-signe.md#la-demande-abandonnée) |
| L'option `reject_redelivered_messages`, que le projet coupe | Messenger 8.2 | [fiche 4](formations/04-inbox-et-idempotence.md) |
| L'attribut `#[AsMessageMiddleware]` place une étape dans le bus | Messenger 8.2 | [TraceMiddleware](../services/orders/src/Infrastructure/Tracing/TraceMiddleware.php) |
| `ChainStamp` : des messages l'un après l'autre | Messenger 8.2 | **Pas utilisé** : [fiche 5](formations/05-la-saga.md#chainstamp-et-pourquoi-il-ne-sert-pas-ici) |
| Messenger se règle à sa propre racine, `messenger:` | Messenger 8.2 | [messenger.yaml](../services/orders/config/packages/messenger.yaml) |
| L'option `signature_format` : le format Standard Webhooks | Webhook 8.2 | [webhook.yaml](../services/payment/config/packages/webhook.yaml), [fiche 8](formations/08-le-webhook-signe.md) |

### Plus ancien, à ne pas confondre

| Élément | Depuis | Dans ce projet |
|---|---|---|
| L'attribut `AsRemoteEventConsumer`, qui reçoit un webhook | RemoteEvent 6.3 | [BankWebhookConsumer](../services/payment/src/Infrastructure/Web/BankWebhookConsumer.php) |
| Les jetons CSRF sans état | FrameworkBundle 7.2 | [csrf.yaml](../services/orders/config/packages/csrf.yaml) |

L'outbox et l'inbox ne sont pas des idées nouvelles. Ce qui est nouveau, c'est que Messenger les fournit.

## Paquets de production

Les six projets ont chacun leurs paquets. Ils sont aujourd'hui à la même version partout, sauf PHPUnit. Rien ne l'exige : un service peut monter seul.

| Paquet | Version | Rôle |
|---|---|---|
| `doctrine/doctrine-bundle` | 3.4.2 | Doctrine dans Symfony |
| `doctrine/doctrine-migrations-bundle` | 4.0.1 | Les migrations |
| `doctrine/orm` | 3.8.0 | Le lien entre une classe et sa table |
| `nyholm/psr7` | 1.8.3 | Les requêtes HTTP de l'envoi des traces |
| `open-telemetry/exporter-otlp` | 1.8.0 | Envoie les traces |
| `open-telemetry/sdk` | 1.21.0 | Crée les traces |
| `opis/json-schema` | 2.6.3 | Compare un JSON à son schéma |
| `phpdocumentor/reflection-docblock` | 6.0.3 | Lit les types écrits en commentaire, pour le sérialiseur |
| `phpstan/phpdoc-parser` | 2.6.1 | Lit les types écrits en commentaire |
| `symfony/amqp-messenger` | v8.2.3 | Le lien avec RabbitMQ |
| `symfony/clock` | v8.2.3 | L'horloge, que les tests peuvent arrêter |
| `symfony/console` | v8.2.3 | Les commandes, dont les workers |
| `symfony/doctrine-messenger` | v8.2.3 | L'outbox, l'inbox et les files en base |
| `symfony/dotenv` | v8.2.3 | La lecture de `.env` |
| `symfony/flex` | v2.12.0 | Les recettes, à l'installation d'un paquet |
| `symfony/framework-bundle` | v8.2.3 | Le cœur du framework |
| `symfony/http-client` | v8.2.3 | L'appel de la banque et l'envoi des webhooks |
| `symfony/mailer` | v8.2.3 | Les emails |
| `symfony/messenger` | v8.2.3 | Les messages et les workers |
| `symfony/monolog-bundle` | v4.1.0 | Les journaux |
| `symfony/process` | v8.2.3 | Lance d'autres programmes, dans les essais |
| `symfony/property-access` | v8.2.3 | Remplit un objet depuis du JSON |
| `symfony/property-info` | v8.2.3 | Lit le type des propriétés |
| `symfony/remote-event` | v8.2.3 | Un événement venu de l'extérieur |
| `symfony/runtime` | v8.2.1 | Le lancement de l'application |
| `symfony/security-csrf` | v8.2.0 | La protection contre les formulaires d'un autre site |
| `symfony/serializer` | v8.2.3 | Du JSON à l'objet, et retour |
| `symfony/twig-bundle` | v8.2.3 | Les pages et les emails |
| `symfony/uid` | v8.2.3 | Les identifiants UUID |
| `symfony/webhook` | v8.2.3 | La signature des webhooks |
| `symfony/yaml` | v8.2.3 | La lecture de la configuration |

`opis/json-schema` et `symfony/process` sont aussi des paquets de développement dans certains projets.

## Paquets de développement

Ils ne sont pas dans les images de production.

| Paquet | Version | Rôle |
|---|---|---|
| `dama/doctrine-test-bundle` | v8.8.0 | Annule après chaque test ce qu'il a écrit en base |
| `deptrac/deptrac` | 4.7.3 | Les règles entre couches |
| `friendsofphp/php-cs-fixer` | v3.96.2 | Le style du code |
| `infection/infection` | 0.35.16 | La mutation |
| `phpstan/extension-installer` | 1.4.4 | Branche les extensions de PHPStan |
| `phpstan/phpstan` | 2.4.1 | Cherche des erreurs sans exécuter le code |
| `phpstan/phpstan-doctrine` | 2.1.10 | PHPStan et Doctrine |
| `phpstan/phpstan-symfony` | 2.1.3 | PHPStan et Symfony |
| `phpunit/phpunit` | 13.5.7 | Les tests |
| `symfony/browser-kit` | v8.2.3 | Simule un navigateur dans un test |
| `symfony/css-selector` | v8.2.3 | Trouve un élément d'une page dans un test |
| `symfony/phpunit-bridge` | v8.2.1 | Les outils de test de Symfony |
