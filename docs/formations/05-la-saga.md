# 5. La saga

Dans une seule application, une commande serait une transaction : réserver, payer, confirmer, tout ou rien. Avec quatre bases, cette transaction n'existe pas. On la remplace par une **saga** : une suite de petites transactions, une par service, reliées par des événements. Si une étape échoue, on ne revient pas en arrière. On **compense** ce qui a été fait ([fiche 6](06-compenser.md)).

## Une commande payée

```mermaid
sequenceDiagram
    actor C as Client
    participant O as Commande
    participant S as Stock
    participant P as Paiement
    participant B as Banque
    participant N as Notification

    C->>O: Commander
    O-->>S: order.placed.v1
    O-->>P: order.placed.v1
    O-->>N: order.contact.v1
    S-->>P: stock.reserved.v1
    P->>B: ouvrir un paiement
    P-->>O: payment.requested.v1
    C->>B: payer
    B->>P: webhook
    P-->>O: payment.succeeded.v1
    O-->>N: order.confirmed.v1
```

Une flèche en pointillés est un événement, une flèche pleine un appel HTTP. L'[index](index.md#le-trajet-dune-commande) relie chaque étape à son fichier.

## Personne ne dirige

Aucun programme ne connaît toute l'histoire. Chaque service écoute, fait sa part, puis annonce le résultat. C'est une **chorégraphie**. L'autre façon est l'**orchestration** : un chef d'orchestre envoie des ordres et attend les réponses.

| | Chorégraphie | Orchestration |
|---|---|---|
| Où lire le parcours | Dans plusieurs services, donc dans [evenements.md](../evenements.md) | Dans une seule classe |
| Ajouter un service qui écoute | Les autres ne changent pas | Le chef change |
| Si une partie tombe | Le reste avance | Sans le chef, rien n'avance |
| Risque | Perdre la vue d'ensemble | Tout mettre dans le chef |

Avec quatre services et onze événements, la chorégraphie reste lisible. Avec dix étapes et des branches, une orchestration serait plus claire.

## Les états

### Les états d'une commande

| État | Sens |
|---|---|
| `checking` | Le stock ou la banque n'a pas encore répondu |
| `to_pay` | La page de paiement est prête |
| `confirmed` | L'argent est reçu |
| `refused` | Il manque un article, ou le paiement a échoué |
| `cancelled` | Le client a annulé une commande confirmée |

### Les états d'un paiement

| État | Sens |
|---|---|
| `waiting` | Il manque le montant ou la réservation |
| `asked` | La banque est interrogée |
| `open` | Le client peut payer |
| `paid` | L'argent est reçu à temps |
| `failed` | Refusé, trop tard, ou banque injoignable |

### Les états d'une réservation

| État | Sens |
|---|---|
| `accepted` | Les articles sont retirés du stock |
| `refused` | Il en manquait au moins un. Rien n'est retiré |
| `released` | Les articles sont revenus en stock |

Chaque état n'avance que dans un sens. Une commande refusée ne redevient jamais payable.

## Les messages se croisent

Deux messages envoyés l'un après l'autre peuvent arriver dans l'autre ordre. Il suffit que le premier soit relancé, ou qu'ils viennent de deux services. Il y a deux réponses possibles : accepter les deux ordres, ou montrer que l'autre ordre est impossible.

**Paiement accepte les deux ordres.** Il attend le montant, venu de Commande, et « réservé », venu de Stock. Le second arrivé, quel qu'il soit, déclenche la demande à la banque. Dans [Payment](../../services/payment/src/Domain/Payment.php) :

```php
if (PaymentStatus::Waiting === $this->status && null !== $this->cents && $this->reserved) {
```

Les deux peuvent aussi arriver au même instant, chez deux workers. La ligne est créée par `INSERT … ON CONFLICT DO NOTHING`, puis verrouillée : [DoctrinePayments](../../services/payment/src/Infrastructure/Persistence/DoctrinePayments.php).

**Notification accepte tous les ordres.** « Confirmée » peut arriver avant l'adresse email. Le fait est gardé, et l'email part quand l'adresse arrive ([Customer](../../services/notification/src/Domain/Customer.php)). Un client peut aussi lire « annulée » avant « confirmée », si l'envoi du premier email a été relancé.

**Commande accepte ce qui peut se croiser.** « Payée » peut arriver avant « à payer » : la commande est confirmée, et la demande de paiement tardive est ignorée. Un remboursement est noté dans tous les états.

