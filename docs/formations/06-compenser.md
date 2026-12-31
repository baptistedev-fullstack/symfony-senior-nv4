# 6. Compenser

Stock a réservé les articles. Puis le paiement échoue. La réservation est enregistrée depuis longtemps, dans une autre base : aucun `ROLLBACK` ne peut l'effacer. Il faut une nouvelle action qui répare l'effet de la première. On l'appelle une **compensation**.

Une compensation n'efface pas l'histoire. Un client débité puis remboursé voit deux opérations sur son compte.

## Ce qui se défait, et comment

| Ce qui a été fait | Ce qui le compense | Quand |
|---|---|---|
| Articles réservés | [ReleaseStock](../../services/stock/src/Application/ReleaseStock.php) les remet en stock | Paiement échoué, ou commande annulée |
| Argent reçu | Paiement demande un remboursement à la banque | Commande annulée, ou argent arrivé après un échec |
| Email envoyé | Un autre email : « annulée », puis « remboursés » | Commande annulée |

Le dernier cas montre la limite. Un email lu ne se reprend pas. On ne peut que le compléter. C'est pourquoi « commande confirmée » part seulement quand l'argent est reçu.

## Les raisons d'un refus

| Raison | Ce qui s'est passé | Ce qu'il faut compenser |
|---|---|---|
| `stock` | Il manque un article | Rien : la banque n'a pas été interrogée |
| `declined` | La banque refuse | Les articles |
| `expired` | Pas payé à temps | Les articles, et l'argent s'il arrive ensuite |
| `unreachable` | La banque n'a pas répondu en deux minutes environ | Les articles, et l'argent s'il arrive ensuite |

L'ordre des étapes compte. On réserve d'abord, on demande l'argent ensuite. Rendre des articles est gratuit et immédiat. Rendre de l'argent dépend d'une banque. On met donc l'étape la plus difficile à défaire **le plus tard possible**.

## L'argent qui arrive trop tard

Le client peut payer après l'échec : la banque simulée accepte un paiement après la date limite, comme le ferait un virement lent. Paiement n'ignore pas cet argent. Dans [Payment](../../services/payment/src/Domain/Payment.php) :

```php
if ($this->isDecided()) {
    if (PaymentStatus::Failed === $this->status) {
        $this->giveBack($bankId, $asked);
    }

    return;
}
```

« Banque injoignable » mérite une attention particulière. Paiement a peut-être été entendu, sans avoir la réponse. Un paiement ouvert à la banque peut donc être payé plus tard. Il sera rendu de la même façon.

## Les états d'un remboursement

Le remboursement n'est pas un état du paiement, mais une information à côté. Un paiement réussi puis annulé reste un paiement réussi.

| État | Sens |
|---|---|
| `none` | Rien à rendre |
| `due` | À rendre. Un travail appelle la banque |
| `done` | Rendu |

Le passage à « dû » et le travail qui appelle la banque sont écrits dans la même transaction. L'appel utilise une clé d'idempotence ([fiche 4](04-inbox-et-idempotence.md#la-clé-didempotence-chez-la-banque)) : l'essayer deux fois ne rend l'argent qu'une fois.

## Une compensation n'a pas le droit d'échouer

Un paiement peut échouer : on prévient le client, et c'est fini. Un remboursement, non : l'argent est dû. Les deux appels à la banque n'ont donc pas les mêmes relances, dans [messenger.yaml](../../services/payment/config/packages/messenger.yaml) :

| Travail | Durée des relances | Ensuite |
|---|---|---|
| Demander un paiement | Environ deux minutes | Le paiement échoue, la commande est refusée |
| Rembourser | Environ une heure | Le travail attend une personne dans `failed` |

Pendant ce temps, la page de la commande dit « remboursement en cours ». Elle le dit aussi quand le travail est dans `failed` : le client n'est pas prévenu du problème. C'est à la personne qui exploite le site de surveiller cette file ([fiche 9](09-les-pannes.md#rejouer-ce-qui-est-dans-failed)).

Deux cas ne sont **pas** compensés automatiquement :

- la banque annonce un autre montant que celui demandé ;
- la banque dit le contraire de ce qu'elle avait dit, ou parle d'un autre paiement pour la même commande.

Dans ces deux cas, la banque et Paiement ne sont pas d'accord. Rembourser au hasard pourrait aggraver l'erreur. Le message reste dans `failed`, et une personne regarde.

## Annuler

Le client peut annuler une commande **confirmée**, pendant 24 heures. [CancelOrder](../../services/orders/src/Application/CancelOrder.php) l'enregistre et l'annonce. Trois services écoutent `order.cancelled.v1` :

```mermaid
flowchart LR
    C[Commande<br/>annulée] -.->|order.cancelled.v1| S[Stock<br/>remet les articles]
    C -.->|order.cancelled.v1| P[Paiement<br/>demande le remboursement]
    C -.->|order.cancelled.v1| N[Notification<br/>écrit au client]
    P -.->|payment.refunded.v1| C
    P -.->|payment.refunded.v1| N
```

La page dit d'abord « annulée, remboursement en cours », puis « annulée, 8,00 € remboursés ». Entre les deux, le système est dans un état intermédiaire que tout le monde peut voir. C'est la **cohérence à terme** : chaque base est juste, mais elles ne sont pas toutes à jour au même instant. Il faut des mots pour ces moments, sur la page aussi.

Une commande « à payer » ne s'annule pas : il suffit de ne pas la payer.

## À essayer

Dans l'[atelier](index.md#préparer-latelier), commandez, payez, puis annulez. Ces gestes existent aussi en commandes. La première écrit la référence, à recopier dans les suivantes :

```bash
./service system-tests bin/parcours commander client@exemple.fr BOITE=2
./service system-tests bin/parcours payer C-…
./service system-tests bin/parcours attendre C-… confirmed
./service system-tests bin/parcours annuler C-…
./service system-tests bin/parcours calme
./service system-tests bin/bilan
```

Le **bilan** relit les quatre bases, la banque, RabbitMQ et les emails. Il vérifie que tout s'accorde : argent reçu et rendu, articles, emails.

## À retenir

- Entre deux bases, on ne revient pas en arrière. On répare par une nouvelle action.
- L'étape la plus difficile à défaire vient en dernier.
- Une compensation se relance longtemps, puis appelle une personne.
- En cas de désaccord sur l'argent, on s'arrête au lieu de deviner.

Suite : [7. Les contrats](07-les-contrats.md)
