# Symfony Senior Nv4 : une boutique en microservices

Dix-neuvième niveau du parcours de formation Symfony, et quatrième du palier Senior. Le projet est une boutique : on commande, le stock réserve, on paie, un email part. On peut annuler et être remboursé.

Quatre petites applications se partagent ce travail. Ce sont des **microservices** : chacune a son code, sa base et ses programmes. Elles ne s'appellent pas entre elles. Elles s'envoient des messages, par **RabbitMQ**. Le sujet du niveau tient en une question : **comment rester juste quand une partie tombe en panne ?**

## Le trajet d'une commande

Une flèche en pointillés est un message qui passe par RabbitMQ. Une flèche pleine est un appel direct, en HTTP.

```mermaid
flowchart LR
    C((Client)) -->|commande, annule| O["Commande<br/>où en est-on ?"]
    O -.->|passée, annulée| S["Stock<br/>réserve"]
    O -.->|passée, annulée| P["Paiement<br/>encaisse et rembourse"]
    S -.->|réservé| P
    S -.->|refusé| O
    P -.->|à payer, payé, échoué, remboursé| O
    P -.->|échoué| S
    P <-->|API et webhook signé| B["Banque simulée"]
    C -->|paie| B
    O -.->|confirmée, refusée, annulée| N["Notification<br/>écrit les emails"]
    P -.->|remboursé| N
```

Quatre affirmations, et leur preuve :

| Affirmation | Preuve |
|---|---|
| Un service arrêté n'empêche pas de commander. Son travail reprend à son retour | [verifier-pannes.sh](tests/verifier-pannes.sh) arrête chaque service à son tour |
| Un programme tué, dans les cinq cas essayés, ne perd aucun message | [verifier-pertes.sh](tests/verifier-pertes.sh) compte les messages, avant et après |
| Un message reçu deux fois ne débite et ne réserve qu'une fois | [verifier-coupures.sh](tests/verifier-coupures.sh) tue des workers en plein travail, puis fait le bilan |
| Un service ne peut pas annoncer un paiement à la place de Paiement | [BrokerTopologyTest](tools/system-tests/tests/BrokerTopologyTest.php) et [BadMessageTest](tools/system-tests/tests/BadMessageTest.php) essaient de mentir |

