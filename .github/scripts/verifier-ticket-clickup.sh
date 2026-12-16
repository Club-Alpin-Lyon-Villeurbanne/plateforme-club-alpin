#!/bin/bash

# Vérifie qu'une PR est rattachée à un ticket ClickUp validé.
# Lancé par .github/workflows/ticket-clickup.yml. Voir docs/revue-de-code.md.
#
# La PR passe si :
#   - sa description contient le lien d'un ticket ClickUp du club dont les specs ont
#     été validées : le ticket n'est plus à son premier statut (« a specker »…), ni
#     à un statut d'avant la validation, ni annulé (voir les statuts plus bas) ;
#   - ou une personne autre que l'auteur a ajouté le label `sans-ticket` : elle a relu
#     la PR et jugé qu'un ticket n'était pas nécessaire (mise à jour de dépendance,
#     correction d'une ligne…). Seules les personnes qui ont au moins le rôle
#     « Triage » sur le dépôt peuvent poser un label ;
#   - ou elle est ouverte par Dependabot (mise à jour de dépendance).
#
# Variables d'environnement :
#   PR_NUMBER          numéro de la PR (obligatoire)
#   DEPOT              dépôt (défaut : $GITHUB_REPOSITORY, sinon celui du club)
#   GH_TOKEN           token GitHub en lecture. En local, `gh` utilise votre connexion.
#   CLICKUP_API_TOKEN  token de l'API ClickUp (secret du même nom)
#
# Usage local (le token est demandé sans s'afficher) :
#   ( read -rs CLICKUP_API_TOKEN && export CLICKUP_API_TOKEN && PR_NUMBER=1858 .github/scripts/verifier-ticket-clickup.sh )

set -euo pipefail

DEPOT=${DEPOT:-${GITHUB_REPOSITORY:-Club-Alpin-Lyon-Villeurbanne/plateforme-club-alpin}}
PR_NUMBER=${PR_NUMBER:?PR_NUMBER est obligatoire}
ESPACE_CLICKUP=42653954
LABEL_SANS_TICKET=sans-ticket

# Statuts refusés dans les listes du club (« Evolution - User Stories », « Board Bugs »,
# ancien « Backlog dev »), comparés en minuscules et sans emoji : ceux d'avant la
# validation des specs, et ceux d'un ticket abandonné. Le premier statut d'une liste
# (type « open ») est refusé même s'il n'est pas listé. À compléter si une liste
# ajoute un statut d'avant la validation.
STATUTS_AVANT_VALIDATION='["a specker", "a prioriser", "a venir"]'
STATUTS_ANNULES='["annulé", "canceled"]'

# Écrit dans le journal et, sur GitHub Actions, dans le résumé de l'exécution.
resume() {
    echo "$1"
    if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
        echo "$1" >> "$GITHUB_STEP_SUMMARY"
    fi
}

reussite() {
    resume "✅ $1"
    exit 0
}

echec() {
    resume "❌ $1"
    resume ""
    resume "Ajoutez à la description de la PR le lien d'un ticket ClickUp validé (https://app.clickup.com/t/…). Sans ticket, une personne de l'équipe peut ajouter le label « $LABEL_SANS_TICKET » après avoir relu la PR."
    exit 1
}

pr=$(gh api "repos/$DEPOT/pulls/$PR_NUMBER")
auteur=$(jq -r '.user.login' <<< "$pr")

# 0. Mises à jour de dépendances ouvertes par Dependabot : pas de ticket. Un compte
#    de personne ne peut pas porter ce nom, réservé aux applications GitHub.
if [ "$auteur" = "dependabot[bot]" ]; then
    reussite "PR de Dependabot : pas de ticket nécessaire."
fi

