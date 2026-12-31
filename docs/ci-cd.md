# CI/CD

La **CI** (intégration continue) lance les vérifications à chaque changement. La **CD** (livraison continue) publie le résultat. Les deux sont dans [ci.yml](../.github/workflows/ci.yml), exécuté par GitHub Actions.

```mermaid
flowchart LR
    S[service<br/>six fois] --> Q[quality]
    I[images] --> E[essais<br/>un job par script] --> D[docker]
    I --> D
    Q --> P[publish]
    D --> P
    P --> G[(GHCR)]
```

- Sur une **pull request**, tout tourne sauf `publish`.
- Sur **`main`**, ou pour une étiquette de version comme `v1.0.0`, `publish` suit si tout a réussi.

**L'idée centrale : les images publiées sont celles qui ont été essayées.** Elles sont construites une seule fois, puis passées de job en job. Chaque job compare leur identifiant. Une seconde construction pourrait donner autre chose, que personne n'aurait essayé.

`quality` et `docker` ne vérifient rien eux-mêmes : ils résument les jobs d'avant. GitHub n'a ainsi que deux contrôles à exiger, même si un script s'ajoute.

## `service`

Le même job, six fois en parallèle : les quatre services, la banque et les essais d'ensemble. Chacun dans l'image de développement.

| Étape | Ce qu'elle attrape |
|---|---|
| Construire l'image de développement | Un `Dockerfile` cassé |
| Valider composer.json | Un `composer.lock` qui n'a pas suivi |
| Installer les dépendances | Un paquet introuvable |
| Vérifier le style, la configuration, les types et les dépendances entre couches | `composer qualite`. Deptrac n'est que dans les quatre services |
| Démarrer la base et RabbitMQ | Rien : la suite en a besoin |
| Vérifier le schéma et lancer les tests | Une migration oubliée, une course perdue, un contrat non suivi |
| Vérifier la couverture | Moins de 90 % des lignes exécutées par les tests |
| Vérifier que les tests détectent une règle modifiée | `composer mutation`, dans les quatre services |
| Chercher les failles connues des dépendances | Une faille publiée dans un paquet PHP |

La **mutation** modifie une règle, par exemple `>` en `>=`, et relance les tests. S'ils passent encore, personne ne surveille cette règle. Au moins 80 % des modifications doivent être détectées.

## `quality`

| Étape | Ce qu'elle attrape |
|---|---|
| Exiger que chaque service ait réussi | Un seul service en échec, annulé ou sauté |

## `images`

| Étape | Ce qu'elle fait |
|---|---|
| Construire les images | Les cinq images de production, à partir des seuls fichiers du dépôt |
| Noter leurs identifiants | Pour les comparer ensuite |
| Ranger les images | Dans un seul fichier |
| Les confier aux jobs suivants | Le fichier est gardé un jour |

## `essais`

Les vraies images, lancées par [compose.prod.yaml](../compose.prod.yaml). Un job par script : à la suite, ils seraient trop longs ; ensemble sur une machine, ils se ralentiraient.

| Étape | Ce qu'elle fait |
|---|---|
| Récupérer les images | Le fichier du job `images` |
| Charger les images et vérifier que ce sont celles qui ont été construites | Compare les identifiants |
| Installer les dépendances | Pour le bilan et les essais d'ensemble |
| Lancer le script | Arrêté après dix-huit minutes s'il est bloqué |
| Garder les journaux d'un échec | Sept jours, pour comprendre. Les emails, les références et les secrets y sont masqués |

Les scripts, dans l'ordre du fichier. La durée est mesurée sur un Mac.

| Script | Ce qu'il prouve |
|---|---|
| [verifier-ensemble.sh](../tests/verifier-ensemble.sh) | Les parcours d'une commande, les droits de RabbitMQ, les bases séparées, les traces. Aucun email ni aucune référence dans les journaux. Huit à dix minutes |
| [verifier-images.sh](../tests/verifier-images.sh) | Le contenu des images, les refus de démarrer, les pages, un arrêt en plein travail. Trois minutes |
| [verifier-coupures.sh](../tests/verifier-coupures.sh) | Une base arrêtée, des workers tués, un identifiant de message emprunté. Quatre minutes |
| [verifier-pannes.sh](../tests/verifier-pannes.sh) | Chaque service arrêté à son tour, puis relancé. Quatre minutes |
| [verifier-pertes.sh](../tests/verifier-pertes.sh) | Cinq façons de perdre un message : aucun perdu. Huit minutes |
| [verifier-hasard.sh](../tests/verifier-hasard.sh) | Soixante commandes pendant que des conteneurs meurent au hasard. Deux minutes |
| [verifier-charge.sh](../tests/verifier-charge.sh) | Cinquante commandes en même temps pour dix boîtes. Une minute |
| [verifier-envoi.sh](../tests/verifier-envoi.sh) | L'envoi d'une image recommence après une panne du registre. Deux minutes |
| [scanner-images.sh](../tests/scanner-images.sh) | Aucune faille haute ou critique qui a un correctif. Une minute et demie |

