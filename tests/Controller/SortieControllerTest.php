<?php

namespace App\Tests\Controller;

use App\Entity\EventParticipation;
use App\Entity\EventUnrecognizedPayer;
use App\Entity\Evt;
use App\Entity\ExpenseReport;
use App\Entity\TransportModeEnum;
use App\Entity\User;
use App\Entity\UserAttr;
use App\Helper\CarbonCostHelper;
use App\Messenger\Message\SortiePubliee;
use App\Tests\WebTestCase;
use App\Utils\Enums\ExpenseReportStatusEnum;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

class SortieControllerTest extends WebTestCase
{
    public function testDisplaySortieToOwner()
    {
        $user = $this->signup();
        $this->signin($user);

        $event = $this->createEvent($user);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($user);
        $this->getContainer()->get('doctrine')->getManager()->flush();
        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);
    }

    public function testUnLienWhatsAppDansLaDescriptionEstSignaleEnHautDuFormulaire(): void
    {
        $user = $this->signup();
        $this->signin($user);
        $event = $this->createEvent($user);
        $this->addAttribute($user, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());
        // relue depuis la base : le constructeur n'initialise pas les champs de paiement que lit le formulaire
        $this->getContainer()->get('doctrine')->getManager()->clear();

        $crawler = $this->client->request('GET', sprintf('/modifier-une-sortie/%d', $event->getId()));
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('event[eventSave]')->form();
        $form['event[description]'] = '<p>Groupe : <a href="https://chat.whatsapp.com/AbCdEf123456">ici</a></p>';
        $form['event[details_caches]'] = 'Groupe : https://chat.whatsapp.com/AbCdEf123456';
        $crawler = $this->client->submit($form);

        $this->assertResponseStatusCodeSame(422);
        $erreurs = $crawler->filter('.alerte.has-errors')->text();
        $this->assertStringContainsString('Les liens WhatsApp sont interdits ici', $erreurs);
        $this->assertSame(1, substr_count($erreurs, 'WhatsApp'));
    }

    public function testAjouterAMonAgendaConserveLesCaracteresSpeciaux(): void
    {
        $user = $this->signup();
        $this->signin($user);

        $titre = 'Saint-Jean d\'Arvey & "Pétchi" </script>';
        $rdv = 'Parking de l\'église & "La Cure"';

        $event = $this->createEvent($user);
        $event->setTitre($titre);
        $event->setRdv($rdv);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($user);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $code = $this->scriptAjouterAMonAgenda($event);

        $this->assertSame($titre, $this->champJs($code, 'name'));
        $this->assertSame($rdv, $this->champJs($code, 'location'));
    }

    public function testAjouterAMonAgendaDonneLeLienDeLaSortieEtLeLieuDeRdv(): void
    {
        $user = $this->signup();
        $this->signin($user);

        $event = $this->createEvent($user);
        $event->setRdv('  Parking du Pont de Chéruy  ');
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($user);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $code = $this->scriptAjouterAMonAgenda($event);

        $this->assertSame(
            sprintf('Fiche de la sortie : [url]http://localhost/sortie/%s-%d.html[/url]', $event->getCode(), $event->getId()),
            $this->champJs($code, 'description'),
        );
        $this->assertSame('Parking du Pont de Chéruy', $this->champJs($code, 'location'));
    }

    #[DataProvider('rdvNonRenseignes')]
    public function testAjouterAMonAgendaSansRdvDonneLesCoordonneesGpsCommeLieu(string $rdv): void
    {
        $user = $this->signup();
        $this->signin($user);

        $event = $this->createEvent($user);
        $event->setRdv($rdv);
        $event->setLat('45.78303930');
        $event->setLong('3.08418670');
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($user);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $code = $this->scriptAjouterAMonAgenda($event);

        $this->assertSame('45.78303930,3.08418670', $this->champJs($code, 'location'));
        $this->assertStringContainsString(sprintf('/sortie/%s-%d.html', $event->getCode(), $event->getId()), $this->champJs($code, 'description'));
    }

    public function testAjouterAMonAgendaSansRdvNiCoordonneesNeRenseignePasDeLieu(): void
    {
        $user = $this->signup();
        $this->signin($user);

        $event = $this->createEvent($user);
        $event->setRdv('');
        $event->setLat(0);
        $event->setLong(0);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($user);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $code = $this->scriptAjouterAMonAgenda($event);

        $this->assertNull($this->champJs($code, 'location'));
    }

    public static function rdvNonRenseignes(): iterable
    {
        yield 'vide' => [''];
        yield 'espaces' => ['   '];
    }

    /** Affiche la fiche sortie et renvoie le code du script « Ajouter à mon agenda ». */
    private function scriptAjouterAMonAgenda(Evt $event): string
    {
        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);

        $script = $this->client->getCrawler()->filterXPath('//script[contains(., "atcb_action")]');
        $this->assertCount(1, $script, 'Le script « Ajouter à mon agenda » doit être présent et non coupé.');

        return $script->text();
    }

    /** Valeur décodée d'un champ chaîne de la configuration JavaScript, ou null s'il est absent. */
    private function champJs(string $code, string $champ): ?string
    {
        if (!preg_match('/\b' . $champ . ': "((?:[^"\\\\]|\\\\.)*)",/', $code, $valeur)) {
            return null;
        }

        return $this->decodeChaineJs($valeur[1]);
    }

    /** Décode une chaîne JavaScript échappée par Twig (\xHH, \uHHHH, \/). */
    private function decodeChaineJs(string $chaine): string
    {
        return json_decode('"' . preg_replace('/\\\\x([0-9A-Fa-f]{2})/', '\\u00$1', $chaine) . '"', true, 512, \JSON_THROW_ON_ERROR);
    }

    public function testFicheSortieEnPdfPourLEncadrant(): void
    {
        // le logo de la fiche passe par LegacyContainer, qui lit le kernel global
        global $kernel;
        $kernel = $this->client->getKernel();

        $user = $this->signup();
        $this->signin($user);
        $event = $this->createEvent($user);

        $this->client->request('GET', sprintf('/sortie/%d/printPDF', $event->getId()));

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $this->client->getResponse()->getContent());
    }

    public function testExportExcelDesParticipantsPourLEncadrant(): void
    {
        $user = $this->signup();
        $this->signin($user);
        $event = $this->createEvent($user);

        $this->client->request('GET', sprintf('/sortie/%d/printXLSX', $event->getId()));

        $this->assertResponseIsSuccessful();
    }

    public function testExportExcelDesParticipantsRefuseAUnAdherentQuiNEncadrePasLaSortie(): void
    {
        $event = $this->createEvent($this->signup());
        $this->signin($this->signup());

        $this->client->request('GET', sprintf('/sortie/%d/printXLSX', $event->getId()));

        $this->assertResponseStatusCodeSame(403);
    }

    public function testMenuActionsRegroupeLesActionsDeLOrganisateur(): void
    {
        $user = $this->signup();
        $event = $this->createEvent($user);
        // droit de créer une sortie dans la commission : nécessaire pour dupliquer
        $this->addAttribute($user, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());
        // sortie terminée : le compte rendu est proposé à l'organisateur
        $event->setStartDate(new \DateTimeImmutable('-3 days'))->setEndDate(new \DateTimeImmutable('-2 days'));
        $this->getContainer()->get('doctrine')->getManager()->flush();
        $this->signin($user);

        $crawler = $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));

        $this->assertResponseIsSuccessful();
        $menu = $crawler->filter('details#sortie-actions-menu');
        $this->assertCount(1, $menu);
        $this->assertSame('Actions', trim($menu->filter('summary')->text()));
        $this->assertSame([
            'Imprimer la fiche de sortie',
            'Imprimer la fiche de sortie en PDF',
            'Exporter la liste des participants en Excel',
            'Dupliquer cette sortie avec ce groupe',
            'Dupliquer cette sortie',
            'Rédiger un compte rendu',
        ], $menu->filter('.sortie-actions-item')->each(fn ($item) => trim($item->text())));

        $router = $this->getContainer()->get('router');
        $this->assertSame([
            $router->generate('feuille_sortie', ['id' => $event->getId()]),
            $router->generate('sortie_pdf', ['id' => $event->getId()]),
            $router->generate('sortie_xlsx', ['id' => $event->getId()]),
            $router->generate('article_new') . '?compterendu=true&commission_article=-1&evt_article=' . $event->getId(),
        ], $menu->filter('a.sortie-actions-item')->each(fn ($lien) => $lien->attr('href')));
        $this->assertSame([
            $router->generate('sortie_duplicate', ['event' => $event->getId(), 'mode' => 'full']),
            $router->generate('sortie_duplicate', ['event' => $event->getId(), 'mode' => 'empty']),
        ], $menu->filter('form')->each(fn ($form) => $form->attr('action')));

        // les actions ne sont plus affichées en double hors du menu
        $this->assertCount(2, $crawler->filter('form[action*="/duplicate/"]'));
        $this->assertCount(1, $crawler->filter(sprintf('a[href="%s"]', $router->generate('sortie_xlsx', ['id' => $event->getId()]))));
    }

    public function testMenuActionsNeProposeQueLesActionsAutorisees(): void
    {
        // encadrant de la sortie sans droit de création dans la commission, sortie à venir
        $user = $this->signup();
        $event = $this->createEvent($user);
        $this->signin($user);

        $crawler = $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));

        $this->assertResponseIsSuccessful();
        $this->assertSame([
            'Imprimer la fiche de sortie',
            'Imprimer la fiche de sortie en PDF',
            'Exporter la liste des participants en Excel',
        ], $crawler->filter('#sortie-actions-menu .sortie-actions-item')->each(fn ($item) => trim($item->text())));
        $this->assertCount(0, $crawler->filter('form[action*="/duplicate/"]'));
        $this->assertCount(1, $crawler->filter('.sortie-actions #add-to-calendar'));
    }

    public function testPasDeMenuActionsPourUnAdherentSansDroitSurLaSortie(): void
    {
        $organisateur = $this->signup();
        $event = $this->createEvent($organisateur);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE)->setStatusWho($organisateur);
        $this->getContainer()->get('doctrine')->getManager()->flush();
        $this->signin($this->signup());

        $crawler = $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('#sortie-actions-menu'));
        $this->assertCount(1, $crawler->filter('.sortie-actions #add-to-calendar'));
    }

    public function testParticipantPayeSousSonEmailApparaitPayeMaisPasUnNomadeSansEmail(): void
    {
        $user = $this->signup();
        $this->signin($user);

        $event = $this->createEvent($user);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE)->setStatusWho($user)->setHasPaymentForm(true)->setPaymentAmount(20.0)->setPaymentUrl('https://www.helloasso.com/sortie');
        $participant = $this->signup();
        $nomade = $this->signup()->setEmail(null);
        $event->addParticipation($participant, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        $event->addParticipation($nomade, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        foreach ([$participant->getEmail(), ''] as $email) {
            $event->addUnrecognizedPayer((new EventUnrecognizedPayer())->setEvent($event)->setEmail($email)->setFirstname('prenom')->setLastname('nom')->setHasPaid(true));
        }
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $crawler = $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));

        $this->assertResponseStatusCodeSame(200);
        $badgesPaye = $crawler->filter('td.event-manage-user span')->reduce(fn ($span) => 'Payé' === trim($span->text()));
        $this->assertCount(1, $badgesPaye);
    }

    public function testLaPremiereColonneDesInscritsEstLeNomAvecLaCaseDeContact(): void
    {
        $user = $this->signup();
        $this->signin($user);

        $event = $this->createEvent($user);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE)->setStatusWho($user);
        $participant = $this->signup();
        $event->addParticipation($participant, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $crawler = $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));

        $this->assertResponseStatusCodeSame(200);
        // la 1re colonne est figée au défilement du tableau (vue compétences) : ce doit être celle du nom
        $tableau = $crawler->filter('.inscrits-table-container table');
        $this->assertSame('Nom / Pseudo', trim($tableau->filter('thead th')->first()->text()));
        $lignes = $tableau->filter('tbody tr');
        $this->assertGreaterThanOrEqual(2, $lignes->count());
        $this->assertCount($lignes->count(), $tableau->filter('tbody tr > td:first-child input.contact-cb'));
        $nomsEnPremiereColonne = $tableau->filter('tbody tr > td:first-child')->each(fn ($td) => $td->text());
        $this->assertStringContainsString(mb_strtoupper($participant->getLastname()), implode(' ', $nomsEnPremiereColonne));
    }

    public function testDisplaySortieWithFiliationsAndEmpietementsToOwner()
    {
        $user = $this->signup();
        $user->setCafnum(123456789);
        $this->signin($user);

        $filiated1 = $this->signup()->setCafnumParent($user->getCafnum());
        $filiated2 = $this->signup()->setCafnumParent($user->getCafnum());

        $event = $this->createEvent($user);
        $event2 = $this->createEvent($user);

        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($user);
        $event2->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($user);

        $this->getContainer()->get('doctrine')->getManager()->flush();
        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);
    }

    public function testDisplaySortiPublishedToOwner()
    {
        $user = $this->signup();
        $this->signin($user);

        $event = $this->createEvent($user);
        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);
    }

    public function testDisplayUnpublishedSortieOtherUser()
    {
        $user = $this->signup();
        $userOwner = $this->signup();
        $this->signin($user);

        $event = $this->createEvent($userOwner);
        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(403);
    }

    public function testDisplayUnpublishedSortieAdminUser()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $commissionAdmin = $this->signup();
        $this->addAttribute($commissionAdmin, UserAttr::RESPONSABLE_COMMISSION, 'commission:' . $event->getCommission()->getCode());

        $this->signin($commissionAdmin);

        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);
    }

    public function testDisplayPublishedSortieOtherUser()
    {
        $user = $this->signup();
        $userOwner = $this->signup();
        $this->signin($user);

        $event = $this->createEvent($userOwner);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($user);
        $this->getContainer()->get('doctrine')->getManager()->flush();
        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);
    }

    public function testInformationsReserveesSignaleesALaPersonneConnectee(): void
    {
        $user = $this->signup();
        $event = $this->createSortiePublieeAvecInformationsReservees($this->signup());
        $this->signin($user);

        $crawler = $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);

        $this->assertSelectorTextContains('.description_evt', 'Une chtite sortie');
        $this->assertAnySelectorTextContains('ul.nice-list li', 'Covoiturage : voir le tableau partagé');
        $this->assertAnySelectorTextContains('ul.nice-list li', 'Péage partagé entre les voitures');

        // Détails pratiques, tarif, détails des frais et RDV : les quatre informations masquées aux visiteurs.
        // Un cadenas les signale, la mention est dans son infobulle CSS (data-infobulle) et dans le texte alternatif.
        // Il est focalisable pour que l'infobulle s'affiche aussi au clavier et au toucher.
        $mention = 'Visible car vous êtes connecté·e : les visiteurs non connectés ne voient pas cette information.';
        $mentions = $crawler->filter('span.mention-visible-connecte');
        $this->assertCount(4, $mentions);
        $this->assertSame(array_fill(0, 4, $mention), $mentions->extract(['data-infobulle']));
        $this->assertSame(array_fill(0, 4, '0'), $mentions->extract(['tabindex']));
        $this->assertSame(array_fill(0, 4, $mention), $mentions->filter('img')->extract(['alt']));
        // Pas d'attribut title : l'infobulle native du navigateur se superposerait à la nôtre.
        $this->assertSelectorNotExists('.mention-visible-connecte[title], .mention-visible-connecte [title]');
        $this->assertSelectorTextNotContains('body', 'Visible car vous êtes connecté·e');
        foreach (['DÉTAILS PRATIQUES', 'TARIF', 'DÉTAILS DES FRAIS', 'RDV'] as $libelle) {
            $this->assertCount(1, $crawler->filter('ul.nice-list li')->reduce(
                static fn ($li) => str_starts_with($li->filter('b')->text(''), $libelle . ' :')
                    && 1 === $li->filter('.mention-visible-connecte')->count()
            ), sprintf('Mention absente de « %s ».', $libelle));
        }
    }

    public function testInformationsReserveesSansMentionPourLeVisiteur(): void
    {
        $event = $this->createSortiePublieeAvecInformationsReservees($this->signup());

        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);

        $this->assertSelectorNotExists('.mention-visible-connecte');
        $this->assertSelectorTextNotContains('body', 'Covoiturage : voir le tableau partagé');
        $this->assertAnySelectorTextContains('ul.nice-list li', 'Détails de la sortie visibles après connexion');
        $this->assertAnySelectorTextContains('ul.nice-list li', 'lieu et heures visibles après connexion');
    }

    private function createSortiePublieeAvecInformationsReservees(User $encadrant): Evt
    {
        $event = $this->createEvent($encadrant);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($encadrant);
        $event->setDetailsCaches('Covoiturage : voir le tableau partagé');
        $event->setTarif(12.5);
        $event->setTarifDetail('Péage partagé entre les voitures');
        $this->getContainer()->get('doctrine')->getManager()->flush();

        return $event;
    }

    public function testSortieValidate()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $commissionAdmin = $this->signup();
        $this->addAttribute($commissionAdmin, UserAttr::RESPONSABLE_COMMISSION, 'commission:' . $event->getCommission()->getCode());

        $this->signin($commissionAdmin);

        $this->client->request('POST', sprintf('/sortie/%d/validate', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'sortie_validate'),
        ]);
        $this->assertResponseStatusCodeSame(302);

        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);

        $this->assertEmailHeaderSame($emails[0], 'To', sprintf('%s <%s>', $userOwner->getNickname(), $userOwner->getEmail()));
        $this->assertEmailTextBodyContains($emails[0], 'Félicitations, votre sortie');
        $this->assertEmailTextBodyContains($emails[0], 'a été approuvée par les responsables.');
        $this->assertEmailHtmlBodyContains($emails[0], 'Félicitations, votre sortie');
        $this->assertEmailHtmlBodyContains($emails[0], 'a été approuvée par les responsables.');

        $messages = self::getContainer()->get(MessageBusInterface::class)->getDispatchedMessages();
        $this->assertCount(2, $messages);
        $this->assertInstanceOf(SortiePubliee::class, $messages[0]['message']);
        $this->assertInstanceOf(SendEmailMessage::class, $messages[1]['message']);
    }

    public function testSortieValidateInvalidCsrf()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $commissionAdmin = $this->signup();
        $this->addAttribute($commissionAdmin, UserAttr::RESPONSABLE_COMMISSION, 'commission:' . $event->getCommission()->getCode());

        $this->signin($commissionAdmin);

        $this->client->request('POST', sprintf('/sortie/%d/validate', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'invalid_csrf'),
        ]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testSortieValidateNoRight()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $notCommissionAdmin = $this->signup();

        $this->signin($notCommissionAdmin);

        $this->client->request('POST', sprintf('/sortie/%d/validate', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'sortie_validate'),
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testModifierSeulementLeTitreNEnvoiePasDEmailMemeSiLesEncadrantsSontDansUnAutreOrdre(): void
    {
        [$event, $organisateur, $inscrit] = $this->sortiePublieeAvecUnInscrit();
        // le formulaire liste les encadrants par prénom, la sortie par ordre d'inscription
        $organisateur->setFirstname('Zoé');
        $autreEncadrant = $this->signup();
        $autreEncadrant->setFirstname('Alice');
        $this->addAttribute($autreEncadrant, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());
        $event->addParticipation($autreEncadrant, EventParticipation::ROLE_ENCADRANT, EventParticipation::STATUS_VALIDE);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $event = $this->modifierSortie($event, ['titre' => 'Nouveau titre de la sortie']);

        $this->assertCount(0, $this->getMailerMessages());
        $this->assertSame(Evt::STATUS_PUBLISHED_VALIDE, $event->getStatus());
    }

    public function testModifierLeRendezVousEnvoieLAvantApresAuxInscrits(): void
    {
        [$event, , $inscrit] = $this->sortiePublieeAvecUnInscrit();

        $event = $this->modifierSortie($event, ['rdv' => 'Parking de la piscine']);

        $emails = $this->emailsEnvoyesA($inscrit);
        $this->assertCount(1, $emails);
        $this->assertEmailHtmlBodyContains($emails[0], 'Lieu de RDV covoiturage');
        $this->assertEmailHtmlBodyContains($emails[0], 'Hotel de ville');
        $this->assertEmailHtmlBodyContains($emails[0], 'Parking de la piscine');
        $this->assertEmailHtmlBodyNotContains($emails[0], 'Nous vous invitons à consulter les modifications');
        $this->assertEmailTextBodyContains($emails[0], 'Lieu de RDV covoiturage : Hotel de ville → Parking de la piscine');
        $this->assertSame(Evt::STATUS_PUBLISHED_VALIDE, $event->getStatus());
    }

    public function testChangerDeCommissionApparaitDansLEmail(): void
    {
        [$event, $organisateur, $inscrit] = $this->sortiePublieeAvecUnInscrit();
        $escalade = $this->createCommission('Escalade');
        $this->addAttribute($organisateur, UserAttr::ENCADRANT, 'commission:' . $escalade->getCode());

        $event = $this->modifierSortie($event, ['commission' => (string) $escalade->getId()]);

        $emails = $this->emailsEnvoyesA($inscrit);
        $this->assertCount(1, $emails);
        $this->assertEmailTextBodyContains($emails[0], 'Commission : Alpinisme → Escalade');
    }

    public function testChangerLeLieuDeDepartDepublieEtAnnonceLesModificationsALaRepublication(): void
    {
        [$event, , $inscrit] = $this->sortiePublieeAvecUnInscrit();

        $event = $this->modifierSortie($event, ['place' => '74000 Annecy']);

        $this->assertCount(0, $this->emailsEnvoyesA($inscrit));
        $this->assertSame(Evt::STATUS_PUBLISHED_UNSEEN, $event->getStatus());

        // une seconde modification avant la republication s'ajoute aux changements en attente
        $event = $this->modifierSortie($event, ['description' => 'Nouvelle description de la sortie']);

        $this->assertCount(0, $this->emailsEnvoyesA($inscrit));

        $event = $this->validerSortie($event);

        $emails = $this->emailsEnvoyesA($inscrit);
        $this->assertCount(1, $emails);
        $this->assertEmailHtmlBodyContains($emails[0], 'Lieu de départ');
        $this->assertEmailHtmlBodyContains($emails[0], '69001 Lyon 1er Arrondissement');
        $this->assertEmailHtmlBodyContains($emails[0], '74000 Annecy');
        $this->assertEmailHtmlBodyContains($emails[0], 'Des modifications ont été apportées à la sortie (description).');
        $this->assertNull($event->getPendingEmailChanges());
    }

    public function testUneModificationAnnuleeAvantLaRepublicationNEstPasAnnoncee(): void
    {
        [$event, , $inscrit] = $this->sortiePublieeAvecUnInscrit();

        $event = $this->modifierSortie($event, ['place' => '74000 Annecy', 'rdv' => 'Parking de la piscine']);
        $event = $this->modifierSortie($event, ['rdv' => 'Hotel de ville']);
        $event = $this->validerSortie($event);

        $emails = $this->emailsEnvoyesA($inscrit);
        $this->assertCount(1, $emails);
        $this->assertEmailHtmlBodyContains($emails[0], '74000 Annecy');
        $this->assertEmailHtmlBodyNotContains($emails[0], 'Lieu de RDV covoiturage');
    }

    public function testUneSortieRefuseePuisModifieeAnnonceLaDerniereValeurALaRepublication(): void
    {
        [$event, $organisateur, $inscrit] = $this->sortiePublieeAvecUnInscrit();

        $event = $this->modifierSortie($event, ['place' => '74000 Annecy']);
        $event = $this->refuserSortie($event);
        // le refus garde les changements en attente : la modification suivante doit s'y ajouter
        $this->signin($organisateur->getEmail());
        $event = $this->modifierSortie($event, ['place' => '38250 Villard-de-Lans']);

        $this->assertSame(Evt::STATUS_PUBLISHED_REFUSE, $event->getStatus());
        $this->assertCount(0, $this->emailsEnvoyesA($inscrit));

        $this->validerSortie($event);

        $emails = $this->emailsEnvoyesA($inscrit);
        $this->assertCount(1, $emails);
        $this->assertEmailTextBodyContains($emails[0], 'Lieu de départ : 69001 Lyon 1er Arrondissement → 38250 Villard-de-Lans');
    }

    public function testDeplacerLeMarqueurDuRendezVousEstAnnonceAuxInscrits(): void
    {
        [$event, , $inscrit] = $this->sortiePublieeAvecUnInscrit();

        $event = $this->modifierSortie($event, ['lat' => '45.7578', 'long' => '4.832']);

        $emails = $this->emailsEnvoyesA($inscrit);
        $this->assertCount(1, $emails);
        $this->assertEmailHtmlBodyContains($emails[0], 'Des modifications ont été apportées à la sortie (point de RDV sur la carte).');
        $this->assertEmailHtmlBodyNotContains($emails[0], 'Lieu de RDV covoiturage');
        $this->assertSame(Evt::STATUS_PUBLISHED_VALIDE, $event->getStatus());
    }

    public function testUnInscritQuiDoitRenouvelerNeRecoitPasLesValeursMasqueesSurLaFiche(): void
    {
        [$event, , $inscrit] = $this->sortiePublieeAvecUnInscrit();
        // adhésion à renouveler : droits d'un visiteur, la fiche lui masque le RDV
        $inscrit->setDoitRenouveler(true);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $this->modifierSortie($event, ['rdv' => 'Parking de la piscine']);

        $emails = $this->emailsEnvoyesA($inscrit);
        $this->assertCount(1, $emails);
        $this->assertEmailHtmlBodyContains($emails[0], 'Des modifications ont été apportées à la sortie (lieu de RDV covoiturage).');
        $this->assertEmailHtmlBodyNotContains($emails[0], 'Parking de la piscine');
        $this->assertEmailHtmlBodyNotContains($emails[0], 'Hotel de ville');
        $this->assertEmailTextBodyNotContains($emails[0], 'Parking de la piscine');
    }

    public function testUneSortieSansDateDeRendezVousEstRefuseeHorsBrouillon(): void
    {
        [$event, , $inscrit] = $this->sortiePublieeAvecUnInscrit();
        $dateAvant = $event->getStartDate();

        $crawler = $this->client->request('GET', sprintf('/modifier-une-sortie/%d', $event->getId()));
        $form = $crawler->selectButton('event_eventSave')->form();
        // le champ n'est obligatoire que dans le navigateur
        $form['event[startDate]'] = '';
        $form['event[rdv]'] = 'Parking de la piscine';
        $this->client->submit($form);

        $this->assertFalse($this->client->getResponse()->isRedirect());
        $this->assertSelectorTextContains('body', 'La date et heure de RDV / covoiturage est obligatoire.');
        $this->assertCount(0, $this->emailsEnvoyesA($inscrit));
        $event = $this->rechargerSortie($event);
        $this->assertEquals($dateAvant, $event->getStartDate());
        $this->assertSame('Hotel de ville', $event->getRdv());
    }

    public function testUneSortieJamaisPublieeNAccumulePasDeModifications(): void
    {
        [$event, , $inscrit] = $this->sortiePublieeAvecUnInscrit();
        $event->setStatus(Evt::STATUS_PUBLISHED_UNSEEN);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $event = $this->modifierSortie($event, ['rdv' => 'Parking de la piscine']);

        $this->assertNull($event->getPendingEmailChanges());
        // sortie non publiée : seuls les encadrants sont prévenus (#1780)
        $this->assertCount(0, $this->emailsEnvoyesA($inscrit));
    }

    public function testValiderUneSortieSansModificationEnAttenteGardeLeMessageGenerique(): void
    {
        [$event, , $inscrit] = $this->sortiePublieeAvecUnInscrit();
        $event->setStatus(Evt::STATUS_PUBLISHED_UNSEEN);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $event = $this->validerSortie($event);

        $emails = $this->emailsEnvoyesA($inscrit);
        $this->assertCount(1, $emails);
        $this->assertEmailHtmlBodyContains($emails[0], 'Nous vous invitons à consulter les modifications.');
        $this->assertEmailHtmlBodyNotContains($emails[0], '>Avant</th>');
    }

    public function testSortieRefus()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $commissionAdmin = $this->signup();
        $this->addAttribute($commissionAdmin, UserAttr::RESPONSABLE_COMMISSION, 'commission:' . $event->getCommission()->getCode());

        $this->signin($commissionAdmin);

        $this->client->request('POST', sprintf('/sortie/%d/refus', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'sortie_refus'),
            'msg' => 'rien ne va plus',
        ]);
        $this->assertResponseStatusCodeSame(302);

        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);

        $this->assertEmailHeaderSame($emails[0], 'To', sprintf('%s <%s>', $userOwner->getNickname(), $userOwner->getEmail()));
        $this->assertEmailTextBodyContains($emails[0], 'Désolé, il semble que votre sortie');
        $this->assertEmailTextBodyContains($emails[0], 'rien ne va plus');
        $this->assertEmailHtmlBodyContains($emails[0], 'Désolé, il semble que votre sortie');
        $this->assertEmailHtmlBodyContains($emails[0], 'rien ne va plus');
    }

    public function testSortieRefusInvalidCsrf()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $commissionAdmin = $this->signup();
        $this->addAttribute($commissionAdmin, UserAttr::RESPONSABLE_COMMISSION, 'commission:' . $event->getCommission()->getCode());

        $this->signin($commissionAdmin);

        $this->client->request('POST', sprintf('/sortie/%d/refus', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'invalid_csrf'),
            'msg' => 'rien ne va plus',
        ]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testSortieRefusNoRight()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $commissionAdmin = $this->signup();

        $this->signin($commissionAdmin);

        $this->client->request('POST', sprintf('/sortie/%d/refus', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'sortie_refus'),
            'msg' => 'rien ne va plus',
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testSortieLegalValidate()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $president = $this->signup();
        $this->addAttribute($president, UserAttr::PRESIDENT);

        $this->signin($president);

        $this->client->request('POST', sprintf('/sortie/%d/legal-validate', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'sortie_legal_validate'),
        ]);
        $this->assertResponseStatusCodeSame(302);

        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);

        $this->assertEmailHeaderSame($emails[0], 'To', sprintf('%s <%s>', $userOwner->getNickname(), $userOwner->getEmail()));
        $this->assertEmailHeaderSame($emails[0], 'Subject', '[' . $event->getCommission()->getTitle() . '][Sortie validée] ' . $event->getTitre() . ' du ' . $event->getStartDate()->format('d/m/Y'));
        $this->assertEmailTextBodyContains($emails[0], 'Félicitations, votre sortie');
        $this->assertEmailHtmlBodyContains($emails[0], 'Félicitations, votre sortie');
    }

    public function testSortieLegalValidateInvalidCsrf()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $president = $this->signup();
        $this->addAttribute($president, UserAttr::PRESIDENT);

        $this->signin($president);

        $this->client->request('POST', sprintf('/sortie/%d/legal-validate', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'invalid_csrf'),
        ]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testSortieLegalValidateNoRights()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $notPresident = $this->signup();

        $this->signin($notPresident);

        $this->client->request('POST', sprintf('/sortie/%d/legal-validate', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'sortie_legal_validate'),
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testSortieLegalRefus()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $president = $this->signup();
        $this->addAttribute($president, UserAttr::PRESIDENT);

        $this->signin($president);

        $this->client->request('POST', sprintf('/sortie/%d/legal-refus', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'sortie_legal_refus'),
        ]);
        $this->assertResponseStatusCodeSame(302);

        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);

        $this->assertEmailHeaderSame($emails[0], 'To', sprintf('%s <%s>', $userOwner->getNickname(), $userOwner->getEmail()));
        $this->assertEmailHeaderSame($emails[0], 'Subject', '[' . $event->getCommission()->getTitle() . '][Sortie refusée] ' . $event->getTitre() . ' du ' . $event->getStartDate()->format('d/m/Y'));
        $this->assertEmailTextBodyContains($emails[0], 'Désolé, votre sortie');
        $this->assertEmailHtmlBodyContains($emails[0], 'Désolé, votre sortie');
    }

    public function testSortieLegalRefusInvalidCsrf()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $president = $this->signup();
        $this->addAttribute($president, UserAttr::PRESIDENT);

        $this->signin($president);

        $this->client->request('POST', sprintf('/sortie/%d/legal-refus', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'invalid_csrf'),
        ]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testSortieLegalRefusNoRight()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $notPresident = $this->signup();

        $this->signin($notPresident);

        $this->client->request('POST', sprintf('/sortie/%d/legal-refus', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'sortie_legal_refus'),
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testSortieUncancel()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $event->setCancelled(true)
            ->setCancellationDate(new \DateTimeImmutable())
            ->setCancelledWho($userOwner);

        $this->signin($userOwner);
        $this->addAttribute($userOwner, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());

        $this->client->request('POST', sprintf('/sortie/%d/uncancel', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'sortie_uncancel'),
        ]);
        $this->assertResponseStatusCodeSame(302);

        $em = $this->getContainer()->get('doctrine')->getManager();
        $em->refresh($event);

        $this->assertFalse($event->getCancelled());
        $this->assertNull($event->getCancellationDate());
        $this->assertNull($event->getCancelledWho());
    }

    public function testSortieUncancelInvalidCsrf()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $event->setCancelled(true)
            ->setCancellationDate(new \DateTimeImmutable())
            ->setCancelledWho($userOwner);

        $this->signin($userOwner);
        $this->addAttribute($userOwner, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());

        $this->client->request('POST', sprintf('/sortie/%d/uncancel', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'invalid_csrf'),
        ]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testSortieUncancelNoRights()
    {
        $userOwner = $this->signup();
        $anotherUser = $this->signup();
        $event = $this->createEvent($userOwner);
        $event->setCancelled(true)
            ->setCancellationDate(new \DateTimeImmutable())
            ->setCancelledWho($userOwner);
        $this->addAttribute($userOwner, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());

        $this->signin($anotherUser);

        $this->client->request('POST', sprintf('/sortie/%d/uncancel', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'sortie_uncancel'),
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testContactParticipants()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $this->addAttribute($userOwner, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());

        $this->signin($userOwner);

        $participants = $event->getParticipations(null, null);
        $testParticipantId = $participants[0]->getId();
        $this->client->request('POST', sprintf('/sortie/%d/contact-participants', $event->getId()), [
            'csrf_token_contact' => $this->generateCsrfToken($this->client, 'contact_participants'),
            'contact_participant' => [$testParticipantId => $testParticipantId],
            'objet' => 'un objet de culte',
            'message' => 'tirelipimpon',
        ]);
        $this->assertResponseStatusCodeSame(302);

        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);

        $this->assertEmailHeaderSame($emails[0], 'To', sprintf('%s <%s>', $userOwner->getNickname(), $userOwner->getEmail()));
        $this->assertEmailHeaderSame($emails[0], 'Subject', 'un objet de culte');
        $this->assertEmailTextBodyContains($emails[0], 'Vous avez reçu un message de');
        // l'objet est le sujet du courriel (repris en titre par le gabarit commun) : plus de ligne « Objet : » dans le corps
        $this->assertEmailTextBodyNotContains($emails[0], 'Objet :');
        $this->assertEmailHtmlBodyNotContains($emails[0], 'Objet :');
        $this->assertEmailTextBodyContains($emails[0], 'tirelipimpon');
        $this->assertEmailHtmlBodyContains($emails[0], 'Vous avez reçu un message de');
        $this->assertEmailHtmlBodyContains($emails[0], 'tirelipimpon');
    }

    public function testContactParticipantsSansObjetGardeLeSujetAutomatique()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $this->addAttribute($userOwner, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());

        $this->signin($userOwner);

        $testParticipantId = $event->getParticipations(null, null)[0]->getId();
        $this->client->request('POST', sprintf('/sortie/%d/contact-participants', $event->getId()), [
            'csrf_token_contact' => $this->generateCsrfToken($this->client, 'contact_participants'),
            'contact_participant' => [$testParticipantId => $testParticipantId],
            'objet' => "  \t ",
            'message' => 'tirelipimpon',
        ]);
        $this->assertResponseStatusCodeSame(302);

        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);

        $this->assertEmailHeaderSame($emails[0], 'Subject', '[' . $event->getCommission()->getTitle() . '][Message] ' . $event->getTitre() . ' du ' . $event->getStartDate()->format('d/m/Y'));
        $this->assertEmailTextBodyNotContains($emails[0], 'Objet :');
        $this->assertEmailTextBodyContains($emails[0], 'tirelipimpon');
    }

    public function testContactParticipantsObjetSurUneSeuleLigne()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $this->addAttribute($userOwner, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());

        $this->signin($userOwner);

        $testParticipantId = $event->getParticipations(null, null)[0]->getId();
        $this->client->request('POST', sprintf('/sortie/%d/contact-participants', $event->getId()), [
            'csrf_token_contact' => $this->generateCsrfToken($this->client, 'contact_participants'),
            'contact_participant' => [$testParticipantId => $testParticipantId],
            'objet' => " Changement d'horaire\r\n  du départ ",
            'message' => 'tirelipimpon',
        ]);
        $this->assertResponseStatusCodeSame(302);

        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);

        $this->assertEmailHeaderSame($emails[0], 'Subject', "Changement d'horaire du départ");
    }

    public function testPageSortiePreremplitLObjetAvecLeSujetAutomatique(): void
    {
        $organizer = $this->signup();
        $event = $this->createPublishedEvent($organizer);
        $event->setTitre("Traversée de l'Aiguille");
        $this->addAttribute($organizer, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $this->signin($organizer);
        $crawler = $this->client->request('GET', sprintf('/sortie/%s-%d.html', $event->getCode(), $event->getId()));

        $this->assertResponseIsSuccessful();
        $this->assertSame(
            sprintf("[%s][Message] Traversée de l'Aiguille du %s", $event->getCommission()->getTitle(), $event->getStartDate()->format('d/m/Y')),
            $crawler->filter('#contact_subject')->attr('value')
        );
    }

    public function testContactParticipantsNoTarget()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $this->addAttribute($userOwner, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());

        $this->signin($userOwner);

        $this->client->request('POST', sprintf('/sortie/%d/contact-participants', $event->getId()), [
            'csrf_token_contact' => $this->generateCsrfToken($this->client, 'contact_participants'),
            'contact_participant' => [17861268532135 => '17861268532135'],
            'objet' => 'un objet de culte',
            'message' => 'tirelipimpon',
        ]);
        $this->assertResponseStatusCodeSame(302);

        $emails = $this->getMailerMessages();
        $this->assertCount(0, $emails);
    }

    public function testContactParticipantsOneTarget()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $this->addAttribute($userOwner, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());

        $this->signin($userOwner);

        $participants = $event->getParticipations(null, null);
        $testParticipantId = $participants[0]->getId();
        $this->client->request('POST', sprintf('/sortie/%d/contact-participants', $event->getId()), [
            'csrf_token_contact' => $this->generateCsrfToken($this->client, 'contact_participants'),
            'contact_participant' => [$testParticipantId => $testParticipantId],
            'objet' => 'un objet de culte',
            'message' => 'Prout PROUT',
        ]);
        $this->assertResponseStatusCodeSame(302);

        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);

        $this->assertEmailHeaderSame($emails[0], 'To', sprintf('%s <%s>', $userOwner->getNickname(), $userOwner->getEmail()));
        $this->assertEmailHeaderSame($emails[0], 'Subject', 'un objet de culte');
        $this->assertEmailTextBodyContains($emails[0], 'Vous avez reçu un message de');
        $this->assertEmailTextBodyContains($emails[0], 'Prout PROUT');
        $this->assertEmailHtmlBodyContains($emails[0], 'Vous avez reçu un message de');
        $this->assertEmailHtmlBodyContains($emails[0], 'Prout PROUT');
    }

    public function testSortieUpdateInscriptionsAccepte()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $participant = $this->signup();

        $participation = new EventParticipation($event, $participant, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_NON_CONFIRME);
        self::getContainer()->get(EntityManagerInterface::class)->persist($participation);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::getContainer()->get(EntityManagerInterface::class)->refresh($event);

        $this->signin($userOwner);
        $this->addAttribute($userOwner, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());

        // Update status to valide
        $this->client->request('POST', sprintf('/sortie/%d/update-inscriptions', $event->getId()), [
            'csrf_token_inscriptions' => $this->generateCsrfToken($this->client, 'sortie_update_inscriptions'),
            'id_evt_join' => [$participation->getId()],
            'status_evt_join_' . $participation->getId() => EventParticipation::STATUS_VALIDE,
            'role_evt_join_' . $participation->getId() => EventParticipation::ROLE_INSCRIT,
        ]);

        $this->assertResponseStatusCodeSame(302);

        // Check email
        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);

        $this->assertEmailHeaderSame($emails[0], 'To', sprintf('%s <%s>', $participant->getNickname(), $participant->getEmail()));
        $this->assertEmailHeaderSame($emails[0], 'Subject', '[' . $event->getCommission()->getTitle() . '][Acceptée] Votre demande d\'inscription à ' . $event->getTitre() . ' du ' . $event->getStartDate()->format('d/m/Y'));

        $this->assertEmailTextBodyContains($emails[0], 'accepté(e)');
        $this->assertEmailTextBodyContains($emails[0], 'Heure de rendez-vous : ' . $event->getStartDate()->format('H:i'));
        $this->assertEmailTextBodyContains($emails[0], 'Lieu de rendez-vous : Hotel de ville');

        $this->assertEmailHtmlBodyContains($emails[0], 'accepté(e)');
        $this->assertEmailHtmlBodyContains($emails[0], '<b>Heure de rendez-vous :</b> ' . $event->getStartDate()->format('H:i'));
        $this->assertEmailHtmlBodyContains($emails[0], '<b>Lieu de rendez-vous :</b> Hotel de ville');
    }

    public function testSortieJoinAutoAcceptEnvoieMailDeConfirmationAvecRendezVous()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($userOwner);
        $event->setAutoAccept(true);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $participant = $this->signup();
        $this->signin($participant);

        $this->client->request('POST', sprintf('/sortie/%d/rejoindre', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'join_event'),
            'confirm' => 'on',
            'message' => 'Bonjour, je participe !',
        ]);
        $this->assertResponseStatusCodeSame(302);

        // 2 mails : un aux encadrants, un au participant accepté
        $emails = $this->getMailerMessages();
        $this->assertCount(2, $emails);

        $emailParticipant = null;
        foreach ($emails as $email) {
            if (str_contains($email->getSubject(), '[Acceptée]')) {
                $emailParticipant = $email;
            }
        }
        $this->assertNotNull($emailParticipant, 'Le participant doit recevoir un mail de confirmation.');

        $recipients = array_map(fn ($address) => $address->getAddress(), $emailParticipant->getTo());
        $recipients = array_merge($recipients, array_map(fn ($address) => $address->getAddress(), $emailParticipant->getBcc()));
        $this->assertContains($participant->getEmail(), $recipients);

        $this->assertEmailTextBodyContains($emailParticipant, 'accepté(e)');
        $this->assertEmailTextBodyContains($emailParticipant, 'Heure de rendez-vous : ' . $event->getStartDate()->format('H:i'));
        $this->assertEmailTextBodyContains($emailParticipant, 'Lieu de rendez-vous : Hotel de ville');

        $this->assertEmailHtmlBodyContains($emailParticipant, 'accepté(e)');
        $this->assertEmailHtmlBodyContains($emailParticipant, '<b>Heure de rendez-vous :</b> ' . $event->getStartDate()->format('H:i'));
        $this->assertEmailHtmlBodyContains($emailParticipant, '<b>Lieu de rendez-vous :</b> Hotel de ville');
    }

    public function testDemandeInscriptionSansMessageNePrevientQueCeuxQuiVeulentChaqueDemande(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        // createEvent inscrit l'organisateur comme encadrant de la sortie
        $organisateur = $this->signup();
        $organisateur->setAlertToutesDemandesInscription(false);
        $event = $this->createSortiePubliee($organisateur);
        $encadrant = $this->signup();
        $event->addParticipation($encadrant, EventParticipation::ROLE_ENCADRANT, EventParticipation::STATUS_VALIDE);
        $coencadrant = $this->signup();
        $coencadrant->setAlertToutesDemandesInscription(false);
        $event->addParticipation($coencadrant, EventParticipation::ROLE_COENCADRANT, EventParticipation::STATUS_VALIDE);
        $em->flush();

        $this->demanderInscription($event, $this->signup());

        $emails = $this->emailsDemandeInscription();
        $this->assertCount(1, $emails);
        $this->assertSame([$encadrant->getEmail()], $this->destinataires($emails[0]));
        $this->assertStringNotContainsString('[Message]', $emails[0]->getSubject());
        $this->assertEmailHtmlBodyContains($emails[0], '/profil/alertes#demandes-inscription');
        $this->assertEmailTextBodyContains($emails[0], '/profil/alertes#demandes-inscription');
    }

    public function testDemandeInscriptionAvecMessagePrevientToutLEncadrementAvecMentionDansLObjet(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $organisateur = $this->signup();
        $organisateur->setAlertToutesDemandesInscription(false);
        $event = $this->createSortiePubliee($organisateur);
        $encadrant = $this->signup();
        $encadrant->setAlertToutesDemandesInscription(false);
        $event->addParticipation($encadrant, EventParticipation::ROLE_ENCADRANT, EventParticipation::STATUS_VALIDE);
        $em->flush();

        $this->demanderInscription($event, $this->signup(), "  Pas de crampons, est-ce critique ?\n ");

        $emails = $this->emailsDemandeInscription();
        $this->assertCount(1, $emails);
        $attendus = [$organisateur->getEmail(), $encadrant->getEmail()];
        sort($attendus);
        $this->assertSame($attendus, $this->destinataires($emails[0]));
        $this->assertEmailHeaderSame($emails[0], 'Subject', sprintf(
            '[Message][%s][1 nouvelle demande] Préinscription à %s du %s',
            $event->getCommission()->getTitle(),
            $event->getTitre(),
            $event->getStartDate()->format('d/m/Y'),
        ));
        // message sans les espaces autour
        $this->assertEmailTextBodyContains($emails[0], 'Message : Pas de crampons, est-ce critique ?' . "\n");
    }

    public function testDemandeInscriptionSansMessageEnvoyeeUneSeuleFoisALOrganisateurQuiEncadre(): void
    {
        // réglage par défaut : un e-mail pour chaque demande
        $organisateur = $this->signup();
        $event = $this->createSortiePubliee($organisateur);

        $this->demanderInscription($event, $this->signup());

        $emails = $this->emailsDemandeInscription();
        $this->assertCount(1, $emails);
        $this->assertSame([$organisateur->getEmail()], $this->destinataires($emails[0]));
        $this->assertStringStartsWith(sprintf('[%s]', $event->getCommission()->getTitle()), $emails[0]->getSubject());
    }

    #[DataProvider('provideMessageVide')]
    public function testDemandeInscriptionAvecUnMessageVideNEstPasEnvoyeeAQuiNeVeutQueLesMessages(string $message): void
    {
        $organisateur = $this->signup();
        $organisateur->setAlertToutesDemandesInscription(false);
        $event = $this->createSortiePubliee($organisateur);

        $participant = $this->signup();
        $this->demanderInscription($event, $participant, $message);

        $this->assertSame([], $this->emailsDemandeInscription());
        // le participant reçoit toujours la confirmation de sa demande
        $this->assertCount(1, $this->getMailerMessages());
        $this->assertSame([$participant->getEmail()], $this->destinataires($this->getMailerMessages()[0]));
    }

    public static function provideMessageVide(): iterable
    {
        yield 'espaces et retour à la ligne' => ["  \n "];
        yield 'espaces insécables' => ["\u{a0}\u{202f} \u{a0}"];
    }

    public function testDemandeInscriptionAvecLeMessage0EstUnMessage(): void
    {
        // « 0 » est faux pour un test de vérité en PHP comme en Twig, mais c'est bien un message
        $organisateur = $this->signup();
        $organisateur->setAlertToutesDemandesInscription(false);
        $event = $this->createSortiePubliee($organisateur);

        $this->demanderInscription($event, $this->signup(), ' 0 ');

        $emails = $this->emailsDemandeInscription();
        $this->assertCount(1, $emails);
        $this->assertSame([$organisateur->getEmail()], $this->destinataires($emails[0]));
        $this->assertStringStartsWith('[Message]', $emails[0]->getSubject());
        $this->assertEmailHtmlBodyContains($emails[0], '<b>Message :</b> 0');
        $this->assertEmailTextBodyContains($emails[0], 'Message : 0' . "\n");
    }

    #[DataProvider('provideReglageDemandesInscription')]
    public function testClocheDuReglageDesDemandesInscriptionPourLOrganisateur(bool $toutesLesDemandes, string $cloche, string $infobulle): void
    {
        $organisateur = $this->signup();
        $organisateur->setAlertToutesDemandesInscription($toutesLesDemandes);
        $event = $this->createSortiePubliee($organisateur);
        $this->signin($organisateur);

        $crawler = $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);

        $lien = $crawler->filter('.sortie-actions a.cloche-demandes-inscription');
        $this->assertCount(1, $lien);
        $this->assertSame('/profil/alertes#demandes-inscription', $lien->attr('href'));
        $this->assertSame($cloche, $lien->text());
        $this->assertStringStartsWith($infobulle, $lien->attr('data-infobulle'));
        $this->assertStringContainsString("«\u{a0}Mes alertes\u{a0}»", $lien->attr('data-infobulle'));
        $this->assertSame($lien->attr('data-infobulle'), $lien->attr('aria-label'));
    }

    public static function provideReglageDemandesInscription(): iterable
    {
        // la première phrase dit ce que l'on reçoit ; un retour à la ligne la sépare de la seconde (comment changer)
        yield 'chaque demande' => [true, '🔔', "Vous recevez un e-mail pour chaque demande d'inscription à cette sortie.\nPour ne recevoir"];
        yield 'seulement avec un message' => [false, '🔕', "Vous ne recevez un e-mail que pour les demandes d'inscription accompagnées d'un message.\nPour les recevoir toutes"];
    }

    public function testClocheDuReglageDesDemandesInscriptionPourUnCoencadrant(): void
    {
        $event = $this->createSortiePubliee($this->signup());
        $coencadrant = $this->signup();
        $event->addParticipation($coencadrant, EventParticipation::ROLE_COENCADRANT, EventParticipation::STATUS_VALIDE);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->signin($coencadrant);

        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorExists('a.cloche-demandes-inscription');
    }

    public function testPasDeClochePourUnParticipant(): void
    {
        $event = $this->createSortiePubliee($this->signup());
        $participant = $this->signup();
        $event->addParticipation($participant, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->signin($participant);

        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorNotExists('.cloche-demandes-inscription');
    }

    public function testPasDeClocheSurUneSortieAnnulee(): void
    {
        $organisateur = $this->signup();
        $event = $this->createSortiePubliee($organisateur);
        $event->setCancelled(true);
        $event->setCancelledWho($organisateur);
        $event->setCancellationDate(new \DateTimeImmutable());
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->signin($organisateur);

        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorNotExists('.cloche-demandes-inscription');
    }

    private function createSortiePubliee(User $organisateur): Evt
    {
        $event = $this->createEvent($organisateur);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($organisateur);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $event;
    }

    private function demanderInscription(Evt $event, User $participant, string $message = ''): void
    {
        $this->signin($participant);
        $this->client->request('POST', sprintf('/sortie/%d/rejoindre', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'join_event'),
            'confirm' => 'on',
            'message' => $message,
        ]);
        $this->assertResponseStatusCodeSame(302);
    }

    /** @return Email[] les e-mails de demande d'inscription envoyés à l'organisateur et à l'encadrement */
    private function emailsDemandeInscription(): array
    {
        return array_values(array_filter(
            $this->getMailerMessages(),
            static fn ($email) => $email instanceof Email
                && 1 === preg_match('/\[\d+ nouvelles? demandes?\] Préinscription à/', $email->getSubject()),
        ));
    }

    /** @return string[] adresses des destinataires (to et bcc), triées */
    private function destinataires(Email $email): array
    {
        $adresses = array_map(
            static fn (Address $adresse) => $adresse->getAddress(),
            array_merge($email->getTo(), $email->getBcc()),
        );
        sort($adresses);

        return $adresses;
    }

    public function testSortieUpdateInscriptionsRefuse()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $participant = $this->signup();

        $participation = new EventParticipation($event, $participant, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_NON_CONFIRME);
        self::getContainer()->get(EntityManagerInterface::class)->persist($participation);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::getContainer()->get(EntityManagerInterface::class)->refresh($event);

        $this->signin($userOwner);
        $this->addAttribute($userOwner, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());

        // Update status to refuse
        $this->client->request('POST', sprintf('/sortie/%d/update-inscriptions', $event->getId()), [
            'csrf_token_inscriptions' => $this->generateCsrfToken($this->client, 'sortie_update_inscriptions'),
            'id_evt_join' => [$participation->getId()],
            'status_evt_join_' . $participation->getId() => EventParticipation::STATUS_REFUSE,
            'role_evt_join_' . $participation->getId() => EventParticipation::ROLE_INSCRIT,
        ]);

        $this->assertResponseStatusCodeSame(302);

        // Check email
        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);

        $this->assertEmailHeaderSame($emails[0], 'To', sprintf('%s <%s>', $participant->getNickname(), $participant->getEmail()));
        $this->assertEmailHeaderSame($emails[0], 'Subject', '[' . $event->getCommission()->getTitle() . '][Refusée] Votre demande d\'inscription à ' . $event->getTitre() . ' du ' . $event->getStartDate()->format('d/m/Y'));
        $this->assertEmailTextBodyContains($emails[0], 'déclinée');
        $this->assertEmailHtmlBodyContains($emails[0], 'déclinée');
    }

    public function testSortieUpdateInscriptionsAbsent()
    {
        $userOwner = $this->signup();
        $event = $this->createEvent($userOwner);
        $participant = $this->signup();

        $participation = new EventParticipation($event, $participant, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        self::getContainer()->get(EntityManagerInterface::class)->persist($participation);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::getContainer()->get(EntityManagerInterface::class)->refresh($event);

        $this->signin($userOwner);
        $this->addAttribute($userOwner, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());

        // Update status to absent
        $this->client->request('POST', sprintf('/sortie/%d/update-inscriptions', $event->getId()), [
            'csrf_token_inscriptions' => $this->generateCsrfToken($this->client, 'sortie_update_inscriptions'),
            'id_evt_join' => [$participation->getId()],
            'status_evt_join_' . $participation->getId() => EventParticipation::STATUS_ABSENT,
            'role_evt_join_' . $participation->getId() => EventParticipation::ROLE_INSCRIT,
        ]);

        $this->assertResponseStatusCodeSame(302);

        // Check email
        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);

        $this->assertEmailHeaderSame($emails[0], 'To', sprintf('%s <%s>', $participant->getNickname(), $participant->getEmail()));
        $this->assertEmailHeaderSame($emails[0], 'Reply-To', sprintf('"%s" <%s>', $userOwner->getEmail(), $userOwner->getEmail()));
        $this->assertEmailHeaderSame($emails[0], 'Subject', '[' . $event->getCommission()->getTitle() . '][Absent] ' . $event->getTitre() . ' du ' . $event->getStartDate()->format('d/m/Y'));
        $this->assertEmailTextBodyContains($emails[0], 'absent à la sortie');
        $this->assertEmailHtmlBodyContains($emails[0], 'absent à la sortie');
    }

    /**
     * Test that a user with a submitted expense report can see the form
     * even if the event is past the 120-day deadline.
     */
    public function testExpenseReportFormVisibleForSubmittedReportPastDeadline()
    {
        $user = $this->signup();
        $this->signin($user);
        $this->addAttribute($user, UserAttr::ENCADRANT, 'commission:*');

        $event = $this->createPastEvent($user);
        $this->createExpenseReport($event, $user, ExpenseReportStatusEnum::SUBMITTED);

        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);

        // The Vue expense report form should be included
        $this->assertSelectorExists('#expense-report-form');
    }

    /**
     * Test that a user with an approved expense report can see the form
     * even if the event is past the 120-day deadline.
     */
    public function testExpenseReportFormVisibleForApprovedReportPastDeadline()
    {
        $user = $this->signup();
        $this->signin($user);
        $this->addAttribute($user, UserAttr::ENCADRANT, 'commission:*');

        $event = $this->createPastEvent($user);
        $this->createExpenseReport($event, $user, ExpenseReportStatusEnum::APPROVED);

        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);

        // The Vue expense report form should be included
        $this->assertSelectorExists('#expense-report-form');
    }

    /**
     * Test that a user with an accounted expense report can see the form
     * even if the event is past the 120-day deadline.
     */
    public function testExpenseReportFormVisibleForAccountedReportPastDeadline()
    {
        $user = $this->signup();
        $this->signin($user);
        $this->addAttribute($user, UserAttr::ENCADRANT, 'commission:*');

        $event = $this->createPastEvent($user);
        $this->createExpenseReport($event, $user, ExpenseReportStatusEnum::ACCOUNTED);

        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);

        // The Vue expense report form should be included
        $this->assertSelectorExists('#expense-report-form');
    }

    /**
     * Test that a user with a draft expense report cannot see the form
     * if the event is past the 120-day deadline.
     */
    public function testExpenseReportFormNotVisibleForDraftReportPastDeadline()
    {
        $user = $this->signup();
        $this->signin($user);
        $this->addAttribute($user, UserAttr::ENCADRANT, 'commission:*');

        $event = $this->createPastEvent($user);
        $this->createExpenseReport($event, $user, ExpenseReportStatusEnum::DRAFT);

        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);

        // The Vue expense report form should NOT be included (draft is not viewable past cutoff)
        $this->assertSelectorNotExists('#expense-report-form');
    }

    /**
     * Test that a user with a rejected expense report cannot see the form
     * if the event is past the 120-day deadline.
     */
    public function testExpenseReportFormNotVisibleForRejectedReportPastDeadline()
    {
        $user = $this->signup();
        $this->signin($user);
        $this->addAttribute($user, UserAttr::ENCADRANT, 'commission:*');

        $event = $this->createPastEvent($user);
        $this->createExpenseReport($event, $user, ExpenseReportStatusEnum::REJECTED);

        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);

        // The Vue expense report form should NOT be included (rejected is not viewable past cutoff)
        $this->assertSelectorNotExists('#expense-report-form');
    }

    /**
     * Test that a user without any expense report cannot see the form
     * if the event is past the 120-day deadline.
     */
    public function testExpenseReportFormNotVisibleWithoutReportPastDeadline()
    {
        $user = $this->signup();
        $this->signin($user);
        $this->addAttribute($user, UserAttr::ENCADRANT, 'commission:*');

        $event = $this->createPastEvent($user);
        // No expense report created

        $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);

        // The Vue expense report form should NOT be included (no report, past cutoff)
        $this->assertSelectorNotExists('#expense-report-form');
    }

    /**
     * Helper method to create a past event (ended more than 120 days ago).
     */
    protected function createPastEvent($user): Evt
    {
        $em = $this->getContainer()->get('doctrine')->getManager();
        $commission = $this->createCommission();

        // Create an event that ended 2 years ago (definitely past the 120-day deadline)
        $event = new Evt(
            $user,
            $commission,
            'Sortie passée',
            'sortie-passee-' . bin2hex(random_bytes(4)),
            new \DateTimeImmutable('-2 years -10 days'),
            new \DateTimeImmutable('-2 years -9 days'),
            'Hotel de ville',
            12,
            2,
            'Une sortie passée',
            12,
            12,
            new \DateTimeImmutable('-2 years -20 days')
        );
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($user);
        $event->setStatusLegal(Evt::STATUS_LEGAL_VALIDE);
        $event->setStatusLegalWho($user);
        $event->addParticipation($user, EventParticipation::ROLE_ENCADRANT, EventParticipation::STATUS_VALIDE);
        $em->persist($event);
        $em->flush();

        return $event;
    }

    /**
     * Test that the expense report form is displayed when the event has been
     * legally validated by the president and the 120-day deadline is still open.
     */
    public function testExpenseReportFormVisibleWhenLegalStatusValidated()
    {
        $user = $this->signup();
        $this->signin($user);
        $this->addAttribute($user, UserAttr::ENCADRANT, 'commission:*');

        $event = $this->createFinishedEvent($user);

        $crawler = $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);

        // The Vue expense report form should be included
        $this->assertSelectorExists('#expense-report-form');
        $this->assertStringNotContainsString('pas été validée par le président', $crawler->text());
    }

    /**
     * Test that the expense report form is NOT displayed when the legal
     * validation of the event has been refused by the president.
     */
    public function testExpenseReportFormNotVisibleWhenLegalStatusRefused()
    {
        $user = $this->signup();
        $this->signin($user);
        $this->addAttribute($user, UserAttr::ENCADRANT, 'commission:*');

        $event = $this->createFinishedEvent($user);
        $event->setStatusLegal(Evt::STATUS_LEGAL_REFUSE);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $crawler = $this->client->request('GET', sprintf('/sortie/%s-%s.html', $event->getCode(), $event->getId()));
        $this->assertResponseStatusCodeSame(200);

        // The Vue expense report form should NOT be included (the event is not legally validated)
        $this->assertSelectorNotExists('#expense-report-form');
        $this->assertStringContainsString('pas été validée par le président', $crawler->text());
    }

    /**
     * Helper method to create an event that ended recently, so that the
     * 120-day deadline for expense reports is still open.
     */
    protected function createFinishedEvent($user): Evt
    {
        $em = $this->getContainer()->get('doctrine')->getManager();
        $commission = $this->createCommission();

        // Create an event that ended 9 days ago (within the 120-day deadline)
        $event = new Evt(
            $user,
            $commission,
            'Sortie terminée',
            'sortie-terminee-' . bin2hex(random_bytes(4)),
            new \DateTimeImmutable('-10 days'),
            new \DateTimeImmutable('-9 days'),
            'Hotel de ville',
            12,
            2,
            'Une sortie terminée',
            12,
            12,
            new \DateTimeImmutable('-20 days')
        );
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($user);
        $event->setStatusLegal(Evt::STATUS_LEGAL_VALIDE);
        $event->setStatusLegalWho($user);
        $event->addParticipation($user, EventParticipation::ROLE_ENCADRANT, EventParticipation::STATUS_VALIDE);
        $em->persist($event);
        $em->flush();

        return $event;
    }

    public function testMethodologieBilanCarboneIsPubliclyAccessible(): void
    {
        $this->client->request('GET', '/sorties/methodologie-bilan-carbone');
        $this->assertResponseStatusCodeSame(200);
        $this->assertSelectorTextContains('h1.page-h1', 'Calcul du bilan carbone des sorties');

        // Sans son bloc CMS, la page s'affiche vide sans lever d'erreur.
        $this->assertSelectorTextContains('#methodologie-bilan-carbone', '281 g/km/véhicule');
    }

    /**
     * Le bilan carbone est figé sur le nombre max de places prévues (ngensMax), pas
     * sur les inscrits réels. Ajouter un participant ne doit donc rien recalculer.
     * Décision Jacob Carbonel : éviter les valeurs très élevées à l'ouverture des
     * inscriptions et la fluctuation à chaque join.
     */
    public function testManualAddDoesNotChangeCarbonCost(): void
    {
        $em = $this->getContainer()->get('doctrine')->getManager();
        $helper = $this->getContainer()->get(CarbonCostHelper::class);

        $organizer = $this->signup();
        $this->signin($organizer);
        $this->addAttribute($organizer, UserAttr::ENCADRANT, 'commission:*');

        $event = $this->createEvent($organizer);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($organizer);
        $event->setModeTransport(TransportModeEnum::THERMIC_CARPOOLING);
        $event->setNbVehicules(1);
        $event->setNbKm(100.0);
        $helper->updateForEvent($event);
        $em->flush();

        // ngensMax=12 (cf. WebTestCase::createEvent), 100 km × 219 g/km × 1 véhicule = 21900 ;
        // perPerson = 21900 / 12 = 1825.
        $this->assertSame(21900.0, $event->getCoutCarbone());
        $this->assertSame(1825.0, $event->getCoutCarbonePerPerson());

        // Ajout manuel d'un second participant via /ajouter-manuel
        $other = $this->signup();
        $this->client->request('POST', sprintf('/ajouter-manuel/%d', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'event_manual_add'),
            'id_user' => [$other->getId()],
            'role_evt_join' => [EventParticipation::ROLE_MANUEL],
            'civ_user' => [''],
            'lastname_user' => [$other->getLastname()],
            'firstname_user' => [$other->getFirstname()],
        ]);

        $em->refresh($event);

        $this->assertSame(21900.0, $event->getCoutCarbone(), 'total inchangé par une inscription');
        $this->assertSame(1825.0, $event->getCoutCarbonePerPerson(), 'perPerson inchangé par une inscription');
    }

    /**
     * Symétrique : le retrait d'un participant ne doit pas modifier le bilan
     * (figé sur ngensMax).
     */
    public function testRemoveParticipantDoesNotChangeCarbonCost(): void
    {
        $em = $this->getContainer()->get('doctrine')->getManager();
        $helper = $this->getContainer()->get(CarbonCostHelper::class);

        $organizer = $this->signup();
        $this->signin($organizer);
        $this->addAttribute($organizer, UserAttr::ENCADRANT, 'commission:*');

        $event = $this->createEvent($organizer);
        $event->setModeTransport(TransportModeEnum::THERMIC_CARPOOLING);
        $event->setNbVehicules(1);
        $event->setNbKm(100.0);

        $other = $this->signup();
        $event->addParticipation($other, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        $helper->updateForEvent($event);
        $em->flush();

        // 21900 / 12 = 1825 (toujours basé sur ngensMax, pas sur les 2 inscrits)
        $this->assertSame(1825.0, $event->getCoutCarbonePerPerson());

        $otherParticipation = $event->getParticipation($other);

        // Le voter PARTICIPANT_ANNULATION n'autorise que le titulaire à retirer
        // sa propre participation (auto-désinscription).
        $this->signin($other);

        $this->client->request('POST', sprintf('/sortie/remove-participant/%d', $otherParticipation->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'remove_participant'),
        ]);

        $em->refresh($event);

        $this->assertSame(1825.0, $event->getCoutCarbonePerPerson(), 'perPerson inchangé par un retrait');
    }

    public function testDesinscriptionPrevientLOrganisateurNonEncadrantEtLEncadrement(): void
    {
        $em = $this->getContainer()->get('doctrine')->getManager();

        $organisateur = $this->signup();
        $event = $this->createEvent($organisateur);
        // l'organisateur n'encadre pas : il est seulement bénévole d'encadrement
        $event->getParticipation($organisateur)->setRole(EventParticipation::ROLE_BENEVOLE);
        $encadrant = $this->signup();
        $event->addParticipation($encadrant, EventParticipation::ROLE_ENCADRANT, EventParticipation::STATUS_VALIDE);
        $participant = $this->signup();
        $event->addParticipation($participant, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        $em->flush();

        $this->seDesinscrire($event, $participant);

        $destinataires = array_map(
            fn ($email) => $email->getTo()[0]->getAddress(),
            $this->getMailerMessages(),
        );
        sort($destinataires);
        $attendus = [$organisateur->getEmail(), $encadrant->getEmail()];
        sort($attendus);
        $this->assertSame($attendus, $destinataires);

        $email = $this->getMailerMessages()[0];
        $this->assertEmailHeaderSame($email, 'Subject', sprintf(
            '[%s][Désinscription] %s %s pour %s du %s',
            $event->getCommission()->getTitle(),
            $participant->getFirstname(),
            $participant->getLastname(),
            $event->getTitre(),
            $event->getStartDate()->format('d/m/Y'),
        ));
    }

    public function testDesinscriptionPrevientUneSeuleFoisLOrganisateurEncadrant(): void
    {
        $em = $this->getContainer()->get('doctrine')->getManager();

        // createEvent inscrit l'organisateur comme encadrant de la sortie
        $organisateur = $this->signup();
        $event = $this->createEvent($organisateur);
        $participant = $this->signup();
        $event->addParticipation($participant, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_NON_CONFIRME);
        $em->flush();

        $this->seDesinscrire($event, $participant);

        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);
        $this->assertSame($organisateur->getEmail(), $emails[0]->getTo()[0]->getAddress());
    }

    public function testDesinscriptionDUneParticipationRefuseeNePrevientPersonne(): void
    {
        $em = $this->getContainer()->get('doctrine')->getManager();

        $organisateur = $this->signup();
        $event = $this->createEvent($organisateur);
        $participant = $this->signup();
        $event->addParticipation($participant, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_REFUSE);
        $em->flush();

        $this->seDesinscrire($event, $participant);

        $this->assertCount(0, $this->getMailerMessages());
    }

    private function seDesinscrire(Evt $event, User $participant): void
    {
        $this->signin($participant);
        $this->client->request('POST', sprintf('/sortie/remove-participant/%d', $event->getParticipation($participant)->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'remove_participant'),
        ]);
        $this->assertResponseStatusCodeSame(302);
    }

    /**
     * Symétrique : valider une inscription en attente ne doit rien recalculer.
     */
    public function testUpdateInscriptionsDoesNotChangeCarbonCost(): void
    {
        $em = $this->getContainer()->get('doctrine')->getManager();
        $helper = $this->getContainer()->get(CarbonCostHelper::class);

        $organizer = $this->signup();
        $this->signin($organizer);
        $this->addAttribute($organizer, UserAttr::ENCADRANT, 'commission:*');

        $event = $this->createEvent($organizer);
        $event->setModeTransport(TransportModeEnum::THERMIC_CARPOOLING);
        $event->setNbVehicules(1);
        $event->setNbKm(100.0);

        $pending = $this->signup();
        $pendingParticipation = $event->addParticipation($pending, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_NON_CONFIRME);
        $helper->updateForEvent($event);
        $em->flush();

        $this->assertSame(1825.0, $event->getCoutCarbonePerPerson());

        $this->client->request('POST', sprintf('/sortie/%d/update-inscriptions', $event->getId()), [
            'csrf_token_inscriptions' => $this->generateCsrfToken($this->client, 'sortie_update_inscriptions'),
            'id_evt_join' => [(string) $pendingParticipation->getId()],
            'status_evt_join_' . $pendingParticipation->getId() => (string) EventParticipation::STATUS_VALIDE,
        ]);

        $em->refresh($event);

        $this->assertSame(1825.0, $event->getCoutCarbonePerPerson(), 'perPerson inchangé par la validation');
    }

    /**
     * Renvoyer le formulaire d'inscription sans recocher un affilié déjà inscrit
     * (ou candidat) ne doit pas le désinscrire.
     */
    public function testJoinNeDesinscritPasUnAffilieNonCoche(): void
    {
        $organizer = $this->signup();
        $event = $this->createPublishedEvent($organizer);
        [$referent, $affilie] = $this->createReferentEtAffilie();
        $event->addParticipation($affilie, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_NON_CONFIRME);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $this->signin($referent);
        $this->client->request('POST', sprintf('/sortie/%d/rejoindre', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'join_event'),
            'confirm' => 'on',
            'filiations' => 'on',
            'id_user_filiation' => [(string) $referent->getId()],
            'message' => '',
        ]);

        $this->assertResponseRedirects(sprintf('/sortie/%s-%d.html', $event->getCode(), $event->getId()));
        $this->assertNotNull($this->findParticipation($event, $affilie), 'l\'affilié non coché reste inscrit');
        $this->assertNotNull($this->findParticipation($event, $referent), 'le référent coché est inscrit');
    }

    public function testJoinSansNouvelInscritNeNotifiePersonne(): void
    {
        $organizer = $this->signup();
        $event = $this->createPublishedEvent($organizer);
        [$referent, $affilie] = $this->createReferentEtAffilie();
        $event->addParticipation($referent, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        $event->addParticipation($affilie, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $this->signin($referent);
        $this->client->request('POST', sprintf('/sortie/%d/rejoindre', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'join_event'),
            'confirm' => 'on',
            'filiations' => 'on',
            'id_user_filiation' => [(string) $referent->getId()],
            'message' => '',
        ]);

        $this->assertResponseStatusCodeSame(302);
        $this->assertNotNull($this->findParticipation($event, $referent));
        $this->assertNotNull($this->findParticipation($event, $affilie));
        $this->assertCount(0, $this->getMailerMessages());
    }

    public function testReferentDesinscritSonAffilieSansSInscrire(): void
    {
        $organizer = $this->signup();
        $event = $this->createPublishedEvent($organizer);
        [$referent, $affilie] = $this->createReferentEtAffilie();
        $participationAffilie = $event->addParticipation($affilie, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $this->signin($referent);
        $this->client->request('POST', sprintf('/sortie/remove-participant/%d', $participationAffilie->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'remove_participant'),
            'cancel_reason' => 'malade',
        ]);

        $this->assertResponseStatusCodeSame(302);
        $this->assertNull($this->findParticipation($event, $affilie), 'l\'affilié est désinscrit');
        $this->assertNull($this->findParticipation($event, $referent), 'le référent ne se retrouve pas inscrit');

        // l'encadrement est averti, comme pour une désinscription par l'adhérent lui-même
        $emails = $this->getMailerMessages();
        $this->assertCount(1, $emails);
        $this->assertEmailHeaderSame($emails[0], 'To', sprintf('%s <%s>', $organizer->getNickname(), $organizer->getEmail()));
        $this->assertEmailTextBodyContains($emails[0], sprintf('annulée par %s', $referent->getFullName()));
        $this->assertEmailTextBodyContains($emails[0], 'malade');
    }

    public function testAdherentNePeutPasDesinscrireUnAdherentQuiNEstPasSonAffilie(): void
    {
        $organizer = $this->signup();
        $event = $this->createPublishedEvent($organizer);
        $participant = $this->signup();
        $participation = $event->addParticipation($participant, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $this->signin($this->signup());
        $this->client->request('POST', sprintf('/sortie/remove-participant/%d', $participation->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'remove_participant'),
        ]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->findParticipation($event, $participant));
    }

    public function testPageSortieProposeLaDesinscriptionDeLAffilie(): void
    {
        $organizer = $this->signup();
        $event = $this->createPublishedEvent($organizer);
        [$referent, $affilie] = $this->createReferentEtAffilie();
        $participationAffilie = $event->addParticipation($affilie, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $this->signin($referent);
        $crawler = $this->client->request('GET', sprintf('/sortie/%s-%d.html', $event->getCode(), $event->getId()));

        $this->assertResponseIsSuccessful();
        // un formulaire d'annulation dédié à l'affilié
        $form = $crawler->filter(sprintf('#inscription-annuler-affilie-%d form', $affilie->getId()));
        $this->assertCount(1, $form);
        $this->assertSame(sprintf('/sortie/remove-participant/%d', $participationAffilie->getId()), $form->attr('action'));
        // dans le formulaire d'inscription, l'affilié déjà inscrit n'est plus envoyé
        $caseAffilie = $crawler->filter(sprintf('#filiation_id_user_%d', $affilie->getId()));
        $this->assertSame('disabled', $caseAffilie->attr('disabled'));
        $this->assertNull($caseAffilie->attr('name'));
        // la ligne est grisée et une aide indique comment désinscrire
        $this->assertSame('off', $crawler->filter(sprintf('label[for="filiation_id_user_%d"]', $affilie->getId()))->attr('class'));
        $this->assertNull($crawler->filter(sprintf('label[for="filiation_id_user_%d"]', $referent->getId()))->attr('class'), 'le référent non inscrit reste cochable');
        $this->assertSelectorTextContains('#aide-desinscription', 'ne peuvent pas être décochées');
    }

    /**
     * Mêmes rôles que pour sa propre participation : un coencadrant ou un bénévole
     * d'encadrement validé peut être désinscrit, pas un encadrant ni un stagiaire.
     */
    public function testPageSortieDesinscriptionDesAffiliesSelonLeRole(): void
    {
        $organizer = $this->signup();
        $event = $this->createPublishedEvent($organizer);
        [$referent, $coencadrant] = $this->createReferentEtAffilie();
        $benevole = $this->signup()->setCafnumParent($referent->getCafnum());
        $encadrant = $this->signup()->setCafnumParent($referent->getCafnum());
        $stagiaire = $this->signup()->setCafnumParent($referent->getCafnum());
        $event->addParticipation($coencadrant, EventParticipation::ROLE_COENCADRANT, EventParticipation::STATUS_VALIDE);
        $event->addParticipation($benevole, EventParticipation::ROLE_BENEVOLE, EventParticipation::STATUS_VALIDE);
        $event->addParticipation($encadrant, EventParticipation::ROLE_ENCADRANT, EventParticipation::STATUS_VALIDE);
        $event->addParticipation($stagiaire, EventParticipation::ROLE_STAGIAIRE, EventParticipation::STATUS_VALIDE);
        $this->getContainer()->get('doctrine')->getManager()->flush();

        $this->signin($referent);
        $this->client->request('GET', sprintf('/sortie/%s-%d.html', $event->getCode(), $event->getId()));

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists(sprintf('#inscription-annuler-affilie-%d form', $coencadrant->getId()));
        $this->assertSelectorExists(sprintf('#inscription-annuler-affilie-%d form', $benevole->getId()));
        $this->assertSelectorNotExists(sprintf('#inscription-annuler-affilie-%d', $encadrant->getId()));
        $this->assertSelectorNotExists(sprintf('#inscription-annuler-affilie-%d', $stagiaire->getId()));
    }

    public function testPageSortieSansInscritNAffichePasLAideDeDesinscription(): void
    {
        $organizer = $this->signup();
        $event = $this->createPublishedEvent($organizer);
        [$referent] = $this->createReferentEtAffilie();

        $this->signin($referent);
        $this->client->request('GET', sprintf('/sortie/%s-%d.html', $event->getCode(), $event->getId()));

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists(sprintf('#filiation_id_user_%d[name]', $referent->getId()));
        $this->assertSelectorNotExists('#aide-desinscription');
    }

    protected function createPublishedEvent($organizer): Evt
    {
        $event = $this->createEvent($organizer);
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($organizer);
        $event->setJoinStartDate(new \DateTimeImmutable('-1 day'));
        $this->getContainer()->get('doctrine')->getManager()->flush();

        return $event;
    }

    /** @return User[] le référent puis son affilié */
    protected function createReferentEtAffilie(): array
    {
        $referent = $this->signup();
        $affilie = $this->signup()->setCafnumParent($referent->getCafnum());
        $this->getContainer()->get('doctrine')->getManager()->flush();

        return [$referent, $affilie];
    }

    protected function findParticipation(Evt $event, User $user): ?EventParticipation
    {
        return $this->getContainer()->get('doctrine')->getManager()
            ->getRepository(EventParticipation::class)
            ->findOneBy(['evt' => $event, 'user' => $user]);
    }

    /**
     * Helper method to create an expense report for testing.
     */
    protected function createExpenseReport(Evt $event, $user, ExpenseReportStatusEnum $status): ExpenseReport
    {
        $em = $this->getContainer()->get('doctrine')->getManager();

        $expenseReport = new ExpenseReport();
        $expenseReport->setEvent($event);
        $expenseReport->setUser($user);
        $expenseReport->setStatus($status);
        $expenseReport->setRefundRequired(true);

        $em->persist($expenseReport);
        $em->flush();

        return $expenseReport;
    }

    /**
     * Sortie publiée avec un inscrit ; son organisateur, encadrant de la commission, est connecté.
     *
     * @return array{Evt, User, User} la sortie, son organisateur et l'inscrit
     */
    private function sortiePublieeAvecUnInscrit(): array
    {
        $organisateur = $this->signup();
        $event = $this->createEvent($organisateur);
        $this->addAttribute($organisateur, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());
        $inscrit = $this->signup();
        $event->addParticipation($inscrit, EventParticipation::ROLE_INSCRIT, EventParticipation::STATUS_VALIDE);
        // valeurs que le formulaire de modification accepte
        $event->setTitre('Escalade du Grand Som');
        $event->setPlace('69001 Lyon 1er Arrondissement');
        $event->setStatus(Evt::STATUS_PUBLISHED_VALIDE);
        $event->setStatusWho($organisateur);
        $em = $this->getContainer()->get('doctrine')->getManager();
        $em->flush();

        // rechargée depuis la base : le constructeur de Evt laisse des propriétés non initialisées
        // que le formulaire de modification lit
        $em->clear();
        $event = $em->find(Evt::class, $event->getId());
        $organisateur = $em->find(User::class, $organisateur->getId());
        $inscrit = $em->find(User::class, $inscrit->getId());

        $this->signin($organisateur);

        return [$event, $organisateur, $inscrit];
    }

    /**
     * Enregistre le formulaire de modification de la sortie, tel qu'il est affiché, avec les champs donnés changés.
     *
     * @param array<string, string> $valeurs valeurs par nom de champ (sans le préfixe « event »)
     */
    private function modifierSortie(Evt $event, array $valeurs): Evt
    {
        $crawler = $this->client->request('GET', sprintf('/modifier-une-sortie/%d', $event->getId()));
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('event_eventSave')->form();
        foreach ($valeurs as $champ => $valeur) {
            $form[sprintf('event[%s]', $champ)] = $valeur;
        }
        $this->client->submit($form);
        $this->assertResponseRedirects();

        return $this->rechargerSortie($event);
    }

    private function validerSortie(Evt $event): Evt
    {
        $validateur = $this->signup();
        $this->addAttribute($validateur, UserAttr::RESPONSABLE_COMMISSION, 'commission:' . $event->getCommission()->getCode());
        $this->signin($validateur);

        $this->client->request('POST', sprintf('/sortie/%d/validate', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'sortie_validate'),
        ]);
        $this->assertResponseRedirects();

        return $this->rechargerSortie($event);
    }

    private function refuserSortie(Evt $event): Evt
    {
        $validateur = $this->signup();
        $this->addAttribute($validateur, UserAttr::RESPONSABLE_COMMISSION, 'commission:' . $event->getCommission()->getCode());
        $this->signin($validateur);

        $this->client->request('POST', sprintf('/sortie/%d/refus', $event->getId()), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'sortie_refus'),
            'msg' => 'Lieu de départ à revoir',
        ]);
        $this->assertResponseRedirects();

        return $this->rechargerSortie($event);
    }

    private function rechargerSortie(Evt $event): Evt
    {
        $em = $this->getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->find(Evt::class, $event->getId());
    }

    /**
     * @return list<RawMessage>
     */
    private function emailsEnvoyesA(User $user): array
    {
        return array_values(array_filter(
            $this->getMailerMessages(),
            static fn (RawMessage $email) => $email instanceof Email
                && \in_array($user->getEmail(), array_map(static fn (Address $address) => $address->getAddress(), $email->getTo()), true),
        ));
    }
}
