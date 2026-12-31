# 1. Découper en services

Un **microservice** est une petite application qui a son propre code, sa propre base et ses propres processus. On peut le modifier, l'arrêter ou le redémarrer sans toucher aux autres. La boutique en compte quatre.

## Quatre services, quatre questions

| Service | La question à laquelle il répond | Ce qu'il ne sait pas |
|---|---|---|
| [Commande](../../services/orders/src/Domain/Order.php) | Où en est la commande ? | Combien il reste d'articles, l'adresse email après l'avoir transmise |
| [Stock](../../services/stock/src/Domain/StockRoom.php) | Peut-on réserver ces articles ? | Le prix, le client |
| [Paiement](../../services/payment/src/Domain/Payment.php) | L'argent est-il reçu, ou à rendre ? | Les articles, le client |
| [Notification](../../services/notification/src/Domain/Customer.php) | Qu'a-t-on déjà annoncé au client ? | Les articles |

Chaque règle a une seule place. « Un paiement reçu après la date limite est rendu » est dans Paiement, et nulle part ailleurs.

La banque simulée, dans [tools/fake-bank](../../tools/fake-bank/src/Bank.php), n'est pas un cinquième service. Elle joue une entreprise extérieure. C'est pourquoi elle parle en HTTP et par webhook, et non par nos événements ([fiche 8](08-le-webhook-signe.md)).

## Ce qu'ils ne partagent pas

**Pas de base commune.** Il y a un seul serveur PostgreSQL, pour économiser la mémoire, mais quatre bases et quatre comptes. [creer-bases.sh](../../infra/postgres/creer-bases.sh) les crée, et retire à tous le droit d'ouvrir les bases des autres. Stock ne peut donc pas lire la table des commandes, même par erreur. [DatabaseIsolationTest](../../tools/system-tests/tests/DatabaseIsolationTest.php) l'essaie.

**Pas d'appel direct.** Aucun service n'appelle un autre en HTTP. S'il le faisait, l'arrêt du second bloquerait le premier. Ils s'envoient des **événements** : « la commande a été passée », « les articles sont réservés ». RabbitMQ les transporte ([fiche 2](02-rabbitmq.md)).

**Pas de classe commune.** Chaque service a ses propres classes, même pour un événement que deux services connaissent. Ils s'accordent sur du JSON ([fiche 7](07-les-contrats.md)).

Il reste un peu de code identique partout, comme la lecture prudente d'un message. Il est **recopié**. Une bibliothèque commune obligerait à livrer les quatre services ensemble à chaque changement. Le prix de la copie est l'oubli : corriger trois services sur quatre. [CopiedCodeTest](../../tools/system-tests/tests/CopiedCodeTest.php) compare les copies et échoue si l'une diffère.

## Deux identifiants pour une commande

| Identifiant | Forme | Qui le reçoit |
|---|---|---|
| `orderId` | Un UUID, interne | Tous les services, et la banque |
| La référence | `C-` et seize caractères tirés au hasard | La personne, et Notification pour écrire le lien |

La référence **ouvre la page de la commande et permet de l'annuler**. C'est donc un secret du client. Stock et Paiement n'en ont pas besoin : ils ne la reçoivent pas. Elle voyage dans un seul événement, `order.contact.v1`, avec l'adresse email. [ContractsTest](../../tools/system-tests/tests/ContractsTest.php) vérifie qu'aucun autre contrat ne les contient.

Une exception existe : le lien de paiement. La boutique y ajoute `?retour=`, l'adresse de la commande, pour que la banque sache où renvoyer le client. La banque voit donc la référence. Elle pourrait annuler la commande. Une vraie boutique fait le même choix. La banque simulée ne l'écrit ni dans sa base, ni dans ses journaux.

## Dans un service

Commande, Stock et Paiement ont trois dossiers, comme au [niveau précédent](https://github.com/baptistedev-fullstack/symfony-senior-nv3) :

| Dossier | Contenu |
|---|---|
| `Domain` | Les règles, en PHP pur, sans Symfony ni Doctrine |
| `Application` | Les gestes, comme « réserver », et les **ports** : les interfaces par lesquelles ils demandent quelque chose à l'extérieur |
| `Infrastructure` | Doctrine, les messages, les pages, la console |

Notification n'a pas d'`Application` : chacun de ses gestes tient en un appel. Une couche vide n'aurait rien apporté. Le fichier `deptrac.yaml` de chaque service, par exemple [celui de Stock](../../services/stock/deptrac.yaml), dit quelle couche peut utiliser quoi. La commande `composer architecture` le vérifie.

## Où couper ?

La première idée est souvent de couper par table : un service « produits », un service « clients ». On obtient des services qui s'appellent sans arrêt. Ici, la coupe suit les **décisions** : chaque service peut décider seul, avec les données qu'il a déjà.

Un bon indice est le nombre d'allers-retours. Pour une commande payée, chaque service travaille avec ce qu'il a reçu, sans poser de question à un autre. S'il devait en poser, la coupe serait mauvaise.

## À essayer

Il faut la pile de développement ([le guide](index.md#préparer-latelier) dit comment). Le compte de Stock ouvre sa base, puis essaie celle de Commande :

```bash
docker compose exec -e PGPASSWORD=stock-db-dev postgres psql -h 127.0.0.1 -U stock stock -c 'SELECT ref, available FROM stock_item'
docker compose exec -e PGPASSWORD=stock-db-dev postgres psql -h 127.0.0.1 -U stock orders -c 'SELECT 1'
```

La seconde commande échoue : `permission denied for database "orders"`.

## À retenir

- Un service a son code, sa base et ses processus.
- On coupe selon les décisions, pas selon les tables.
- Ne rien partager coûte de la copie. C'est le prix pour changer un service seul.
- Un identifiant qui donne un droit ne va qu'à ceux qui en ont besoin.

Suite : [2. RabbitMQ](02-rabbitmq.md)
