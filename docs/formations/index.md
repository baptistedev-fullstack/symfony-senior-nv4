# Le guide de formation

Ce niveau apprend à **faire travailler ensemble des services qui peuvent tomber en panne** : ne rien perdre, ne rien compter deux fois, et réparer ce qui ne peut pas être annulé. Il apprend aussi à dire quand cela n'en vaut pas la peine. Les fiches se lisent dans l'ordre. Le code est à côté, et chaque fiche dit où le voir.

## Ce que vous saurez expliquer

- Où couper une application en services, et que ne faut-il pas partager ?
- Comment enregistrer un changement et l'annoncer, sans perdre l'un des deux ?
- Que faire d'un message qui arrive deux fois, ou avant un autre ?
- Comment remplacer une transaction quand il y a quatre bases ?
- Comment rendre l'argent quand une étape échoue ?
- Comment croire un message venu d'une autre entreprise ?
- Que se passe-t-il quand RabbitMQ, la base ou la banque s'arrête ?
- Que coûtent les microservices, et quand s'en passer ?

## L'ordre de lecture

| Fiche | Titre | Ce qu'elle répond |
|---|---|---|
| [1](01-decouper-en-services.md) | Découper en services | Quatre services, et ce qu'ils ne partagent pas |
| [2](02-rabbitmq.md) | RabbitMQ | Le chemin d'un message, les relances, les droits |
| [3](03-outbox.md) | L'outbox | Enregistrer et annoncer ensemble |
| [4](04-inbox-et-idempotence.md) | L'inbox et l'idempotence | Recevoir deux fois, agir une fois |
| [5](05-la-saga.md) | La saga | Une histoire en plusieurs transactions |
| [6](06-compenser.md) | Compenser | Rendre les articles et l'argent |
| [7](07-les-contrats.md) | Les contrats | Se comprendre sans code commun |
| [8](08-le-webhook-signe.md) | Le webhook signé | Parler à une autre entreprise |
| [9](09-les-pannes.md) | Les pannes | Les provoquer, et lire le bilan |
| [10](10-defendre-ce-choix.md) | Défendre ce choix | Le coût mesuré, et les questions d'un entretien |

Les fiches 1 et 2 posent le décor. Les fiches 3 et 4 vont ensemble : l'une envoie, l'autre reçoit. Les fiches 5 et 6 racontent la commande. Les fiches 7 et 8 parlent des frontières. La fiche 9 casse tout, et la fiche 10 remet tout en question.

## Préparer l'atelier

Les fiches proposent des commandes à essayer. Elles utilisent la pile de **développement**, dans un terminal **sans** la ligne `export COMPOSE_FILE=…` du README. Si la pile de production tourne, arrêtez-la : les ports sont les mêmes.

```bash
docker compose build system-tests
for nom in orders stock payment notification bank system-tests; do ./service $nom composer install; done
docker compose up -d --wait
```

| Où regarder | Adresse |
|---|---|
| La boutique | <http://127.0.0.1:8084> |
| Les emails | <http://127.0.0.1:8086> |

Commandez, payez et annulez une fois avec le navigateur avant de lire la suite.

Le script `bin/parcours` fait les mêmes gestes depuis le terminal. Sans argument, il en donne la liste :

```bash
./service system-tests bin/parcours
```

Dans les commandes des fiches, remplacez `C-…` par la référence d'une commande. Après une expérience dans le code, `git restore services` le remet en place. Pour repartir de zéro, `docker compose down --volumes` efface les données de cette pile.

## Le trajet d'une commande

```mermaid
sequenceDiagram
    actor C as Client
    participant O as Commande
    participant S as Stock
    participant P as Paiement
    participant B as Banque
    participant N as Notification

    C->>O: 1. Commander
    O-->>S: 2. commande passée
    O-->>P: 2. commande passée
    O-->>N: 2. adresse email
    S-->>P: 3. articles réservés
    P->>B: 4. ouvrir un paiement
    P-->>O: 5. à payer
    C->>B: 6. payer
    B->>P: 7. webhook signé
    P-->>O: 8. payé
    O-->>N: 9. confirmée
    N-->>C: 10. email
```

