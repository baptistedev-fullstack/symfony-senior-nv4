# 4. L'inbox et l'idempotence

L'outbox garantit « au moins une fois ». Un message peut donc arriver deux fois. Cette fiche explique d'où viennent les doublons, et pourquoi ils n'ont pas d'effet.

Un traitement est **idempotent** quand le faire deux fois donne le même résultat que le faire une fois. Appuyer deux fois sur le bouton d'un étage est idempotent. Retirer deux fois un article du stock ne l'est pas.

## D'où viennent les doublons

| Origine | Ce qui se passe |
|---|---|
| Le relais meurt | RabbitMQ a le message, mais la ligne de l'outbox n'est pas effacée. Il repart |
| Le worker meurt | Le travail est enregistré, mais l'accusé de réception n'est pas parti. RabbitMQ redonne le message |
| La personne clique deux fois | Deux requêtes « Commander » |
| La réponse de la banque se perd | Paiement redemande, sans savoir si la première demande a été comprise |
| La banque n'a pas reçu notre réponse | Elle renvoie son webhook |

Le réseau ne permet pas de distinguer « pas reçu » de « reçu, mais la réponse s'est perdue ». On ne peut donc pas supprimer les doublons. On les rend sans effet. La garantie du projet est : **au moins une fois, avec un effet unique en base**.

## Premier filet : l'inbox

L'**inbox**, la boîte de réception, est une table qui retient l'identifiant des messages déjà traités. Elle s'appelle `messenger_inbox`. Chaque message a un identifiant, donné à l'envoi et gardé lors des relances.

L'identifiant est écrit **dans la même transaction que le travail**. Si le travail est annulé, l'identifiant l'est aussi, et le message pourra être repris. S'il est enregistré, l'identifiant l'est aussi, et le doublon est ignoré.

Trois réglages de [messenger.yaml](../../services/stock/config/packages/messenger.yaml) vont ensemble :

- `identity_stamps: true` donne un identifiant à chaque message ;
- `inbox: true`, sur la file d'entrée, tient la table ;
- `doctrine_transaction`, dans la liste des middlewares, met tout dans une transaction. Un **middleware** est une étape que chaque message traverse avant et après son traitement.

L'option `inbox` arrive avec Symfony 8.2. Elle garde les identifiants sept jours. Un message rejoué plus tard, depuis `failed` par exemple, ne serait plus reconnu : le second filet reste donc nécessaire.

Un quatrième réglage étonne : `reject_redelivered_messages: false`. Par défaut, Messenger retire de RabbitMQ un message redonné, pour le remettre lui-même en relance ou dans `failed`. Si la base est coupée à ce moment, il est retiré d'un côté et ne s'écrit pas de l'autre : il est perdu. L'inbox suffit contre les doublons, donc on garde le message dans RabbitMQ.

## Second filet : le métier

L'inbox reconnaît un **message** déjà vu. Elle ne reconnaît pas la même **demande** dans un autre message. Le métier a donc sa propre protection. Dans [ReserveStock](../../services/stock/src/Application/ReserveStock.php) :

```php
$items = $this->items->getForChange(array_keys($wanted));
if (null !== $this->reservations->find($orderId)) {
    return;
}
```

Une commande a une seule réservation : l'identifiant de la commande est la clé de la table. Le verrou sur les articles est pris **avant** de regarder. Deux doublons traités au même instant passent donc l'un après l'autre, et le second voit la réservation du premier.

| Service | Ce qui rend le doublon sans effet |
|---|---|
| Commande | [Order](../../services/orders/src/Domain/Order.php) ignore une réponse déjà connue, et refuse une réponse contraire |
| Stock | Une réservation par commande, rendue une seule fois |
| Paiement | Une ligne par commande. Un remboursement passe de « dû » à « fait » une seule fois |
| Notification | Une ligne par commande. Chaque fait note s'il a été envoyé |

Aucun des deux filets ne suffit seul. Sans l'inbox, chaque nouveau traitement doit être idempotent, et un oubli se paie cher. Sans le métier, deux messages différents pour la même commande comptent deux fois.

## Le double clic

La page contient un identifiant de formulaire caché, `form_id`. [PlaceOrder](../../services/orders/src/Application/PlaceOrder.php) prend un verrou sur cet identifiant, puis cherche une commande qui le porte. Le second clic attend, trouve la commande du premier, et mène à la même page.

