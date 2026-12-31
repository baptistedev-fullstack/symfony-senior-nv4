# Git

Les bases (commit, branche, index, pull request) sont dans [la fiche du premier niveau](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/08-git.md). Voici ce qui est propre à ce projet.

## Un seul dépôt pour quatre services

Les quatre services sont dans le même dépôt : un **monorepo**. Un contrat, son publicateur et ses lecteurs changent alors ensemble, dans une seule pull request, et la CI les essaie ensemble.

L'autre choix est un dépôt par service. Chaque équipe avance à son rythme, mais un contrat devient un accord entre dépôts. Il faut alors publier les contrats à part, avec leur version.

Le monorepo a un piège : modifier deux services dans un commit laisse croire qu'ils seront livrés au même instant. Ce n'est pas le cas. Un message écrit par l'ancien code peut être lu par le nouveau ([fiche 7](formations/07-les-contrats.md#changer-un-contrat)).

## Les branches

| Branche | Rôle |
|---|---|
| `main` | Doit rester en état de marche. Une arrivée publie les images si la CI réussit ([ci-cd.md](ci-cd.md)) |
| `feat/microservices` | La construction de ce niveau |

Une branche sert à un seul sujet, et rejoint `main` par une pull request, une fois la CI verte.

## Les messages de commit

Ils suivent la convention [Conventional Commits](https://www.conventionalcommits.org/fr/v1.0.0/) : un type, deux points, puis ce que fait le changement.

| Type | Usage | Exemple tiré de l'historique |
|---|---|---|
| `feat` | Une fonction de plus | `feat: ajoute la banque simulée et ses webhooks signés` |
| `fix` | Une correction | `fix: garde une relance si RabbitMQ est tué aussitôt après` |
| `test` | Les tests seuls | `test: refuse qu'un service lie une file de service` |
| `ci` | L'intégration continue | `ci: ajoute les essais de pannes, de charge et la CI des cinq images` |
| `docs` | La documentation | `docs: explique le découpage, les messages et la saga` |
| `chore` | L'entretien du dépôt | `chore: ajoute la licence et les règles de base du dépôt` |

Un bon message dit l'effet, pas le geste. « Garde une relance si RabbitMQ est tué » se comprend sans ouvrir le code. « Modifie messenger.yaml » n'apprend rien.

## Lire l'histoire du projet

```bash
git log --oneline --reverse
```

L'ordre va de l'accord vers les services :

1. les contrats, RabbitMQ et les bases séparées, avant tout code métier ;
2. Stock, puis Commande et ses pages ;
3. Paiement et la banque simulée ;
4. Notification ;
5. les essais d'ensemble, le bilan et les traces ;
6. les images de production, les pannes et la CI.

Les commits `fix` valent la lecture. Chacun corrige un défaut trouvé en relisant ou en essayant, souvent une panne à un moment précis :

```bash
git log --oneline --grep='^fix'
```

`git show` suivi d'un identifiant affiche la correction, avec son test.

## Ce qui n'est jamais commité

| Fichier | Pourquoi |
|---|---|
| `.env.local` et ses variantes | Les secrets de production, écrits par [creer-secrets.sh](../infra/creer-secrets.sh) |
| `config/secrets/**/*.decrypt.private.php` | Une clé qui ouvre les secrets chiffrés de Symfony. Le projet n'en a pas, mais la règle est là |
| `vendor/`, `var/` | Ils se refont avec une commande |

Les règles sont dans [.gitignore](../.gitignore) et dans celui de chaque service. Les fichiers `.env`, `.env.dev` et `.env.test` des services sont commités : ils ne contiennent que des valeurs de développement, donc publiques. La production les refuse ([docker.md](docker.md#le-refus-de-démarrer)).

Un secret commité par erreur reste dans l'historique, même supprimé ensuite. Il faut le remplacer, pas seulement l'effacer.
