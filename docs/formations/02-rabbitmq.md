# 2. RabbitMQ

RabbitMQ est un **courtier de messages** : un programme qui reçoit des messages, les garde, et les donne à ceux qui les attendent. Celui qui envoie et celui qui reçoit n'ont pas besoin d'être en marche en même temps.

## Cinq mots

| Mot | Sens | Ici |
|---|---|---|
| File | Une liste de messages en attente | `orders`, `stock`, `payment`, `notification` : une par service |
| Échangeur | L'entrée du courtier. Il ne garde rien, il distribue | `events_orders`, `events_stock`, `events_payment` |
| Clé de routage | L'étiquette du message | Le nom de l'événement, comme `order.placed.v1` |
| Liaison | Une règle : « cette clé va dans cette file » | `order.placed.v1` va dans `stock` et dans `payment` |
| Accusé de réception | « J'ai fini avec ce message, tu peux l'oublier » | Envoyé par le worker après son travail |

```mermaid
flowchart LR
    O[Commande] --> EO{{events_orders}}
    S[Stock] --> ES{{events_stock}}
    P[Paiement] --> EP{{events_payment}}
    EO --> QS[(stock)] & QP[(payment)] & QN[(notification)]
    ES --> QO[(orders)] & QP
    EP --> QO & QS & QN
```

[evenements.md](../evenements.md) donne la liste complète. L'envoyeur ne sait pas qui écoute. Ajouter un service qui écoute les commandes ne change pas une ligne de Commande.

Un **worker** est un programme qui tourne en continu et traite les messages d'une file, un par un. Si un worker meurt avant l'accusé de réception, RabbitMQ redonne le message. Le même message peut donc être traité deux fois : la [fiche 4](04-inbox-et-idempotence.md) dit comment on s'en protège.

## Tout existe avant le premier message

Dans beaucoup de projets, chaque application crée sa file à son démarrage. Imaginez que Stock n'ait encore jamais démarré, et qu'une commande arrive. La file de Stock n'existe pas : RabbitMQ jette la copie qui lui était destinée. **Aucune erreur ne le dit.** Nous l'avons essayé : le message est perdu même avec un accusé d'envoi et le drapeau AMQP « obligatoire ».

Ici, RabbitMQ crée tout lui-même, avant d'ouvrir ses ports. Il lit [definitions.template.json](../../infra/rabbitmq/definitions.template.json) : comptes, droits, échangeurs, files et liaisons. [demarrer.sh](../../infra/rabbitmq/demarrer.sh) y met les empreintes des mots de passe. Les services ont `auto_setup: false` dans leur [messenger.yaml](../../services/stock/config/packages/messenger.yaml) : ils ne créent rien.

**Ce fichier ajoute, il ne retire rien.** Au redémarrage, RabbitMQ crée ce qui manque. Une liaison effacée du fichier reste dans un RabbitMQ déjà installé, et continue de distribuer. Une file qui existe garde ses anciens réglages. Retirer un échangeur ou une liaison d'une version déjà installée demande donc une étape à part, à la main ou par un script.

## Pourquoi `alternate-exchange` ne voit pas tout

Un échangeur peut avoir un remplaçant, son `alternate-exchange`. Un message qui ne va nulle part part chez lui. Ici, c'est l'échangeur `unrouted`, relié à la file du même nom. Le bilan signale tout message qui s'y trouve.

On pourrait croire que cela protège de la file absente. Non : le remplaçant ne reçoit que les messages **sans aucun destinataire**. `order.placed.v1` en a deux. Si la file de Stock manque, celle de Paiement reçoit sa copie, et RabbitMQ est satisfait. Personne ne signale la copie perdue.

Il attrape donc une faute de frappe dans une clé, pas l'oubli d'un abonné sur deux. Contre l'oubli, il y a les définitions, et [EventMapTest](../../tools/system-tests/tests/EventMapTest.php) : il compare la documentation, les liaisons et le code.

## Des files qui survivent

Les files sont de type `quorum`. RabbitMQ écrit chaque message sur le disque avant de le confirmer. Dans une vraie installation, il le copie aussi sur plusieurs serveurs. Ici, il n'y en a qu'un : un arrêt brutal ne perd rien, la perte du disque perd tout.

`x-delivery-limit` vaut `-1` : RabbitMQ redonne un message autant de fois qu'il le faut. Avec une limite, il le jetterait après plusieurs morts du worker. Le revers est dans la [fiche 9](09-les-pannes.md#le-message-qui-bloque-sa-file).

## Les relances

Un traitement échoue. Le worker veut réessayer dans deux secondes, sans rester bloqué. Il pose le message dans une **file de délai**, que personne ne lit. Au bout de deux secondes, le message expire, et RabbitMQ le renvoie dans la file du service.

```mermaid
flowchart LR
    Q[(stock)] -->|échec| D{{delays_stock}}
    D --> F[(delay_stock_2000_retry)]
    F -->|après 2 s| R{{retry_stock}}
    R --> Q
```

