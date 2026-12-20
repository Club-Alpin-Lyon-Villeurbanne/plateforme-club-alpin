# Revue de code automatique (CodeRabbit)

Une PR vers `main` peut être fusionnée sans relecture humaine si elle passe ces garde-fous :

- la CI est verte ;
- [CodeRabbit](https://www.coderabbit.ai/) l'a relue et [approuvée](#approbation-automatique) : sa revue du dernier commit est terminée, ses remarques sont traitées et le risque qu'il évalue est faible ;
- elle ne touche aucune partie sensible : sinon, une personne doit approuver ;
- elle est rattachée à un ticket ClickUp validé, ou une personne de l'équipe a jugé qu'un ticket n'était pas nécessaire.

La mise en production, elle, passe toujours par la PR « Push to prod », approuvée par une autre personne ([Déploiement](deploiement.md)).

Cette page décrit chaque pièce : CodeRabbit et son approbation, qui peut fusionner, les consignes de revue, le check du ticket, la limite de revues et sa relance automatique, le compte technique qui la fait.

## CodeRabbit sur le dépôt

- **Installation** : application GitHub installée sur l'organisation, avec le plan gratuit pour les projets open source.
- **Réglages** : le fichier [`.coderabbit.yaml`](../.coderabbit.yaml) porte l'approbation automatique. Le reste (langue, profil de revue « Chill », fichiers exclus…) se règle dans l'interface web ([app.coderabbit.ai](https://app.coderabbit.ai)) : le fichier en hérite grâce à `inheritance: true`.
- **PR relues** : celles qui visent `main`, hors brouillons. Les PR vers `production` ne sont pas relues (revues désactivées pour cette branche).
- **Consignes** : CodeRabbit lit [`CLAUDE.md`](../CLAUDE.md) et s'en sert comme critères de revue. La section « Revue de code » y liste les points à vérifier : droits, multi-club, legacy, décisions passées, données personnelles, tests.

Il publie sur chaque PR un check « CodeRabbit », qui n'est pas obligatoire pour fusionner :

| Titre du check | Conclusion | Signification |
|---|---|---|
| Finished | succès | revue faite |
| Review rate limited | neutre | revue **pas faite** : limite de revues atteinte |
| Review skipped: … | ignoré | revue sautée (branche non relue, fichiers exclus…) |

Un check neutre ne bloque pas une fusion. C'est l'approbation de CodeRabbit, et non son check, qui fait barrière : une PR que la limite a empêché de relire n'est pas approuvée par CodeRabbit, et ne peut être fusionnée que si une personne l'approuve. La [relance automatique](#relance-automatique) redemande la revue de ces PR.

## Approbation automatique

`main` exige une approbation. CodeRabbit la donne quand :

- sa revue du dernier commit est terminée ;
- ses fils de discussion sont résolus ;
- le risque de fusion qu'il évalue pour la PR est au plus « faible » ;
- aucun fichier sensible n'est touché (liste ci-dessous).

**Ce que vaut son approbation.** Un fil se résout de deux façons : CodeRabbit le résout lui-même quand un nouveau commit corrige le problème, ou l'auteur le résout à la main. Son approbation veut donc dire « CodeRabbit a relu, et l'auteur estime avoir traité ses remarques », pas « une personne a vérifié ».

Son approbation saute à chaque nouveau push, comme celle d'une personne : il doit relire le nouveau commit avant de réapprouver.

**Limite de risque.** Les droits se vérifient dans chaque contrôleur : on ne peut pas lister tous les fichiers sensibles. CodeRabbit évalue sur chaque PR un risque de fusion (« Merge Risk ») et n'approuve pas au-dessus de « faible » (`max_merge_risk`). Des consignes (`merge_risk_instructions`) lui font noter au moins « moderate » toute PR qui touche aux droits, à la connexion, aux données personnelles exposées, à l'envoi de fichiers, aux paiements ou au SQL écrit à la main. Sans évaluation du dernier commit, par exemple quand la limite de revues a sauté la revue ou que tous les fichiers sont exclus (`composer.lock` seul), il n'approuve pas non plus.

Il n'y a pas de limite sur le risque de sécurité (`max_security_risk`). CodeRabbit ne l'évalue que sur les PR qui changent l'architecture de sécurité : avec cette limite, il n'approuverait aucune autre PR ([documentation](https://docs.coderabbit.ai/pr-reviews/approval-risk-limits#set-a-security-risk-limit)).

**Fichiers sensibles.** Sur ces fichiers, CodeRabbit relit mais n'approuve jamais : une autre personne doit approuver. Un seul fichier concerné suffit. La liste est dans [`.coderabbit.yaml`](../.coderabbit.yaml) :

- migrations de base de données (`migrations/`) ;
- droits et sécurité : `src/Security/`, `UserRights.php`, attribution des droits (`UserRight*`, `Usertype*`, `UserAttr*`), connexion (`LoginController`), administration (`AdminController`), configuration de sécurité et des jetons JWT ;
- données exposées par l'API : `config/packages/api_platform.yaml`, `src/Serializer/` ;
- tout le code legacy (`legacy/`), où les droits sont vérifiés page par page ;
- paiements HelloAsso, et leur enregistrement dans Loxya ;
- synchronisation des adhérents avec la FFCAM, dont la fusion des doublons ;
- les garde-fous eux-mêmes : `.coderabbit.yaml`, `CLAUDE.md`, `.github/` (CI, check du ticket, relance).

Limites à connaître :

- **`@coderabbitai approve` et `@coderabbitai resolve`** résolvent les fils de CodeRabbit et approuvent la PR. L'auteur ne peut pas les lancer sur sa propre PR (`allow_author_approval: false`), mais n'importe quel autre compte le peut, y compris le compte bot ou un autre compte extérieur à l'organisation, tant que `chat.allow_non_org_members` est activé (c'est le défaut). L'approbation qui en résulte est celle de CodeRabbit, quel que soit le compte qui a lancé la commande : elle compte pour la règle « 1 approbation » de `main`. Comme l'auteur qui résout les fils à la main, ils respectent la limite de risque et les fichiers sensibles, demandent une revue terminée du dernier commit, et ne dispensent pas des checks obligatoires de GitHub. Une seule différence : ils approuvent même si un pré-merge check de CodeRabbit en mode « error » échoue, alors que résoudre les fils à la main ne le permet pas. En mode « warning », le réglage par défaut, ces checks ne bloquent l'approbation dans aucun des deux cas. Les pré-merge checks de CodeRabbit ne sont donc jamais une garantie : une règle qui doit bloquer la fusion passe par un check obligatoire de GitHub, comme « Ticket ClickUp ».
- **Les admins du dépôt contournent les règles de `main`**, comme avant : ils peuvent fusionner sans aucune approbation, même sur les fichiers sensibles (voir [Qui peut fusionner dans `main`](#qui-peut-fusionner-dans-main)).
- **Une PR ouverte depuis une branche du dépôt du club** par une personne en écriture, et non depuis un fork, serait relue avec le `.coderabbit.yaml` de sa propre branche si la source de configuration de CodeRabbit restait sur « Auto », son réglage par défaut : elle pourrait retirer ses propres exclusions. Le réglage « Default branch » (voir [Activation](#activation)) ferme cette porte. La ligne « Source mode » de la « Run configuration », en bas des commentaires de CodeRabbit, indique le réglage utilisé.
- **Une PR que la limite a empêché de relire n'est pas approuvée.** Elle attend la relance automatique décrite plus bas.

### Activation

L'approbation automatique s'active avec `enabled: true` dans [`.coderabbit.yaml`](../.coderabbit.yaml). Elle suppose :

1. **L'accord de l'équipe** : elle change qui peut fusionner (voir [Qui peut fusionner dans `main`](#qui-peut-fusionner-dans-main)).
2. **Des droits d'écriture réservés** aux personnes qui connaissent le fonctionnement de l'équipe (Settings → Collaborators and teams).
3. **CodeRabbit lit sa configuration sur `main`** : dans les réglages du dépôt sur [app.coderabbit.ai](https://app.coderabbit.ai), « Configuration source » passe à « Default branch », et « Allow configuration changes from trusted PRs » est décoché. Une PR ne peut alors plus changer les règles qui s'appliquent à elle. Seul un admin de l'organisation sur CodeRabbit peut le faire ([documentation](https://docs.coderabbit.ai/configuration/branch)).

Juste après l'activation, vérifier sur des PR de test :

4. **Le fonctionnement réel** : CodeRabbit approuve une PR simple, et son approbation débloque la fusion ; il n'approuve pas une PR qui touche un fichier sensible. Son résumé (« Recent review info » → « Automatic approval policy ») indique les limites appliquées et, s'il n'approuve pas, pourquoi.

## Qui peut fusionner dans `main`

Les règles viennent du ruleset `main-protection` (Settings → Rules → Rulesets). Le rôle de chacun se lit dans Settings → Collaborators and teams.

| Rôle sur le dépôt | Peut fusionner une PR vers `main` |
|---|---|
| Admin du dépôt, ou propriétaire de l'organisation | **Oui, seul.** Il contourne toutes les règles de `main` : fusion sans approbation (humaine ou de CodeRabbit), avec des checks rouges ou en cours, et même push direct sans PR |
| Écriture (« Write » ou « Maintain ») | Oui, une fois la PR approuvée et les checks obligatoires verts |
| Triage | Non. Peut poser des labels, dont `sans-ticket` |
| Lecture | Non |

- **L'approbation doit venir d'un autre compte que l'auteur** : GitHub interdit d'approuver sa propre PR. Elle compte si elle vient d'une personne qui a au moins le droit d'écriture, ou de CodeRabbit.
- **Une fois la PR approuvée et les checks verts**, n'importe quelle personne en écriture peut cliquer sur « Merge », l'auteur compris.
- **Avec l'approbation automatique**, une personne en écriture peut donc fusionner sa propre PR sans relecture humaine dès que CodeRabbit l'a approuvée, sauf fichier sensible ou risque au-dessus de « faible ». C'est pour ça que le droit d'écriture doit être réservé aux personnes qui connaissent le fonctionnement de l'équipe.
- **Les admins ne sont arrêtés par rien** : ni les fichiers sensibles, ni les checks. Leur nombre doit rester petit.

## Ticket ClickUp

Le workflow [`ticket-clickup.yml`](../.github/workflows/ticket-clickup.yml) publie sur chaque PR vers `main` un check « Ticket ClickUp ». Il lance le script [`verifier-ticket-clickup.sh`](../.github/scripts/verifier-ticket-clickup.sh). Le check passe si l'une de ces conditions est remplie :

- **La description contient le lien d'un ticket ClickUp validé**, sous la forme `https://app.clickup.com/t/…`. Est validé un ticket de l'espace du club dont les specs ont été validées : il n'est plus à son premier statut (« a specker », « a prioriser »), ni à « a venir », ni annulé. « prêt à dev », « spec prête », « developpement », « code review » et les statuts suivants passent.
- **Une personne de l'équipe a ajouté le label `sans-ticket`** après avoir relu la PR : correction d'une ligne, mise à jour de dépendance faite à la main… Le label ne compte que s'il a été posé par quelqu'un d'autre que l'auteur. Poser un label demande au moins le rôle « Triage » sur le dépôt.
- **La PR est ouverte par Dependabot** (`dependabot[bot]`) : une mise à jour de dépendance n'a pas besoin de ticket.

Il se relance quand la PR est ouverte, poussée, sa description modifiée ou un label ajouté ou retiré. Si un ticket change de statut après coup, modifier la description de la PR (même sans rien changer d'utile) relance la vérification. En cas d'échec, le résumé de l'exécution dit pourquoi.

**Le token ClickUp.** Le script interroge l'API ClickUp avec le secret `CLICKUP_API_TOKEN`, le token du compte ClickUp technique `github-bot@clubalpinlyon.fr` (voir [plus bas](#son-compte-clickup)). Sans ce secret, le check échoue avec un message explicite.

**Sécurité.** Le workflow utilise `pull_request_target`, le seul déclencheur qui donne accès au secret pour une PR venant d'un fork. En contrepartie, il ne doit jamais récupérer ni exécuter le code de la PR : il prend le script sur `main` et lit la PR par l'API GitHub. Toute modification de ce workflow doit garder cette règle, et passe par une relecture humaine (`.github/` fait partie des fichiers sensibles).

**Politique d'Actions.** GitHub bloque `pull_request_target` par défaut sur les dépôts publics : le check échoue alors au démarrage (« Startup failure »), avant même de lancer le script. Une politique du dépôt l'autorise pour ce seul workflow (Settings → Actions → Policies, « Ticket ClickUp : autoriser pull_request_target », limitée à `.github/workflows/ticket-clickup.yml`). Renommer ou déplacer le workflow demande de mettre à jour cette politique. Détails : [documentation GitHub](https://docs.github.com/en/actions/reference/security/securely-using-pull_request_target#default-policy-for-pull_request_target).

**Tester en local**, avec `gh` connecté et `jq` installé, dans un terminal. Le token est demandé sans s'afficher, et il ne reste ni dans l'historique ni dans le terminal :

```bash
( read -rs CLICKUP_API_TOKEN && export CLICKUP_API_TOKEN && PR_NUMBER=1858 .github/scripts/verifier-ticket-clickup.sh )
```

**Nouveaux statuts.** Si une liste ClickUp ajoute un statut d'avant la validation des specs, il faut l'ajouter à `STATUTS_AVANT_VALIDATION`, en tête du script.

## La limite de revues

- Chaque push sur une PR compte pour une revue, et chaque commande `@coderabbitai review` aussi.
- La limite est glissante : une revue redevient disponible quand une ancienne sort de la fenêtre. Elle s'applique par développeur et par dépôt.
- Quand la limite est atteinte, le commentaire de CodeRabbit sur la PR affiche « Review limit reached » et le délai avant la prochaine revue (« Next included review available in 41 minutes »).
- **CodeRabbit ne relance jamais la revue tout seul.** Sans nouvelle commande, la PR reste sans revue.
- Pour savoir quand une revue sera possible, commenter `@coderabbitai rate limit`.

Pour en consommer moins :

- regrouper ses commits avant de pousser ;
- ouvrir la PR en brouillon tant qu'elle n'est pas prête, car CodeRabbit ne relit pas les brouillons par défaut.

Détails : [documentation CodeRabbit sur les limites](https://docs.coderabbit.ai/management/rate-limits).

## Relance automatique

Le workflow [`relance-coderabbit.yml`](../.github/workflows/relance-coderabbit.yml) tourne toutes les 30 minutes, à h07 et h37. Il lance le script [`relance-coderabbit.sh`](../.github/scripts/relance-coderabbit.sh), qui commente `@coderabbitai review` sur une PR quand :

1. elle est ouverte, vise `main` et n'est pas en brouillon ;
2. le dernier check « CodeRabbit » de son dernier commit est « Review rate limited » ;
3. le délai annoncé par CodeRabbit est écoulé ;
4. le compte bot ne l'a pas déjà relancée depuis moins d'une heure.

Une seule PR est relancée par passage, la plus ancienne, car chaque relance consomme une revue. Si la limite est encore atteinte, la PR reste bloquée et un passage suivant réessaiera, au plus une fois par heure.

Le commentaire est posté par le compte technique `club-alpin-lyon-bot` (voir plus bas) et pas par `github-actions` : **CodeRabbit ignore les commandes postées par des bots.**

### Lancer ou vérifier à la main

- **Sur GitHub** : onglet Actions → « Relance CodeRabbit » → « Run workflow ». La case « Simulation » affiche la PR qui serait relancée, sans commenter.
- **En local**, avec `gh` connecté et `jq` installé : `SIMULATION=1 .github/scripts/relance-coderabbit.sh`.
- **Résultat d'un passage** : le résumé de l'exécution dans l'onglet Actions indique la PR relancée, ou « Aucune PR à relancer ». Le journal détaille les PR en attente du délai ou déjà relancées.
- **En cas d'échec**, GitHub prévient une seule personne, pas toute l'équipe : celle qui a modifié en dernier la ligne `cron` du workflow, ou celle qui l'a réactivé s'il a été désactivé ([documentation GitHub](https://docs.github.com/en/actions/concepts/workflows-and-actions/notifications-for-workflow-runs)). Le mail ne part que si cette personne a gardé les notifications GitHub Actions par e-mail (Settings → Notifications, rubrique « Actions »). Sinon, un échec ne se voit que dans l'onglet Actions : vérifier ce réglage après chaque changement de destinataire.

## Le compte technique `club-alpin-lyon-bot`

Compte GitHub « machine », dédié aux automatisations du club. Les conditions de GitHub l'autorisent : une personne le crée et reste responsable de ce qu'il fait. La même adresse sert au compte ClickUp utilisé par le check du ticket ([plus bas](#son-compte-clickup)).

| Élément | Valeur |
|---|---|
| Login | [`club-alpin-lyon-bot`](https://github.com/club-alpin-lyon-bot) |
| Adresse e-mail | groupe Google `github-bot@clubalpinlyon.fr`, dont le groupe `informatique@clubalpinlyon.fr` est membre |
| Identifiants | coffre Vaultwarden du club, collection « gestionnaire » |
| Droits sur le dépôt | aucun : le dépôt est public, n'importe quel compte peut y commenter |
| Membre de l'organisation | non |

- **L'adresse est un groupe Google**, pour que plusieurs personnes reçoivent les mails de GitHub et de ClickUp : codes de vérification, invitations, réinitialisation du mot de passe, alertes de sécurité. Ces mails n'arrivent qu'aux membres d'`informatique@` ; ils se lisent aussi dans les conversations du groupe sur groups.google.com. Le groupe doit accepter les e-mails venant de l'extérieur du club, sinon ces mails sont refusés.
- **La double authentification** se fait avec une appli d'authentification. Sa clé se range dans le coffre avec le mot de passe, pour que d'autres admins puissent se connecter.
- **Ne jamais lui donner le droit d'écriture.** Son approbation compterait alors pour fusionner dans `main`, et son token permettrait de pousser du code.
- **CodeRabbit répond à ce compte** bien qu'il ne soit pas membre de l'organisation, tant que le réglage `chat.allow_non_org_members` reste activé (c'est le défaut). Si on le désactive un jour, il faudra ajouter le compte à l'organisation, sans droit sur le dépôt.
- **Ses notifications e-mail sont à couper** (Settings → Notifications du compte), sinon chaque PR qu'il commente envoie des mails à tout le groupe.

### Le token

| Élément | Valeur |
|---|---|
| Type | token « classic » |
| Droit | `public_repo` uniquement (suffit pour commenter) |
| Secret GitHub | `GITHUBBOT_FOR_CODERABBIT_TOKEN`, dans les secrets Actions du dépôt du club |
| Expiration | aucune (vérifié le 16 décembre 2026) : il n'a que `public_repo`, sur un compte sans droit sur le dépôt. GitHub révoque un token inutilisé pendant un an, ce qui n'arrive pas ici : la relance s'en sert toutes les 30 minutes |

Un token « fine-grained » ne convient pas : il ne permet pas d'écrire sur le dépôt public d'une organisation dont le compte n'est pas membre.

Si le workflow échoue avec une erreur d'authentification (`Bad credentials`, HTTP 401), le token a été révoqué. Pour le renouveler :

1. Se connecter à GitHub avec le compte bot (identifiants dans le coffre).
2. Settings → Developer settings → Personal access tokens → Tokens (classic) → ouvrir le token → « Regenerate token », en gardant le seul droit `public_repo` et sans date d'expiration.
3. Dans le dépôt du club : Settings → Secrets and variables → Actions → mettre à jour `GITHUBBOT_FOR_CODERABBIT_TOKEN`.
4. Lancer le workflow à la main en simulation pour vérifier.

### Son compte ClickUp

Le check du ticket lit ClickUp avec un compte dédié, pour deux raisons :

- un token ClickUp a tous les droits de son compte, dans tous ses espaces, et n'expire jamais ;
- toute personne qui a le droit d'écriture sur le dépôt peut lire les secrets GitHub (par exemple en poussant un workflow qui les affiche).

Le token d'un compte personnel exposerait donc tout ce que voit cette personne, et le check casserait le jour où elle quitte l'espace.

| Élément | Valeur |
|---|---|
| Compte | `github-bot@clubalpinlyon.fr`, nom « Bot GitHub Actions – CAF Lyon » |
| Identifiants | coffre Vaultwarden du club, collection « gestionnaire » |
| Rôle | **invité**, en lecture seule, sur les listes de tickets : « Evolution - User Stories », « Board Bugs », « Backlog dev » |
| Token | token personnel (avatar → Settings → Apps → API Token), rangé dans le secret `CLICKUP_API_TOKEN` du dépôt du club ; il n'expire pas |

- **Ne pas lui donner le rôle membre** : il verrait tous les espaces publics, pourrait modifier les tickets, et son token aussi.
- **Une nouvelle liste de tickets doit lui être partagée.** Sinon le check répond « ticket introuvable » pour les tickets de cette liste.
- **Si le check répond « ticket introuvable » sur un ticket qui existe**, le compte n'a pas accès à sa liste, ou le token a été révoqué.
- **Pour changer de token** : se connecter à ClickUp avec ce compte, Settings → Apps → API Token → « Regenerate ». L'ancien cesse aussitôt de fonctionner : mettre tout de suite à jour le secret `CLICKUP_API_TOKEN` (Settings → Secrets and variables → Actions du dépôt du club), puis tester en local comme décrit dans [Ticket ClickUp](#ticket-clickup).

## Réglages GitHub qui accompagnent ces fichiers

Ces réglages ne sont pas dans le dépôt. Un admin les fait dans les réglages du dépôt du club :

| Réglage | Où | Pourquoi |
|---|---|---|
| Droits d'écriture réservés aux personnes qui connaissent le fonctionnement de l'équipe | Settings → Collaborators and teams | Chaque personne en écriture peut fusionner seule une PR approuvée par CodeRabbit |
| Label `sans-ticket` | Issues → Labels | Utilisé par le check du ticket |
| Politique d'Actions « Ticket ClickUp : autoriser pull_request_target » | Settings → Actions → Policies | Sans elle, GitHub bloque le check du ticket au démarrage |
| Secret `CLICKUP_API_TOKEN` | Settings → Secrets and variables → Actions | Utilisé par le check du ticket ; token du [compte ClickUp technique](#son-compte-clickup) |
| Secret `GITHUBBOT_FOR_CODERABBIT_TOKEN` | idem | Utilisé par la relance |
| Checks obligatoires sur `main` : Playwright et « Ticket ClickUp », en plus de PHPUnit, PHPStan, PHP CS Fixer et GitGuardian | Settings → Rules → Rulesets → `main-protection` | Sans ça, ces checks ne bloquent pas une fusion |
| Une approbation exigée sur `main` | idem | CodeRabbit ou une personne la donne ; elle reste exigée pour que les fichiers sensibles demandent une personne |

## Questions ouvertes

- **Quota consommé par les relances** : la documentation de CodeRabbit ne dit pas si une revue relancée par le compte bot est décomptée sur le quota du bot ou sur celui de l'auteur de la PR.
- **Fréquence** : 30 minutes est un compromis entre le délai de revue et le nombre de commentaires du bot. Elle se règle dans le `cron` du workflow.
- **Défaire une décision récente** : aucun outil ne vérifie qu'une PR va à l'encontre d'un choix passé. Le meilleur moment pour le repérer reste la validation du ticket ; CodeRabbit le signale si `CLAUDE.md` ou `docs/decisions/` le documentent.
