# 8. Le webhook signé

La banque est une autre entreprise. Elle n'a ni notre base, ni notre RabbitMQ. On lui parle en HTTP, dans les deux sens :

- Paiement **appelle** la banque : « ouvre un paiement », « rembourse » ;
- la banque **rappelle** Paiement : « le client a payé ». Cet appel dans l'autre sens est un **webhook**.

L'adresse d'un webhook est souvent publique. N'importe qui pourrait y écrire « c'est payé ». Il faut donc vérifier qui parle.

## La signature

La banque et Paiement partagent un secret, `BANK_WEBHOOK_SECRET`. La banque calcule une empreinte de son message avec ce secret, et l'envoie à côté. Paiement refait le calcul. Sans le secret, on ne peut pas produire la bonne empreinte. Et si un seul caractère du message change, elle ne correspond plus.

Le projet suit **Standard Webhooks**, une convention commune à plusieurs services. Trois en-têtes accompagnent le message :

| En-tête | Rôle |
|---|---|
| `Webhook-Id` | L'identifiant de l'annonce, le même à chaque nouvel essai |
| `Webhook-Timestamp` | L'heure d'envoi |
| `Webhook-Signature` | L'empreinte de l'identifiant, de l'heure et du corps |

Symfony 8.2 sait vérifier ce format. La configuration est dans [webhook.yaml](../../services/payment/config/packages/webhook.yaml) :

```yaml
# Standard Webhooks : la signature couvre l'identifiant, l'heure d'envoi et le corps tel qu'il a été reçu.
signature_format: standard
# Cinq minutes, en secondes : plus tard, un webhook intercepté ne peut plus être renvoyé.
timestamp_tolerance: 300
```

L'heure évite le **rejeu** : une personne qui aurait copié un vrai webhook ne peut pas le renvoyer le lendemain. Pendant 5 minutes, elle le pourrait encore. L'identifiant ferme cette porte : un webhook déjà vu n'a pas d'effet.

Un webhook refusé reçoit 406. [BankWebhookTest](../../services/payment/tests/Web/BankWebhookTest.php) essaie un mauvais secret, un corps modifié, une heure trop vieille et une signature absente.

## Répondre vite, travailler après

[BankWebhookConsumer](../../services/payment/src/Infrastructure/Web/BankWebhookConsumer.php) ne décide rien. Il retient le webhook et range un travail, dans la même transaction :

```php
if ($this->webhooks->remember($event->getId())) {
    $this->jobBus->dispatch(new RecordBankAnswer($type, $payload));
}
```

Puis il répond 202 : « reçu, je m'en occupe ». Un worker fait le reste. C'est une petite inbox, dans la table `webhook_event`.

La banque répète un webhook jusqu'à une réponse 2xx. Répondre par une erreur à un message qu'on ne comprendra jamais le ferait donc revenir sans fin. Un webhook bien signé mais absurde, par exemple avec un mauvais montant, est accepté. Son travail échoue ensuite, et finit dans `failed` avec le contenu reçu. Une personne peut l'examiner. Un webhook d'un type inconnu reçoit aussi une réponse 2xx, mais ne fait rien : seul le journal le dit.

Une exception subsiste : un webhook bien signé dont le corps n'est pas du JSON reçoit 406 de Symfony, avant notre code. La banque le répéterait. La nôtre n'en envoie pas.

## Appeler la banque

[HttpBank](../../services/payment/src/Infrastructure/Bank/HttpBank.php) applique quatre règles :

- **Une clé d'idempotence** ([fiche 4](04-inbox-et-idempotence.md#la-clé-didempotence-chez-la-banque)).
- **Cinq secondes au plus.** Un worker ne peut pas attendre sans fin.
- **Aucune transaction ouverte pendant l'appel.** Sinon, une banque lente garderait des lignes verrouillées. [CallBank](../../services/payment/src/Application/CallBank.php) appelle d'abord, puis verrouille et enregistre. Pendant l'appel, le client a pu payer : c'est l'état relu sous verrou qui décide.
- **Se méfier de la réponse.** Le client va suivre l'adresse de paiement reçue. Elle doit donc commencer par l'adresse connue de la banque.