Trois conséquences à connaître :

- **Retour en arrière, autres quantités, « Commander » : l'ancienne commande s'affiche.** C'est le même formulaire. Pour une nouvelle commande, il faut ouvrir la page de la boutique.
- **Une page trop ancienne ou un contrôle de sécurité raté rendent un formulaire vide.** Le site vérifie que l'envoi vient bien de sa page (protection **CSRF**). Sinon, il ne réaffiche rien : un autre site aurait pu choisir les articles et l'email.
- **Ce formulaire vide a un nouvel identifiant.** Si un premier envoi avait réussi sans que la personne le voie, elle peut alors commander deux fois.

## La clé d'idempotence, chez la banque

Paiement ne partage aucune base avec la banque. Il envoie donc une **clé d'idempotence** : un en-tête qui dit « c'est toujours la même demande ». Dans [HttpBank](../../services/payment/src/Infrastructure/Bank/HttpBank.php), elle vaut `pay-` suivi de l'identifiant de la commande, ou `refund-` pour un remboursement.

La banque garde la clé avec une empreinte de la demande. Même clé, même demande : elle rend la première réponse. Même clé, autre demande : elle refuse avec le code 409. La date limite fait partie de la demande. Elle est donc fixée une fois, puis transportée par le travail. Calculée à chaque essai, elle changerait, et la banque refuserait.

## Un email peut partir plusieurs fois

Un serveur d'emails n'a ni transaction ni clé d'idempotence. Notification envoie l'email, puis note « envoyé ». Entre les deux, la base peut tomber, ou le worker mourir. Au retour, l'email repart. Tant que la note ne s'enregistre pas, **chaque nouvel essai envoie une copie**.

Noter d'abord et envoyer ensuite ferait l'inverse : un email parfois jamais envoyé. Entre un email en double et un email perdu, nous avons choisi le double.

Les copies ont le même `Message-ID`, construit avec la commande et le fait annoncé. Certains logiciels de messagerie s'en servent pour n'en montrer qu'une. Le code est dans [SendDueEmails](../../services/notification/src/Infrastructure/Messaging/SendDueEmails.php) et [OrderMailer](../../services/notification/src/Infrastructure/Mail/OrderMailer.php). [FailureTest](../../services/notification/tests/Messaging/FailureTest.php) provoque la panne.

L'envoi se fait dans le worker, et non par une file d'emails : le verrou de la ligne empêche deux workers d'envoyer le même. Un serveur lent retient donc le worker, cinq secondes au plus pour chaque réponse attendue.

## Une limite : l'identifiant emprunté

L'inbox croit l'identifiant écrit dans le message. Un service piraté peut lire l'identifiant d'un événement qu'il reçoit, puis publier **un événement à lui avec ce même identifiant**. S'il est traité avant l'original, l'inbox prend l'original pour un doublon.

L'effet dépend du message ignoré. Une commande peut rester bloquée. Si Paiement ignore une annulation, il garde l'argent.

Le projet ne l'empêche pas : il faut un service déjà piraté, et un original en retard. Il le **détecte** : le bilan annonce les centimes encaissés et non rendus. [verifier-coupures.sh](../../tests/verifier-coupures.sh) joue ce scénario, puis la réparation : Commande publie de nouveau l'annulation, sous un nouvel identifiant.

## À essayer

Les messages déjà vus par Stock, après une commande dans l'[atelier](index.md#préparer-latelier) :

```bash
docker compose exec postgres psql -U postgres stock -c 'SELECT consumer, message_id, handled_at FROM messenger_inbox ORDER BY handled_at DESC LIMIT 5'
```

Puis cassez la protection du métier. Retirez le `if` de l'extrait ci-dessus dans `services/stock/src/Application/ReserveStock.php`, et lancez :

```bash
./service stock composer test:domaine
```

Deux tests échouent, dont `testARepeatedOrderPlacedReservesOnce`. Remettez le code en place avec `git restore services/stock`.

## À retenir

- « Exactement une fois » n'existe pas entre deux programmes. « Au moins une fois, sans effet en double » existe.
- L'inbox et le travail s'écrivent dans la même transaction.
- La clé d'idempotence vient de la commande, pas du hasard : après une panne, elle est la même.
- Un email ne se reprend pas. On choisit entre le doublon et la perte.

Suite : [5. La saga](05-la-saga.md)
