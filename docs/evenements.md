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

Les contrats sont dans [`contracts/`](../contracts) : un schéma JSON et un exemple par événement. `EventMapTest` compare ce tableau aux liaisons de RabbitMQ et aux classes des services : un oubli d'un côté le fait échouer.
