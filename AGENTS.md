# AGENTS.md

Règles pour un assistant de code qui travaille sur ce dépôt. Le projet est une petite boutique en quatre microservices, avec Symfony 8.2 et RabbitMQ. C'est un dépôt de formation : le code et la documentation doivent se lire facilement.

## Les commandes

Tout passe par [service](service), qui utilise l'image de développement. N'utilisez pas le PHP de la machine.

```bash
docker compose build system-tests
./service stock composer install
docker compose up -d --wait postgres rabbitmq
./service stock composer test:domaine
./service stock composer test
./service stock composer qualite
./service stock composer mutation
```

- Les noms : `orders`, `stock`, `payment`, `notification`, `bank`, `system-tests`.
- Pendant le travail : `./service stock vendor/bin/phpunit --filter NomDuTest`.
- Avant un commit : `composer test` et `composer qualite` dans chaque service modifié, sans erreur ni dépréciation.
- Après un changement d'un message, d'une file ou d'un droit : `bash tests/verifier-ensemble.sh`.
- Après un changement d'une image ou de la production : `bash tests/construire-images.sh`, puis `bash tests/verifier-images.sh`.
- Après un changement des relances, des verrous ou d'une transaction : aussi `bash tests/verifier-coupures.sh`, `bash tests/verifier-pertes.sh` et `bash tests/verifier-charge.sh`.
- Un script d'essai a sa propre pile et la supprime. Lancez-les un par un.

## Les services

- Un service n'utilise jamais une classe, une table ou une adresse HTTP d'un autre. Ils se parlent par les événements de [docs/evenements.md](docs/evenements.md).
- Le code identique dans plusieurs services est une copie. Modifiez toutes les copies : [CopiedCodeTest](tools/system-tests/tests/CopiedCodeTest.php) les compare.
- Dans un service, `Domain` n'utilise que PHP. `Application` ajoute des ports. `Infrastructure` contient Symfony et Doctrine. Le `deptrac.yaml` du service le vérifie : n'y ajoutez pas d'exception.
- Un nouvel événement, ou un nouvel abonné, est une décision d'architecture. Demandez avant.

## Les messages

- Un contrat publié ne perd aucun champ et n'en change pas le sens. Sinon, créez une version `.v2` ([fiche 7](docs/formations/07-les-contrats.md#changer-un-contrat)).
- Un message peut arriver deux fois, et dans le désordre. Un handler donne le même résultat la seconde fois. S'il refuse un ordre d'arrivée, dites pourquoi cet ordre est impossible.
- Un événement part par l'outbox, dans la transaction du changement. N'envoyez rien directement à RabbitMQ.
- Aucune transaction ouverte pendant un appel HTTP.
- Une clé d'idempotence se déduit de la commande. Elle n'est pas tirée au hasard.
- Aucun handler ne lance `UnrecoverableMessageHandlingException` : un message rejoué depuis `failed` serait supprimé. La seule exception est l'événement forgé.
- Une attente de relance différente demande une file de délai de plus dans [definitions.template.json](infra/rabbitmq/definitions.template.json).

## Le style

- Interface, documentation, commentaires et messages de commit en français, avec les accents. Noms du code en anglais.
- Un commentaire explique un pourquoi, en une ou deux phrases.
- Les tables changent seulement par une migration.
- Une correction commence par un test qui échoue.
- Un changement ne contient que ce que la tâche demande.
- Commits : [docs/git.md](docs/git.md).

## La documentation

[DocsConsistencyTest](tools/system-tests/tests/DocsConsistencyTest.php) compare la documentation au projet. Un fichier ajouté doit figurer dans [docs/arborescence.md](docs/arborescence.md). Un extrait de code est la copie exacte de sa source.

```bash
./service system-tests vendor/bin/phpunit --filter DocsConsistencyTest
```

## La sécurité

- L'email et la référence d'une commande ne vont ni dans un journal, ni dans une trace, ni dans le texte d'une erreur. Pour nommer une commande, utilisez son `orderId`.
- Seul `order.contact.v1` les transporte.
- N'élargissez ni `trusted_hosts`, ni les droits d'un compte RabbitMQ.
- N'ajoutez pas `x-forwarded-host` aux en-têtes acceptés.
- Un secret de production n'a pas de valeur par défaut. Une valeur de développement s'ajoute à la liste de [verifier-environnement.php](docker/verifier-environnement.php).
- Jamais de `.env.local` ni de clé privée dans un commit.

## En cas de doute

Lisez la version installée : `vendor/symfony/<paquet>/CHANGELOG.md` dans le dossier du service, et les commandes `debug:` et `lint:` de la console.
