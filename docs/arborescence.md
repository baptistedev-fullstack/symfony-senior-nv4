# L'arborescence

Chaque fichier du dépôt et son rôle, sauf les fiches, listées dans [le guide](formations/index.md). [DocsConsistencyTest](../tools/system-tests/tests/DocsConsistencyTest.php) échoue si un fichier manque ici.

```text
services/       les quatre applications Symfony, une par service
contracts/      la forme de chaque événement
infra/          RabbitMQ, PostgreSQL et les secrets
docker/         ce que contiennent les images
tools/          la banque simulée et les essais d'ensemble
tests/          les scripts qui essaient les vraies images
docs/           cette documentation
```

## La racine

| Fichier | Rôle |
|---|---|
| [README.md](../README.md) | Démarrer, les pages, les limites |
| [AGENTS.md](../AGENTS.md) | Les règles pour un assistant de code |
| [compose.yaml](../compose.yaml) | La pile de développement |
| [compose.prod.yaml](../compose.prod.yaml) | La pile de production |
| [Dockerfile](../Dockerfile) | Les images, de développement et de production |
| [service](../service) | Lance une commande dans le conteneur d'un service |
| [.github/workflows/ci.yml](../.github/workflows/ci.yml) | La CI |
| [.dockerignore](../.dockerignore) | Ce qui n'entre pas dans une image |
| [.editorconfig](../.editorconfig) | Les réglages de l'éditeur |
| [.gitignore](../.gitignore) | Ce que Git ignore |
| [.trivyignore.yaml](../.trivyignore.yaml) | Les failles acceptées pour un temps. Aucune |
| [LICENSE](../LICENSE) | La licence MIT |

## `docs/`

| Fichier | Rôle |
|---|---|
| [evenements.md](evenements.md) | Qui annonce quoi, et qui l'écoute |
| [base-de-donnees.md](base-de-donnees.md) | Les quatre bases et leurs tables |
| [docker.md](docker.md) | Les images, les services, les variables |
| [ci-cd.md](ci-cd.md) | Les vérifications et la publication |
| [git.md](git.md) | Les branches et les commits |
| [versions.md](versions.md) | Les paquets, les images, les nouveautés |

## `contracts/`

| Événement | Forme | Donnée d'essai |
|---|---|---|
| `order.cancelled.v1` | [schéma](../contracts/order.cancelled.v1.schema.json) | [exemple](../contracts/examples/order.cancelled.v1.json) |
| `order.confirmed.v1` | [schéma](../contracts/order.confirmed.v1.schema.json) | [exemple](../contracts/examples/order.confirmed.v1.json) |
| `order.contact.v1` | [schéma](../contracts/order.contact.v1.schema.json) | [exemple](../contracts/examples/order.contact.v1.json) |
| `order.placed.v1` | [schéma](../contracts/order.placed.v1.schema.json) | [exemple](../contracts/examples/order.placed.v1.json) |
| `order.refused.v1` | [schéma](../contracts/order.refused.v1.schema.json) | [exemple](../contracts/examples/order.refused.v1.json) |
| `payment.failed.v1` | [schéma](../contracts/payment.failed.v1.schema.json) | [exemple](../contracts/examples/payment.failed.v1.json) |
| `payment.refunded.v1` | [schéma](../contracts/payment.refunded.v1.schema.json) | [exemple](../contracts/examples/payment.refunded.v1.json) |
| `payment.requested.v1` | [schéma](../contracts/payment.requested.v1.schema.json) | [exemple](../contracts/examples/payment.requested.v1.json) |
| `payment.succeeded.v1` | [schéma](../contracts/payment.succeeded.v1.schema.json) | [exemple](../contracts/examples/payment.succeeded.v1.json) |
| `stock.refused.v1` | [schéma](../contracts/stock.refused.v1.schema.json) | [exemple](../contracts/examples/stock.refused.v1.json) |
| `stock.reserved.v1` | [schéma](../contracts/stock.reserved.v1.schema.json) | [exemple](../contracts/examples/stock.reserved.v1.json) |

## `infra/` et `docker/`

| Fichier | Rôle |
|---|---|
| [infra/creer-secrets.sh](../infra/creer-secrets.sh) | Tire au hasard les secrets de production |
| [infra/rabbitmq/definitions.template.json](../infra/rabbitmq/definitions.template.json) | Comptes, droits, échangeurs, files et liaisons |
| [infra/rabbitmq/essais.template.json](../infra/rabbitmq/essais.template.json) | Le compte des essais, absent de la production |
| [infra/rabbitmq/demarrer.sh](../infra/rabbitmq/demarrer.sh) | Remplit les deux modèles, puis lance RabbitMQ |
| [infra/rabbitmq/rabbitmq.conf](../infra/rabbitmq/rabbitmq.conf) | Les réglages de RabbitMQ |
| [infra/postgres/creer-bases.sh](../infra/postgres/creer-bases.sh) | Une base et un compte par service |
| [infra/observabilite/tempo.yaml](../infra/observabilite/tempo.yaml) | Le programme qui garde les traces |
| [infra/observabilite/grafana/sources.yaml](../infra/observabilite/grafana/sources.yaml) | Relie Grafana à Tempo |
| [docker/Caddyfile](../docker/Caddyfile) | Le serveur web et ses en-têtes |
| [docker/entrypoint.sh](../docker/entrypoint.sh) | Contrôle l'environnement, puis démarre |
| [docker/verifier-environnement.php](../docker/verifier-environnement.php) | Refuse un réglage absent ou dangereux |
| [docker/php.ini](../docker/php.ini) | Les réglages de PHP |
| [docker/php-prod.ini](../docker/php-prod.ini) | Ceux de la production |

## `tests/` : les scripts

