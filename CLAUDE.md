# CLAUDE.md

Application web de gestion du Club Alpin Français de Lyon-Villeurbanne (adhérents, sorties, commissions, articles, notes de frais, paiements). Le même code sert plusieurs clubs : **Lyon, Chambéry, Clermont**. Projet open source (MIT), maintenu par des bénévoles.

Tout le projet est en français : code métier, interface, commits, PRs, documentation. Utiliser les termes de [docs/glossaire.md](docs/glossaire.md).

## Stack

- PHP, Symfony, Doctrine ORM, MySQL : versions dans `composer.json` (PHP et paquets) et `docker-compose.yml` (MySQL)
- API REST : API Platform + JWT (lexik + refresh tokens), consommée notamment par l'application mobile
- Front : Twig ; Vue 3 + TypeScript + Tailwind pour les notes de frais ; assets compilés par Vite
- Hébergement : Clever Cloud (staging et prod), erreurs remontées dans Sentry

## Commandes

Les commandes `make` se lancent depuis l'hôte (`make help` pour la liste complète) ; la plupart exécutent PHP et Composer dans le conteneur Docker `www_pca` via `docker exec`. Playwright se lance aussi sur l'hôte : prérequis dans [e2e/README.md](e2e/README.md).

```bash
make init && make database-init        # première installation (seed minimal)
make tests clear=1                     # la première fois : crée la base de test (caf_test) ; ensuite, la recrée
make tests                             # tous les tests PHPUnit
make tests path=tests/Service/FooTest.php   # un fichier
make phpstan                           # analyse statique, legacy inclus (niveau et exclusions dans phpstan.dist.neon)
make php-cs-fix                        # corrige le style
make php-cs                            # vérifie le style de src/ et tests/, sans corriger
make database-diff                     # génère une migration Doctrine
make database-migrate                  # applique les migrations
make consume-mails                     # consomme la file Messenger des e-mails
npm run test:e2e                       # tests Playwright, sur l'hôte (config dans .env.test)
```

Avant de proposer une PR : `make tests`, `make phpstan` et `make php-cs` doivent passer. La CI vérifie aussi le style des fichiers de `legacy/` modifiés par la PR, sauf ceux qu'elle exclut (`legacy/pages/`, `legacy/includes/`… : liste dans `.github/scripts/get-changed-php-files.sh`). Pour vérifier un fichier legacy modifié, le passer en argument, par exemple `make php-cs args=legacy/app/fichier.php`. Elle lance aussi GitGuardian et Playwright.

## Architecture

- `src/` : code Symfony (contrôleurs, entités, services, commandes, voters, ressources API).
- `legacy/` : code PHP d'avant 2019, encore en production. Il est servi par [src/Controller/LegacyController.php](src/Controller/LegacyController.php), qui fait un `require` des pages pour les routes `/`, `/ajax/{file}` et `/{p1}.html` à `/{p1}/{p2}/{p3}/{p4}.html` (jusqu'à quatre segments). **Le nouveau code va dans Symfony**, jamais dans `legacy/` ; migrer du legacy vers Symfony est la priorité de la dette technique ([docs/dette-technique.md](docs/dette-technique.md)).
- Entités clés : `User`, `Evt` (une **sortie**), `EventParticipation`, `Commission`, `Article`, `ExpenseReport` (note de frais), `Formation*` (brevets et compétences FFCAM).
- Droits : service `UserRights` ([src/UserRights.php](src/UserRights.php)), injecté puis appelé avec `$this->userRights->allowed('code_du_droit')` ou `allowedOnCommission()`, plus des voters Symfony dans `src/Security/Voter/`.
- Multi-club : tout ce qui varie d'un club à l'autre passe par des variables d'environnement (`CAF_ID`, `CLUB_CAFNUM_PREFIX`, `SITENAME`, drapeaux comme `DISPLAY_NOTES_DE_FRAIS`…). Ne jamais coder en dur une valeur propre à Lyon.
- Tâches planifiées : [clevercloud/cron.json](clevercloud/cron.json) → scripts `clevercloud/crons/*.sh` → commandes de `src/Command/`. Voir [docs/taches-planifiees.md](docs/taches-planifiees.md).

## Intégrations externes

| Service | Usage | Doc |
|---|---|---|
| FFCAM | synchro nocturne des adhérents (fichier CSV) | [docs/synchronisation.md](docs/synchronisation.md) |
| FFCAM formations | import hebdo, **hors de ce dépôt** (`ffcam-formations-scraper`) | [docs/schema-formations-competences.md](docs/schema-formations-competences.md) |
| HelloAsso | paiements + webhook | [docs/hello-asso.md](docs/hello-asso.md) |
| MailerLite | circuits d'accueil des adhérents | [docs/email-marketing-integration.md](docs/email-marketing-integration.md) |
| Google Groups | listes de diffusion | — |
| Firebase | notifications push | — |
| Metabase | statistiques | — |

