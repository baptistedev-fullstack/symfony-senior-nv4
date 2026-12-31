# Docker

Deux fichiers Compose, pour deux usages :

| Fichier | Usage | Code |
|---|---|---|
| [compose.yaml](../compose.yaml) | Développer, essayer, provoquer des pannes | Votre dossier, monté dans les conteneurs |
| [compose.prod.yaml](../compose.prod.yaml) | Lancer les images publiées | Celui des images |

Leurs projets Compose s'appellent `senior-nv4` et `senior-nv4-prod`. Ils ne partagent ni conteneur ni volume, mais ouvrent les mêmes ports : arrêtez l'un avant de lancer l'autre.

## Les services

« À la demande » : le service ne démarre pas avec les autres. Il sert à [lancer une commande](#lancer-une-commande).

| Service | Développement | Production | Rôle |
|---|---|---|---|
| `secrets` | non | oui | Refuse un secret absent ou public, avant tout le reste |
| `rabbitmq` | oui | oui | Le courtier de messages |
| `postgres` | oui | oui | Un serveur, quatre bases |
| `mailpit` | oui | oui | Reçoit les emails et n'en transmet aucun |
| `orders` | oui | oui | Le site de la boutique |
| `orders-migrate` | oui | oui | Crée ou modifie les tables, puis s'arrête |
| `orders-relay` | oui | oui | Porte l'outbox à RabbitMQ |
| `orders-worker` | oui | oui | Traite les événements reçus |
| `stock` | à la demande | non | Les commandes de Stock, qui n'a pas de site |
| `stock-migrate` | oui | oui | Crée les tables et installe les articles |
| `stock-relay` | oui | oui | Porte l'outbox à RabbitMQ |
| `stock-worker` | oui | oui | Réserve et remet en stock |
| `payment` | oui | oui | Reçoit les webhooks. Aucun port ouvert vers la machine |
| `payment-migrate` | oui | oui | Contrôle les réglages et crée les tables |
| `payment-relay` | oui | oui | Porte l'outbox à RabbitMQ |
| `payment-worker` | oui | oui | Traite les événements reçus |
| `payment-jobs` | oui | oui | Appelle la banque, contrôle les dates limites |
| `notification` | à la demande | non | Les commandes de Notification, qui n'a pas de site |
| `notification-migrate` | oui | oui | Crée les tables |
| `notification-worker` | oui | oui | Traite les événements et envoie les emails |
| `bank` | oui | oui | La page et l'API de la banque simulée |
| `bank-migrate` | oui | oui | Contrôle ses réglages et crée ses tables |
| `bank-worker` | oui | oui | Encaisse et envoie les webhooks |
| `system-tests` | à la demande | non | Les essais d'ensemble, les gestes et le bilan |
| `tempo` | avec les traces | non | Garde les traces |
| `grafana` | avec les traces | non | Les affiche |

Pour un service, le site, le relais et les workers sont **la même image**. Seule la commande change. Ils sont séparés pour pouvoir s'arrêter, redémarrer et se multiplier l'un sans l'autre.

Les tables sont créées par une étape à part. Si chaque processus le faisait au démarrage, plusieurs migreraient en même temps.

La boutique n'attend pas RabbitMQ pour démarrer : on commande aussi sans lui.

## Les ports

Tous sont ouverts sur `127.0.0.1` : votre machine seulement.

| Adresse | Quoi |
|---|---|
| <http://127.0.0.1:8084> | La boutique |
| <http://127.0.0.1:8085> | La banque simulée. Sa page de paiement s'ouvre par le lien « Payer » |
| <http://127.0.0.1:8086> | Les emails, dans Mailpit |
| <http://127.0.0.1:8087> | Les traces, dans Grafana, en développement |

RabbitMQ et PostgreSQL n'ouvrent aucun port vers la machine. On leur parle par `docker compose exec`.

## Lancer une commande

Le script [service](../service) lance une commande dans le conteneur de développement d'un service, puis supprime ce conteneur :

```bash
./service stock composer test
./service orders php bin/console debug:messenger
```

Les noms possibles sont `orders`, `stock`, `payment`, `notification`, `bank` et `system-tests`. Le conteneur reçoit seulement le dossier de son service : un service ne peut pas utiliser le code d'un autre par erreur. `system-tests` fait exception : il lit tout le dépôt, sans pouvoir y écrire hors de son dossier.

Un worker garde en mémoire le code qu'il a chargé. Après un changement, redémarrez-le :

```bash
docker compose restart stock-worker
```

## Les images

Un seul [Dockerfile](../Dockerfile) sert aux quatre services et à la banque. L'argument `APP_DIR` dit lequel construire. Il a quatre étapes :

| Étape | Rôle |
|---|---|
| `base` | FrankenPHP, et les extensions PHP `amqp`, `intl`, `opcache`, `pcntl` et `pdo_pgsql` |
| `dev` | Avec Composer et `pcov`, qui mesure la couverture. Sans le code |
| `build` | Installe les dépendances et prépare le cache |
| `production` | Reçoit seulement `/app` de l'étape `build` |

Une image de production pèse environ 750 Mo. Presque tout est commun aux cinq : Docker ne le garde qu'une fois.

Les images publiées s'appellent `ghcr.io/baptistedev-fullstack/symfony-senior-nv4-`, suivi de `orders`, `stock`, `payment`, `notification` ou `bank`. Elles n'existent que pour les processeurs `amd64`.

**Construire les images soi-même**, par exemple sur un Mac récent :

```bash
bash tests/construire-images.sh
export IMAGE_PREFIX=senior-nv4- IMAGE_SUFFIX=-prod
```

Puis reprenez le [démarrage](../README.md#démarrage-avec-les-images-publiées), dans le même terminal.

**Ce que les images ne contiennent pas** : Composer, les tests, les contrats, la documentation et les fichiers `.env` du dépôt. **Aucun secret n'y est copié** : ils arrivent au démarrage, par les variables. [verifier-images.sh](../tests/verifier-images.sh) le contrôle.

**Un paquet du système n'a pas de version figée.** L'image de base contient `linux-libc-dev`, des fichiers du noyau Linux pour la compilation. Des failles y ont été corrigées après sa construction. L'étape `production` installe donc la dernière version de ce paquet, celle du jour de la construction. Deux constructions à un mois d'écart peuvent différer sur ce point. La ligne sera à retirer quand une image de base plus récente contiendra la correction.

## Les protections des conteneurs

Si une faille permettait d'exécuter du code dans un conteneur, ces réglages en limiteraient les effets. En production, ils valent pour les quatre services et la banque :

| Réglage | Effet |
|---|---|
| Utilisateur 10001 | Rien ne tourne en `root` |
| `read_only: true` | Le disque du conteneur ne s'écrit pas |
| `tmpfs` | Quelques dossiers en mémoire, où l'application peut écrire |
| `cap_drop: [ALL]` | Aucun droit spécial du système |
| `no-new-privileges` | Un programme ne peut pas en gagner en se lançant |

## Le refus de démarrer

Avant toute la pile, le service `secrets` lance [verifier-environnement.php](../docker/verifier-environnement.php). Il refuse un secret vide, trop court, ou écrit dans ce dépôt : une valeur lue par tout le monde n'est pas un secret. Il ne répète jamais une valeur, car elle finirait dans les journaux. Chaque conteneur refait le contrôle pour ce qu'il reçoit.

Il s'exécute **avant** RabbitMQ et PostgreSQL, car les deux gardent dans leur volume le mot de passe de leur premier démarrage. Le changer ensuite dans le fichier empêche les services de se connecter.

```bash
docker compose logs secrets
```

## Les variables de la production

[creer-secrets.sh](../infra/creer-secrets.sh) tire toutes celles qui sont obligatoires. Pour les autres, ajoutez une ligne dans `.env.local`, puis relancez `docker compose up -d --wait`.

| Variable | Valeur par défaut | Rôle |
|---|---|---|
| `ORDERS_APP_SECRET` | **obligatoire** | Le secret de Symfony pour Commande, 32 octets au moins |
| `STOCK_APP_SECRET` | **obligatoire** | Pour Stock |
| `PAYMENT_APP_SECRET` | **obligatoire** | Pour Paiement |
| `NOTIFICATION_APP_SECRET` | **obligatoire** | Pour Notification |
| `BANK_APP_SECRET` | **obligatoire** | Pour la banque |
| `ORDERS_DB_PASSWORD` | **obligatoire** | Le compte PostgreSQL de Commande |
| `STOCK_DB_PASSWORD` | **obligatoire** | Celui de Stock |
| `PAYMENT_DB_PASSWORD` | **obligatoire** | Celui de Paiement |
| `NOTIFICATION_DB_PASSWORD` | **obligatoire** | Celui de Notification |
| `POSTGRES_PASSWORD` | **obligatoire** | L'administrateur de PostgreSQL |
| `ORDERS_AMQP_PASSWORD` | **obligatoire** | Le compte RabbitMQ de Commande |
| `STOCK_AMQP_PASSWORD` | **obligatoire** | Celui de Stock |
| `PAYMENT_AMQP_PASSWORD` | **obligatoire** | Celui de Paiement |
| `NOTIFICATION_AMQP_PASSWORD` | **obligatoire** | Celui de Notification |
| `BANK_API_TOKEN` | **obligatoire** | Prouve à la banque que c'est Paiement qui appelle |
| `BANK_WEBHOOK_SECRET` | **obligatoire** | Signe les webhooks |
| `IMAGE_PREFIX` | `ghcr.io/baptistedev-fullstack/symfony-senior-nv4-` | Le début du nom des images |
| `IMAGE_SUFFIX` | vide | La fin de leur nom |
| `IMAGE_TAG` | `latest` | Leur étiquette |
| `ORDERS_PORT` | `8084` | Le port de la boutique |
| `BANK_PORT` | `8085` | Celui de la banque |
| `MAILPIT_PORT` | `8086` | Celui des emails |
| `PAYMENT_DELAY` | `PT15M` | Le temps donné pour payer, de `PT1S` à `PT1H` |
| `SHOP_PUBLIC_URL` | `http://127.0.0.1:${ORDERS_PORT:-8084}` | L'adresse de la boutique, vue du navigateur |
| `BANK_PUBLIC_URL` | `http://127.0.0.1:${BANK_PORT:-8085}` | Celle de la banque |
| `BANK_INTERNAL_URL` | `http://bank:8080` | Celle de la banque, vue de Paiement |
| `PAYMENT_WEBHOOK_URL` | `http://payment:8080/webhook/bank` | Où la banque envoie ses webhooks |
| `SYMFONY_TRUSTED_PROXIES` | aucune | L'adresse du proxy, obligatoire si un site est en `https` |

`PT15M` est l'écriture standard d'une durée : quinze minutes. `PT1M` vaut une minute.

**Ne donnez pas `ESSAIS_DB_PASSWORD` en production.** Elle crée un compte qui lit les quatre bases, pour le bilan. Le fichier de production ne la transmet pas.

## Les variables du développement

[compose.yaml](../compose.yaml) donne une valeur à tout : rien n'est à créer. Ces valeurs sont publiques, et ne servent que sur votre machine. Il connaît en plus :

| Variable | Valeur par défaut | Rôle |
|---|---|---|
| `ESSAIS_DB_PASSWORD` | `essais-db-dev` | Le compte qui lit les quatre bases, pour le bilan |
| `ESSAIS_AMQP_PASSWORD` | `essais-amqp-dev` | Le compte qui surveille RabbitMQ |
| `GRAFANA_PORT` | `8087` | Le port de Grafana |
| `OTEL_SDK_DISABLED` | `true` | Les traces sont coupées. `false` les allume |

PostgreSQL lit son script de création une seule fois, quand le volume est vide. Retirer ensuite `ESSAIS_DB_PASSWORD` ne supprime pas le compte.

## Les journaux et les traces

Chaque ligne de journal écrite pendant le traitement d'un message porte l'identifiant interne de la commande. On suit ainsi une commande dans les quatre services :

```bash
docker compose logs --no-log-prefix orders-worker stock-worker payment-worker notification-worker | grep IDENTIFIANT
```

`IDENTIFIANT` est le `orderId`. `./service system-tests bin/parcours identifiant C-…` le donne à partir d'une référence.

Ni l'email ni la référence ne doivent aller dans un journal : l'un désigne une personne, l'autre ouvre sa commande. Une classe les masque, et le serveur web coupe les adresses.

Une **trace** montre la même histoire en image, avec la durée de chaque étape :

```bash
OTEL_SDK_DISABLED=false docker compose --profile traces up -d --wait
```

Ouvrez <http://127.0.0.1:8087>, puis « Explore ». L'identifiant de la trace est celui de la commande, sans ses tirets.

Les traces sont coupées par défaut, et absentes de la production : Grafana et Tempo y ajouteraient de la mémoire et un site à protéger. Si Tempo tombe, un service attend au plus deux dixièmes de seconde, puis cesse d'envoyer pendant trente secondes. En développement, chaque page écrit alors un avertissement dans le journal.

## L'hôte est contrôlé

Les sites n'écoutent que sur votre machine. Cela ne suffit pas : votre navigateur y est aussi, et il ouvre des pages venues d'ailleurs. Une page piégée peut faire pointer son propre nom vers `127.0.0.1`, puis lire et envoyer les formulaires de la boutique. C'est le ***DNS rebinding***.

La défense : la boutique et la banque comparent l'en-tête `Host` à leur adresse connue. Tout autre nom reçoit 400. Mailpit fait de même, et répond 403 : c'est `MP_ALLOWED_HOSTS`, dans [compose.yaml](../compose.yaml). Pour la boutique et la banque, le réglage est `trusted_hosts`, dans [framework.yaml](../services/orders/config/packages/framework.yaml).

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8084/sante/pret
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: pirate.example' http://127.0.0.1:8084/sante/pret
```

## Une connexion à la base par page

Le serveur garde PHP en mémoire entre deux pages. Il pourrait aussi garder la connexion à PostgreSQL. [CloseConnectionAfterResponse](../services/orders/src/Infrastructure/Persistence/CloseConnectionAfterResponse.php) la ferme pourtant après chaque réponse. Sinon, après un redémarrage de la base, la première page servie par chaque fil échouerait. Le prix est une connexion à ouvrir par page.

## Derrière un proxy en https

Les images parlent HTTP. Le HTTPS revient à un **proxy**, un serveur placé devant. Donnez les adresses publiques et celle du proxy :

```text
SHOP_PUBLIC_URL=https://boutique.exemple.fr
BANK_PUBLIC_URL=https://banque.exemple.fr
SYMFONY_TRUSTED_PROXIES=172.18.0.2
```

Un site en `https` sans proxy déclaré ne démarre pas. Un proxy « de n'importe où » non plus.

Deux réglages du proxy sont à votre charge, car le conteneur ne peut pas les vérifier : **transmettre `Host` tel quel**, et **remplacer** les en-têtes `X-Forwarded-*` du visiteur au lieu de les recopier.

Rappel : cette boutique n'a pas de comptes. Ne l'ouvrez pas telle quelle sur internet ([les limites](../README.md#limites-connues)).

## Avec une autre banque

Paiement ne connaît que l'API de la banque simulée. Une passerelle qui parle la même API la remplace par quatre variables : `BANK_INTERNAL_URL`, `BANK_PUBLIC_URL`, `BANK_API_TOKEN` et `BANK_WEBHOOK_SECRET`. On démarre alors sans la nôtre :

```bash
docker compose up -d --wait --scale bank=0 --scale bank-worker=0 --scale bank-migrate=0
```

## Arrêter et relancer

- `docker compose down` arrête tout et garde les données. Avec `--volumes`, il les efface, sans retour possible.
- Docker relance un programme qui s'arrête seul. Il ne relance pas ce que vous avez arrêté, même avec `docker compose kill` : il faut `docker compose start`.
- **Après une coupure de la base, relancez d'abord la base.** Les workers la retrouvent seuls ([fiche 9](formations/09-les-pannes.md)).
- Un worker s'arrête de lui-même chaque heure, et Docker le relance. Rien ne s'accumule ainsi sans fin dans sa mémoire.

**Le contrôle de santé ne prouve pas que le travail avance.** Pour un worker, il prouve que sa file est joignable, rien de plus. Un message bloqué ou mis de côté ne le fait pas échouer. Pour cela, il y a le [bilan](formations/09-les-pannes.md#lire-le-bilan) en développement, et `messenger:stats` en production.

## Oublier les anciens clients

L'email et la référence d'une commande restent dans la base de Notification. Une commande les efface après trente jours. **Rien ne la lance tout seul.** À programmer chaque jour, par exemple avec `cron` :

```bash
docker compose exec notification-worker php bin/console app:customers:forget --days=30
```

Elle vide aussi les messages du même âge gardés dans `failed`, qui peuvent contenir une adresse.
