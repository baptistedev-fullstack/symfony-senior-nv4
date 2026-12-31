# Les événements

Chaque service annonce ce qui lui est arrivé, et ne sait pas qui l'écoute. RabbitMQ porte chaque événement aux files des services qui l'écoutent.

| Événement | Publié par | Écouté par | Contient |
|---|---|---|---|
| `order.placed.v1` | Commande | Stock, Paiement | articles, total |
| `order.contact.v1` | Commande | Notification | email, référence |
| `stock.reserved.v1` | Stock | Paiement | rien de plus |
| `stock.refused.v1` | Stock | Commande | manques |
| `payment.requested.v1` | Paiement | Commande | adresse de paiement, date limite |
| `payment.succeeded.v1` | Paiement | Commande | montant |
| `payment.failed.v1` | Paiement | Commande, Stock | raison |
| `payment.refunded.v1` | Paiement | Commande, Notification | montant |
| `order.confirmed.v1` | Commande | Notification | montant |
| `order.refused.v1` | Commande | Notification | raison |
| `order.cancelled.v1` | Commande | Stock, Paiement, Notification | rien de plus |

Tous portent l'identifiant interne de la commande, `orderId`. Sa référence publique et l'email du client voyagent dans le seul `order.contact.v1` : Stock et Paiement ne les reçoivent jamais.

Les contrats sont dans [`contracts/`](../contracts) : un schéma JSON et un exemple par événement. [EventMapTest](../tools/system-tests/tests/EventMapTest.php) compare ce tableau aux liaisons de RabbitMQ et aux classes des services : un oubli d'un côté le fait échouer.

## Suivre les cinq parcours

| Parcours | Événements, dans l'ordre habituel |
|---|---|
| Payée | `order.placed.v1`, `stock.reserved.v1`, `payment.requested.v1`, `payment.succeeded.v1`, `order.confirmed.v1` |
| Il manque un article | `order.placed.v1`, `stock.refused.v1`, `order.refused.v1` |
| Paiement refusé, ou trop tard | `order.placed.v1`, `stock.reserved.v1`, `payment.requested.v1`, `payment.failed.v1`, `order.refused.v1` |
| Payée après la limite | Le parcours précédent, puis `payment.refunded.v1` |
| Annulée | Le parcours « payée », puis `order.cancelled.v1` et `payment.refunded.v1` |

`order.contact.v1` part toujours avec `order.placed.v1`. Si la banque ne répond pas, `payment.failed.v1` arrive sans `payment.requested.v1`. L'ordre peut changer : la [fiche 5](formations/05-la-saga.md#les-messages-se-croisent) dit ce que chaque service en fait. [JourneyTest](../tools/system-tests/tests/JourneyTest.php) joue ces parcours sur la vraie pile.

## Le nom et l'enveloppe

Un nom a trois parties : qui parle, ce qui s'est passé, et la version du contrat. Il est au passé, car un événement est un fait. Personne ne peut le refuser.

| Autour du JSON | Rôle |
|---|---|
| La clé de routage | Le nom de l'événement. RabbitMQ s'en sert pour distribuer |
| L'en-tête `type` | Le même nom. Symfony s'en sert pour choisir la classe |
| `message_id` | L'identifiant du message, le même à chaque relance. L'inbox s'en sert |
| `correlation_id` | L'identifiant de la commande, pour suivre les journaux |
| `user_id` | Le compte qui publie. RabbitMQ refuse un faux |
| `traceparent` | L'étape de la trace, si les traces sont allumées |

## Ce qui n'est pas un événement

Paiement se donne aussi du travail : interroger la banque, contrôler la date limite, reporter un webhook, rembourser. Ces messages restent dans sa base, et aucun autre service ne les voit. Un événement dit « voilà ce qui s'est passé ». Un travail dit « fais ceci ». Les mélanger obligerait les autres services à connaître la banque.

## Ajouter un événement ou un abonné

1. Le schéma et l'exemple, dans `contracts/`.
2. La liaison entre l'échangeur du publicateur et la file de l'abonné, dans [definitions.template.json](../infra/rabbitmq/definitions.template.json). Un nouvel abonné demande aussi son compte, sa file et ses files de délai.
3. La classe publiée, et la classe lue chez chaque abonné. Celui-ci ajoute le publicateur aux auteurs qu'il accepte, dans [RefuseForgedEvent](../services/stock/src/Infrastructure/Messaging/RefuseForgedEvent.php), s'il ne l'écoutait pas encore.
4. La ligne du tableau, en haut de cette page.

RabbitMQ lit les définitions à son démarrage : `docker compose restart rabbitmq`. Il ajoute, et ne retire rien ([fiche 2](formations/02-rabbitmq.md#tout-existe-avant-le-premier-message)).