## La demande abandonnée

La banque ne répond pas. Paiement réessaie pendant deux minutes environ, puis abandonne. Comment le savoir ? Au moment d'envoyer le travail, [QueuedPaymentEvents](../../services/payment/src/Infrastructure/Messaging/QueuedPaymentEvents.php) lui attache la suite à donner à un échec :

```php
$this->jobBus->dispatch(
    new AskBank($event->orderId, $event->cents, $event->deadline),
    [new DispatchOnFailureStamp(new AbandonPayment($event->orderId))],
);
```

`DispatchOnFailureStamp` est une nouveauté de Symfony 8.2. Après la dernière relance, Messenger envoie `AbandonPayment` **à la place** du transport d'échec. La demande abandonnée n'est donc **pas** dans `failed`. Son erreur est seulement dans le journal, et on ne peut pas la rejouer à la main.

C'est voulu. Une banque injoignable n'est pas une anomalie à examiner, c'est un résultat prévu : la commande est refusée, les articles reviennent. Une demande rejouée le lendemain n'aurait pas de sens. La file `failed` garde ainsi son rôle : ce qui s'y trouve demande une personne.

Un remboursement impossible, lui, y va.

## Un seul worker pour trois files

Le service `payment-jobs` lit trois files, dans cet ordre :

1. `jobs` : les réponses de la banque, les dates limites, les abandons ;
2. `bank_requests` : ouvrir un paiement ;
3. `bank_refunds` : rembourser.

Il fait un travail à la fois. Quand il est libre, il prend d'abord dans la première file. Si la banque ne répond plus, chaque appel prend jusqu'à cinq secondes, et tout le reste attend derrière lui. Avec beaucoup de commandes, il faudrait plusieurs workers : `docker compose up -d --scale payment-jobs=2`. Les verrous le permettent, et [verifier-charge.sh](../../tests/verifier-charge.sh) l'essaie.

## La banque simulée

Elle est dans [tools/fake-bank](../../tools/fake-bank/src/Bank.php), et n'encaisse rien. Elle a son propre stockage, SQLite, et trois boutons : « Payer », « Refuser », « Payer après le délai ».

Elle enregistre le webhook dans la transaction qui décide, puis un worker l'envoie. C'est encore une outbox. Il les envoie **un par un** : si Paiement est lent, les webhooks suivants attendent leur tour. Un webhook non reçu repart après 1, 2, 4, 8, puis toutes les 10 secondes ([OutgoingWebhook](../../tools/fake-bank/src/Entity/OutgoingWebhook.php)).

Elle accepte un paiement après la date limite. C'est volontaire : la règle « trop tard » appartient à Paiement.

## Ce qui n'est pas fait

- **`webhook_event` n'est jamais vidée.** Chaque webhook y ajoute une petite ligne, sans donnée personnelle. Un vrai site effacerait les lignes plus vieilles que la tolérance et les répétitions de sa banque.
- **Le secret ne se remplace pas en douceur.** On change la valeur des deux côtés, et les webhooks envoyés entre-temps sont refusés, puis répétés.

## À essayer

Dans l'[atelier](index.md#préparer-latelier), envoyez un webhook sans signature, depuis le réseau interne :

```bash
docker compose exec payment curl -s -o /dev/null -w '%{http_code}\n' -H 'Content-Type: application/json' -d '{"type":"payment.paid","data":{}}' http://payment:8080/webhook/bank
```

La réponse est 406. Puis arrêtez le site de Paiement, payez une commande, et regardez la banque insister :

```bash
docker compose stop payment
docker compose logs --tail=5 bank-worker
docker compose start payment
```

## À retenir

- Une signature prouve qui parle, et que rien n'a changé en route.
- L'heure et l'identifiant empêchent de rejouer un vrai message.
- On range, on répond, puis on travaille.
- Jamais de transaction ouverte pendant un appel extérieur.

Suite : [9. Les pannes](09-les-pannes.md)
