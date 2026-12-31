# 7. Les contrats

Deux services s'échangent des messages sans partager de classe. Il leur faut un accord écrit : un **contrat**. Il dit le nom de l'événement, ses champs et leur forme.

## Un schéma et un exemple par événement

Les contrats sont dans [contracts/](../../contracts). Chacun est un **schéma JSON** : un fichier qui décrit la forme d'un autre fichier JSON. Voici un extrait de [order.placed.v1](../../contracts/order.placed.v1.schema.json) :

```json
"quantity": {
    "type": "integer",
    "minimum": 1,
    "maximum": 10,
    "description": "Nombre d'exemplaires"
}
```

À côté, un exemple complet. Celui de [stock.refused.v1](../../contracts/examples/stock.refused.v1.json) :

```json
{
    "orderId": "0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15",
    "shortages": [
        {
            "ref": "INFUSEUR",
            "wanted": 2,
            "available": 1
        }
    ]
}
```

L'exemple sert de documentation, et de donnée d'essai aux deux côtés.

## Un nom public

Le type d'un message est un nom choisi, comme `order.placed.v1`, et non celui d'une classe PHP. L'attribut `#[AsMessage]` fait le lien. Voici la classe de [Stock](../../services/stock/src/Infrastructure/Messaging/Incoming/OrderPlaced.php) :

```php
/** Seulement ce que Stock utilise : le total, présent dans le contrat, est ignoré. */
#[AsMessage(serializedTypeName: 'order.placed.v1')]
final readonly class OrderPlaced
```

Celle de [Commande](../../services/orders/src/Infrastructure/Messaging/Published/OrderPlaced.php) est différente. Les deux ne se connaissent pas. L'`interop_serializer` de Symfony 8.2 écrit et lit ce JSON avec de simples en-têtes. Un service écrit dans un autre langage pourrait donc se brancher.

Pour l'outbox et les travaux internes, le même nom public est écrit en base. On peut renommer ou déplacer une classe, et les messages en attente se lisent encore. Deux classes font exception, [AskBank](../../services/payment/src/Infrastructure/Jobs/AskBank.php) et [AbandonPayment](../../services/payment/src/Infrastructure/Jobs/AbandonPayment.php) : Symfony écrit leur nom dans un message en attente. Leur commentaire le dit.

## Lire avec tolérance, écrire avec rigueur

**Celui qui lit ignore ce qu'il ne connaît pas.** Le schéma accepte un champ inconnu. Commande peut donc ajouter un champ sans prévenir personne. Stock déclare seulement `orderId` et les articles.

**Celui qui écrit ne publie que ce qui est au contrat.** Son test refuse un champ en trop. Sans cela, un champ interne partirait un jour par erreur, et quelqu'un finirait par s'en servir.

| Test | Ce qu'il vérifie |
|---|---|
| [ContractsTest](../../tools/system-tests/tests/ContractsTest.php) | Chaque exemple suit son schéma. L'email et la référence sont dans un seul contrat |
| `PublishedEventsTest`, par exemple [chez Commande](../../services/orders/tests/Messaging/PublishedEventsTest.php) | Ce que le service publie suit le contrat, sans rien de plus |
| `IncomingEventsTest`, par exemple [chez Stock](../../services/stock/tests/Messaging/IncomingEventsTest.php) | Le service comprend l'exemple du contrat |
| [EventMapTest](../../tools/system-tests/tests/EventMapTest.php) | [evenements.md](../evenements.md), les liaisons de RabbitMQ et les classes disent la même chose |

Ces tests n'ont pas besoin des quatre services en marche. Commande vérifie sa moitié, Stock la sienne, et le contrat les relie.

## Changer un contrat

| Changement | Que faire |
|---|---|
| Ajouter un champ facultatif | L'ajouter au schéma et à l'exemple. Les lecteurs l'ignorent tant qu'ils n'en ont pas besoin |
| Renommer ou retirer un champ, changer son sens | Créer `order.placed.v2` à côté de `order.placed.v1` |

Pour un `v2`, la suite se fait dans l'ordre :

1. RabbitMQ reçoit la nouvelle liaison ;
2. chaque lecteur apprend à lire `v2`, et garde `v1` ;
3. l'envoyeur publie `v2` ;
4. quand plus aucun `v1` n'attend, ni dans une file, ni dans une outbox, ni dans `failed`, on retire l'ancien.

On ne livre jamais les quatre services au même instant. Il y a donc toujours un moment où deux versions vivent ensemble.

## Se méfier de ce qui arrive

Un contrat dit ce qui **devrait** arriver. Le code se prépare au reste, dans deux classes recopiées dans chaque service :

- [BoundedSerializer](../../services/stock/src/Infrastructure/Messaging/BoundedSerializer.php) limite le corps à 64 Kio et ne garde que les en-têtes connus. RabbitMQ refuse de son côté un message de plus de 1 Mio.
- [SafeSerializer](../../services/stock/src/Infrastructure/Messaging/SafeSerializer.php) attrape l'erreur de lecture. Sans lui, un message illisible arrêterait le worker, RabbitMQ le redonnerait, et le worker s'arrêterait à nouveau.

Un message illisible est relancé comme les autres, puis mis dans `failed`. S'il était trop gros, seul son début y est gardé : on peut l'examiner, pas le rejouer. Entre deux essais, l'erreur précédente n'est que dans le journal : le worker ne croit pas une erreur écrite dans un message, car l'envoyeur aurait pu l'écrire lui-même.

La [fiche 9](09-les-pannes.md#un-message-illisible) mesure ce que coûte un tel message aux suivants.

## À essayer

Ajoutez un champ `"extra": 1` à la fin de `contracts/examples/order.confirmed.v1.json`, sans l'ajouter au schéma, puis :

```bash
./service system-tests vendor/bin/phpunit tests/ContractsTest.php
```

Le test échoue : l'exemple montre un champ que le schéma ne décrit pas. `git restore contracts` remet le fichier.

## À retenir

- Le contrat est du JSON, pas une classe partagée.
- Lire avec tolérance, écrire avec rigueur.
- Un changement qui casse crée une nouvelle version, à côté de l'ancienne.
- Un message mal formé ne doit ni arrêter le worker, ni disparaître.

Suite : [8. Le webhook signé](08-le-webhook-signe.md)
