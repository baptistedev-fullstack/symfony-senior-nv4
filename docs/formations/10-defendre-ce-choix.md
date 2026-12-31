# 10. Défendre ce choix

Un choix d'architecture se défend avec son prix. Cette fiche commence donc par la facture, mesurée face au [niveau précédent](https://github.com/baptistedev-fullstack/symfony-senior-nv3) : une boutique proche, dans une seule application.

## Ce que cela coûte ici

| Mesure | Senior-Nv3, une application | Senior-Nv4, quatre services |
|---|---|---|
| Conteneurs en marche | 3 | 15 |
| Mémoire après vingt commandes | 298 Mio | 972 Mio |
| Bases à migrer | 1 | 4, et celle de la banque |
| Fichiers PHP des services, dans `src/` | 145 | 254 |
| Lignes de ces fichiers | 4 751 | 9 282 |
| Réponse à « Commander » | 5 ms | 18 ms |
| Du clic à « stock réservé » sur la page | 35 ms | De 1 à 3 s |

**Les conditions.** Le même Mac, l'un après l'autre, images de production construites sur place, bases neuves. Vingt commandes d'une tasse, à la suite. La page est relue toutes les vingt millisecondes. Les temps sont des médianes, sauf la fourchette. La mémoire est lue trente secondes après la dernière commande. Vos chiffres seront différents ; l'écart devrait rester.

**Les deux boutiques ne font pas la même chose.** Senior-Nv3 a un panier et des promotions. Senior-Nv4 a un paiement, des remboursements et des emails. Le nombre de lignes compare donc deux projets, pas deux façons d'écrire le même. La banque simulée compte dans les conteneurs et la mémoire, mais pas dans le code.

### Refaire la mesure

Dans le dossier de chaque projet, avec sa pile de production démarrée :

```bash
docker compose ps -q | wc -l
docker stats --no-stream $(docker compose ps -q)
```

Le code, d'abord dans Senior-Nv3, puis dans Senior-Nv4 :

```bash
find src -name '*.php' | wc -l
find src -name '*.php' -exec cat {} + | wc -l
```

```bash
find services/*/src -name '*.php' | wc -l
find services/*/src -name '*.php' -exec cat {} + | wc -l
```

Le temps d'une commande, dans Senior-Nv4. La première ligne commande une tasse, la seconde attend que la page change :

```bash
url=$(curl -s -o /dev/null -w '%{redirect_url}' -H 'Origin: http://127.0.0.1:8084' -d _token=csrf-token -d form_id=$(uuidgen | tr A-Z a-z) -d 'quantities[TASSE]=1' -d email=client@exemple.fr http://127.0.0.1:8084/commander)
time ( until curl -s "$url" | grep -q 'à payer avant'; do sleep 0.02; done )
```

### Où passe le temps

Les services ne calculent presque rien. **Ils attendent.** Un worker Messenger qui ne trouve rien patiente une seconde avant de regarder à nouveau. Une commande passe par plusieurs workers, donc par plusieurs attentes.

- **Les files de RabbitMQ** : le worker attend toute sa seconde. Rien ne le réveille.
- **Les files de PostgreSQL** : la base réveille le worker dès qu'un message arrive. Les relais de Commande et de Stock n'attendent donc presque pas.
- **Celles de Paiement font exception.** L'outbox et les travaux internes sont dans la même table. Un message pour l'une de ces files interrompt aussi l'attente du worker de l'autre. Il voit que ce n'est pas pour lui, et finit sa seconde sans plus écouter.

Avec l'option `--sleep=0.05` sur les quatre workers qui lisent RabbitMQ, `payment-relay` et `payment-jobs`, la même mesure donne 126 ms au lieu d'une à trois secondes. Sur les quatre premiers seulement, il reste une seconde. Le prix est de demander vingt fois par seconde s'il y a du travail. Senior-Nv3 n'a pas ce délai : ses messages sont dans PostgreSQL, sans file voisine qui dérange.

Le projet garde la seconde. Le client doit de toute façon aller payer.

### Le coût qui ne se mesure pas

- **Le code recopié.** Vingt fichiers existent à l'identique dans deux à quatre services. Une correction se fait partout, et un test surveille l'oubli.
- **Une histoire dispersée.** Pour comprendre une commande, il faut lire quatre services et [une carte](../evenements.md). Dans Senior-Nv3, « trouver les usages » suffisait souvent.
- **Des états intermédiaires.** « Remboursement en cours » n'existe pas quand tout se fait ensemble.
- **Des pannes nouvelles.** Toute la [fiche 9](09-les-pannes.md) parle de problèmes que le découpage a créés.
- **Le travail d'essai.** Le [bilan](../../tools/system-tests/src/Report.php) et les scripts de coupures sont une petite application à eux seuls.

## Ce que cela apporte ici

| Gain | Preuve |
|---|---|
| Un service arrêté n'arrête pas la vente | [verifier-pannes.sh](../../tests/verifier-pannes.sh) |
| Un défaut dans Notification ne touche pas l'argent | Sa base et son compte sont à part ([fiche 1](01-decouper-en-services.md)) |
| On multiplie seulement ce qui est lent, avec `--scale` | [verifier-charge.sh](../../tests/verifier-charge.sh), deux workers par service |
| Un service peut monter de version seul | Permis par les [contrats](07-les-contrats.md). Non essayé ici |
| Une équipe par service, qui livre quand elle veut | Une promesse, pas une mesure : ce projet n'a pas quatre équipes |

Regardez la première ligne de près. Senior-Nv3 aussi continue de vendre quand son worker est arrêté. Ce gain vient des **messages**, pas du découpage. Beaucoup de projets cherchent dans les microservices ce qu'une simple file leur donnerait.

