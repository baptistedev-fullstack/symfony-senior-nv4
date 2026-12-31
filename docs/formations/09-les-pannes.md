# 9. Les pannes

Avec un seul programme, tout marche ou rien ne marche. Avec quatre services, un courtier et une banque, il y a presque toujours une partie qui manque. Le but n'est pas d'éviter les pannes. C'est que tout redevienne juste après.

Cette fiche se lit au clavier. Préparez l'[atelier](index.md#préparer-latelier), avec une minute pour payer :

```bash
export PAYMENT_DELAY=PT1M
docker compose up -d --wait
```

`docker compose stop` arrête proprement : le programme finit son message. `docker compose kill` le tue sur-le-champ, comme une coupure de courant.

## Provoquer une panne

Après chaque essai, demandez le [bilan](#lire-le-bilan).

### Un worker est tué

```bash
docker compose kill stock-worker
```

Passez une commande sur <http://127.0.0.1:8084>. Elle est acceptée, et reste en vérification. Son message attend dans la file `stock`.

```bash
docker compose start stock-worker
```

La commande avance en quelques secondes. Tué au milieu d'une réservation, le worker n'a rien enregistré : la base annule sa transaction, et RabbitMQ redonne le message.

Les travaux internes de Paiement sont plus lents à revenir. Leur file est dans PostgreSQL, qui ne sait pas que le worker est mort. Un travail commencé est repris après une minute environ.

### RabbitMQ est tué

```bash
docker compose kill rabbitmq
```

Commandez encore : la boutique répond comme d'habitude. L'annonce attend dans l'outbox ([fiche 3](03-outbox.md)).

```bash
docker compose start rabbitmq
```

Les services se reconnectent seuls. La commande avance après une demi-minute environ, le temps que RabbitMQ démarre.

### La base est coupée

```bash
docker compose stop postgres
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8084/sante/pret
```

La réponse est 503. La page d'accueil s'affiche encore, car les produits sont dans le code. Une page de commande donne une erreur 500.

```bash
docker compose start postgres
```

Un message ne doit pas finir dans `failed` parce que la base est absente : il n'y est pour rien. De plus, `failed` est **dans** cette base. [WaitForDatabase](../../services/stock/src/Infrastructure/Messaging/WaitForDatabase.php) fait donc attendre le message sans limite, avec un essai toutes les cinq secondes.

L'attente vaut pour toute base injoignable. Un mauvais mot de passe la déclenche aussi : les messages s'accumulent sans aller dans `failed`. Le journal le dit.

Un worker qui s'arrête pendant la coupure est relancé par Docker, qui attend un peu plus longtemps à chaque fois. Il peut revenir jusqu'à une minute après la base.

### La banque est arrêtée

```bash
docker compose stop bank
```

Commandez deux boîtes à thé. Stock les réserve. Paiement appelle la banque, réessaie, puis abandonne après deux minutes environ. La commande est refusée, « banque injoignable », et les boîtes reviennent en stock.

```bash
docker compose start bank
```

### Le site de Paiement est arrêté

Passez une commande, et ouvrez la page de la banque. Puis arrêtez le site de Paiement, et payez :

```bash
docker compose stop payment
```

La banque répète son webhook. Relancez avant la fin de la minute : la commande est confirmée. Relancez après : elle est **refusée et remboursée**, car le contrôle de la date limite a tourné entre-temps ([fiche 5](05-la-saga.md#payer-au-même-instant-que-la-limite)).

```bash
docker compose start payment
```

### Le serveur d'emails est arrêté

```bash
docker compose stop mailpit
```

Passez une commande et payez-la. Elle est confirmée. L'email, lui, échoue six fois en une vingtaine de secondes, puis son message va dans `failed`. Relancez le serveur, et [rejouez-le](#rejouer-ce-qui-est-dans-failed).

```bash
docker compose start mailpit
```

Mailpit garde les emails en mémoire : son arrêt efface les anciens. Le bilan le signale par « À savoir ».

Le client n'a pas attendu : écrire un email n'est pas une condition pour vendre.

### Un message illisible

Ce geste publie un événement incomplet, au nom de Commande. Donnez la référence d'une commande :

```bash
./service system-tests bin/parcours publier orders order.placed.v1 C-…
```

Stock et Paiement le lisent, échouent, et réessaient cinq fois. Puis chacun le met de côté. Regardez la file `failed` de Stock :

```bash
docker compose exec stock-worker php bin/console messenger:failed:show
```

Pourquoi relancer un message qui ne se lira jamais ? Parce que le worker ne sait pas en être sûr. Un nouveau code peut arriver, qui sait le lire.

Ce message coûte aux autres. Après chaque échec, le worker attend de une à trois secondes, pour ne pas s'épuiser si tout est en panne. Avec un message illisible par file, on ne voit rien. Avec dix, une commande a mis une minute à devenir payable, au lieu de quelques secondes.

## Les relances

Un échec est souvent passager : une base qui redémarre, un réseau qui coupe. On réessaie donc, en attendant de plus en plus longtemps.

| File | Relances | Attentes | Ensuite |
|---|---|---|---|
| `outbox` | 1 000 000 | 1, 2, 4, puis 5 s | Sans fin en pratique : une annonce doit partir |
| `incoming` | 5 | 0,5, 1, 2, 4 et 8 s | `failed` |
| `jobs` | 5 | 1, 2, 4, 8 et 16 s | `failed` |
| `bank_requests` | 6 | 2, 4, 8, 16, 32 et 60 s | Le paiement est abandonné |
| `bank_refunds` | 13 | 2, 4, 8, 16, 32, 64, 128, 256, 512, 600, 600, 600 et 600 s | `failed` : l'argent est dû |
| `failed` | 1 000 000 | 60 s | Rejoué à la main seulement. Il y reste tant qu'il échoue |

Ces réglages sont dans le [messenger.yaml](../../services/payment/config/packages/messenger.yaml) de chaque service. Les attentes des files de PostgreSQL varient de 10 %, au hasard. Celles d'`incoming` non : chacune a sa file dans RabbitMQ ([fiche 2](02-rabbitmq.md#les-relances)).

## Lire le bilan

```bash
./service system-tests bin/bilan
```

Le bilan relit tout de l'extérieur : les quatre bases, la banque, RabbitMQ et les emails. Son code est dans [Report](../../tools/system-tests/src/Report.php).

| Il écrit | Sens |
|---|---|
| `Bilan juste à cet instant.` | Tout s'accorde. Un travail est peut-être encore en route |
| `En cours` | Un travail n'est pas fini. Ce n'est pas une erreur |
| `FAUX` | Deux parties se contredisent, ou un message est dans `failed` |
| `À savoir` | Une remarque sans gravité, par exemple un email que Mailpit a oublié en redémarrant |
| `Aucun bilan` | Il n'a pas pu lire une des parties, par exemple RabbitMQ qui démarre encore. Ce n'est ni juste, ni faux : redemandez |

Pour un verdict définitif :

```bash
./service system-tests bin/bilan --final
```

Il attend d'abord le calme, puis exige que rien ne reste en cours. Le calme se juge sur six secondes. Un worker figé plus longtemps avec un message en main pourrait lui échapper, car RabbitMQ compte ces messages avec retard. C'est rare : en cas de doute, relancez le bilan.

Le code de retour est 0 si tout est juste, 1 si quelque chose est faux, et 2 s'il n'y a pas de bilan.

Il compte les articles à partir du stock de départ. Après une livraison, `app:stock:receive`, il annonce donc un écart, `FAUX`, qui n'en est pas forcément un. Son message le rappelle.

Le bilan est un outil d'essai. Il lit les quatre bases, ce qu'aucun service n'a le droit de faire. Il n'existe pas en production.

## Rejouer ce qui est dans `failed`

`failed` contient ce qui demande une personne. **Rien n'alerte quand un message y arrive.** Chaque service a la sienne :

```bash
docker compose exec stock-worker php bin/console messenger:failed:show
docker compose exec payment-jobs php bin/console messenger:failed:show
docker compose exec orders-worker php bin/console messenger:failed:show
docker compose exec notification-worker php bin/console messenger:failed:show
```

1. **Lire l'erreur.** Ajoutez l'identifiant et `-vv` pour le détail. Celui d'un message de Notification peut montrer l'adresse du client : ne le collez pas dans un ticket.
2. **Corriger la cause** : relancer le serveur, livrer un nouveau code.
3. **Rejouer** : `messenger:failed:retry`, l'identifiant, puis `--force`.
4. **Ou retirer**, si le message n'a plus de sens : `messenger:failed:remove` et l'identifiant.

Un message rejoué sans succès retourne dans `failed`. Pendant une minute environ, la liste ne le montre pas : ne le croyez pas réglé. Une seule exception : un événement au nom d'un autre service est supprimé à son premier rejeu ([fiche 2](02-rabbitmq.md#peut-on-publier-au-nom-dun-autre-)).

Ce qu'on peut y trouver, et quoi en penser :

| Message | Ce que cela veut dire |
|---|---|
| Un remboursement, dans Paiement | La banque refuse depuis une heure. L'argent est dû |
| Une réponse de la banque, dans Paiement | Un autre montant, ou une contradiction. À voir avec elle |
| Un événement, dans Notification | Un email n'est pas parti |
| Un événement contradictoire | Un défaut du code, ou un service qui ment |

## Le message qui bloque sa file

Un message **illisible** est mis de côté. Un message qui **tue** le worker, par exemple en prenant toute sa mémoire, est un autre cas. Le worker meurt sans rien dire. RabbitMQ redonne le message en tête de file. Docker relance le worker. Il meurt à nouveau.

RabbitMQ sait jeter un message après un nombre de retours. Le projet coupe cette limite, avec `x-delivery-limit: -1` dans les [définitions](../../infra/rabbitmq/definitions.template.json). Sinon, une série de redémarrages ferait jeter un message sain. Nous préférons une file bloquée, que l'on voit, à une perte que l'on ne voit pas.

C'est rare, car la taille des messages est limitée. La sortie est de corriger le code : le message passe avec la nouvelle version. Les signes sont une file qui grandit, dans `rabbitmqctl list_queues`, et un worker qui redémarre sans arrêt, dans `docker compose ps`.

## Les pertes vues, puis corrigées

Avant d'écrire la boutique, un prototype a servi à casser des choses. Trois pannes y ont perdu des messages, avec des réglages courants :

| Panne | Avec les réglages courants | Remède | Après |
|---|---|---|---|
| RabbitMQ tué pendant que des messages attendent leur relance | **200 perdus sur 200** | Files de délai `quorum`, en `at-least-once`, avec `reject-publish` | 0 sur 200, deux fois |
| Base coupée plus longtemps que les relances | Perdu : retiré de RabbitMQ, impossible à écrire dans `failed` | `reject_redelivered_messages: false`, `x-delivery-limit: -1`, puis l'attente sans limite | Repris au retour |
| File d'un service absente au moment de l'envoi | Perdu, **sans aucune erreur** | RabbitMQ crée les files avant d'ouvrir ses ports | Rien de perdu |

Une quatrième est apparue plus tard, avec la boutique finie. Messenger créait une file de délai à la première relance de chaque durée. RabbitMQ tué juste après oubliait le message, pourtant confirmé :

| RabbitMQ tué | File créée au besoin | File déjà là |
|---|---|---|
| Aussitôt | 5 perdus sur 5 | 0 sur 5 |
| Après une seconde | 2 sur 5 | |
| Après trois secondes | 0 sur 5 | |

D'où les vingt-quatre files fixes. La même prudence explique pourquoi le contrôle de santé de RabbitMQ attend deux secondes de plus dans [compose.yaml](../../compose.yaml).

La leçon : ces pertes ne se devinent pas en lisant la documentation. Il faut couper, compter, corriger, puis recompter. [verifier-pertes.sh](../../tests/verifier-pertes.sh) le refait à chaque changement.

## Les pannes au hasard

On ne provoque à la main que les pannes auxquelles on pense. [verifier-hasard.sh](../../tests/verifier-hasard.sh) passe soixante commandes pendant que les conteneurs meurent, à des moments tirés au hasard. Puis le bilan juge. Un échec affiche sa **graine**, qui redonne les mêmes choix.

## À essayer

Faites deux pannes à la fois. Tuez RabbitMQ et le worker de Paiement, passez trois commandes, puis relancez tout :

```bash
docker compose kill rabbitmq payment-worker
docker compose start rabbitmq payment-worker
./service system-tests bin/parcours calme 120
./service system-tests bin/bilan
```

Une commande peut être refusée : la minute pour payer est passée. Ce n'est pas une erreur. Le bilan est juste.

## À retenir

- Une panne ne doit rien perdre. Elle peut retarder, et parfois faire refuser une vente.
- Relancer, attendre de plus en plus, puis mettre de côté pour une personne.
- `failed` sans surveillance est une corbeille.
- On ne sait pas qu'on ne perd rien tant qu'on n'a pas compté.

Suite : [10. Défendre ce choix](10-defendre-ce-choix.md)
