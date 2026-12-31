# 3. L'outbox

Une personne clique sur « Commander ». Commande doit faire deux choses : enregistrer la commande dans PostgreSQL, et l'annoncer dans RabbitMQ. Ce sont deux programmes. Aucun des deux ne peut annuler ce que l'autre a fait.

## Le problème de la double écriture

| Ordre choisi | Panne entre les deux | Résultat |
|---|---|---|
| Enregistrer, puis annoncer | L'annonce ne part pas | Une commande que Stock ne verra jamais |
| Annoncer, puis enregistrer | L'enregistrement échoue | Des articles réservés pour une commande qui n'existe pas |

Changer l'ordre ne répare rien. Attraper l'erreur non plus : si le serveur s'éteint entre les deux, aucun `catch` ne s'exécute.

## La solution : une seule écriture

L'annonce est d'abord écrite **dans la même base que la commande, dans la même transaction**. Une transaction, c'est tout ou rien : les deux existent, ou aucune. Cette liste d'annonces à envoyer s'appelle l'**outbox**, la boîte d'envoi.

Un second programme, le **relais**, lit l'outbox et porte chaque message à RabbitMQ. Il efface la ligne quand RabbitMQ a confirmé.

```mermaid
sequenceDiagram
    participant C as Commande
    participant B as Base orders
    participant R as Relais
    participant Q as RabbitMQ
    rect rgba(128, 128, 128, 0.15)
        Note over C,B: une transaction
        C->>B: la commande
        C->>B: order.placed.v1, dans l'outbox
    end
    R->>B: quelque chose à envoyer ?
    B-->>R: order.placed.v1
    R->>Q: order.placed.v1
    Q-->>R: confirmé
    R->>B: ligne effacée
```

## Dans le code

[PlaceOrder](../../services/orders/src/Application/PlaceOrder.php) ouvre la transaction, enregistre, puis publie :

```php
$this->orders->add($order);
// L'email n'est pas enregistré avec la commande : il part avec son événement, puis le service l'oublie.
$this->events->publish(...$order->pullEvents(), ...[new ContactWasGiven($order->id, $order->reference, $email)]);
```

« Publier » n'envoie rien à RabbitMQ. [QueuedOrderEvents](../../services/orders/src/Infrastructure/Messaging/QueuedOrderEvents.php) traduit le fait en événement, et Messenger l'écrit dans la table `messenger_messages`. Une seule option le décide, dans [messenger.yaml](../../services/orders/config/packages/messenger.yaml) :

```yaml
events:
    dsn: '%env(MESSENGER_AMQP_DSN)%'
    serializer: messenger.transport.interop_serializer
    outbox: outbox
```

L'option `outbox` est une nouveauté de Symfony 8.2. Avant, il fallait écrire ce mécanisme à la main.

Le relais est un worker ordinaire : `messenger:consume outbox`. C'est le service `orders-relay` de [compose.yaml](../../compose.yaml).

## Les réglages qui comptent

- **`confirm_timeout: 3`**. Sans cette option, le relais envoie et n'attend aucune réponse. Il effacerait la ligne d'un message que RabbitMQ n'a pas reçu. Avec elle, il attend la confirmation pendant trois secondes au plus.
- **`max_retries: 1000000`**. RabbitMQ peut rester arrêté une heure. Avec trois essais, toutes les annonces partiraient dans `failed`. Le relais essaie donc sans limite pratique, toutes les cinq secondes au plus.
- **`cooldown_strategy`**. Si la base est coupée, le relais patiente au lieu de s'arrêter et de redémarrer en boucle.
- **`redeliver_timeout=60`**. Un relais prend un message, puis meurt. La ligne est marquée « en cours ». Après soixante secondes, un autre la reprend.

## Ce que l'outbox garantit

**Une annonce part si, et seulement si, le changement est enregistré.** Et la boutique prend des commandes même quand RabbitMQ est arrêté.

**Elle peut partir deux fois.** Le relais envoie, RabbitMQ confirme, et le relais meurt avant d'effacer la ligne. Elle repartira. C'est ce qu'on appelle « **au moins une fois** ». La [fiche 4](04-inbox-et-idempotence.md) s'occupe du double.

**L'ordre n'est pas garanti.** Une relance laisse passer les messages suivants.

**L'email y attend.** `order.contact.v1` porte l'adresse du client. D'habitude, elle ne passe qu'un instant dans l'outbox. Si RabbitMQ est arrêté, elle y reste jusqu'à son retour. La commande enregistrée, elle, ne contient pas l'adresse.

Commande, Stock et Paiement ont une outbox. Notification n'en a pas : elle ne publie rien.

Paiement range aussi ses travaux internes, comme « appeler la banque », dans des files de sa propre base. Le changement du paiement et le travail sont donc écrits ensemble, comme avec l'outbox.

## À essayer

Dans l'[atelier](index.md#préparer-latelier), arrêtez RabbitMQ :

```bash
docker compose stop rabbitmq
```

Passez une commande sur <http://127.0.0.1:8084>. Elle est acceptée, et reste en « vérification du stock ». Ses annonces attendent dans la base :

```bash
docker compose exec postgres psql -U postgres orders -c "SELECT queue_name, headers::json->>'type' AS type, created_at FROM messenger_messages"
```

Relancez RabbitMQ :

```bash
docker compose start rabbitmq
```

Rechargez la page de la commande après une demi-minute environ : elle a avancé, et la table est vide.

La colonne `headers` contient du JSON, avec le nom public de l'événement et non celui d'une classe. On peut renommer une classe sans perdre les messages en attente. [FailureTest](../../services/orders/tests/Messaging/FailureTest.php) et [PlacingTest](../../services/orders/tests/Messaging/PlacingTest.php) essaient les cas de panne.

## À retenir

- Deux systèmes ne peuvent pas écrire « ensemble ». On écrit dans un seul, puis on copie.
- L'outbox remplace « peut-être jamais » par « au moins une fois ».
- Un relais qui n'attend pas la confirmation annule tout le bénéfice.

Suite : [4. L'inbox et l'idempotence](04-inbox-et-idempotence.md)
