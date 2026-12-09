#!/bin/bash

# Relance la revue CodeRabbit d'une PR restée sans revue parce que CodeRabbit avait
# atteint sa limite de revues gratuites : CodeRabbit ne la relance jamais tout seul.
# Lancé par .github/workflows/relance-coderabbit.yml. Voir docs/revue-de-code.md.
#
# Une PR est relancée quand :
#   - elle est ouverte, vise `main` et n'est pas en brouillon ;
#   - le dernier check « CodeRabbit » de son dernier commit est « Review rate limited » ;
#   - le délai annoncé par CodeRabbit (« Next included review available in … ») est écoulé ;
#   - le compte bot ne l'a pas déjà relancée depuis moins de DELAI_ENTRE_RELANCES minutes.
# Une seule PR est relancée par passage, la plus ancienne, car chaque relance consomme
# une revue.
#
# Variables d'environnement :
#   GH_TOKEN              token du compte bot (secret GITHUBBOT_FOR_CODERABBIT_TOKEN).
#                         En local, `gh` utilise votre propre connexion.
#   DEPOT                 dépôt traité (défaut : $GITHUB_REPOSITORY, sinon celui du club)
#   COMPTE_BOT            login du compte bot (défaut : club-alpin-lyon-bot)
#   DELAI_ENTRE_RELANCES  minutes minimum entre deux relances d'une même PR (défaut : 60)
#   SIMULATION            1 pour afficher la PR qui serait relancée, sans commenter
#
# Usage local : SIMULATION=1 .github/scripts/relance-coderabbit.sh

set -euo pipefail

DEPOT=${DEPOT:-${GITHUB_REPOSITORY:-Club-Alpin-Lyon-Villeurbanne/plateforme-club-alpin}}
COMPTE_BOT=${COMPTE_BOT:-club-alpin-lyon-bot}
DELAI_ENTRE_RELANCES=${DELAI_ENTRE_RELANCES:-60}
SIMULATION=${SIMULATION:-0}
COMMANDE='@coderabbitai review'

maintenant=$(date -u +%s)

# Écrit dans le journal et, sur GitHub Actions, dans le résumé de l'exécution.
resume() {
    echo "$1"
    if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
        echo "$1" >> "$GITHUB_STEP_SUMMARY"
    fi
}

# Date ISO 8601 de GitHub (2026-12-02T21:12:33Z) → secondes depuis 1970.
en_secondes() {
    jq -rn --arg d "$1" '$d | fromdateiso8601'
}

# Délai annoncé par CodeRabbit (« 41 minutes », « 1 hour and 5 minutes »…) → secondes.
# Une phrase sans durée chiffrée (« less than a minute ») vaut 0.
delai_en_secondes() {
    local total=0 nombre unite
    while read -r nombre unite; do
        case $unite in
            hour*) total=$((total + nombre * 3600)) ;;
            minute*) total=$((total + nombre * 60)) ;;
            second*) total=$((total + nombre)) ;;
        esac
    done < <(grep -oE '[0-9]+ +(hours?|minutes?|seconds?)' <<< "$1" || true)
    echo "$total"
}

# PR ouvertes vers main, hors brouillons, de la plus ancienne à la plus récente.
# La limite haute fait parcourir toutes les PR ouvertes (gh pagine lui-même).
prs=$(gh pr list --repo "$DEPOT" --state open --base main --limit 5000 \
    --json number,isDraft,headRefOid \
    | jq -r '[.[] | select(.isDraft | not)] | sort_by(.number) | .[] | "\(.number) \(.headRefOid)"')

while read -r numero sha <&3; do
    [ -n "$numero" ] || continue

    # Dernier check « CodeRabbit » du dernier commit de la PR.
    check=$(gh api "repos/$DEPOT/commits/$sha/check-runs?check_name=CodeRabbit&filter=all&per_page=100" \
        | jq -r '[.check_runs[] | select(.app.slug == "coderabbitai")] | sort_by(.id) | last // empty
                 | [.status, (.output.title // ""), (.completed_at // "")] | @tsv')
    statut= titre= fin=
    IFS=$'\t' read -r statut titre fin <<< "$check" || true
    if [ "$statut" != completed ] || [ "$titre" != "Review rate limited" ] || [ -z "$fin" ]; then
        continue
    fi

    commentaires=$(gh api --paginate "repos/$DEPOT/issues/$numero/comments?per_page=100")

    # Délai annoncé dans le dernier message de limite de CodeRabbit, compté depuis le check.
    phrase=$(jq -r '.[] | select(.user.login == "coderabbitai[bot]"
                                 and (.body | contains("rate limited by coderabbit.ai")))
                    | (.body | capture("Next included review available in (?<d>[^.*\n]+)").d // "")' \
        <<< "$commentaires" | tail -n 1)
    disponible=$(( $(en_secondes "$fin") + $(delai_en_secondes "$phrase") ))
    if [ "$maintenant" -lt "$disponible" ]; then
        echo "PR #$numero : limite atteinte, revue possible dans $(( (disponible - maintenant + 59) / 60 )) min."
        continue
    fi

    # Relance précédente du compte bot sur cette PR.
    derniere_relance=$(jq -r --arg bot "$COMPTE_BOT" --arg commande "$COMMANDE" \
        '.[] | select(.user.login == $bot and (.body | startswith($commande))) | .created_at' \
        <<< "$commentaires" | tail -n 1)
    if [ -n "$derniere_relance" ]; then
        ecart=$(( maintenant - $(en_secondes "$derniere_relance") ))
        if [ "$ecart" -lt $((DELAI_ENTRE_RELANCES * 60)) ]; then
            echo "PR #$numero : déjà relancée il y a $((ecart / 60)) min."
            continue
        fi
    fi

    if [ "$SIMULATION" = 1 ]; then
        resume "Simulation : la PR #$numero serait relancée."
    else
        gh pr comment "$numero" --repo "$DEPOT" --body "$COMMANDE" > /dev/null
        resume "PR #$numero relancée (« $COMMANDE »)."
    fi
    exit 0
done 3<<< "$prs"

resume "Aucune PR à relancer."