Ils se lancent depuis la machine, et arrêtent de vrais conteneurs. [ci-cd.md](ci-cd.md#essais) dit ce que prouve chacun.

| Fichier | Rôle |
|---|---|
| [commun.sh](../tests/commun.sh) | Une pile à part pour chaque script, et son ménage |
| [compose.essais.yaml](../tests/compose.essais.yaml) | Ajoute les essais d'ensemble à la pile de production |
| [construire-images.sh](../tests/construire-images.sh) | Construit les images |
| [identifier-images.sh](../tests/identifier-images.sh) | Écrit leurs identifiants |
| [envoyer-image.sh](../tests/envoyer-image.sh) | Envoie une image, en trois essais |
| [verifier-ensemble.sh](../tests/verifier-ensemble.sh) | Les essais d'ensemble |
| [verifier-images.sh](../tests/verifier-images.sh) | Les images de production |
| [verifier-coupures.sh](../tests/verifier-coupures.sh) | Une base arrêtée, des workers tués |
| [verifier-pannes.sh](../tests/verifier-pannes.sh) | Une panne par service |
| [verifier-pertes.sh](../tests/verifier-pertes.sh) | Cinq façons de perdre un message |
| [verifier-hasard.sh](../tests/verifier-hasard.sh) | Des pannes tirées au hasard |
| [verifier-charge.sh](../tests/verifier-charge.sh) | Cinquante commandes en même temps |
| [charge/commandes.js](../tests/charge/commandes.js) | Ces cinquante commandes |
| [verifier-envoi.sh](../tests/verifier-envoi.sh) | L'envoi vers un registre local |
| [scanner-images.sh](../tests/scanner-images.sh) | Les failles connues des images |
| [verifier-couverture.php](../tests/verifier-couverture.php) | Exige un minimum de code testé |

## `services/` : les quatre applications

Chaque ligne est un fichier. Quand plusieurs services l'ont, un lien mène à chacun. Un même nom ne veut pas dire un même contenu, sauf pour les fichiers que compare [CopiedCodeTest](../tools/system-tests/tests/CopiedCodeTest.php).

### Domaine

| Fichier | Service | Rôle |
|---|---|---|
| `Domain/Order.php` | [Commande](../services/orders/src/Domain/Order.php) | Une commande : ses lignes, son total, son état |
| `Domain/OrderLine.php` | [Commande](../services/orders/src/Domain/OrderLine.php) | Une ligne achetée, au nom et au prix du jour |
| `Domain/OrderStatus.php` | [Commande](../services/orders/src/Domain/OrderStatus.php) | Les états d'une commande |
| `Domain/PaymentRequest.php` | [Commande](../services/orders/src/Domain/PaymentRequest.php) | Où payer, et jusqu'à quand |
| `Domain/Product.php` | [Commande](../services/orders/src/Domain/Product.php) | Un produit en vente |
| `Domain/Shop.php` | [Commande](../services/orders/src/Domain/Shop.php) | Les quatre produits |
| `Domain/Money.php` | [Commande](../services/orders/src/Domain/Money.php) | Un montant en centimes |
| `Domain/Refund.php` | [Commande](../services/orders/src/Domain/Refund.php) | L'argent rendu au client |
| `Domain/RefusalReason.php` | [Commande](../services/orders/src/Domain/RefusalReason.php), [Notification](../services/notification/src/Domain/RefusalReason.php) | Les raisons d'un refus |
| `Domain/ContradictoryAnswer.php` | [Commande](../services/orders/src/Domain/ContradictoryAnswer.php), [Paiement](../services/payment/src/Domain/ContradictoryAnswer.php) | Un autre service contredit une décision prise |
| `Domain/CorruptedOrder.php` | [Commande](../services/orders/src/Domain/CorruptedOrder.php) | Des données qui ne forment pas une commande |
| `Domain/Event/ContactWasGiven.php` | [Commande](../services/orders/src/Domain/Event/ContactWasGiven.php) | Fait : comment joindre le client |
| `Domain/Event/OrderWasCancelled.php` | [Commande](../services/orders/src/Domain/Event/OrderWasCancelled.php) | Fait : la commande est annulée |
| `Domain/Event/OrderWasConfirmed.php` | [Commande](../services/orders/src/Domain/Event/OrderWasConfirmed.php) | Fait : elle est confirmée |
| `Domain/Event/OrderWasPlaced.php` | [Commande](../services/orders/src/Domain/Event/OrderWasPlaced.php) | Fait : elle est passée |
| `Domain/Event/OrderWasRefused.php` | [Commande](../services/orders/src/Domain/Event/OrderWasRefused.php) | Fait : elle est refusée |
| `Domain/Refusal/Refusal.php` | [Commande](../services/orders/src/Domain/Refusal/Refusal.php), [Stock](../services/stock/src/Domain/Refusal/Refusal.php) | La base des refus du métier |
| `Domain/Refusal/CancellationTooLate.php` | [Commande](../services/orders/src/Domain/Refusal/CancellationTooLate.php) | Refus : plus de 24 heures |
| `Domain/Refusal/InvalidQuantity.php` | [Commande](../services/orders/src/Domain/Refusal/InvalidQuantity.php) | Refus : pas entre 1 et 10 |
| `Domain/Refusal/NotCancellable.php` | [Commande](../services/orders/src/Domain/Refusal/NotCancellable.php) | Refus : la commande n'est pas confirmée |
| `Domain/Refusal/NothingToOrder.php` | [Commande](../services/orders/src/Domain/Refusal/NothingToOrder.php) | Refus : aucun article |
| `Domain/Refusal/UnknownProduct.php` | [Commande](../services/orders/src/Domain/Refusal/UnknownProduct.php) | Refus : produit inconnu |
| `Domain/Refusal/InvalidDelivery.php` | [Stock](../services/stock/src/Domain/Refusal/InvalidDelivery.php) | Refus : livraison hors limites |
| `Domain/StockRoom.php` | [Stock](../services/stock/src/Domain/StockRoom.php) | Tout réserver, ou rien |
| `Domain/StockItem.php` | [Stock](../services/stock/src/Domain/StockItem.php) | Les exemplaires disponibles d'un produit |
| `Domain/Reservation.php` | [Stock](../services/stock/src/Domain/Reservation.php) | La réponse du stock à une commande |
| `Domain/ReservationStatus.php` | [Stock](../services/stock/src/Domain/ReservationStatus.php) | Les états d'une réservation |
| `Domain/Shortage.php` | [Commande](../services/orders/src/Domain/Shortage.php), [Stock](../services/stock/src/Domain/Shortage.php) | Un article demandé au-delà de ce qu'il restait |
| `Domain/Event/StockWasRefused.php` | [Stock](../services/stock/src/Domain/Event/StockWasRefused.php) | Fait : il manque des articles |
| `Domain/Event/StockWasReserved.php` | [Stock](../services/stock/src/Domain/Event/StockWasReserved.php) | Fait : tout est réservé |
| `Domain/Payment.php` | [Paiement](../services/payment/src/Domain/Payment.php) | Le paiement d'une commande, et sa décision |
| `Domain/PaymentStatus.php` | [Paiement](../services/payment/src/Domain/PaymentStatus.php) | Les états d'un paiement |
| `Domain/RefundStatus.php` | [Paiement](../services/payment/src/Domain/RefundStatus.php) | Les états d'un remboursement |
| `Domain/FailureReason.php` | [Paiement](../services/payment/src/Domain/FailureReason.php) | Les raisons d'un échec |
| `Domain/WrongAmount.php` | [Paiement](../services/payment/src/Domain/WrongAmount.php) | La banque annonce une autre somme |
| `Domain/CorruptedPayment.php` | [Paiement](../services/payment/src/Domain/CorruptedPayment.php) | Des données qui ne forment pas un paiement |
| `Domain/Event/BankMustBeAsked.php` | [Paiement](../services/payment/src/Domain/Event/BankMustBeAsked.php) | Fait interne : la banque est à interroger |
| `Domain/Event/RefundIsDue.php` | [Paiement](../services/payment/src/Domain/Event/RefundIsDue.php) | Fait interne : l'argent est à rendre |
| `Domain/Event/PaymentWasRequested.php` | [Paiement](../services/payment/src/Domain/Event/PaymentWasRequested.php) | Fait : le client peut payer |
| `Domain/Event/PaymentSucceeded.php` | [Paiement](../services/payment/src/Domain/Event/PaymentSucceeded.php) | Fait : l'argent est reçu |
| `Domain/Event/PaymentFailed.php` | [Paiement](../services/payment/src/Domain/Event/PaymentFailed.php) | Fait : le paiement a échoué |
| `Domain/Event/PaymentWasRefunded.php` | [Paiement](../services/payment/src/Domain/Event/PaymentWasRefunded.php) | Fait : l'argent est rendu |
| `Domain/Customer.php` | [Notification](../services/notification/src/Domain/Customer.php) | Le client d'une commande, et ce qu'il reste à lui dire |
| `Domain/Fact.php` | [Notification](../services/notification/src/Domain/Fact.php) | Un fait à annoncer |
| `Domain/FactKind.php` | [Notification](../services/notification/src/Domain/FactKind.php) | Les quatre sortes d'emails |
| `Domain/ContradictoryMessage.php` | [Notification](../services/notification/src/Domain/ContradictoryMessage.php) | Un message contredit ce qui est connu |
| `Domain/InvalidContact.php` | [Notification](../services/notification/src/Domain/InvalidContact.php) | Une adresse ou une référence mal écrite |
| `Domain/CorruptedCustomer.php` | [Notification](../services/notification/src/Domain/CorruptedCustomer.php) | Des données qui ne forment pas un client |

### Application

| Fichier | Service | Rôle |
|---|---|---|
| `Application/PlaceOrder.php` | [Commande](../services/orders/src/Application/PlaceOrder.php) | Passer une commande, une fois par formulaire |
| `Application/CancelOrder.php` | [Commande](../services/orders/src/Application/CancelOrder.php) | Annuler une commande |
| `Application/FollowOrder.php` | [Commande](../services/orders/src/Application/FollowOrder.php) | Reporter ce que disent Stock et Paiement |
| `Application/ViewOrder.php` | [Commande](../services/orders/src/Application/ViewOrder.php) | Relire une commande |
| `Application/Orders.php` | [Commande](../services/orders/src/Application/Orders.php) | Port : les commandes enregistrées |
| `Application/OrderEvents.php` | [Commande](../services/orders/src/Application/OrderEvents.php) | Port : annoncer |
| `Application/OrderReferences.php` | [Commande](../services/orders/src/Application/OrderReferences.php) | Port : tirer une référence |
| `Application/Transaction.php` | [Commande](../services/orders/src/Application/Transaction.php), [Stock](../services/stock/src/Application/Transaction.php), [Paiement](../services/payment/src/Application/Transaction.php) | Port : tout ou rien |
| `Application/Refusal/OrderNotFound.php` | [Commande](../services/orders/src/Application/Refusal/OrderNotFound.php) | Refus : aucune commande de ce nom |
| `Application/ReserveStock.php` | [Stock](../services/stock/src/Application/ReserveStock.php) | Réserver pour une commande |
| `Application/ReleaseStock.php` | [Stock](../services/stock/src/Application/ReleaseStock.php) | Remettre en stock, une seule fois |
| `Application/ReceiveStock.php` | [Stock](../services/stock/src/Application/ReceiveStock.php) | Recevoir une livraison |
| `Application/Reservations.php` | [Stock](../services/stock/src/Application/Reservations.php) | Port : les réservations |
| `Application/StockItems.php` | [Stock](../services/stock/src/Application/StockItems.php) | Port : les articles |
| `Application/StockEvents.php` | [Stock](../services/stock/src/Application/StockEvents.php) | Port : annoncer |
| `Application/Refusal/UnknownItem.php` | [Stock](../services/stock/src/Application/Refusal/UnknownItem.php) | Refus : article inconnu |
| `Application/PreparePayment.php` | [Paiement](../services/payment/src/Application/PreparePayment.php) | Réunir le montant et la réservation |
| `Application/CallBank.php` | [Paiement](../services/payment/src/Application/CallBank.php) | Appeler la banque sans rien verrouiller |
| `Application/SettlePayment.php` | [Paiement](../services/payment/src/Application/SettlePayment.php) | Décider : payé, échoué ou à rendre |
| `Application/PaymentDelay.php` | [Paiement](../services/payment/src/Application/PaymentDelay.php) | Le temps donné pour payer |
| `Application/Payments.php` | [Paiement](../services/payment/src/Application/Payments.php) | Port : les paiements enregistrés |
| `Application/PaymentEvents.php` | [Paiement](../services/payment/src/Application/PaymentEvents.php) | Port : annoncer, ou ranger un travail |
| `Application/Bank.php` | [Paiement](../services/payment/src/Application/Bank.php) | Port : la banque |
| `Application/BankPayment.php` | [Paiement](../services/payment/src/Application/BankPayment.php) | Le paiement ouvert par la banque |
| `Application/BankRefused.php` | [Paiement](../services/payment/src/Application/BankRefused.php) | La banque refuse la demande |
| `Application/BankUnavailable.php` | [Paiement](../services/payment/src/Application/BankUnavailable.php) | Aucune réponse utilisable |
| `Application/PaymentNotFound.php` | [Paiement](../services/payment/src/Application/PaymentNotFound.php) | Paiement inconnu |

### Infrastructure : les messages

| Fichier | Service | Rôle |
|---|---|---|
| `Messaging/Published/Event.php` | [Commande](../services/orders/src/Infrastructure/Messaging/Published/Event.php), [Stock](../services/stock/src/Infrastructure/Messaging/Published/Event.php), [Paiement](../services/payment/src/Infrastructure/Messaging/Published/Event.php) | Ce qu'ont en commun les événements publiés |
| `Messaging/Published/OrderPlaced.php` | [Commande](../services/orders/src/Infrastructure/Messaging/Published/OrderPlaced.php) | Publie `order.placed.v1` |
| `Messaging/Published/OrderContact.php` | [Commande](../services/orders/src/Infrastructure/Messaging/Published/OrderContact.php) | Publie `order.contact.v1` |
| `Messaging/Published/OrderConfirmed.php` | [Commande](../services/orders/src/Infrastructure/Messaging/Published/OrderConfirmed.php) | Publie `order.confirmed.v1` |
| `Messaging/Published/OrderRefused.php` | [Commande](../services/orders/src/Infrastructure/Messaging/Published/OrderRefused.php) | Publie `order.refused.v1` |
| `Messaging/Published/OrderCancelled.php` | [Commande](../services/orders/src/Infrastructure/Messaging/Published/OrderCancelled.php) | Publie `order.cancelled.v1` |
| `Messaging/Published/StockReserved.php` | [Stock](../services/stock/src/Infrastructure/Messaging/Published/StockReserved.php) | Publie `stock.reserved.v1` |
| `Messaging/Published/StockRefused.php` | [Stock](../services/stock/src/Infrastructure/Messaging/Published/StockRefused.php) | Publie `stock.refused.v1` |
| `Messaging/Published/PaymentRequested.php` | [Paiement](../services/payment/src/Infrastructure/Messaging/Published/PaymentRequested.php) | Publie `payment.requested.v1` |
| `Messaging/Published/PaymentSucceeded.php` | [Paiement](../services/payment/src/Infrastructure/Messaging/Published/PaymentSucceeded.php) | Publie `payment.succeeded.v1` |
| `Messaging/Published/PaymentFailed.php` | [Paiement](../services/payment/src/Infrastructure/Messaging/Published/PaymentFailed.php) | Publie `payment.failed.v1` |
| `Messaging/Published/PaymentRefunded.php` | [Paiement](../services/payment/src/Infrastructure/Messaging/Published/PaymentRefunded.php) | Publie `payment.refunded.v1` |
| `Messaging/Incoming/OrderPlaced.php` | [Stock](../services/stock/src/Infrastructure/Messaging/Incoming/OrderPlaced.php), [Paiement](../services/payment/src/Infrastructure/Messaging/Incoming/OrderPlaced.php) | Lit `order.placed.v1` |
| `Messaging/Incoming/OrderedItem.php` | [Stock](../services/stock/src/Infrastructure/Messaging/Incoming/OrderedItem.php) | Une ligne de cet événement |
| `Messaging/Incoming/OrderContact.php` | [Notification](../services/notification/src/Infrastructure/Messaging/Incoming/OrderContact.php) | Lit `order.contact.v1` |
| `Messaging/Incoming/OrderConfirmed.php` | [Notification](../services/notification/src/Infrastructure/Messaging/Incoming/OrderConfirmed.php) | Lit `order.confirmed.v1` |
| `Messaging/Incoming/OrderRefused.php` | [Notification](../services/notification/src/Infrastructure/Messaging/Incoming/OrderRefused.php) | Lit `order.refused.v1` |
| `Messaging/Incoming/OrderCancelled.php` | [Stock](../services/stock/src/Infrastructure/Messaging/Incoming/OrderCancelled.php), [Paiement](../services/payment/src/Infrastructure/Messaging/Incoming/OrderCancelled.php), [Notification](../services/notification/src/Infrastructure/Messaging/Incoming/OrderCancelled.php) | Lit `order.cancelled.v1` |
| `Messaging/Incoming/StockReserved.php` | [Paiement](../services/payment/src/Infrastructure/Messaging/Incoming/StockReserved.php) | Lit `stock.reserved.v1` |
| `Messaging/Incoming/StockRefused.php` | [Commande](../services/orders/src/Infrastructure/Messaging/Incoming/StockRefused.php) | Lit `stock.refused.v1` |
| `Messaging/Incoming/MissingItem.php` | [Commande](../services/orders/src/Infrastructure/Messaging/Incoming/MissingItem.php) | Une ligne de cet événement |
| `Messaging/Incoming/PaymentRequested.php` | [Commande](../services/orders/src/Infrastructure/Messaging/Incoming/PaymentRequested.php) | Lit `payment.requested.v1` |
| `Messaging/Incoming/PaymentSucceeded.php` | [Commande](../services/orders/src/Infrastructure/Messaging/Incoming/PaymentSucceeded.php) | Lit `payment.succeeded.v1` |
| `Messaging/Incoming/PaymentFailed.php` | [Commande](../services/orders/src/Infrastructure/Messaging/Incoming/PaymentFailed.php), [Stock](../services/stock/src/Infrastructure/Messaging/Incoming/PaymentFailed.php) | Lit `payment.failed.v1` |
| `Messaging/Incoming/PaymentRefunded.php` | [Commande](../services/orders/src/Infrastructure/Messaging/Incoming/PaymentRefunded.php), [Notification](../services/notification/src/Infrastructure/Messaging/Incoming/PaymentRefunded.php) | Lit `payment.refunded.v1` |
| `Messaging/AskPaymentOnPaymentRequested.php` | [Commande](../services/orders/src/Infrastructure/Messaging/AskPaymentOnPaymentRequested.php) | Handler : « à payer » |
| `Messaging/ConfirmOnPaymentSucceeded.php` | [Commande](../services/orders/src/Infrastructure/Messaging/ConfirmOnPaymentSucceeded.php) | Handler : « confirmée » |
| `Messaging/RefuseOnPaymentFailed.php` | [Commande](../services/orders/src/Infrastructure/Messaging/RefuseOnPaymentFailed.php) | Handler : « refusée », faute de paiement |
| `Messaging/RefuseOnStockRefused.php` | [Commande](../services/orders/src/Infrastructure/Messaging/RefuseOnStockRefused.php) | Handler : « refusée », faute de stock |
| `Messaging/RecordRefundOnPaymentRefunded.php` | [Commande](../services/orders/src/Infrastructure/Messaging/RecordRefundOnPaymentRefunded.php), [Notification](../services/notification/src/Infrastructure/Messaging/RecordRefundOnPaymentRefunded.php) | Handler : note l'argent rendu |
| `Messaging/ReserveOnOrderPlaced.php` | [Stock](../services/stock/src/Infrastructure/Messaging/ReserveOnOrderPlaced.php) | Handler : réserve |
| `Messaging/ReleaseOnOrderCancelled.php` | [Stock](../services/stock/src/Infrastructure/Messaging/ReleaseOnOrderCancelled.php) | Handler : remet en stock après une annulation |
| `Messaging/ReleaseOnPaymentFailed.php` | [Stock](../services/stock/src/Infrastructure/Messaging/ReleaseOnPaymentFailed.php) | Handler : remet en stock après un échec |
| `Messaging/LearnAmountOnOrderPlaced.php` | [Paiement](../services/payment/src/Infrastructure/Messaging/LearnAmountOnOrderPlaced.php) | Handler : apprend le montant |
| `Messaging/LearnReservationOnStockReserved.php` | [Paiement](../services/payment/src/Infrastructure/Messaging/LearnReservationOnStockReserved.php) | Handler : apprend la réservation |
| `Messaging/RefundOnOrderCancelled.php` | [Paiement](../services/payment/src/Infrastructure/Messaging/RefundOnOrderCancelled.php) | Handler : rend l'argent |
| `Messaging/RecordContactOnOrderContact.php` | [Notification](../services/notification/src/Infrastructure/Messaging/RecordContactOnOrderContact.php) | Handler : note l'adresse |
| `Messaging/RecordConfirmationOnOrderConfirmed.php` | [Notification](../services/notification/src/Infrastructure/Messaging/RecordConfirmationOnOrderConfirmed.php) | Handler : note « confirmée » |
| `Messaging/RecordRefusalOnOrderRefused.php` | [Notification](../services/notification/src/Infrastructure/Messaging/RecordRefusalOnOrderRefused.php) | Handler : note « refusée » |
| `Messaging/RecordCancellationOnOrderCancelled.php` | [Notification](../services/notification/src/Infrastructure/Messaging/RecordCancellationOnOrderCancelled.php) | Handler : note « annulée » |
| `Messaging/AboutAnOrder.php` | [Notification](../services/notification/src/Infrastructure/Messaging/AboutAnOrder.php) | Ce qu'ont en commun les événements lus par Notification |
| `Messaging/SendDueEmails.php` | [Notification](../services/notification/src/Infrastructure/Messaging/SendDueEmails.php) | Envoie les emails dus, après la transaction |
| `Messaging/QueuedOrderEvents.php` | [Commande](../services/orders/src/Infrastructure/Messaging/QueuedOrderEvents.php) | Traduit les faits en événements publiés |
| `Messaging/QueuedStockEvents.php` | [Stock](../services/stock/src/Infrastructure/Messaging/QueuedStockEvents.php) | Traduit les faits en événements publiés |
| `Messaging/QueuedPaymentEvents.php` | [Paiement](../services/payment/src/Infrastructure/Messaging/QueuedPaymentEvents.php) | Traduit les faits en événements, ou en travaux internes |
| `Messaging/CheckDelayAtStart.php` | [Paiement](../services/payment/src/Infrastructure/Messaging/CheckDelayAtStart.php) | Arrête le worker si le délai de paiement est mal écrit |
| `Messaging/RoutingKeyMiddleware.php` | [Commande](../services/orders/src/Infrastructure/Messaging/RoutingKeyMiddleware.php), [Stock](../services/stock/src/Infrastructure/Messaging/RoutingKeyMiddleware.php), [Paiement](../services/payment/src/Infrastructure/Messaging/RoutingKeyMiddleware.php) | Pose la clé de routage et l'auteur |
| `Messaging/RefuseForgedEvent.php` | [Commande](../services/orders/src/Infrastructure/Messaging/RefuseForgedEvent.php), [Stock](../services/stock/src/Infrastructure/Messaging/RefuseForgedEvent.php), [Paiement](../services/payment/src/Infrastructure/Messaging/RefuseForgedEvent.php), [Notification](../services/notification/src/Infrastructure/Messaging/RefuseForgedEvent.php) | Refuse l'événement d'un auteur qui n'y a pas droit |
| `Messaging/ForgedEvent.php` | [Commande](../services/orders/src/Infrastructure/Messaging/ForgedEvent.php), [Stock](../services/stock/src/Infrastructure/Messaging/ForgedEvent.php), [Paiement](../services/payment/src/Infrastructure/Messaging/ForgedEvent.php), [Notification](../services/notification/src/Infrastructure/Messaging/ForgedEvent.php) | L'erreur de ce refus |
| `Messaging/BoundedSerializer.php` | [Commande](../services/orders/src/Infrastructure/Messaging/BoundedSerializer.php), [Stock](../services/stock/src/Infrastructure/Messaging/BoundedSerializer.php), [Paiement](../services/payment/src/Infrastructure/Messaging/BoundedSerializer.php), [Notification](../services/notification/src/Infrastructure/Messaging/BoundedSerializer.php) | Borne la taille et les en-têtes |
| `Messaging/SafeSerializer.php` | [Commande](../services/orders/src/Infrastructure/Messaging/SafeSerializer.php), [Stock](../services/stock/src/Infrastructure/Messaging/SafeSerializer.php), [Paiement](../services/payment/src/Infrastructure/Messaging/SafeSerializer.php), [Notification](../services/notification/src/Infrastructure/Messaging/SafeSerializer.php) | Un message illisible n'arrête pas le worker |
| `Messaging/WaitForDatabase.php` | [Commande](../services/orders/src/Infrastructure/Messaging/WaitForDatabase.php), [Stock](../services/stock/src/Infrastructure/Messaging/WaitForDatabase.php), [Paiement](../services/payment/src/Infrastructure/Messaging/WaitForDatabase.php), [Notification](../services/notification/src/Infrastructure/Messaging/WaitForDatabase.php) | Base coupée : attendre sans user les relances |
| `Messaging/DatabaseUnreachable.php` | [Commande](../services/orders/src/Infrastructure/Messaging/DatabaseUnreachable.php), [Stock](../services/stock/src/Infrastructure/Messaging/DatabaseUnreachable.php), [Paiement](../services/payment/src/Infrastructure/Messaging/DatabaseUnreachable.php), [Notification](../services/notification/src/Infrastructure/Messaging/DatabaseUnreachable.php) | L'erreur de cette attente |

### Infrastructure : la banque et ses travaux

| Fichier | Service | Rôle |
|---|---|---|
| `Bank/HttpBank.php` | [Paiement](../services/payment/src/Infrastructure/Bank/HttpBank.php) | Le port `Bank`, en HTTP |
| `Jobs/AskBank.php` | [Paiement](../services/payment/src/Infrastructure/Jobs/AskBank.php) | Travail : demander un paiement |
| `Jobs/AskBankHandler.php` | [Paiement](../services/payment/src/Infrastructure/Jobs/AskBankHandler.php) | Le fait |
| `Jobs/AbandonPayment.php` | [Paiement](../services/payment/src/Infrastructure/Jobs/AbandonPayment.php) | Travail : abandonner, la banque n'a pas répondu |
| `Jobs/AbandonPaymentHandler.php` | [Paiement](../services/payment/src/Infrastructure/Jobs/AbandonPaymentHandler.php) | Le fait |
| `Jobs/CheckDeadline.php` | [Paiement](../services/payment/src/Infrastructure/Jobs/CheckDeadline.php) | Travail : contrôler la date limite |
| `Jobs/CheckDeadlineHandler.php` | [Paiement](../services/payment/src/Infrastructure/Jobs/CheckDeadlineHandler.php) | Le fait |
| `Jobs/RecordBankAnswer.php` | [Paiement](../services/payment/src/Infrastructure/Jobs/RecordBankAnswer.php) | Travail : reporter un webhook |
| `Jobs/RecordBankAnswerHandler.php` | [Paiement](../services/payment/src/Infrastructure/Jobs/RecordBankAnswerHandler.php) | Le fait |
| `Jobs/RefundPayment.php` | [Paiement](../services/payment/src/Infrastructure/Jobs/RefundPayment.php) | Travail : rendre l'argent |
| `Jobs/RefundPaymentHandler.php` | [Paiement](../services/payment/src/Infrastructure/Jobs/RefundPaymentHandler.php) | Le fait |
| `Jobs/UnreadableBankAnswer.php` | [Paiement](../services/payment/src/Infrastructure/Jobs/UnreadableBankAnswer.php) | Un webhook signé, mais incompréhensible |

### Infrastructure : la base

| Fichier | Service | Rôle |
|---|---|---|
| `Persistence/CloseConnectionAfterResponse.php` | [Commande](../services/orders/src/Infrastructure/Persistence/CloseConnectionAfterResponse.php), [Paiement](../services/payment/src/Infrastructure/Persistence/CloseConnectionAfterResponse.php) | Rend la connexion après chaque page |
| `Persistence/DoctrineTransaction.php` | [Commande](../services/orders/src/Infrastructure/Persistence/DoctrineTransaction.php), [Stock](../services/stock/src/Infrastructure/Persistence/DoctrineTransaction.php), [Paiement](../services/payment/src/Infrastructure/Persistence/DoctrineTransaction.php) | Le port `Transaction` |
| `Persistence/DoctrineOrders.php` | [Commande](../services/orders/src/Infrastructure/Persistence/DoctrineOrders.php) | Le port `Orders` |
| `Persistence/OrderRecord.php` | [Commande](../services/orders/src/Infrastructure/Persistence/OrderRecord.php) | Une ligne de la table `orders` |
| `Persistence/OrderTranslator.php` | [Commande](../services/orders/src/Infrastructure/Persistence/OrderTranslator.php) | De la ligne à la commande, et retour |
| `Persistence/DoctrineReservations.php` | [Stock](../services/stock/src/Infrastructure/Persistence/DoctrineReservations.php) | Le port `Reservations` |
| `Persistence/DoctrineStockItems.php` | [Stock](../services/stock/src/Infrastructure/Persistence/DoctrineStockItems.php) | Le port `StockItems`, et ses verrous |
| `Persistence/ReservationRecord.php` | [Stock](../services/stock/src/Infrastructure/Persistence/ReservationRecord.php) | Une ligne de la table `reservation` |
| `Persistence/ReservationTranslator.php` | [Stock](../services/stock/src/Infrastructure/Persistence/ReservationTranslator.php) | De la ligne à la réservation, et retour |
| `Persistence/StockItemRecord.php` | [Stock](../services/stock/src/Infrastructure/Persistence/StockItemRecord.php) | Une ligne de la table `stock_item` |
| `Persistence/StockItemTranslator.php` | [Stock](../services/stock/src/Infrastructure/Persistence/StockItemTranslator.php) | De la ligne à l'article, et retour |
| `Persistence/DoctrinePayments.php` | [Paiement](../services/payment/src/Infrastructure/Persistence/DoctrinePayments.php) | Le port `Payments`, et ses verrous |
| `Persistence/PaymentRecord.php` | [Paiement](../services/payment/src/Infrastructure/Persistence/PaymentRecord.php) | Une ligne de la table `payment` |
| `Persistence/PaymentTranslator.php` | [Paiement](../services/payment/src/Infrastructure/Persistence/PaymentTranslator.php) | De la ligne au paiement, et retour |
| `Persistence/ReceivedWebhooks.php` | [Paiement](../services/payment/src/Infrastructure/Persistence/ReceivedWebhooks.php) | Retient les webhooks déjà vus |
| `Persistence/WebhookRecord.php` | [Paiement](../services/payment/src/Infrastructure/Persistence/WebhookRecord.php) | Une ligne de la table `webhook_event` |
| `Persistence/DoctrineCustomers.php` | [Notification](../services/notification/src/Infrastructure/Persistence/DoctrineCustomers.php) | Les clients enregistrés, et leurs verrous |
| `Persistence/CustomerRecord.php` | [Notification](../services/notification/src/Infrastructure/Persistence/CustomerRecord.php) | Une ligne de la table `customer` |
| `Persistence/CustomerTranslator.php` | [Notification](../services/notification/src/Infrastructure/Persistence/CustomerTranslator.php) | De la ligne au client, et retour |
| `Migrations/Version20261228231933.php` | [Stock](../services/stock/src/Migrations/Version20261228231933.php) | Crée les tables de Stock |
| `Migrations/Version20261229004333.php` | [Commande](../services/orders/src/Migrations/Version20261229004333.php) | Crée les tables de Commande |
| `Migrations/Version20261229081642.php` | [Paiement](../services/payment/src/Migrations/Version20261229081642.php) | Crée les tables de Paiement |
| `Migrations/Version20261229090715.php` | [Paiement](../services/payment/src/Migrations/Version20261229090715.php) | Ajoute la table des webhooks reçus |
| `Migrations/Version20261229100950.php` | [Notification](../services/notification/src/Migrations/Version20261229100950.php) | Crée les tables de Notification |

### Infrastructure : pages, console, emails, journaux et traces

| Fichier | Service | Rôle |
|---|---|---|
| `Web/ShopController.php` | [Commande](../services/orders/src/Infrastructure/Web/ShopController.php) | La boutique et son formulaire |
| `Web/OrderController.php` | [Commande](../services/orders/src/Infrastructure/Web/OrderController.php) | La page d'une commande, et son annulation |
| `Web/HealthController.php` | [Commande](../services/orders/src/Infrastructure/Web/HealthController.php), [Paiement](../services/payment/src/Infrastructure/Web/HealthController.php) | Les contrôles de santé |
| `Web/BankLink.php` | [Commande](../services/orders/src/Infrastructure/Web/BankLink.php) | N'accepte qu'un lien vers la banque |
| `Web/Formats.php` | [Commande](../services/orders/src/Infrastructure/Web/Formats.php) | Les montants, écrits en euros |
| `Web/HostPattern.php` | [Commande](../services/orders/src/Infrastructure/Web/HostPattern.php) | Tire l'hôte accepté d'une adresse |
| `Web/PostedForm.php` | [Commande](../services/orders/src/Infrastructure/Web/PostedForm.php) | Lit un champ sans le croire |
| `Web/RefusalMessages.php` | [Commande](../services/orders/src/Infrastructure/Web/RefusalMessages.php) | La phrase de chaque refus |
| `Web/RefuseOversizedForm.php` | [Commande](../services/orders/src/Infrastructure/Web/RefuseOversizedForm.php) | Refuse un formulaire trop gros |
| `Web/BankWebhookConsumer.php` | [Paiement](../services/payment/src/Infrastructure/Web/BankWebhookConsumer.php) | Reçoit un webhook et range un travail |
| `Web/FollowBankAnswer.php` | [Paiement](../services/payment/src/Infrastructure/Web/FollowBankAnswer.php) | Relie un webhook au suivi de sa commande |
| `RandomOrderReferences.php` | [Commande](../services/orders/src/Infrastructure/RandomOrderReferences.php) | Tire une référence impossible à deviner |
| `Console/InstallStockCommand.php` | [Stock](../services/stock/src/Infrastructure/Console/InstallStockCommand.php) | `app:stock:install` |
| `Console/ReceiveStockCommand.php` | [Stock](../services/stock/src/Infrastructure/Console/ReceiveStockCommand.php) | `app:stock:receive` |
| `Console/CheckSettingsCommand.php` | [Paiement](../services/payment/src/Infrastructure/Console/CheckSettingsCommand.php) | `app:payment:check` |
| `Console/ForgetCustomersCommand.php` | [Notification](../services/notification/src/Infrastructure/Console/ForgetCustomersCommand.php) | `app:customers:forget` |
| `Mail/OrderMailer.php` | [Notification](../services/notification/src/Infrastructure/Mail/OrderMailer.php) | Écrit et envoie un email |
| `Mail/MailNotSent.php` | [Notification](../services/notification/src/Infrastructure/Mail/MailNotSent.php) | L'échec d'un envoi, sans l'adresse |
| `Logging/CorrelationId.php` | [Commande](../services/orders/src/Infrastructure/Logging/CorrelationId.php), [Stock](../services/stock/src/Infrastructure/Logging/CorrelationId.php), [Paiement](../services/payment/src/Infrastructure/Logging/CorrelationId.php), [Notification](../services/notification/src/Infrastructure/Logging/CorrelationId.php) | Ajoute l'identifiant de la commande aux journaux |
| `Logging/RedactPersonalData.php` | [Commande](../services/orders/src/Infrastructure/Logging/RedactPersonalData.php), [Notification](../services/notification/src/Infrastructure/Logging/RedactPersonalData.php) | Masque les emails et les références |
| `Tracing/Traces.php` | [Commande](../services/orders/src/Infrastructure/Tracing/Traces.php), [Stock](../services/stock/src/Infrastructure/Tracing/Traces.php), [Paiement](../services/payment/src/Infrastructure/Tracing/Traces.php), [Notification](../services/notification/src/Infrastructure/Tracing/Traces.php) | Ouvre, relie et envoie les étapes d'une trace |
| `Tracing/TraceMiddleware.php` | [Commande](../services/orders/src/Infrastructure/Tracing/TraceMiddleware.php), [Stock](../services/stock/src/Infrastructure/Tracing/TraceMiddleware.php), [Paiement](../services/payment/src/Infrastructure/Tracing/TraceMiddleware.php), [Notification](../services/notification/src/Infrastructure/Tracing/TraceMiddleware.php) | Une étape par message |
| `Tracing/TraceStamp.php` | [Commande](../services/orders/src/Infrastructure/Tracing/TraceStamp.php), [Stock](../services/stock/src/Infrastructure/Tracing/TraceStamp.php), [Paiement](../services/payment/src/Infrastructure/Tracing/TraceStamp.php), [Notification](../services/notification/src/Infrastructure/Tracing/TraceStamp.php) | L'étape d'origine, portée par le message |
| `Tracing/TraceStampHeaderMapper.php` | [Commande](../services/orders/src/Infrastructure/Tracing/TraceStampHeaderMapper.php), [Stock](../services/stock/src/Infrastructure/Tracing/TraceStampHeaderMapper.php), [Paiement](../services/payment/src/Infrastructure/Tracing/TraceStampHeaderMapper.php), [Notification](../services/notification/src/Infrastructure/Tracing/TraceStampHeaderMapper.php) | La même, dans un en-tête |
| `Tracing/OrderTraceIds.php` | [Commande](../services/orders/src/Infrastructure/Tracing/OrderTraceIds.php), [Stock](../services/stock/src/Infrastructure/Tracing/OrderTraceIds.php), [Paiement](../services/payment/src/Infrastructure/Tracing/OrderTraceIds.php), [Notification](../services/notification/src/Infrastructure/Tracing/OrderTraceIds.php) | La trace porte l'identifiant de la commande |
| `Tracing/PausingExporter.php` | [Commande](../services/orders/src/Infrastructure/Tracing/PausingExporter.php), [Stock](../services/stock/src/Infrastructure/Tracing/PausingExporter.php), [Paiement](../services/payment/src/Infrastructure/Tracing/PausingExporter.php), [Notification](../services/notification/src/Infrastructure/Tracing/PausingExporter.php) | Tempo en panne : trente secondes de pause |
| `Kernel.php` | [Commande](../services/orders/src/Kernel.php), [Stock](../services/stock/src/Kernel.php), [Paiement](../services/payment/src/Kernel.php), [Notification](../services/notification/src/Kernel.php) | Le noyau de Symfony |
| `templates/base.html.twig` | [Commande](../services/orders/templates/base.html.twig) | Le cadre des pages |
| `templates/shop.html.twig` | [Commande](../services/orders/templates/shop.html.twig) | La boutique |
| `templates/order.html.twig` | [Commande](../services/orders/templates/order.html.twig) | La page d'une commande |
| `templates/bundles/TwigBundle/Exception/error.html.twig` | [Commande](../services/orders/templates/bundles/TwigBundle/Exception/error.html.twig) | La page d'erreur |
| `templates/bundles/TwigBundle/Exception/error404.html.twig` | [Commande](../services/orders/templates/bundles/TwigBundle/Exception/error404.html.twig) | La page introuvable |
| `templates/emails/fact.html.twig` | [Notification](../services/notification/templates/emails/fact.html.twig) | L'email, en HTML |
| `templates/emails/fact.txt.twig` | [Notification](../services/notification/templates/emails/fact.txt.twig) | L'email, en texte |

### Tests des règles

| Fichier | Service | Rôle |
|---|---|---|
| `Domain/EveryArrivalOrderTest.php` | [Commande](../services/orders/tests/Domain/EveryArrivalOrderTest.php), [Paiement](../services/payment/tests/Domain/EveryArrivalOrderTest.php), [Notification](../services/notification/tests/Domain/EveryArrivalOrderTest.php) | Tous les ordres d'arrivée |
| `Domain/OrderTest.php` | [Commande](../services/orders/tests/Domain/OrderTest.php) | Les règles d'une commande |
| `Domain/ReservationTest.php` | [Stock](../services/stock/tests/Domain/ReservationTest.php) | Une réservation, rendue une fois |
| `Domain/StockItemTest.php` | [Stock](../services/stock/tests/Domain/StockItemTest.php) | Un stock jamais négatif |
| `Domain/StockRoomTest.php` | [Stock](../services/stock/tests/Domain/StockRoomTest.php) | Tout ou rien |
| `Domain/PaymentTest.php` | [Paiement](../services/payment/tests/Domain/PaymentTest.php) | Les règles d'un paiement |
| `Domain/RandomPaymentTest.php` | [Paiement](../services/payment/tests/Domain/RandomPaymentTest.php) | Des messages tirés au hasard |
| `Domain/CustomerTest.php` | [Notification](../services/notification/tests/Domain/CustomerTest.php) | Ce qu'on annonce, et quand |
| `Application/OrderUseCasesTest.php` | [Commande](../services/orders/tests/Application/OrderUseCasesTest.php) | Les gestes de Commande, sans base |
| `Application/StockUseCasesTest.php` | [Stock](../services/stock/tests/Application/StockUseCasesTest.php) | Les gestes de Stock, sans base |
| `Application/PaymentUseCasesTest.php` | [Paiement](../services/payment/tests/Application/PaymentUseCasesTest.php) | Les gestes de Paiement, sans base |
| `Application/PaymentDelayTest.php` | [Paiement](../services/payment/tests/Application/PaymentDelayTest.php) | Le délai de paiement |
| `Isolation/AggregateShapeTest.php` | [Commande](../services/orders/tests/Isolation/AggregateShapeTest.php), [Stock](../services/stock/tests/Isolation/AggregateShapeTest.php), [Paiement](../services/payment/tests/Isolation/AggregateShapeTest.php), [Notification](../services/notification/tests/Isolation/AggregateShapeTest.php) | Rien ne contourne les règles du domaine |
| `Isolation/NoFrameworkLoadedTest.php` | [Commande](../services/orders/tests/Isolation/NoFrameworkLoadedTest.php), [Stock](../services/stock/tests/Isolation/NoFrameworkLoadedTest.php), [Paiement](../services/payment/tests/Isolation/NoFrameworkLoadedTest.php), [Notification](../services/notification/tests/Isolation/NoFrameworkLoadedTest.php) | Les règles se testent sans framework |
| `Architecture/EntryPointsTest.php` | [Commande](../services/orders/tests/Architecture/EntryPointsTest.php), [Stock](../services/stock/tests/Architecture/EntryPointsTest.php), [Paiement](../services/payment/tests/Architecture/EntryPointsTest.php), [Notification](../services/notification/tests/Architecture/EntryPointsTest.php) | Un point d'entrée ne décide rien |
| `Architecture/LayersTest.php` | [Commande](../services/orders/tests/Architecture/LayersTest.php), [Stock](../services/stock/tests/Architecture/LayersTest.php), [Paiement](../services/payment/tests/Architecture/LayersTest.php), [Notification](../services/notification/tests/Architecture/LayersTest.php) | Chaque classe est dans une couche |
| `Architecture/MessageNamesTest.php` | [Commande](../services/orders/tests/Architecture/MessageNamesTest.php), [Stock](../services/stock/tests/Architecture/MessageNamesTest.php), [Paiement](../services/payment/tests/Architecture/MessageNamesTest.php), [Notification](../services/notification/tests/Architecture/MessageNamesTest.php) | Chaque message a un nom public |
| `Architecture/RefusalMessagesTest.php` | [Commande](../services/orders/tests/Architecture/RefusalMessagesTest.php) | Chaque refus a sa phrase |

### Tests avec la base, les messages et les pages

| Fichier | Service | Rôle |
|---|---|---|
| `Contract/DoctrineAdapter.php` | [Commande](../services/orders/tests/Contract/DoctrineAdapter.php), [Stock](../services/stock/tests/Contract/DoctrineAdapter.php), [Paiement](../services/payment/tests/Contract/DoctrineAdapter.php) | Branche les essais communs sur Doctrine |
| `Contract/OrdersContract.php` | [Commande](../services/orders/tests/Contract/OrdersContract.php) | Ce que doit faire tout adaptateur de `Orders` |
| `Contract/DoctrineOrdersTest.php` | [Commande](../services/orders/tests/Contract/DoctrineOrdersTest.php) | Avec PostgreSQL |
| `Contract/InMemoryOrdersTest.php` | [Commande](../services/orders/tests/Contract/InMemoryOrdersTest.php) | En mémoire |
| `Contract/PaymentsContract.php` | [Paiement](../services/payment/tests/Contract/PaymentsContract.php) | Ce que doit faire tout adaptateur de `Payments` |
| `Contract/DoctrinePaymentsTest.php` | [Paiement](../services/payment/tests/Contract/DoctrinePaymentsTest.php) | Avec PostgreSQL |
| `Contract/InMemoryPaymentsTest.php` | [Paiement](../services/payment/tests/Contract/InMemoryPaymentsTest.php) | En mémoire |
| `Contract/ReservationsContract.php` | [Stock](../services/stock/tests/Contract/ReservationsContract.php) | Ce que doit faire tout adaptateur de `Reservations` |
| `Contract/DoctrineReservationsTest.php` | [Stock](../services/stock/tests/Contract/DoctrineReservationsTest.php) | Avec PostgreSQL |
| `Contract/InMemoryReservationsTest.php` | [Stock](../services/stock/tests/Contract/InMemoryReservationsTest.php) | En mémoire |
| `Contract/StockItemsContract.php` | [Stock](../services/stock/tests/Contract/StockItemsContract.php) | Ce que doit faire tout adaptateur de `StockItems` |
| `Contract/DoctrineStockItemsTest.php` | [Stock](../services/stock/tests/Contract/DoctrineStockItemsTest.php) | Avec PostgreSQL |
| `Contract/InMemoryStockItemsTest.php` | [Stock](../services/stock/tests/Contract/InMemoryStockItemsTest.php) | En mémoire |
| `Messaging/PublishedEventsTest.php` | [Commande](../services/orders/tests/Messaging/PublishedEventsTest.php), [Stock](../services/stock/tests/Messaging/PublishedEventsTest.php), [Paiement](../services/payment/tests/Messaging/PublishedEventsTest.php) | Ce qui est publié suit le contrat |
| `Messaging/IncomingEventsTest.php` | [Commande](../services/orders/tests/Messaging/IncomingEventsTest.php), [Stock](../services/stock/tests/Messaging/IncomingEventsTest.php), [Paiement](../services/payment/tests/Messaging/IncomingEventsTest.php), [Notification](../services/notification/tests/Messaging/IncomingEventsTest.php) | L'exemple du contrat est compris |
| `Messaging/OrderFlowTest.php` | [Commande](../services/orders/tests/Messaging/OrderFlowTest.php) | D'un événement reçu à la commande |
| `Messaging/StockFlowTest.php` | [Stock](../services/stock/tests/Messaging/StockFlowTest.php) | D'un événement reçu à la réponse |
| `Messaging/PaymentFlowTest.php` | [Paiement](../services/payment/tests/Messaging/PaymentFlowTest.php) | D'un événement reçu au travail demandé |
| `Messaging/NotificationFlowTest.php` | [Notification](../services/notification/tests/Messaging/NotificationFlowTest.php) | D'un événement reçu à l'email |
| `Messaging/PlacingTest.php` | [Commande](../services/orders/tests/Messaging/PlacingTest.php) | Une panne pendant « Commander » |
| `Messaging/FailureTest.php` | [Commande](../services/orders/tests/Messaging/FailureTest.php), [Stock](../services/stock/tests/Messaging/FailureTest.php), [Paiement](../services/payment/tests/Messaging/FailureTest.php), [Notification](../services/notification/tests/Messaging/FailureTest.php) | Une panne pendant un traitement |
| `Messaging/WaitForDatabaseTest.php` | [Commande](../services/orders/tests/Messaging/WaitForDatabaseTest.php), [Stock](../services/stock/tests/Messaging/WaitForDatabaseTest.php), [Paiement](../services/payment/tests/Messaging/WaitForDatabaseTest.php), [Notification](../services/notification/tests/Messaging/WaitForDatabaseTest.php) | L'attente du retour de la base |
| `Messaging/ForgedEventsTest.php` | [Commande](../services/orders/tests/Messaging/ForgedEventsTest.php), [Stock](../services/stock/tests/Messaging/ForgedEventsTest.php), [Paiement](../services/payment/tests/Messaging/ForgedEventsTest.php), [Notification](../services/notification/tests/Messaging/ForgedEventsTest.php) | Les événements d'un faux auteur |
| `Messaging/BoundedSerializerTest.php` | [Commande](../services/orders/tests/Messaging/BoundedSerializerTest.php), [Stock](../services/stock/tests/Messaging/BoundedSerializerTest.php), [Paiement](../services/payment/tests/Messaging/BoundedSerializerTest.php), [Notification](../services/notification/tests/Messaging/BoundedSerializerTest.php) | Les tailles et les en-têtes |
| `Messaging/SafeSerializerTest.php` | [Commande](../services/orders/tests/Messaging/SafeSerializerTest.php), [Stock](../services/stock/tests/Messaging/SafeSerializerTest.php), [Paiement](../services/payment/tests/Messaging/SafeSerializerTest.php), [Notification](../services/notification/tests/Messaging/SafeSerializerTest.php) | Les messages illisibles |
| `Messaging/DelayQueuesTest.php` | [Commande](../services/orders/tests/Messaging/DelayQueuesTest.php), [Stock](../services/stock/tests/Messaging/DelayQueuesTest.php), [Paiement](../services/payment/tests/Messaging/DelayQueuesTest.php), [Notification](../services/notification/tests/Messaging/DelayQueuesTest.php) | Les attentes ont toutes leur file |
| `Messaging/DelayAtStartTest.php` | [Paiement](../services/payment/tests/Messaging/DelayAtStartTest.php) | Un délai mal écrit arrête le worker |
| `Messaging/ContactPrivacyTest.php` | [Commande](../services/orders/tests/Messaging/ContactPrivacyTest.php) | L'email ne reste que dans l'outbox |
| `Messaging/LastItemRaceTest.php` | [Stock](../services/stock/tests/Messaging/LastItemRaceTest.php) | Deux workers pour le dernier article |
| `Messaging/RaceTest.php` | [Notification](../services/notification/tests/Messaging/RaceTest.php) | Deux workers pour le même client |
| `Persistence/SchemaTest.php` | [Commande](../services/orders/tests/Persistence/SchemaTest.php), [Stock](../services/stock/tests/Persistence/SchemaTest.php), [Paiement](../services/payment/tests/Persistence/SchemaTest.php), [Notification](../services/notification/tests/Persistence/SchemaTest.php) | Ce que Doctrine ne contrôle pas du schéma |
| `Persistence/CorruptedRowsTest.php` | [Commande](../services/orders/tests/Persistence/CorruptedRowsTest.php), [Stock](../services/stock/tests/Persistence/CorruptedRowsTest.php), [Paiement](../services/payment/tests/Persistence/CorruptedRowsTest.php), [Notification](../services/notification/tests/Persistence/CorruptedRowsTest.php) | Une ligne abîmée est refusée |
| `Persistence/DoctrineTransactionTest.php` | [Commande](../services/orders/tests/Persistence/DoctrineTransactionTest.php), [Stock](../services/stock/tests/Persistence/DoctrineTransactionTest.php), [Paiement](../services/payment/tests/Persistence/DoctrineTransactionTest.php) | Tout, ou rien |
| `Persistence/TranslatorsTest.php` | [Commande](../services/orders/tests/Persistence/TranslatorsTest.php), [Stock](../services/stock/tests/Persistence/TranslatorsTest.php), [Paiement](../services/payment/tests/Persistence/TranslatorsTest.php) | Aucun champ oublié entre l'objet et la ligne |
| `Persistence/RandomOrderReferencesTest.php` | [Commande](../services/orders/tests/Persistence/RandomOrderReferencesTest.php) | La forme des références |
| `Persistence/SimultaneousCancellationTest.php` | [Commande](../services/orders/tests/Persistence/SimultaneousCancellationTest.php) | Deux annulations en même temps |
| `Persistence/SimultaneousFormTest.php` | [Commande](../services/orders/tests/Persistence/SimultaneousFormTest.php) | Deux envois du même formulaire |
| `Persistence/FirstMessagesRaceTest.php` | [Paiement](../services/payment/tests/Persistence/FirstMessagesRaceTest.php) | Les deux premiers messages en même temps |
| `Persistence/PaidOrExpiredRaceTest.php` | [Paiement](../services/payment/tests/Persistence/PaidOrExpiredRaceTest.php) | « Payé » et « trop tard » en même temps |
| `Bank/HttpBankTest.php` | [Paiement](../services/payment/tests/Bank/HttpBankTest.php) | Les réponses possibles de la banque |
| `Jobs/BankJobsTest.php` | [Paiement](../services/payment/tests/Jobs/BankJobsTest.php) | Les travaux internes et leurs relances |
| `Jobs/RealWorkerTest.php` | [Paiement](../services/payment/tests/Jobs/RealWorkerTest.php) | Un vrai worker, tué au pire moment |
| `Console/CommandsTest.php` | [Stock](../services/stock/tests/Console/CommandsTest.php) | Les commandes de Stock |
| `Console/CheckSettingsTest.php` | [Paiement](../services/payment/tests/Console/CheckSettingsTest.php) | Les réglages refusés |
| `Console/ForgetCustomersTest.php` | [Notification](../services/notification/tests/Console/ForgetCustomersTest.php) | L'oubli des clients |
| `Mail/EmailTest.php` | [Notification](../services/notification/tests/Mail/EmailTest.php) | Ce que le client lit |
| `Mail/SmtpTest.php` | [Notification](../services/notification/tests/Mail/SmtpTest.php) | Un vrai envoi, vers un faux serveur |
| `Web/ShopPageTest.php` | [Commande](../services/orders/tests/Web/ShopPageTest.php) | La boutique |
| `Web/OrderPageTest.php` | [Commande](../services/orders/tests/Web/OrderPageTest.php) | La page d'une commande |
| `Web/BankWebhookTest.php` | [Paiement](../services/payment/tests/Web/BankWebhookTest.php) | Les webhooks, bons et mauvais |
| `Web/HealthTest.php` | [Commande](../services/orders/tests/Web/HealthTest.php), [Paiement](../services/payment/tests/Web/HealthTest.php) | Les contrôles de santé |
| `Web/ErrorPagesTest.php` | [Commande](../services/orders/tests/Web/ErrorPagesTest.php) | Les pages d'erreur |
| `Web/ConnectionReleaseTest.php` | [Commande](../services/orders/tests/Web/ConnectionReleaseTest.php), [Paiement](../services/payment/tests/Web/ConnectionReleaseTest.php) | La connexion rendue après chaque page |
| `Web/DeclaredProxyTest.php` | [Commande](../services/orders/tests/Web/DeclaredProxyTest.php) | Derrière un proxy |
| `Web/TrustedHostsTest.php` | [Commande](../services/orders/tests/Web/TrustedHostsTest.php), [Paiement](../services/payment/tests/Web/TrustedHostsTest.php) | Les hôtes refusés |
| `Logging/CorrelationIdTest.php` | [Commande](../services/orders/tests/Logging/CorrelationIdTest.php), [Stock](../services/stock/tests/Logging/CorrelationIdTest.php), [Paiement](../services/payment/tests/Logging/CorrelationIdTest.php), [Notification](../services/notification/tests/Logging/CorrelationIdTest.php) | L'identifiant dans les journaux |
| `Logging/FailedTraceTest.php` | [Commande](../services/orders/tests/Logging/FailedTraceTest.php) | `failed` ne garde aucune donnée personnelle dans la trace |
| `Logging/ImageSettingsTest.php` | [Commande](../services/orders/tests/Logging/ImageSettingsTest.php), [Notification](../services/notification/tests/Logging/ImageSettingsTest.php) | Les réglages de PHP dans l'image |
| `Logging/RedactionTest.php` | [Commande](../services/orders/tests/Logging/RedactionTest.php), [Notification](../services/notification/tests/Logging/RedactionTest.php) | Le masquage |
| `Tracing/TracesTest.php` | [Commande](../services/orders/tests/Tracing/TracesTest.php), [Stock](../services/stock/tests/Tracing/TracesTest.php), [Paiement](../services/payment/tests/Tracing/TracesTest.php), [Notification](../services/notification/tests/Tracing/TracesTest.php) | Les traces, allumées et coupées |
| `bootstrap.php` | [Commande](../services/orders/tests/bootstrap.php), [Stock](../services/stock/tests/bootstrap.php), [Paiement](../services/payment/tests/bootstrap.php), [Notification](../services/notification/tests/bootstrap.php) | Prépare les tests |

### Outils des tests

| Fichier | Service | Rôle |
|---|---|---|
| `Support/Broker.php` | [Commande](../services/orders/tests/Support/Broker.php), [Stock](../services/stock/tests/Support/Broker.php), [Paiement](../services/payment/tests/Support/Broker.php), [Notification](../services/notification/tests/Support/Broker.php) | Ajoute l'auteur, comme RabbitMQ |
| `Support/Events.php` | [Notification](../services/notification/tests/Support/Events.php) | Les événements d'une commande |
| `Support/FakeSmtp.php` | [Notification](../services/notification/tests/Support/FakeSmtp.php) | Lance un faux serveur d'emails |
| `Support/fake-smtp.php` | [Notification](../services/notification/tests/Support/fake-smtp.php) | Ce serveur |
| `Support/fake-bank.php` | [Paiement](../services/payment/tests/Support/fake-bank.php) | Une fausse banque sur un vrai port |
| `Support/InterruptedTransaction.php` | [Commande](../services/orders/tests/Support/InterruptedTransaction.php), [Stock](../services/stock/tests/Support/InterruptedTransaction.php), [Paiement](../services/payment/tests/Support/InterruptedTransaction.php) | Une panne au pire moment |
| `Support/Memory/FrozenClock.php` | [Commande](../services/orders/tests/Support/Memory/FrozenClock.php), [Paiement](../services/payment/tests/Support/Memory/FrozenClock.php) | Une horloge arrêtée |
| `Support/Memory/InMemoryOrderEvents.php` | [Commande](../services/orders/tests/Support/Memory/InMemoryOrderEvents.php) | Les annonces, en mémoire |
| `Support/Memory/InMemoryOrderReferences.php` | [Commande](../services/orders/tests/Support/Memory/InMemoryOrderReferences.php) | Des références prévues |
| `Support/Memory/InMemoryOrders.php` | [Commande](../services/orders/tests/Support/Memory/InMemoryOrders.php) | Les commandes, en mémoire |
| `Support/Memory/InMemoryPaymentEvents.php` | [Paiement](../services/payment/tests/Support/Memory/InMemoryPaymentEvents.php) | Les annonces, en mémoire |
| `Support/Memory/InMemoryPayments.php` | [Paiement](../services/payment/tests/Support/Memory/InMemoryPayments.php) | Les paiements, en mémoire |
| `Support/Memory/InMemoryReservations.php` | [Stock](../services/stock/tests/Support/Memory/InMemoryReservations.php) | Les réservations, en mémoire |
| `Support/Memory/InMemoryStockEvents.php` | [Stock](../services/stock/tests/Support/Memory/InMemoryStockEvents.php) | Les annonces, en mémoire |
| `Support/Memory/InMemoryStockItems.php` | [Stock](../services/stock/tests/Support/Memory/InMemoryStockItems.php) | Les articles, en mémoire |
| `Support/Memory/InMemoryTransaction.php` | [Commande](../services/orders/tests/Support/Memory/InMemoryTransaction.php), [Stock](../services/stock/tests/Support/Memory/InMemoryTransaction.php), [Paiement](../services/payment/tests/Support/Memory/InMemoryTransaction.php) | Note l'ordre des étapes |
| `Support/OrderState.php` | [Commande](../services/orders/tests/Support/OrderState.php) | Ce que contient la base |
| `Support/PaymentState.php` | [Paiement](../services/payment/tests/Support/PaymentState.php) | Ce que contient la base |
| `Support/StockState.php` | [Stock](../services/stock/tests/Support/StockState.php) | Ce que contient la base |
| `Support/Ports.php` | [Commande](../services/orders/tests/Support/Ports.php), [Stock](../services/stock/tests/Support/Ports.php), [Paiement](../services/payment/tests/Support/Ports.php) | Les ports, comme l'application les branche |
| `Support/Race/RaceTestCase.php` | [Commande](../services/orders/tests/Support/Race/RaceTestCase.php), [Paiement](../services/payment/tests/Support/Race/RaceTestCase.php) | Prouve qu'un processus attend un verrou |
| `Support/Race/Worker.php` | [Commande](../services/orders/tests/Support/Race/Worker.php), [Stock](../services/stock/tests/Support/Race/Worker.php), [Paiement](../services/payment/tests/Support/Race/Worker.php), [Notification](../services/notification/tests/Support/Race/Worker.php) | Un vrai worker, dans son processus |
| `Support/Race/work.php` | [Commande](../services/orders/tests/Support/Race/work.php), [Stock](../services/stock/tests/Support/Race/work.php), [Paiement](../services/payment/tests/Support/Race/work.php), [Notification](../services/notification/tests/Support/Race/work.php) | Le programme de ce processus |
| `Support/RawMessage.php` | [Commande](../services/orders/tests/Support/RawMessage.php), [Stock](../services/stock/tests/Support/RawMessage.php), [Paiement](../services/payment/tests/Support/RawMessage.php), [Notification](../services/notification/tests/Support/RawMessage.php) | Un message écrit par un autre service |
| `Support/ReceivesEvents.php` | [Commande](../services/orders/tests/Support/ReceivesEvents.php), [Stock](../services/stock/tests/Support/ReceivesEvents.php), [Paiement](../services/payment/tests/Support/ReceivesEvents.php), [Notification](../services/notification/tests/Support/ReceivesEvents.php) | Fait traiter un événement |
| `Support/RunsJobs.php` | [Paiement](../services/payment/tests/Support/RunsJobs.php) | Fait traiter les travaux internes |
| `Support/ShopWebTestCase.php` | [Commande](../services/orders/tests/Support/ShopWebTestCase.php) | Visite la boutique |
| `Support/SimulatedBank.php` | [Paiement](../services/payment/tests/Support/SimulatedBank.php) | Une banque qui note les demandes |
| `Support/SimulatedMail.php` | [Notification](../services/notification/tests/Support/SimulatedMail.php) | Un envoi d'emails qui note tout |
| `Support/SourceClasses.php` | [Commande](../services/orders/tests/Support/SourceClasses.php), [Stock](../services/stock/tests/Support/SourceClasses.php), [Paiement](../services/payment/tests/Support/SourceClasses.php), [Notification](../services/notification/tests/Support/SourceClasses.php) | La liste des classes de `src/` |

### Réglages, communs aux services

| Fichier | Service | Rôle |
|---|---|---|
| `.env` | [Commande](../services/orders/.env), [Stock](../services/stock/.env), [Paiement](../services/payment/.env), [Notification](../services/notification/.env) | Les réglages de départ, sans secret |
| `.env.dev` | [Commande](../services/orders/.env.dev), [Stock](../services/stock/.env.dev), [Paiement](../services/payment/.env.dev), [Notification](../services/notification/.env.dev) | Les réglages du développement |
| `.env.test` | [Commande](../services/orders/.env.test), [Stock](../services/stock/.env.test), [Paiement](../services/payment/.env.test), [Notification](../services/notification/.env.test) | Les réglages des tests |
| `.gitignore` | [Commande](../services/orders/.gitignore), [Stock](../services/stock/.gitignore), [Paiement](../services/payment/.gitignore), [Notification](../services/notification/.gitignore) | Ce que Git ignore dans ce projet |
| `.php-cs-fixer.dist.php` | [Commande](../services/orders/.php-cs-fixer.dist.php), [Stock](../services/stock/.php-cs-fixer.dist.php), [Paiement](../services/payment/.php-cs-fixer.dist.php), [Notification](../services/notification/.php-cs-fixer.dist.php) | Le style du code |
| `bin/console` | [Commande](../services/orders/bin/console), [Stock](../services/stock/bin/console), [Paiement](../services/payment/bin/console), [Notification](../services/notification/bin/console) | Les commandes de Symfony |
| `bin/phpunit` | [Commande](../services/orders/bin/phpunit), [Stock](../services/stock/bin/phpunit), [Paiement](../services/payment/bin/phpunit), [Notification](../services/notification/bin/phpunit) | Lance PHPUnit |
| `composer.json` | [Commande](../services/orders/composer.json), [Stock](../services/stock/composer.json), [Paiement](../services/payment/composer.json), [Notification](../services/notification/composer.json) | Les paquets, et les scripts comme `composer test` |
| `composer.lock` | [Commande](../services/orders/composer.lock), [Stock](../services/stock/composer.lock), [Paiement](../services/payment/composer.lock), [Notification](../services/notification/composer.lock) | Les versions exactes installées |
| `symfony.lock` | [Commande](../services/orders/symfony.lock), [Stock](../services/stock/symfony.lock), [Paiement](../services/payment/symfony.lock), [Notification](../services/notification/symfony.lock) | Les recettes déjà appliquées |
| `deptrac.yaml` | [Commande](../services/orders/deptrac.yaml), [Stock](../services/stock/deptrac.yaml), [Paiement](../services/payment/deptrac.yaml), [Notification](../services/notification/deptrac.yaml) | Les couches, et ce que chacune peut utiliser |
| `phpstan.dist.neon` | [Commande](../services/orders/phpstan.dist.neon), [Stock](../services/stock/phpstan.dist.neon), [Paiement](../services/payment/phpstan.dist.neon), [Notification](../services/notification/phpstan.dist.neon) | Les réglages de l'analyse de types |
| `phpunit.dist.xml` | [Commande](../services/orders/phpunit.dist.xml), [Stock](../services/stock/phpunit.dist.xml), [Paiement](../services/payment/phpunit.dist.xml), [Notification](../services/notification/phpunit.dist.xml) | La suite complète |
| `phpunit.domain.xml` | [Commande](../services/orders/phpunit.domain.xml), [Stock](../services/stock/phpunit.domain.xml), [Paiement](../services/payment/phpunit.domain.xml), [Notification](../services/notification/phpunit.domain.xml) | Les tests des règles, sans framework |
| `public/index.php` | [Commande](../services/orders/public/index.php), [Paiement](../services/payment/public/index.php) | Le point d'entrée du site |
| `public/style.css` | [Commande](../services/orders/public/style.css) | Le style des pages |
| `infection/domaine.json5` | [Commande](../services/orders/infection/domaine.json5), [Stock](../services/stock/infection/domaine.json5), [Paiement](../services/payment/infection/domaine.json5), [Notification](../services/notification/infection/domaine.json5) | Les règles que la mutation modifie, avec les tests rapides |
| `infection/infection.json5` | [Commande](../services/orders/infection/infection.json5), [Stock](../services/stock/infection/infection.json5), [Paiement](../services/payment/infection/infection.json5) | La mutation de quelques classes hors du domaine |
| `infection/phpunit.xml` | [Commande](../services/orders/infection/phpunit.xml), [Stock](../services/stock/infection/phpunit.xml), [Paiement](../services/payment/infection/phpunit.xml), [Notification](../services/notification/infection/phpunit.xml) | Les tests que lance la mutation |
| `config/bundles.php` | [Commande](../services/orders/config/bundles.php), [Stock](../services/stock/config/bundles.php), [Paiement](../services/payment/config/bundles.php), [Notification](../services/notification/config/bundles.php) | Les bundles de Symfony utilisés |
| `config/packages/csrf.yaml` | [Commande](../services/orders/config/packages/csrf.yaml) | Les jetons des formulaires, sans session |
| `config/packages/doctrine.yaml` | [Commande](../services/orders/config/packages/doctrine.yaml), [Stock](../services/stock/config/packages/doctrine.yaml), [Paiement](../services/payment/config/packages/doctrine.yaml), [Notification](../services/notification/config/packages/doctrine.yaml) | La base de données |
| `config/packages/doctrine_migrations.yaml` | [Commande](../services/orders/config/packages/doctrine_migrations.yaml), [Stock](../services/stock/config/packages/doctrine_migrations.yaml), [Paiement](../services/payment/config/packages/doctrine_migrations.yaml), [Notification](../services/notification/config/packages/doctrine_migrations.yaml) | Où sont les migrations |
| `config/packages/framework.yaml` | [Commande](../services/orders/config/packages/framework.yaml), [Stock](../services/stock/config/packages/framework.yaml), [Paiement](../services/payment/config/packages/framework.yaml), [Notification](../services/notification/config/packages/framework.yaml) | Les hôtes acceptés, le proxy, et l'appel de la banque pour Paiement |
| `config/packages/mailer.yaml` | [Notification](../services/notification/config/packages/mailer.yaml) | L'envoi des emails |
| `config/packages/messenger.yaml` | [Commande](../services/orders/config/packages/messenger.yaml), [Stock](../services/stock/config/packages/messenger.yaml), [Paiement](../services/payment/config/packages/messenger.yaml), [Notification](../services/notification/config/packages/messenger.yaml) | Les files, les relances, l'outbox et l'inbox |
| `config/packages/monolog.yaml` | [Commande](../services/orders/config/packages/monolog.yaml), [Stock](../services/stock/config/packages/monolog.yaml), [Paiement](../services/payment/config/packages/monolog.yaml), [Notification](../services/notification/config/packages/monolog.yaml) | Les journaux |
| `config/packages/routing.yaml` | [Commande](../services/orders/config/packages/routing.yaml) | Les réglages des routes |
| `config/packages/twig.yaml` | [Commande](../services/orders/config/packages/twig.yaml), [Notification](../services/notification/config/packages/twig.yaml) | Les gabarits |
| `config/packages/webhook.yaml` | [Paiement](../services/payment/config/packages/webhook.yaml) | La signature des webhooks |
| `config/reference.php` | [Commande](../services/orders/config/reference.php), [Stock](../services/stock/config/reference.php), [Paiement](../services/payment/config/reference.php), [Notification](../services/notification/config/reference.php) | L'aide à la saisie de la configuration, écrite par Symfony |
| `config/schema.json` | [Commande](../services/orders/config/schema.json), [Stock](../services/stock/config/schema.json), [Paiement](../services/payment/config/schema.json), [Notification](../services/notification/config/schema.json) | La même aide, pour les fichiers YAML |
| `config/routes.yaml` | [Commande](../services/orders/config/routes.yaml), [Paiement](../services/payment/config/routes.yaml) | Où chercher les routes |
| `config/routes/framework.yaml` | [Commande](../services/orders/config/routes/framework.yaml), [Paiement](../services/payment/config/routes/framework.yaml) | Les pages d'erreur, en développement |
| `config/routes/webhook.yaml` | [Paiement](../services/payment/config/routes/webhook.yaml) | L'adresse qui reçoit les webhooks |
| `config/services.yaml` | [Commande](../services/orders/config/services.yaml), [Stock](../services/stock/config/services.yaml), [Paiement](../services/payment/config/services.yaml), [Notification](../services/notification/config/services.yaml) | Le conteneur de services |

## `tools/fake-bank/` : la banque simulée

| Fichier | Rôle |
|---|---|
| [src/Bank.php](../tools/fake-bank/src/Bank.php) | Ce que fait la banque, dans une transaction |
| [src/Decision.php](../tools/fake-bank/src/Decision.php) | Le bouton choisi par le client |
| [src/Refused.php](../tools/fake-bank/src/Refused.php) | Une demande refusée, et son code HTTP |
| [src/Command/CheckSettingsCommand.php](../tools/fake-bank/src/Command/CheckSettingsCommand.php) | `app:bank:check` |
| [src/Command/RunBankCommand.php](../tools/fake-bank/src/Command/RunBankCommand.php) | `app:bank:run`, son worker |
| [src/Controller/ApiController.php](../tools/fake-bank/src/Controller/ApiController.php) | L'API pour Paiement |
| [src/Controller/HealthController.php](../tools/fake-bank/src/Controller/HealthController.php) | Les contrôles de santé |
| [src/Controller/PayController.php](../tools/fake-bank/src/Controller/PayController.php) | La page de paiement |
| [src/Entity/BankPayment.php](../tools/fake-bank/src/Entity/BankPayment.php) | Un paiement |
| [src/Entity/BankRefund.php](../tools/fake-bank/src/Entity/BankRefund.php) | Un remboursement |
| [src/Entity/OutgoingWebhook.php](../tools/fake-bank/src/Entity/OutgoingWebhook.php) | Un webhook à envoyer, et ses essais |
| [src/Entity/PaymentStatus.php](../tools/fake-bank/src/Entity/PaymentStatus.php) | Les états d'un paiement |
| [src/Logging/RedactPersonalData.php](../tools/fake-bank/src/Logging/RedactPersonalData.php) | Masque les références |
| [src/Migrations/Version20261229083220.php](../tools/fake-bank/src/Migrations/Version20261229083220.php) | Crée ses tables |
| [src/Web/Formats.php](../tools/fake-bank/src/Web/Formats.php) | Les montants, écrits en euros |
| [src/Web/HostPattern.php](../tools/fake-bank/src/Web/HostPattern.php) | Tire l'hôte accepté d'une adresse |
| [src/Web/ShopAddress.php](../tools/fake-bank/src/Web/ShopAddress.php) | N'accepte qu'un retour vers la boutique |
| [src/Webhook/SendDueWebhooks.php](../tools/fake-bank/src/Webhook/SendDueWebhooks.php) | Envoie les webhooks, un par un |
| [src/Kernel.php](../tools/fake-bank/src/Kernel.php) | Le noyau de Symfony |
| [templates/base.html.twig](../tools/fake-bank/templates/base.html.twig) | Le cadre des pages |
| [templates/pay.html.twig](../tools/fake-bank/templates/pay.html.twig) | La page de paiement |
| [templates/bundles/TwigBundle/Exception/error.html.twig](../tools/fake-bank/templates/bundles/TwigBundle/Exception/error.html.twig) | La page d'erreur |
| [templates/bundles/TwigBundle/Exception/error404.html.twig](../tools/fake-bank/templates/bundles/TwigBundle/Exception/error404.html.twig) | La page introuvable |
| [tests/ApiTest.php](../tools/fake-bank/tests/ApiTest.php) | L'API |
| [tests/ConcurrencyTest.php](../tools/fake-bank/tests/ConcurrencyTest.php) | Deux requêtes en même temps |
| [tests/ErrorPagesTest.php](../tools/fake-bank/tests/ErrorPagesTest.php) | Les pages d'erreur |
| [tests/HealthAndSettingsTest.php](../tools/fake-bank/tests/HealthAndSettingsTest.php) | La santé et les réglages |
| [tests/PayPageTest.php](../tools/fake-bank/tests/PayPageTest.php) | La page de paiement |
| [tests/RedactionTest.php](../tools/fake-bank/tests/RedactionTest.php) | Le masquage |
| [tests/TrustedHostsTest.php](../tools/fake-bank/tests/TrustedHostsTest.php) | Les hôtes refusés |
| [tests/WebhookTest.php](../tools/fake-bank/tests/WebhookTest.php) | L'envoi et la répétition des webhooks |
| [tests/Support/BankDatabase.php](../tools/fake-bank/tests/Support/BankDatabase.php) | Sa base de test |
| [tests/Support/BankWebTestCase.php](../tools/fake-bank/tests/Support/BankWebTestCase.php) | Appelle la banque |
| [tests/Support/Race/work.php](../tools/fake-bank/tests/Support/Race/work.php) | Le programme d'un second processus |
| [tests/Support/Receiver.php](../tools/fake-bank/tests/Support/Receiver.php) | Lance un faux Paiement |
| [tests/Support/fake-payment.php](../tools/fake-bank/tests/Support/fake-payment.php) | Ce faux Paiement |
| [tests/bootstrap.php](../tools/fake-bank/tests/bootstrap.php) | Prépare les tests |
| [.env](../tools/fake-bank/.env) | Les réglages de départ, sans secret |
| [.env.dev](../tools/fake-bank/.env.dev) | Les réglages du développement |
| [.env.test](../tools/fake-bank/.env.test) | Les réglages des tests |
| [.gitignore](../tools/fake-bank/.gitignore) | Ce que Git ignore dans ce projet |
| [.php-cs-fixer.dist.php](../tools/fake-bank/.php-cs-fixer.dist.php) | Le style du code |
| [bin/console](../tools/fake-bank/bin/console) | Les commandes de Symfony |
| [bin/phpunit](../tools/fake-bank/bin/phpunit) | Lance PHPUnit |
| [composer.json](../tools/fake-bank/composer.json) | Les paquets, et les scripts comme `composer test` |
| [composer.lock](../tools/fake-bank/composer.lock) | Les versions exactes installées |
| [symfony.lock](../tools/fake-bank/symfony.lock) | Les recettes déjà appliquées |
| [phpstan.dist.neon](../tools/fake-bank/phpstan.dist.neon) | Les réglages de l'analyse de types |
| [phpunit.dist.xml](../tools/fake-bank/phpunit.dist.xml) | La suite complète |
| [public/index.php](../tools/fake-bank/public/index.php) | Le point d'entrée du site |
| [public/style.css](../tools/fake-bank/public/style.css) | Le style des pages |
| [config/bundles.php](../tools/fake-bank/config/bundles.php) | Les bundles de Symfony utilisés |
| [config/packages/csrf.yaml](../tools/fake-bank/config/packages/csrf.yaml) | Les jetons des formulaires, sans session |
| [config/packages/doctrine.yaml](../tools/fake-bank/config/packages/doctrine.yaml) | La base de données |
| [config/packages/doctrine_migrations.yaml](../tools/fake-bank/config/packages/doctrine_migrations.yaml) | Où sont les migrations |
| [config/packages/framework.yaml](../tools/fake-bank/config/packages/framework.yaml) | Les hôtes acceptés, le proxy, et l'appel de la banque pour Paiement |
| [config/packages/monolog.yaml](../tools/fake-bank/config/packages/monolog.yaml) | Les journaux |
| [config/packages/routing.yaml](../tools/fake-bank/config/packages/routing.yaml) | Les réglages des routes |
| [config/packages/twig.yaml](../tools/fake-bank/config/packages/twig.yaml) | Les gabarits |
| [config/packages/webhook.yaml](../tools/fake-bank/config/packages/webhook.yaml) | La signature des webhooks |
| [config/reference.php](../tools/fake-bank/config/reference.php) | L'aide à la saisie de la configuration, écrite par Symfony |
| [config/schema.json](../tools/fake-bank/config/schema.json) | La même aide, pour les fichiers YAML |
| [config/routes.yaml](../tools/fake-bank/config/routes.yaml) | Où chercher les routes |
| [config/routes/framework.yaml](../tools/fake-bank/config/routes/framework.yaml) | Les pages d'erreur, en développement |
| [config/services.yaml](../tools/fake-bank/config/services.yaml) | Le conteneur de services |

## `tools/system-tests/` : les essais d'ensemble et le bilan

| Fichier | Rôle |
|---|---|
| [bin/bilan](../tools/system-tests/bin/bilan) | Dit si tout s'accorde |
| [bin/parcours](../tools/system-tests/bin/parcours) | Des gestes : commander, payer, annuler |
| [src/BankClient.php](../tools/system-tests/src/BankClient.php) | Utilise la page de la banque |
| [src/Broker.php](../tools/system-tests/src/Broker.php) | Lit et publie dans RabbitMQ |
| [src/Databases.php](../tools/system-tests/src/Databases.php) | Lit les quatre bases |
| [src/Hazard.php](../tools/system-tests/src/Hazard.php) | Les choix tirés au hasard |
| [src/Report.php](../tools/system-tests/src/Report.php) | Le bilan |
| [src/Shop.php](../tools/system-tests/src/Shop.php) | Utilise les pages de la boutique |
| [src/Stack.php](../tools/system-tests/src/Stack.php) | Attend le calme |
| [tests/BadMessageTest.php](../tools/system-tests/tests/BadMessageTest.php) | Des messages faux ou menteurs |
| [tests/BrokerTest.php](../tools/system-tests/tests/BrokerTest.php) | La liste des files |
| [tests/BrokerTopologyTest.php](../tools/system-tests/tests/BrokerTopologyTest.php) | Les droits de chaque compte RabbitMQ |
| [tests/CiWorkflowTest.php](../tools/system-tests/tests/CiWorkflowTest.php) | Les règles de la CI |
| [tests/ContractsTest.php](../tools/system-tests/tests/ContractsTest.php) | Les contrats et leurs exemples |
| [tests/CopiedCodeTest.php](../tools/system-tests/tests/CopiedCodeTest.php) | Les fichiers recopiés sont identiques |
| [tests/CorrelationTest.php](../tools/system-tests/tests/CorrelationTest.php) | Une commande suivie dans les journaux et les traces |
| [tests/DatabaseIsolationTest.php](../tools/system-tests/tests/DatabaseIsolationTest.php) | Un compte n'ouvre que sa base |
| [tests/DocsConsistencyTest.php](../tools/system-tests/tests/DocsConsistencyTest.php) | Cette documentation est fidèle au projet |
| [tests/EventMapTest.php](../tools/system-tests/tests/EventMapTest.php) | La carte des événements est exacte |
| [tests/HazardTest.php](../tools/system-tests/tests/HazardTest.php) | La même graine donne les mêmes choix |
| [tests/JourneyTest.php](../tools/system-tests/tests/JourneyTest.php) | Les cinq parcours d'une commande |
| [tests/ProductionSetupTest.php](../tools/system-tests/tests/ProductionSetupTest.php) | Ce que la production exige |
| [tests/ReportTest.php](../tools/system-tests/tests/ReportTest.php) | Le bilan voit chaque erreur |
| [tests/StackTest.php](../tools/system-tests/tests/StackTest.php) | L'attente du calme |
| [tests/UsesTheStack.php](../tools/system-tests/tests/UsesTheStack.php) | Ce que partagent ces essais |
| [.gitignore](../tools/system-tests/.gitignore) | Ce que Git ignore dans ce projet |
| [.php-cs-fixer.dist.php](../tools/system-tests/.php-cs-fixer.dist.php) | Le style du code |
| [composer.json](../tools/system-tests/composer.json) | Les paquets, et les scripts comme `composer test` |
| [composer.lock](../tools/system-tests/composer.lock) | Les versions exactes installées |
| [phpstan.dist.neon](../tools/system-tests/phpstan.dist.neon) | Les réglages de l'analyse de types |
| [phpunit.dist.xml](../tools/system-tests/phpunit.dist.xml) | La suite complète |