### Ce que chaque service ne peut pas recevoir en désordre

| Service | L'ordre impossible | Pourquoi il ne peut pas arriver |
|---|---|---|
| Commande | Une réponse pour une commande inconnue | La commande est enregistrée avant l'annonce que les autres écoutent |
| Commande | « Stock insuffisant » après « à payer » | Paiement n'interroge la banque qu'après « réservé », et Stock ne répond qu'une fois |
| Stock | « Annulée » ou « paiement échoué » avant la réservation | Ces deux événements supposent un paiement demandé, donc une réservation que Stock a déjà enregistrée |
| Paiement | « Annulée » avant « payée » | Commande n'accepte d'annuler qu'une commande confirmée, donc après l'annonce du paiement par Paiement |

L'explication est toujours la même : **la cause est enregistrée avant que sa conséquence soit annoncée**. L'outbox le garantit.

Et si cela arrivait quand même ? Le service lève une erreur, comme ici dans [ReleaseStock](../../services/stock/src/Application/ReleaseStock.php). Après ses relances, le message va dans `failed`, et le bilan le signale. Ignorer l'événement cacherait une anomalie. Les tests [EveryArrivalOrderTest](../../services/payment/tests/Domain/EveryArrivalOrderTest.php) essaient tous les ordres possibles.

## « Payé » et « trop tard » au même instant

Le client a quinze minutes pour payer. Un travail retardé, [CheckDeadline](../../services/payment/src/Infrastructure/Jobs/CheckDeadline.php), regarde ensuite si c'est fait. Il peut tomber à la même seconde que le webhook de la banque.

Paiement décide **seul**, sous le verrou de la ligne du paiement. Le premier des deux gagne, et l'autre voit une décision déjà prise. [PaidOrExpiredRaceTest](../../services/payment/tests/Persistence/PaidOrExpiredRaceTest.php) les lance ensemble.

La règle compare l'heure du **paiement**, et non celle du webhook. Mais elle ne sert que si le webhook arrive avant la fermeture. Deux cas perdent une vente, sans perdre d'argent :

- **payé dans la dernière seconde** : le contrôle ferme le paiement avant que le webhook arrive ;
- **payé à temps pendant que le site de Paiement est arrêté** : le webhook arrive après la limite.

Dans les deux cas, la commande est refusée et l'argent rendu. Attendre plus longtemps garderait les articles bloqués pour tous.

## `ChainStamp`, et pourquoi il ne sert pas ici

Symfony 8.2 apporte `ChainStamp`. On l'attache à un message avec une liste d'autres messages. Quand le premier est traité, le deuxième part, et ainsi de suite. Cela ressemble à une saga :

```php
// Exemple, qui n'est pas dans le projet.
$bus->dispatch(new Reserver($id), [new ChainStamp(new Payer($id), new Confirmer($id))]);
```

Nous ne l'utilisons pas, pour trois raisons :

- **Le premier service connaîtrait toute la suite.** Commande devrait nommer les étapes de Stock et de Paiement. C'est une orchestration cachée dans un message.
- **La suite n'est pas une ligne droite.** Après « réserver », il y a deux chemins. Après « demander le paiement », il faut attendre une personne, pendant quinze minutes.
- **Rien n'est prévu pour compenser.** Si une étape échoue, la chaîne s'arrête. Les articles restent réservés.

Il convient à une suite de tâches techniques dans une même application : recevoir une image, la réduire, puis l'envoyer.

## À essayer

Arrêtez Stock, puis passez une commande : elle reste en vérification. Regardez ce que Paiement en sait.

```bash
docker compose stop stock-worker
docker compose exec postgres psql -U postgres payment -c 'SELECT order_id, status, cents, reserved FROM payment ORDER BY order_id DESC LIMIT 1'
docker compose start stock-worker
```

Paiement connaît le montant, pas encore la réservation : `waiting`. Rejouez la dernière requête après le retour de Stock : `open`.

## À retenir

- Une saga remplace une transaction impossible par une suite de transactions et de compensations.
- Pour chaque message, demandez : « et s'il arrive avant l'autre ? »
- Un ordre impossible se démontre, puis lève une erreur au lieu d'être ignoré.
- Une décision disputée se prend à un seul endroit, sous un seul verrou.

Suite : [6. Compenser](06-compenser.md)