`verifier-hasard.sh` affiche une **graine**, un nombre d'où viennent tous ses choix. `bash tests/verifier-hasard.sh 12345` refait les mêmes. Les instants exacts, eux, dépendent de la machine. Ce script ne prouve pas que les doublons sont écartés : les autres le font.

## `docker`

| Étape | Ce qu'elle attrape |
|---|---|
| Exiger que les images et chaque essai aient réussi | Un seul essai en échec, annulé ou sauté |

## `publish`

Le seul job qui a le droit d'écrire un paquet. Il ne tourne que dans le dépôt d'origine : dans une copie sur GitHub (*fork*), il est ignoré.

| Étape | Ce qu'elle fait |
|---|---|
| Récupérer les images essayées | Le fichier du job `images` |
| Charger les images et vérifier que ce sont celles qui ont été essayées | Compare les identifiants, et s'arrête s'ils diffèrent |
| Refuser une étiquette qui ne nomme pas une version | `v1.0.0` est acceptée, `v1.0` non |
| Se connecter à GHCR | Avec le jeton que GitHub crée pour cette exécution |
| Envoyer les images du commit, depuis main | L'étiquette `sha-…`, en trois essais au plus |
| Envoyer la version, ou latest si le commit est la tête de main | `latest` ne recule pas si on relance un vieux commit |
| Se déconnecter de GHCR | Toujours, même après un échec |

Les cinq images sont envoyées l'une après l'autre. Si l'envoi casse au milieu, `latest` peut désigner un instant des images de deux commits. Relancer le job le répare. Pour un vrai site, donnez à `IMAGE_TAG` une version ou un `sha-…`.

**Un commit de `main` peut rester sans image `sha-…`.** GitHub ne garde qu'une exécution en attente : si trois commits arrivent de près, celle du deuxième peut être annulée.

## Ce que le scan ne voit pas

[scanner-images.sh](../tests/scanner-images.sh) utilise **Trivy**, qui compare les paquets de l'image à une liste de failles publiées.

**Il ne voit pas PHP**, que l'image de base compile depuis ses sources. Il faut suivre les annonces de PHP et monter l'image de base.

**Il peut échouer sans changement du code.** La liste grandit chaque jour. C'est ainsi que `linux-libc-dev` a dû être monté dans le [Dockerfile](../Dockerfile) ([docker.md](docker.md#les-images)). Une faille peut être acceptée pour un temps dans [.trivyignore.yaml](../.trivyignore.yaml), avec une raison et une date de fin. La liste est vide.

## Rejouer la CI chez soi

Dans un terminal **sans** la ligne `export` du README, depuis le dossier du projet. Remplacez `stock` par chaque service :

```bash
docker compose build system-tests
docker compose up -d --wait postgres rabbitmq
./service stock composer validate --strict
./service stock composer install
./service stock composer qualite
./service stock composer test
./service stock composer mutation
./service stock composer audit
```

Puis les images, avec les scripts de votre choix :

```bash
./service system-tests composer install
bash tests/construire-images.sh
bash tests/verifier-pannes.sh
bash tests/verifier-charge.sh
```

`verifier-ensemble.sh` demande les dépendances des six projets, installées comme dans le [README](../README.md#démarrage-pour-développer).

Chaque script a ses propres conteneurs et ses propres ports, et les supprime à la fin. Prévoyez environ 8 Go de mémoire pour Docker, et lancez-les un par un. `GARDER=1` devant la commande laisse la pile en marche après un échec.

**Un essai local ne prouve pas tout.** GitHub utilise des machines Linux `amd64`. Un Mac récent construit et essaie des images `arm64`.
