# Les bases de données

Un serveur PostgreSQL, quatre bases, quatre comptes. Chaque compte ne peut ouvrir que sa base. La banque simulée a la sienne, un fichier SQLite, comme si elle était ailleurs.

| Base | Service | Tables du métier |
|---|---|---|
| `orders` | Commande | `orders` |
| `stock` | Stock | `stock_item`, `reservation` |
| `payment` | Paiement | `payment`, `webhook_event` |
| `notification` | Notification | `customer` |

Aucune clé étrangère ne relie deux bases : c'est impossible. Seul l'identifiant de la commande se retrouve partout. L'accord entre les bases repose sur les événements, et le [bilan](formations/09-les-pannes.md#lire-le-bilan) le contrôle.

[creer-bases.sh](../infra/postgres/creer-bases.sh) crée les bases et les comptes, une seule fois, quand le volume est vide. Les tables viennent ensuite des **migrations** : des fichiers PHP, dans `src/Migrations` de chaque service, qui décrivent un changement et son retour.

## Commande

### `orders`

| Colonne | Contenu |
|---|---|
| `id` | L'identifiant interne, un UUID. C'est le `orderId` des événements |
| `reference` | La référence publique, unique |
| `form_id` | Le formulaire d'origine, unique : deux clics donnent une commande |
| `lines` | Les articles, avec le nom et le prix du jour, en JSON |
| `total_cents` | Le total, en centimes |
| `placed_at` | La date de la commande |
| `status` | L'état ([fiche 5](formations/05-la-saga.md#les-états-dune-commande)) |
| `payment_url`, `payment_deadline` | Où payer, et jusqu'à quand |
| `reason`, `shortages` | Pourquoi elle est refusée, et ce qui manquait |
| `refunded_cents`, `refunded_at` | L'argent rendu |

**Il n'y a pas de colonne pour l'email.** Commande le transmet à Notification, puis l'oublie.

Les lignes sont en JSON parce qu'on les lit toujours avec leur commande, et qu'elles ne changent plus.

## Stock

### `stock_item`

| Colonne | Contenu |
|---|---|
| `ref` | La référence du produit |
| `available` | Le nombre disponible. PostgreSQL refuse un nombre négatif, même si le code se trompe |

### `reservation`

| Colonne | Contenu |
|---|---|
| `order_id` | La commande. Une seule réservation chacune |
| `quantities` | Ce qui est demandé, en JSON |
| `status` | Acceptée, refusée ou rendue |
| `shortages` | Ce qui manquait |

Les articles d'une commande sont verrouillés dans l'ordre de leur référence. Sinon, une commande « tasse puis théière » et une autre « théière puis tasse » s'attendraient l'une l'autre : un **interblocage**. [LastItemRaceTest](../services/stock/tests/Messaging/LastItemRaceTest.php) l'essaie avec deux vrais workers.

## Paiement

### `payment`

| Colonne | Contenu |
|---|---|
| `order_id` | La commande. Un seul paiement chacune |
| `status` | L'état ([fiche 5](formations/05-la-saga.md#les-états-dun-paiement)) |
| `cents` | Le montant. Vide tant que Commande ne l'a pas donné |
| `reserved` | Stock a-t-il réservé ? |
| `deadline` | La date limite, fixée au moment d'interroger la banque |
| `bank_id` | L'identifiant du paiement à la banque |
| `reason` | La raison d'un échec |
| `refund` | Rien à rendre, à rendre, ou rendu |

### `webhook_event`

Une empreinte par webhook reçu, et sa date. L'identifiant vient de la banque : son empreinte a toujours la même taille. Cette table n'est jamais vidée.

## Notification

### `customer`

| Colonne | Contenu |
|---|---|
| `order_id` | La commande |
| `received_at` | La date du premier message reçu |
| `email`, `reference` | De quoi écrire au client. Effacés par `app:customers:forget` |
| `forgotten` | Ces deux données ont été effacées |
| `facts` | Ce qui s'est passé, et ce qui a déjà été envoyé, en JSON |

## Les tables de Messenger

Les quatre bases ont ces deux tables :

| Table | Contenu |
|---|---|
| `messenger_inbox` | Les messages déjà traités ([fiche 4](formations/04-inbox-et-idempotence.md)) |
| `messenger_messages` | Les messages en attente dans la base : l'outbox, `failed`, et les travaux de Paiement. La colonne `queue_name` dit laquelle |

Elles viennent aussi d'une migration. Messenger sait les créer au premier message, mais ce serait au milieu d'une transaction du métier.

## La banque

Son fichier SQLite contient `bank_payment`, `bank_refund` et `outgoing_webhook`. La clé d'idempotence y est unique.

## Regarder

```bash
docker compose exec postgres psql -U postgres orders -c 'SELECT id, status, reason, total_cents FROM orders ORDER BY placed_at DESC LIMIT 5'
docker compose exec postgres psql -U postgres stock -c 'SELECT * FROM stock_item'
docker compose exec postgres psql -U postgres payment -c 'SELECT order_id, status, refund FROM payment LIMIT 5'
docker compose exec postgres psql -U postgres notification -c 'SELECT order_id, facts FROM customer LIMIT 5'
```

`postgres` est l'administrateur : il ouvre tout. Les services ne l'utilisent pas.

## Changer une table

Exemple avec Stock. Modifiez la classe `…Record`, puis laissez Doctrine écrire la différence :

```bash
./service stock php bin/console doctrine:migrations:diff
./service stock composer test
```

Relisez toujours la migration écrite. `composer test` la joue sur une base de test, puis vérifie que les tables et les classes disent la même chose.

Une migration tourne pendant que l'ancien code peut encore fonctionner. Ajoutez une colonne facultative d'abord, et retirez l'ancienne dans une version suivante.

## Les limites

- **Un seul serveur.** S'il s'arrête, les quatre services attendent. Dans une vraie entreprise, chaque service aurait souvent le sien.
- **Pas de sauvegarde.** Restaurer une seule des quatre bases à la date d'hier les mettrait en désaccord. C'est un vrai sujet des microservices, hors de ce niveau.
- **`webhook_event` grandit sans fin.** Un vrai site effacerait les lignes anciennes. `messenger_inbox`, elle, se vide : Symfony y efface les lignes de plus de sept jours.
