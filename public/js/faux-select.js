$(function() {

    // Faux select (ex : page agenda)
    // La liste s'ouvre au survol de la souris, au focus clavier ou au toucher du choix courant.
    // Elle se ferme quand on choisit une option, qu'on retouche le choix courant, qu'on touche ailleurs,
    // qu'on presse Échap, que la souris quitte le sélecteur ou que le focus clavier en sort.
    //
    // Un sélecteur sans choix courant (a.up) n'est pas replié : toutes ses options restent visibles.
    var $selects = $('.faux-select').filter(function() {
        return $(this).children('a.up').length > 0;
    });

    // Distance au-delà de laquelle un contact est un défilement et non un toucher.
    var SEUIL_TOUCHER_PX = 10;

    function options($select) {
        return $select.children('a').not('.up');
    }

    function choixCourant($select) {
        return $select.children('a.up');
    }

    function estOuvert($select) {
        return $select.hasClass('faux-select-ouvert');
    }

    function ouvrir($select) {
        $selects.not($select).each(function() {
            fermer($(this));
        });
        if (estOuvert($select)) {
            return;
        }
        $select.addClass('faux-select-ouvert');
        choixCourant($select).attr('aria-expanded', 'true');
        options($select).stop(true, true).fadeIn({duration: 100, queue: false});
    }

    function fermer($select) {
        if (!estOuvert($select)) {
            return;
        }
        $select.removeClass('faux-select-ouvert');
        choixCourant($select).attr('aria-expanded', 'false');
        options($select).stop(true, true).fadeOut({duration: 100, queue: false});
    }

    // Fermeture par la souris ou le toucher : on retire aussi le focus, sinon le navigateur
    // le rendrait au retour sur l'onglet et la liste se rouvrirait.
    function fermerSansFocus($select) {
        fermer($select);
        if ($.contains($select[0], document.activeElement)) {
            document.activeElement.blur();
        }
    }

    function estSouris(event) {
        return event.originalEvent && event.originalEvent.pointerType === 'mouse';
    }

    // Le focus vient-il du clavier ? Un focus donné par un clic ou un toucher n'ouvre pas la liste.
    function estFocusClavier(element) {
        try {
            return element.matches(':focus-visible');
        } catch (e) {
            // Navigateur sans :focus-visible : on garde l'ouverture au focus.
            return true;
        }
    }

    $selects.each(function() {
        var $select = $(this);
        options($select).hide();
        choixCourant($select).attr({
            'role': 'button',
            'aria-haspopup': 'true',
            'aria-expanded': 'false'
        });
    });

    // Survol à la souris (ordinateur) : on ignore les pointeurs tactiles,
    // dont les événements simulés refermaient la liste avant le toucher de l'option.
    $selects.on('pointerenter', function(event) {
        if (estSouris(event)) {
            $(this).data('survol', true);
            ouvrir($(this));
        }
    });
    $selects.on('pointerleave', function(event) {
        if (estSouris(event)) {
            $(this).data('survol', false);
            fermerSansFocus($(this));
        }
    });

    // Toucher ou clic sur le choix courant : ouvre ou referme la liste sans recharger la page.
    // Ctrl, Cmd ou Maj + clic gardent le comportement du lien (nouvel onglet, nouvelle fenêtre).
    $selects.on('click', 'a.up', function(event) {
        if (event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }
        event.preventDefault();
        var $select = $(event.delegateTarget);
        // À la souris, le survol a déjà ouvert la liste : le clic ne doit pas la refermer.
        if (estOuvert($select) && !$select.data('survol')) {
            fermer($select);
        } else {
            ouvrir($select);
        }
    });

    // Choix d'une option : la liste se referme (utile si la page est restaurée par le bouton retour).
    $selects.on('click', 'a:not(.up)', function(event) {
        if (!(event.ctrlKey || event.metaKey || event.shiftKey)) {
            fermer($(event.delegateTarget));
        }
    });

    // Clavier : le focus ouvre la liste, la sortie du focus ou Échap la referme.
    var retourFocusApresEchap = false;
    $selects.on('focusin', function(event) {
        if (retourFocusApresEchap) {
            retourFocusApresEchap = false;
            return;
        }
        if (estFocusClavier(event.target)) {
            ouvrir($(this));
        }
    });
    $selects.on('focusout', function() {
        var $select = $(this);
        setTimeout(function() {
            if (!$.contains($select[0], document.activeElement)) {
                fermer($select);
            }
        }, 0);
    });
    $selects.on('keydown', function(event) {
        if (event.key === 'Escape' || event.key === 'Esc') {
            var $courant = choixCourant($(this));
            fermer($(this));
            if (document.activeElement !== $courant[0]) {
                retourFocusApresEchap = true;
                $courant.trigger('focus');
            }
        }
    });

    // Toucher ou clic en dehors d'un sélecteur : referme les listes ouvertes.
    // Seul un vrai toucher compte : un défilement, un pincement ou un deuxième doigt ne referment rien.
    var contact = null;
    $(document).on('pointerdown', function(event) {
        var pointeur = event.originalEvent;
        if (!pointeur.isPrimary) {
            contact = null;
            return;
        }
        contact = {id: pointeur.pointerId, x: pointeur.clientX, y: pointeur.clientY};
    });
    $(document).on('pointercancel', function() {
        contact = null;
    });
    $(document).on('pointerup', function(event) {
        var pointeur = event.originalEvent;
        var debut = contact;
        contact = null;
        if (!debut || debut.id !== pointeur.pointerId
            || Math.abs(pointeur.clientX - debut.x) > SEUIL_TOUCHER_PX
            || Math.abs(pointeur.clientY - debut.y) > SEUIL_TOUCHER_PX) {
            return;
        }
        $selects.each(function() {
            if (!$.contains(this, event.target)) {
                fermerSansFocus($(this));
            }
        });
    });

    // Page restaurée par le bouton retour : les listes repartent fermées.
    $(window).on('pageshow', function(event) {
        if (event.originalEvent.persisted) {
            $selects.each(function() {
                fermer($(this));
            });
        }
    });
});