Il y a une file par attente et par service, comme `delay_stock_2000_retry`. Trois réglages ont été choisis après avoir perdu des messages ([les mesures](09-les-pannes.md#les-pertes-vues-puis-corrigées)) :

- **`quorum`, `at-least-once` et `reject-publish`**. Avec les réglages courants, RabbitMQ tué pendant l'attente perd les messages. `at-least-once` lui fait garder le message jusqu'à ce que la file du service l'ait bien reçu.
- **Des files fixes.** Messenger sait créer une file pour chaque attente, au moment du besoin. Mais une file toute neuve oublie un message, pourtant confirmé, si RabbitMQ est tué dans ses premières secondes. Les vingt-quatre files naissent donc avec RabbitMQ.
- **Pas de hasard dans l'attente** : `jitter: 0`. D'habitude, Messenger fait varier l'attente de 10 % pour étaler les relances. Une attente de 1 940 ms demanderait sa propre file, qui n'existe pas. Des échecs simultanés reviennent donc ensemble.

Une attente nouvelle se change dans `messenger.yaml` et dans les définitions, droits compris. Celle de cinq secondes, quand la base est coupée, est écrite dans [DatabaseUnreachable](../../services/stock/src/Infrastructure/Messaging/DatabaseUnreachable.php). [DelayQueuesTest](../../services/stock/tests/Messaging/DelayQueuesTest.php) compare les attentes, les files et leurs liaisons, mais pas les droits. Les essais d'ensemble ont aussi leurs deux listes, dans [Broker](../../tools/system-tests/src/Broker.php) et [BrokerTopologyTest](../../tools/system-tests/tests/BrokerTopologyTest.php).

## Peut-on publier au nom d'un autre ?

Supposons que Stock soit piraté. Peut-il annoncer `payment.succeeded.v1`, pour faire croire que la commande est payée ? Il faut fermer quatre portes.

**1. La porte normale.** Chaque service publie dans son propre échangeur. Le compte `stock` écrit dans `events_stock`, avec une clé qui commence par `stock.`. Ailleurs, RabbitMQ répond 403.

**2. L'échangeur par défaut.** AMQP a un échangeur sans nom, `amq.default`, qui dépose un message directement dans la file nommée par la clé. Avec ce droit, Stock écrirait dans la file de Commande. Or Messenger s'en sert pour ramener les relances. Le droit est donc retiré, et les relances reviennent par `retry_stock`, l'échangeur du service. Une relance n'a jamais une attente nulle : Messenger la publierait alors par l'échangeur par défaut, et RabbitMQ refuserait.

**3. L'échangeur commun.** Un seul échangeur `events` pour tous paraît plus simple. Mais un message peut porter des clés en plus, dans ses en-têtes `CC` et `BCC`. RabbitMQ les contrôle quand on publie directement. Il ne les contrôle plus si le message passe d'abord par un échangeur de délai, qui le renvoie ensuite. Par ce détour, un échangeur commun distribuerait un message de Stock sous une clé de Paiement. Avec un échangeur par service, relié directement aux files, le détour ne mène à rien.

**4. Le mensonge dans le message.** RabbitMQ contrôle la clé, pas l'en-tête `type` que lit Symfony. Stock pourrait publier avec la clé `stock.reserved.v1` et écrire dedans `payment.succeeded.v1`. Le receveur vérifie donc l'auteur. Chaque message porte la propriété `user_id`, que RabbitMQ compare au compte connecté : une fausse est refusée. [RefuseForgedEvent](../../services/orders/src/Infrastructure/Messaging/RefuseForgedEvent.php) la compare ensuite à la famille de l'événement :

```php
/** Le compte RabbitMQ qui possède chaque famille d'événements écoutée ici. */
private const OWNERS = ['stock' => 'stock', 'payment' => 'payment'];
```

Un message refusé par ce contrôle va dans `failed` sans être relancé. Une relance le republierait sous le nom de notre propre service, et il serait cru. C'est aussi le seul message que son premier rejeu supprime : c'est un faux. Les autres restent dans `failed` jusqu'à leur succès, ou jusqu'à ce qu'une personne les retire.

[BrokerTopologyTest](../../tools/system-tests/tests/BrokerTopologyTest.php) essaie les portes une par une sur un vrai RabbitMQ, avec à chaque fois un témoin permis. [BadMessageTest](../../tools/system-tests/tests/BadMessageTest.php) envoie les mensonges aux workers.

**Ce qui reste possible.** Un service piraté peut toujours mentir sur ses propres événements. Il peut aussi réutiliser l'identifiant d'un message d'un autre : la [fiche 4](04-inbox-et-idempotence.md#une-limite--lidentifiant-emprunté) décrit l'effet.

## À essayer

Les files et ce qu'elles contiennent :

```bash
docker compose exec rabbitmq rabbitmqctl list_queues name type messages
```

Les droits de chaque compte :

```bash
docker compose exec rabbitmq rabbitmqctl list_permissions
```

Puis arrêtez le worker de Stock, passez une commande sur <http://127.0.0.1:8084>, et regardez à nouveau les files : la file `stock` contient un message. Relancez le worker, il disparaît.

```bash
docker compose stop stock-worker
docker compose start stock-worker
```

`rabbitmqctl` compte avec quelques secondes de retard. Attendez un peu avant de conclure.

## À retenir

- L'envoyeur connaît un échangeur, le receveur sa file. Ils ne se connaissent pas.
- Les files existent avant les services, sinon des messages se perdent sans bruit.
- `alternate-exchange` voit un message sans destinataire, pas un destinataire oublié.
- Les droits de RabbitMQ portent sur la clé. L'auteur se vérifie à la réception.

Suite : [3. L'outbox](03-outbox.md)