# 1. Label « sans-ticket », posé par quelqu'un d'autre que l'auteur.
if jq -e --arg label "$LABEL_SANS_TICKET" '.labels | any(.name == $label)' <<< "$pr" > /dev/null; then
    # Seul le dernier ajout du label compte : s'il vient d'un bot ou de l'auteur, un
    # ajout plus ancien par une autre personne ne suffit pas.
    dernier_ajout=$(gh api --paginate "repos/$DEPOT/issues/$PR_NUMBER/events?per_page=100" \
        | jq -r --arg label "$LABEL_SANS_TICKET" \
            '.[] | select(.event == "labeled" and .label.name == $label) | "\(.actor.type // "") \(.actor.login // "")"' \
        | tail -n 1)
    read -r type_poseur poseur <<< "$dernier_ajout"
    if [ "$type_poseur" = User ] && [ -n "$poseur" ] && [ "$poseur" != "$auteur" ]; then
        reussite "Pas de ticket : le label « $LABEL_SANS_TICKET » a été ajouté par $poseur."
    fi
    echo "Le label « $LABEL_SANS_TICKET » n'a pas été ajouté par une personne autre que l'auteur : il ne compte pas."
fi

# 2. Tickets cités dans la description : https://app.clickup.com/t/<id> ou
#    https://app.clickup.com/t/<espace>/<id>. L'identifiant ne garde que [a-z0-9].
tickets=$(jq -r '.body // ""' <<< "$pr" \
    | grep -oiE 'app\.clickup\.com/t/([0-9]+/)?[a-z0-9]+' \
    | sed -E 's#.*/##' | tr 'A-Z' 'a-z' | sort -u || true)

if [ -z "$tickets" ]; then
    echec "La description de la PR ne contient aucun lien vers un ticket ClickUp."
fi
if [ -z "${CLICKUP_API_TOKEN:-}" ]; then
    echec "Le secret CLICKUP_API_TOKEN n'est pas configuré : impossible de vérifier le ticket."
fi

raisons=""
while read -r ticket <&3; do
    reponse=$(curl -sS --max-time 20 -w '\n%{http_code}' \
        -H "Authorization: $CLICKUP_API_TOKEN" \
        "https://api.clickup.com/api/v2/task/$ticket") || {
        raisons="$raisons
- $ticket : l'API ClickUp ne répond pas."
        continue
    }
    code=${reponse##*$'\n'}
    if [ "$code" != 200 ]; then
        raisons="$raisons
- $ticket : ticket introuvable (HTTP $code)."
        continue
    fi

    # Une ligne : verdict, statut, liste, nom du ticket.
    verdict=$(jq -r --arg espace "$ESPACE_CLICKUP" \
        --argjson avant "$STATUTS_AVANT_VALIDATION" --argjson annules "$STATUTS_ANNULES" '
        # Minuscules, y compris pour les lettres accentuées (« ANNULÉ » → « annulé ») :
        # ascii_downcase ne traite que A-Z. Couvre A-Z, À-Þ (hors ×) et Œ.
        def minuscules: explode
            | map(if (. >= 65 and . <= 90) or (. >= 192 and . <= 222 and . != 215) then . + 32
                  elif . == 338 then 339 else . end)
            | implode;
        (.status.status // "" | minuscules | gsub("[^\\p{L} ]"; "") | gsub("^ +| +$"; "")) as $statut
        | (if ((.team_id // $espace) | tostring) != $espace then "autre-espace"
           elif ($annules | index($statut)) != null then "annule"
           elif .status.type == "open" or ($avant | index($statut)) != null then "avant-validation"
           else "valide" end) as $verdict
        | [$verdict, (.status.status // ""), (.list.name // ""), (.name // "")] | @tsv' \
        <<< "${reponse%$'\n'*}")
    IFS=$'\t' read -r etat statut liste nom <<< "$verdict"

    case $etat in
        valide)
            reussite "Ticket $ticket « $nom » (liste « $liste ») au statut « $statut »." ;;
        autre-espace)
            raisons="$raisons
- $ticket : ce ticket n'appartient pas à l'espace ClickUp du club." ;;
        annule)
            raisons="$raisons
- $ticket « $nom » : ticket annulé." ;;
        *)
            raisons="$raisons
- $ticket « $nom » : statut « $statut », les specs ne sont pas encore validées." ;;
    esac
done 3<<< "$tickets"

echec "Aucun ticket ClickUp validé dans la description :$raisons"