**Et les microservices étaient-ils nécessaires ?** Non. Pour cette boutique, une seule application suffirait, comme au [niveau précédent](https://github.com/baptistedev-fullstack/symfony-senior-nv3). La [fiche 10](docs/formations/10-defendre-ce-choix.md) compare les deux, chiffres à l'appui.

Commencez par [le guide de formation](docs/formations/index.md). Si vous n'avez qu'une heure, lisez [la fiche 3](docs/formations/03-outbox.md), [la fiche 5](docs/formations/05-la-saga.md), puis [la fiche 10](docs/formations/10-defendre-ce-choix.md).

## Prérequis

- Connaître Symfony, Doctrine, Messenger et Docker Compose. Les couches `Domain`, `Application` et `Infrastructure` viennent du [niveau précédent](https://github.com/baptistedev-fullstack/symfony-senior-nv3). Leur rôle est rappelé ici.
- Docker avec Docker Compose 2.24 ou plus, `git` et `openssl`. PHP et Composer ne sont pas nécessaires.
- Environ 2 Go de mémoire libre pour Docker, et 8 Go pour lancer tous les essais.

Les commandes sont écrites pour un terminal `bash` ou `zsh`. Sous Windows, utilisez WSL (non essayé).

## Démarrage avec les images publiées

Une **image** est un paquet qui contient une application, son serveur web et PHP. Les cinq de ce projet sont publiées sur GHCR, le registre d'images de GitHub : vous n'avez rien à construire. Elles sont faites pour les processeurs `amd64` (Intel et AMD). **Sur un Mac récent (Apple Silicon)**, faites l'étape 1, [construisez les images](docs/docker.md#les-images), puis reprenez à l'étape 2 dans le même terminal.

**1. Récupérer le dépôt.**

```bash
git clone https://github.com/baptistedev-fullstack/symfony-senior-nv4.git
cd symfony-senior-nv4
```

**2. Tirer les secrets au hasard.** Le script écrit seize valeurs dans `.env.local`, lisible par vous seul. Git ignore ce fichier.

```bash
bash infra/creer-secrets.sh
```

**3. Dire à Docker Compose quels fichiers lire**, pour ce terminal. Refaites cette ligne dans chaque nouveau terminal. Sans elle, Compose lirait `compose.yaml`, le projet de développement.

```bash
export COMPOSE_FILE=compose.prod.yaml COMPOSE_ENV_FILES=.env.local
```

**4. Démarrer.** La commande rend la main quand tout répond.

```bash
docker compose up -d --wait
```

**5. Commander.** Ouvrez <http://127.0.0.1:8084>. Demandez deux théières, donnez une adresse inventée comme `client@exemple.fr`, et cliquez sur « Commander ». La page dit « vérification du stock ». Rechargez-la : « 60,00 € à payer ».

**6. Payer.** Cliquez sur « Payer ». Vous êtes sur la banque simulée, qui n'encaisse rien. Cliquez sur « Payer » : vous revenez à la boutique. Rechargez la page : la commande est **confirmée**. L'email est dans la boîte d'essai, <http://127.0.0.1:8086>.

**7. Annuler.** Sur la page de la commande, cliquez sur « Annuler ». Rechargez : « annulée, 60,00 € remboursés ». Deux emails de plus sont arrivés.

**8. Se faire refuser.** Il n'y a qu'un infuseur en stock. Demandez-en deux : la commande est refusée, et la banque n'est pas interrogée.

**9. Payer trop tard.** Donnez une minute pour payer, au lieu de quinze :

```bash
echo 'PAYMENT_DELAY=PT1M' >> .env.local
docker compose up -d --wait
```

Passez une commande. À la banque, choisissez « **Payer après le délai** ». La banque accepte, mais encaisse après la date limite. Vous revenez à la boutique. Attendez une minute et demie, puis rechargez la page : elle est refusée, « délai dépassé », et l'argent est remboursé.

Pour retrouver les quinze minutes, retirez la ligne `PAYMENT_DELAY=PT1M` de `.env.local`, puis relancez `docker compose up -d --wait`.

**10. Arrêter un service.** Arrêtez celui qui réserve le stock, et passez une commande :

```bash
docker compose stop stock-worker
```

La boutique l'accepte. Elle reste en vérification. Relancez le service : la commande avance seule.

```bash
docker compose start stock-worker
```

Si un port est pris, ajoutez par exemple `ORDERS_PORT=8094` dans `.env.local`. Les autres variables sont dans [docker.md](docs/docker.md#les-variables-de-la-production).

### Gérer la boutique

Il n'y a pas d'écran d'administration. Une commande enregistre une livraison, une autre efface les adresses des anciens clients :

```bash
docker compose exec stock-worker php bin/console app:stock:receive INFUSEUR 20
docker compose exec notification-worker php bin/console app:customers:forget --days=30
```

La seconde est à programmer chaque jour ([docker.md](docs/docker.md#oublier-les-anciens-clients)).

### Arrêter

```bash
docker compose down
```

Les données restent. `docker compose down --volumes` les efface, sans retour possible.

## Démarrage pour développer

Prenez un **nouveau terminal**, sans la ligne `export` précédente, et arrêtez la production : les deux utilisent les mêmes ports. Aucun secret n'est à créer.

```bash
docker compose build system-tests
for nom in orders stock payment notification bank system-tests; do ./service $nom composer install; done
docker compose up -d --wait
```

Le code est monté dans les conteneurs : une page modifiée est lue aussitôt. Un worker, lui, est à redémarrer.

Le script [service](service) lance une commande dans un service : `orders`, `stock`, `payment`, `notification`, `bank` ou `system-tests`.

```bash
./service stock composer test:domaine
./service stock composer test
./service stock composer qualite
```

| Commande | Ce qu'elle fait |
|---|---|
| `composer test:domaine` | Les règles et les gestes, sans framework ni base |
| `composer test` | Joue les migrations, compare les tables aux classes, puis lance toute la suite |
| `composer architecture` | Deptrac : qui a le droit d'utiliser quoi |
| `composer qualite` | Style, configuration, PHPStan, puis Deptrac |
| `composer mutation` | Modifie les règles et vérifie qu'un test échoue |

La banque a seulement `test` et `qualite`. Les essais d'ensemble se lancent par des scripts, sur leur propre pile : voir [ci-cd.md](docs/ci-cd.md#rejouer-la-ci-chez-soi).

Après quelques commandes, demandez si tout s'accorde entre les quatre bases, la banque et les emails :

```bash
./service system-tests bin/bilan
```

## Les pages

Stock et Notification n'ont pas de page. Paiement n'ouvre aucun port vers votre machine : seule la banque l'appelle, depuis le réseau des conteneurs.

| Où | Adresse | Méthodes | Rôle |
|---|---|---|---|
| Boutique | `/` | `GET` | Les produits et le formulaire |
| Boutique | `/commander` | `POST` | Passer une commande |
| Boutique | `/commande/{reference}` | `GET` | Suivre une commande |
| Boutique | `/commande/{reference}/annuler` | `POST` | L'annuler |
| Boutique | `/sante/vivant` | `GET`, `HEAD` | PHP répond |
| Boutique | `/sante/pret` | `GET`, `HEAD` | La base répond aussi |
| Paiement | `/webhook/bank` | `POST` | Recevoir une annonce signée de la banque |
| Paiement | `/sante/vivant` | `GET`, `HEAD` | PHP répond |
| Paiement | `/sante/pret` | `GET`, `HEAD` | La base répond aussi |
| Banque | `/payer/{id}` | `GET` | La page de paiement |
| Banque | `/payer/{id}` | `POST` | Payer, refuser, ou payer après le délai |
| Banque | `/api/payments` | `POST` | Ouvrir un paiement |
| Banque | `/api/payments` | `GET` | Le relevé, pour le bilan |
| Banque | `/api/refunds` | `POST` | Rembourser |
| Banque | `/sante/vivant` | `GET`, `HEAD` | PHP répond |
| Banque | `/sante/pret` | `GET`, `HEAD` | La base répond aussi |

## La boutique installée

| Produit | Référence | Prix | Stock de départ |
|---|---|---|---|
| Théière | `THEIERE` | 30,00 € | 20 |
| Tasse | `TASSE` | 8,00 € | 50 |
| Boîte à thé | `BOITE` | 12,50 € | 10 |
| Infuseur | `INFUSEUR` | 6,90 € | 1 |

Les noms et les prix sont dans Commande. Stock ne connaît que les références.

## Les règles de la boutique

- Une commande contient de 1 à 10 exemplaires de chaque produit choisi.
- Le stock accepte toute la commande, ou rien.
- Il reste 15 minutes pour payer. Ensuite, la commande est refusée et les articles reviennent en stock.
- L'argent reçu après la limite est rendu.
- Une commande confirmée s'annule pendant 24 heures. Les articles et l'argent sont rendus.
- Un email part à chaque étape : confirmée, refusée, annulée, remboursée.

## Limites connues

**Le choix d'architecture**

- **Une seule application suffirait pour cette boutique.** Les microservices sont le sujet, pas une nécessité. Voir [la fiche 10](docs/formations/10-defendre-ce-choix.md#quand-sen-passer).
- **RabbitMQ et PostgreSQL n'existent qu'en un exemplaire.** Leur arrêt est supporté. La perte de leur disque ne l'est pas : il n'y a ni copie ni sauvegarde.
- **La garantie est « au moins une fois, avec un effet unique en base »**, et non « exactement une fois ».

**La sécurité**

- **Il n'y a pas de comptes.** N'importe qui peut réserver tout le stock pendant quinze minutes, et saisir l'adresse email d'une autre personne. Les emails restent donc dans la boîte d'essai Mailpit. N'ouvrez pas ce site tel quel sur internet.
- **La référence d'une commande suffit pour la voir et l'annuler.** Elle est longue et tirée au hasard. Mais toute personne qui reçoit l'adresse de la page a vos droits. La banque la reçoit aussi, dans le lien de retour.
- **Un service piraté pourrait réutiliser l'identifiant d'un message.** Une commande resterait bloquée, ou l'argent d'une annulation ne serait pas rendu. Le bilan le montre, rien ne l'empêche. Voir [la fiche 4](docs/formations/04-inbox-et-idempotence.md#une-limite--lidentifiant-emprunté).
- **Derrière un proxy, deux réglages sont à votre charge.** Voir [docker.md](docs/docker.md#derrière-un-proxy-en-https).

**L'argent**

- **Aucun argent réel ne circule.** La banque est simulée.
- **Payer dans la toute dernière seconde peut donner un refus suivi d'un remboursement.** De même si le site de Paiement est arrêté quand la banque l'appelle, et ne revient qu'après la limite. Voir [la fiche 5](docs/formations/05-la-saga.md#payer-au-même-instant-que-la-limite).
- **Un remboursement impossible attend une personne.** Après une heure d'essais environ, il va dans la file `failed`. La page dit toujours « remboursement en cours ».
- **Si la banque annonce un autre montant ou se contredit, rien n'est remboursé seul.** Le message attend aussi dans `failed`.
- **Une demande de paiement abandonnée n'est pas dans `failed`.** Son erreur n'est que dans le journal. Voir [la fiche 8](docs/formations/08-le-webhook-signe.md#la-demande-abandonnée).

**La commande et les emails**

- **Une page ne se met pas à jour seule.** Il n'y a pas de JavaScript : rechargez-la.
- **Revenir en arrière et changer les quantités montre l'ancienne commande.** Pour en passer une autre, ouvrez la page de la boutique. Voir [la fiche 4](docs/formations/04-inbox-et-idempotence.md#le-double-clic).
- **Un formulaire refusé par le contrôle de sécurité revient vide**, avec un nouvel identifiant. Si le premier envoi avait réussi, une seconde commande est possible.
- **Un email peut arriver en plusieurs exemplaires** après une panne, et « annulée » avant « confirmée ».
- **L'email de refus dit seulement « stock insuffisant ».** Le détail est sur la page.
- **Les adresses ne s'effacent pas seules.** Une commande est à programmer. En attendant RabbitMQ, une adresse peut aussi rester dans l'outbox de Commande.

**L'exploitation**

- **Rien n'alerte.** Il n'y a pas de surveillance de la file `failed` : regardez-la, ou programmez le contrôle.
- **Quelques messages illisibles ralentissent toute leur file**, et un message qui tue son worker la bloque. Voir [la fiche 9](docs/formations/09-les-pannes.md#le-message-qui-bloque-sa-file).
- **Les traces ne sont pas dans la production.** Voir [docker.md](docs/docker.md#les-journaux-et-les-traces).
- **`amd64` seulement** pour les images publiées.

**Hors sujet à ce niveau** : panier, promotions, livraison, comptes, écrans d'administration, vrai paiement, plusieurs monnaies, remboursement partiel, event sourcing, Kubernetes, passerelle d'API, RabbitMQ sur plusieurs machines.

## Documentation

| Document | Contenu |
|---|---|
| [Le guide](docs/formations/index.md) | L'ordre de lecture, l'atelier et le vocabulaire |
| [1. Découper en services](docs/formations/01-decouper-en-services.md) | Quatre services, et ce qu'ils ne partagent pas |
| [2. RabbitMQ](docs/formations/02-rabbitmq.md) | Échangeurs, files, relances et droits |
| [3. L'outbox](docs/formations/03-outbox.md) | Enregistrer et annoncer, sans perdre l'un des deux |
| [4. L'inbox et l'idempotence](docs/formations/04-inbox-et-idempotence.md) | Recevoir deux fois, agir une fois |
| [5. La saga](docs/formations/05-la-saga.md) | Une histoire en plusieurs transactions, et le désordre |
| [6. Compenser](docs/formations/06-compenser.md) | Rendre les articles et l'argent |
| [7. Les contrats](docs/formations/07-les-contrats.md) | Se comprendre sans code commun |
| [8. Le webhook signé](docs/formations/08-le-webhook-signe.md) | Parler à une autre entreprise |
| [9. Les pannes](docs/formations/09-les-pannes.md) | Les provoquer, et lire le bilan |
| [10. Défendre ce choix](docs/formations/10-defendre-ce-choix.md) | Le coût mesuré, et les questions d'un entretien |
| [evenements.md](docs/evenements.md) | Qui annonce quoi, et qui l'écoute |
| [arborescence.md](docs/arborescence.md) | Chaque fichier |
| [base-de-donnees.md](docs/base-de-donnees.md) | Quatre bases et leurs tables |
| [docker.md](docs/docker.md) | Les services, les images, les variables |
| [ci-cd.md](docs/ci-cd.md) | Les vérifications et la publication |
| [git.md](docs/git.md) | Les branches et les commits |
| [versions.md](docs/versions.md) | Paquets, images, nouveautés |

## Navigation dans le parcours

- Niveau précédent : [symfony-senior-nv3](https://github.com/baptistedev-fullstack/symfony-senior-nv3), une boutique en DDD, dans une seule application.
- Niveau suivant : [symfony-senior-nv5](https://github.com/baptistedev-fullstack/symfony-senior-nv5), la facturation de plusieurs entreprises. C'est le dernier.

## Licence

MIT, voir [LICENSE](LICENSE).
