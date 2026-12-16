# Déploiement

## Environnements

### Staging

- **URL** : [www.clubalpinlyon.top](https://www.clubalpinlyon.top)
- Déploiement automatique à chaque push sur `main`
- Hébergé sur [Clever Cloud](https://www.clever-cloud.com/)

### Production

- **URL** : [www.clubalpinlyon.fr](https://www.clubalpinlyon.fr)
- Déploiement automatique via GitHub Actions à chaque push sur `production`
- Hébergé sur [Clever Cloud](https://www.clever-cloud.com/)

### Infrastructure technique

- Base de données MySQL 8.0 (hébergée et managée par Clever Cloud)
- Variables d'environnement gérées dans la console Clever Cloud
- filesystem fourni par Clever Cloud

## Workflows GitHub Actions

### Qualité de code

- **code-quality.yaml** : Lint et analyse statique sur chaque PR
- **relance-coderabbit.yml** : toutes les 30 min, relance la revue CodeRabbit d'une PR bloquée par la limite de revues (voir [Revue de code automatique](revue-de-code.md))
- **ticket-clickup.yml** : vérifie sur chaque PR vers `main` qu'elle est rattachée à un ticket ClickUp validé (voir [Revue de code automatique](revue-de-code.md#ticket-clickup))

### Déploiement

| Workflow | Déclencheur | Cible |
|----------|-------------|-------|
| Production Lyon | Push sur `production` | clubalpinlyon.fr |
| Autres clubs | Manuel (workflow_dispatch) | Chambéry, etc. |

#### Branches et déploiements

| Branche | Staging (Clever Cloud) | Prod Lyon (GitHub Actions) | Prod autres (GitHub Actions) |
|---------|------------------------|----------------------------|------------------------------|
| `main` | ✅ Auto | ❌ | ❌ |
| `production` | ❌ | ✅ Auto | ✅ Manuel |
| `hotfix-prod-*` | ❌ | ✅ Manuel | ✅ Manuel |

## Procédure de déploiement en production

La branche `production` est protégée par le ruleset `production-protection` : PR obligatoire avec une approbation, CI verte (PHPUnit, PHP CS Fixer, PHPStan, GitGuardian), historique linéaire, pas de force push. Sa règle « Restrict updates » réserve toute mise à jour de la branche, bouton de fusion compris, à la liste de contournement : les admins du dépôt et de l'organisation. Eux peuvent encore cliquer sur « Squash and merge » : l'avertissement ci-dessous les concerne.

Dans les commandes ci-dessous, `origin` désigne le dépôt du club. Dans un clone fait depuis un fork (voir le [guide de contribution](contribution.md)), remplacer `origin` par `upstream`.

1. Valider sur staging : le pied de page de clubalpinlyon.top (« Version du site ») affiche le dernier commit de `main`, et Sentry staging ne montre pas d'erreur nouvelle.
2. Ouvrir une PR « Push to prod » : `main` vers `production`, avec le contenu livré et les vérifications à faire après le déploiement.
3. La faire approuver par un autre mainteneur (l'auteur ne peut pas approuver sa propre PR).
4. Un admin la fusionne **en fast-forward, depuis son terminal**, sur le SHA approuvé. Avant, il vérifie dans la PR que l'approbation et la CI portent bien sur ce commit, et que ce commit contient la correction de toute hotfix active (sa PR vers `main` a été fusionnée avant lui, voir [Hotfix urgent](#hotfix-urgent)). Si `main` a avancé après l'approbation, GitHub l'a annulée (option « Dismiss stale pull request approvals when new commits are pushed », activée dans le ruleset) : la faire renouveler. Pousser l'ancien SHA approuvé reste possible, car c'est toujours un fast-forward, mais la PR n'est alors pas marquée comme fusionnée : elle reste ouverte avec les commits suivants.

   ```bash
   git fetch origin
   git push origin <sha approuvé>:refs/heads/production
   ```

   Sans `--force`, Git refuse ce push s'il ne s'agit pas d'un fast-forward. Viser un SHA précis plutôt que `main` garantit de livrer exactement ce qui a été relu. GitHub marque la PR comme fusionnée quand son dernier commit arrive sur `production`, et le push déclenche le déploiement de Lyon.
5. Déclencher à la main les workflows des autres clubs.

> ⚠️ **Ne pas fusionner une PR « Push to prod » avec le bouton de GitHub.** Le dépôt n'autorise que le squash dans l'interface : le bouton crée sur `production` un commit qui n'existe pas dans `main`. `production` n'est alors plus un ancêtre de `main`, le fast-forward suivant échoue et les PR « Push to prod » suivantes réaffichent tout ce qui a déjà été livré. « Rebase and merge » ne conviendrait pas davantage : GitHub recrée les commits avec de nouveaux SHA.

### Réaligner `production` après un squash

Les commandes de cette section sont écrites pour bash : sous Windows, les lancer dans Git Bash, pas dans PowerShell.

Pour savoir si `production` est toujours un ancêtre de `main` :

```bash
git fetch origin
git merge-base --is-ancestor origin/production origin/main && echo aligné || echo divergé
```

Si elle a divergé, un admin la fait pointer sur le commit de `main` qui a le même contenu, c'est-à-dire le dernier commit de la PR squashée (`gh pr view <numéro> --json headRefOid` ; GitHub garde le SHA qu'avait la PR au moment de la fusion, même si `main` a avancé depuis) :

```bash
PROD=$(git rev-parse origin/production)
CIBLE=<sha du dernier commit de la PR squashée>
git diff --stat "$PROD" "$CIBLE"   # doit être vide
```

Si le diff n'est pas vide, ne pas forcer : s'arrêter et en parler entre mainteneurs. C'est le cas, par exemple, si une hotfix a été fusionnée dans `production`.

Avant le push, vérifier aussi si une hotfix est active (voir [Hotfix urgent](#hotfix-urgent)) : elle devra être redéployée après le réalignement.

Pousser ensuite, dans le même terminal. La commande ne pousse rien si le diff n'est pas vide ou si l'un des deux SHA est introuvable :

```bash
git diff --quiet "$PROD" "$CIBLE" && git push --force-with-lease=production:"$PROD" origin "$CIBLE":refs/heads/production
```

Le diff et le `--force-with-lease` portent sur le même SHA de `production` : si quelqu'un la modifie entre-temps, le push est refusé. Le push relance le déploiement de Lyon sans changer le code, sauf si une hotfix est active : il la retire. Attendre alors la fin de ce déploiement, puis redéployer la hotfix depuis sa branche et vérifier son commit dans le pied de page.

Attendre aussi la fin du déploiement de réalignement avant de pousser la « Push to prod » suivante : un nouveau push sur `production` annule le déploiement en cours (`cancel-in-progress`).

Ceux qui ont une branche `production` locale la recalent ensuite :

```bash
git fetch origin
git branch -f production origin/production
```

`git branch -f` ne touche pas au répertoire de travail et refuse d'agir sur la branche courante : si `production` est extraite, passer d'abord sur une autre branche.

### Hotfix urgent

Une hotfix est **active** tant qu'elle tourne en production sans être arrivée sur `production` par une « Push to prod ». Le pied de page du site du club (« Version du site ») affiche alors un commit qui n'est pas celui de `production`. Cet écart ne suffit pas à conclure : il apparaît aussi quand le dernier déploiement de `production` a échoué, a été annulé ou n'a pas encore été lancé. Pour trancher, vérifier si le commit affiché fait partie de l'historique de `production` :

```bash
git fetch origin
git merge-base --is-ancestor <sha du pied de page> origin/production && echo "pas de hotfix" || echo "hotfix active"
```

Tout déploiement qui ne contient pas la correction d'une hotfix active la retire : une autre hotfix, une « Push to prod » ou un réalignement. Un déploiement de hotfix et un déploiement de `production` ne s'annulent pas l'un l'autre : le dernier à finir l'emporte. Avant une « Push to prod » ou un réalignement, prévenir les autres mainteneurs pour qu'aucune hotfix ne parte avant la fin du déploiement, puis contrôler le commit du pied de page.

1. Créer une branche `hotfix-prod-*` depuis `production`, corriger et tester. Si une hotfix est déjà active, partir de sa branche plutôt que de `production`, et tester les deux corrections ensemble.
2. Déployer depuis cette branche en déclenchant à la main le workflow du club concerné. Le déploiement ne tourne que sur `production` et `hotfix-prod-*` : lancé depuis une autre branche, il est sauté (« skipped ») sans erreur et rien n'est déployé. Vérifier que le run a réussi et que le pied de page affiche le commit de la hotfix.
3. Fusionner la correction dans `main` par une PR normale (le squash convient), sans attendre : une « Push to prod » faite avant la retirerait de la production.
4. Ne jamais fusionner la branche de hotfix dans `production` : la correction y arrive avec la « Push to prod » suivante, en fast-forward. Une fusion par le bouton créerait sur `production` un commit absent de `main`, et `production` divergerait comme après un squash.

## Changer de version de PHP

La version mineure de PHP (8.5 aujourd'hui) est fixée à la fois dans le dépôt et sur Clever Cloud. Les deux doivent changer ensemble : un build Clever dont la version de PHP ne correspond pas à `composer.json` échoue au `composer install`, et l'application reste sur son instance précédente.

Dans le dépôt, en une seule PR :

- `composer.json` : `require.php`, puis `composer update --lock`. `composer why-not php 8.6.0` liste les dépendances qui bloquent la nouvelle version.
- `docker/Dockerfile` : `PHP_VERSION`, et les versions des extensions si elles ne compilent pas.
- `.github/actions/prepare-for-quality/action.yml` : `php-version`.
- `README.md` : le badge et la ligne « Backend ».

Sur Clever Cloud, c'est la variable `CC_PHP_VERSION` de chaque application (prod de chaque club et staging). Lyon et le staging la lisent dans un configuration provider partagé, Clermont dans le sien, et Chambéry la porte directement sur l'application. Il faut la modifier là où elle est définie, sinon on crée un doublon. Elle ne prend effet qu'au build suivant. La changer au moment du déploiement qui apporte la nouvelle version : à la fusion dans `main` pour le staging, à la mise en production de chaque club pour la prod. Le log de build n'affiche que la version mineure. La version exacte se lit avec `clever ssh --alias <app> --instance any --command 'php -v'`.

En local, `make docker-start` reconstruit l'image quand le Dockerfile change.

## Token Clever Cloud

> **Note importante** : Un seul token Clever Cloud est partagé entre tous les clubs utilisant cette plateforme.

Le déploiement en production via GitHub Actions nécessite un token d'authentification Clever Cloud avec les contraintes suivantes :

- **Expiration** : Le token expire après 1 an et doit être renouvelé
- **Type de compte** : Token nominatif lié à un compte personnel
- **Impact** : Une expiration ou révocation du token empêche tous les déploiements automatiques pour tous les clubs

### Renouvellement du token

1. Se connecter à [Clever Cloud Console](https://console.clever-cloud.com/)
2. Aller dans Profile > Tokens
3. Créer un nouveau token
4. Mettre à jour les secrets `CLEVER_TOKEN` et `CLEVER_SECRET` dans GitHub

## Commandes utiles

```bash
# Formatage PHP
make php-cs-check  # Vérifier
make php-cs-fix    # Corriger

# Analyse statique
make phpstan

# Tests
make tests
```

## Test local avec `act`

```bash
# Installation
brew install act  # macOS
curl https://raw.githubusercontent.com/nektos/act/master/install.sh | sudo bash  # Linux

# Utilisation
act pull_request  # Simuler une PR
```