| Étape | Où le voir |
|---|---|
| 1. La commande et ses annonces sont enregistrées ensemble | [PlaceOrder](../../services/orders/src/Application/PlaceOrder.php), [fiche 3](03-outbox.md) |
| 2. Le relais porte les annonces à RabbitMQ | [messenger.yaml](../../services/orders/config/packages/messenger.yaml), [fiche 2](02-rabbitmq.md) |
| 3. Stock réserve tout, ou rien | [ReserveStock](../../services/stock/src/Application/ReserveStock.php), [StockRoom](../../services/stock/src/Domain/StockRoom.php) |
| 4. Paiement a le montant et la réservation : il appelle la banque | [PreparePayment](../../services/payment/src/Application/PreparePayment.php), [CallBank](../../services/payment/src/Application/CallBank.php) |
| 5. La page montre le lien « Payer » | [Order](../../services/orders/src/Domain/Order.php) |
| 6. La banque encaisse | [Bank](../../tools/fake-bank/src/Bank.php) |
| 7. Paiement vérifie la signature et range un travail | [BankWebhookConsumer](../../services/payment/src/Infrastructure/Web/BankWebhookConsumer.php), [fiche 8](08-le-webhook-signe.md) |
| 8. Paiement décide : à temps, ou trop tard | [SettlePayment](../../services/payment/src/Application/SettlePayment.php), [fiche 5](05-la-saga.md) |
| 9. La commande est confirmée | [FollowOrder](../../services/orders/src/Application/FollowOrder.php) |
| 10. L'email part | [SendDueEmails](../../services/notification/src/Infrastructure/Messaging/SendDueEmails.php), [fiche 4](04-inbox-et-idempotence.md#un-email-peut-partir-plusieurs-fois) |

L'annulation est racontée dans la [fiche 6](06-compenser.md#annuler).

## Le vocabulaire

| Mot | Sens ici | Fiche |
|---|---|---|
| Microservice | Une application avec son code, sa base et ses programmes | [1](01-decouper-en-services.md) |
| Courtier | Le programme qui garde et distribue les messages : RabbitMQ | [2](02-rabbitmq.md) |
| Événement | Un fait passé, annoncé aux autres | [2](02-rabbitmq.md) |
| Worker | Un programme qui tourne en continu et traite une file | [2](02-rabbitmq.md) |
| Outbox | Les annonces enregistrées avec le changement, en attente d'envoi | [3](03-outbox.md) |
| Relais | Le worker qui vide l'outbox vers RabbitMQ | [3](03-outbox.md) |
| Inbox | La liste des messages déjà traités | [4](04-inbox-et-idempotence.md) |
| Idempotent | Même résultat, fait une fois ou plusieurs | [4](04-inbox-et-idempotence.md) |
| Saga | Une suite de transactions, une par service | [5](05-la-saga.md) |
| Chorégraphie | Une saga sans chef : chacun réagit aux événements | [5](05-la-saga.md#personne-ne-dirige) |
| Compensation | Une action qui répare l'effet d'une autre | [6](06-compenser.md) |
| Cohérence à terme | Tout finit par s'accorder, pas au même instant | [6](06-compenser.md#annuler) |
| Contrat | La forme promise d'un événement | [7](07-les-contrats.md) |
| Webhook | Un appel HTTP que l'autre entreprise nous fait | [8](08-le-webhook-signe.md) |
| Bilan | Le contrôle de tout, vu de l'extérieur | [9](09-les-pannes.md#lire-le-bilan) |

## Les documents autour

| Document | Contenu |
|---|---|
| [README](../../README.md) | Démarrer, les pages, les limites |
| [evenements.md](../evenements.md) | Qui annonce quoi, et qui l'écoute |
| [arborescence.md](../arborescence.md) | Chaque fichier |
| [base-de-donnees.md](../base-de-donnees.md) | Quatre bases et leurs tables |
| [docker.md](../docker.md) | Les services, les images, les variables |
| [ci-cd.md](../ci-cd.md) | Les vérifications et la publication |
| [git.md](../git.md) | Les branches et les commits |
| [versions.md](../versions.md) | Paquets, images, nouveautés |