## Quand s'en passer

**Pour cette boutique, une seule application suffirait.** Elle serait plus rapide, plus petite, et plus simple à comprendre.

Les microservices ne valent pas leur prix quand :

- une seule équipe écrit tout ;
- les frontières ne sont pas encore claires. Une mauvaise coupe dans le code se corrige en un après-midi. Entre deux services, elle demande des contrats et une migration de données ;
- personne ne surveille les files, les journaux et les bases en production ;
- la raison est « pour tenir la charge ». Plusieurs copies de la même application y répondent souvent.

Ils commencent à valoir leur prix quand :

- plusieurs équipes se gênent pour livrer ;
- une partie a des besoins très différents : une charge, une sécurité ou un langage à part ;
- une panne d'une partie ne doit vraiment pas toucher les autres.

**L'étape du milieu** est le **monolithe modulaire** : une application, avec des frontières contrôlées dans le code. C'est Senior-Nv3. On peut en sortir un service plus tard, celui qui en a besoin, et lui seul.

## Les choix écartés

### Un appel HTTP entre services

Commande demanderait à Stock : « y en a-t-il ? », et attendrait. Le client aurait sa réponse tout de suite. Mais Stock arrêté, on ne vendrait plus. Et une réponse perdue poserait la question « a-t-il réservé ? ». C'est un bon choix pour **lire** une donnée dont on peut se passer.

### Une transaction sur les quatre bases

Le protocole existe : la **validation en deux phases**. Chaque base promet, puis toutes valident. Si le programme qui dirige meurt entre les deux, les bases gardent leurs verrous en l'attendant. Et une banque n'y participera jamais.

### Un orchestrateur

Un service qui dirige les autres, étape par étape. La [fiche 5](05-la-saga.md#personne-ne-dirige) compare les deux. Avec plus d'étapes, ce serait notre choix.

### Une bibliothèque commune

Elle supprimerait les vingt fichiers recopiés. Mais un changement dedans obligerait à mettre à jour les quatre services. C'est acceptable pour de la technique stable. C'est dangereux pour des classes du métier.

### L'event sourcing

Garder tous les événements, et en déduire l'état. Ici, les événements annoncent un changement ; l'état est dans une table ordinaire. C'est un autre sujet, avec un autre prix.

## Les questions d'un entretien

**« Pourquoi des microservices ? »**
Pour apprendre. En entreprise, je les choisirais pour des équipes qui se gênent, ou pour une partie aux besoins à part. Pas par défaut.

**« Comment garantissez-vous qu'un message est traité exactement une fois ? »**
Je ne le garantis pas : entre deux programmes, on ne peut pas. L'outbox garantit au moins une fois. L'inbox et les règles du métier rendent le doublon sans effet dans la base. Un email, lui, peut partir deux fois.

**« Pourquoi une outbox, plutôt que publier après l'enregistrement ? »**
Parce que le programme peut mourir entre les deux. La commande existerait, et personne ne le saurait.

**« Que se passe-t-il si le paiement réussit, mais que le stock manque ? »**
Cela ne peut pas arriver ici : on réserve avant de demander l'argent. L'étape la plus difficile à défaire vient en dernier.

**« Et si le client paie juste après la limite ? »**
Un seul service décide, sous un verrou. L'argent arrivé trop tard est rendu.

**« Comment changez-vous un événement ? »**
J'ajoute un champ facultatif, sinon je crée une version 2 à côté. Les lecteurs passent d'abord, l'envoyeur ensuite.

**« RabbitMQ tombe. Que voit le client ? »**
Il commande normalement. Sa commande avance au retour.

**« Comment savez-vous que vous ne perdez rien ? »**
Je coupe, puis je compte. Un prototype avec des réglages courants a perdu deux cents messages sur deux cents. Les réglages actuels n'en perdent aucun dans les mêmes conditions. Un bilan compare ensuite les bases, la banque et les emails.

**« Un service piraté peut-il se faire passer pour un autre ? »**
Pas pour annoncer un paiement : RabbitMQ limite chaque compte à son échangeur, et le receveur vérifie l'auteur. Il peut encore réutiliser l'identifiant d'un message. Je le détecte, je ne l'empêche pas.

**« Referiez-vous ce choix ? »**
Pas pour cette boutique. Je commencerais par une application bien découpée, avec une file.

## La réponse en une minute

> « J'ai construit une boutique en quatre microservices Symfony, pour apprendre : commande, stock, paiement et notification. Chacun a sa base. Ils se parlent par RabbitMQ, avec des contrats JSON et sans code commun. Une commande est une saga : chaque service fait sa transaction et annonce le résultat. Si une étape échoue, on compense : on rend les articles, puis l'argent. L'outbox évite de perdre une annonce, l'inbox de la compter deux fois. J'ai tué les workers et RabbitMQ en plein travail, puis compté les messages. Face à une boutique proche dans une seule application, il faut cinq fois plus de conteneurs et trois fois plus de mémoire, et la réponse du stock passe de quelques dizaines de millisecondes à une seconde ou plus. Pour une boutique de cette taille, c'est trop. Je le choisirais quand plusieurs équipes doivent livrer sans s'attendre. »

## À retenir

- Les messages apportent la résistance aux pannes. Le découpage apporte l'indépendance des équipes. Ce sont deux choix.
- Le prix se paie tous les jours : mémoire, attente, copies, surveillance.
- Commencez par des frontières dans le code. Sortez un service quand une raison précise l'exige.
- Savoir dire « ici, c'était trop » fait partie de la réponse.

[Retour au guide](index.md)