## Git, PRs et déploiement

- Les PR visent `main` du dépôt du club `Club-Alpin-Lyon-Villeurbanne/plateforme-club-alpin`. Elles partent d'une branche de ce dépôt ou d'un fork, selon les droits et l'habitude de chacun : regarder `git remote -v` avant de pousser ou d'ouvrir une PR (depuis un fork : `gh pr create --repo Club-Alpin-Lyon-Villeurbanne/plateforme-club-alpin`).
- Branches depuis un `main` à jour du dépôt du club : `feat/*`, `fix/*`, `docs/*`.
- Messages de commit : `type(scope): description en français (#numéro de PR)`, par ex. `fix(notes-de-frais): …`. Types : `feat`, `fix`, `chore`, `docs`.
- PR rédigée en français ; captures avant/après pour tout changement visuel. Sa description contient le lien du ticket ClickUp (`https://app.clickup.com/t/…`), vérifié par le check « Ticket ClickUp ».
- Merge dans `main` → déploiement automatique sur le staging (clubalpinlyon.top).
- Prod Lyon : PR « Push to prod » de `main` vers `production`, approuvée par une autre personne, puis fusionnée en fast-forward en ligne de commande par un admin (le bouton de fusion squashe, ce qui désaligne `production` de `main`). Le push sur `production` déclenche le déploiement (GitHub Actions). Les autres clubs se déploient à la main (`workflow_dispatch`). Hotfix : branche `hotfix-prod-*` depuis `production`.
- **Ne jamais pousser sur `production` ni déclencher un déploiement sans demande explicite.**
- Détails : [docs/contribution.md](docs/contribution.md), [docs/deploiement.md](docs/deploiement.md).

## ClickUp

Les tickets sont dans ClickUp (workspace `42653954`), surtout dans les listes « Evolution - User Stories » et « Board Bugs » ; l'ancienne liste « Backlog dev » (`222711017`) est en cours d'abandon. Un ticket n'est développé qu'une fois ses specs validées : statut « prêt à dev » (« spec prête » pour un bug). Pendant le dev il passe en « developpement » (« fix en cours »), puis en « code review » avec le lien de la PR en commentaire.

## Revue de code

Voir [docs/revue-de-code.md](docs/revue-de-code.md). CodeRabbit relit chaque PR vers `main`, hors brouillons ; ces consignes lui servent de critères de revue. Il approuve une PR quand sa revue du dernier commit est terminée, ses remarques traitées et le risque faible. Sur les migrations, les droits et la sécurité, l'API, le legacy, HelloAsso, la synchro FFCAM et les garde-fous eux-mêmes (`.coderabbit.yaml`, ce fichier, `.github/`), il n'approuve pas : une personne doit relire.

Points à vérifier en revue, en plus des bugs :

- **Droits** : toute nouvelle page, action ou route d'API contrôle les droits (`$this->userRights->allowed()`, voters), y compris pour un utilisateur connecté sans rôle.
- **Multi-club** : aucune valeur propre à Lyon en dur ; ce qui varie d'un club à l'autre passe par une variable d'environnement.
- **Legacy** : pas de nouveau code dans `legacy/` ; une modification legacy reste minimale.
- **Décisions passées** : une PR qui défait un comportement ou un choix récent (voir `docs/decisions/` et l'historique des lignes touchées) doit le dire et renvoyer à une discussion ou un ticket. Sinon, le signaler.
- **Données personnelles** : rien de personnel dans les logs, les messages d'erreur ni Sentry.
- **Tests** : une correction de bug ou une règle métier nouvelle vient avec un test PHPUnit.

## Pièges connus

- L'upload d'images ne fonctionne pas sous Docker en local.
- La version de PHP est épinglée à plusieurs endroits qui doivent changer ensemble (`composer.json`, `docker/Dockerfile`, `.github/actions/prepare-for-quality/action.yml`, README) **et** dans `CC_PHP_VERSION` sur Clever Cloud. Voir [docs/deploiement.md](docs/deploiement.md#changer-de-version-de-php).
- Un seul token Clever Cloud, nominatif et valable un an, sert aux déploiements de tous les clubs.
- PHPStan analyse aussi `legacy/` (hors `excludePaths` de `phpstan.dist.neon`) : une modification legacy peut faire échouer la CI.
- Les identifiants locaux de test sont dans [docs/installation.md](docs/installation.md#accès) ; ne pas les recopier ailleurs.
