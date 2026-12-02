<?php

namespace App\Tests\Controller;

use App\Entity\User;
use App\Entity\UserAttr;
use App\Tests\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Formulaire « Contacter » : MAX_MESSAGES_CONTACT_PAR_JOUR messages par expéditeur et par jour.
 */
class QuotaMessagesContactTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string LIMITE_ATTEINTE = 'Vous avez atteint la limite de 5 messages par jour';

    public function testLeQuotaEstCommunATousLesDestinataires(): void
    {
        $this->signin($this->signup());

        foreach (range(1, 5) as $numero) {
            $this->envoyer($this->signup());
            $this->assertCount(1, $this->getMailerMessages(), "message n° $numero");
        }

        $this->envoyer($this->signup());

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $this->getMailerMessages());
        $this->assertSelectorTextContains('.alerte', 'Votre message n\'a pas été envoyé.');
        $this->assertSelectorTextContains('.alerte', self::LIMITE_ATTEINTE);
        // le formulaire reste ouvert, avec le texte saisi, sans bouton d'envoi
        $this->assertFormulaireOuvert();
        $this->assertSame('Un message assez long', $this->client->getCrawler()->filter('#user_contact_message')->text());
        $this->assertSelectorNotExists('input[value="> Envoyer mon message"]');
    }

    public function testLeQuotaEstCommunAuxDeuxFiches(): void
    {
        $expediteur = $this->signup();
        $this->addAttribute($expediteur, UserAttr::PRESIDENT);
        $this->signin($expediteur);
        $destinataire = $this->signup();

        foreach (range(1, 5) as $numero) {
            $this->envoyer($destinataire, 1 === $numero % 2 ? '/fiche-profil/%d' : '/user-full/%d.html');
            $this->assertCount(1, $this->getMailerMessages(), "message n° $numero");
        }

        foreach (['/fiche-profil/%d', '/user-full/%d.html'] as $url) {
            $this->envoyer($destinataire, $url);
            $this->assertCount(0, $this->getMailerMessages(), $url);
        }
    }

    public function testUneFoisLeQuotaAtteintLaFicheAfficheLaLimiteALaPlaceDuFormulaire(): void
    {
        $this->signin($this->signup());
        $destinataire = $this->signup();

        $this->client->request('GET', sprintf('/fiche-profil/%d', $destinataire->getId()));
        $this->assertSelectorExists('form[name="user_contact"]');
        $this->assertSelectorNotExists('.alerte');

        $this->epuiserLeQuota($destinataire);

        $this->client->request('GET', sprintf('/fiche-profil/%d', $this->signup()->getId()));
        $this->assertSelectorTextContains('.alerte', self::LIMITE_ATTEINTE);
        $this->assertSelectorTextNotContains('.alerte', 'n\'a pas été envoyé');
        $this->assertSelectorNotExists('form[name="user_contact"]');
    }

    public function testLeQuotaNEstPasPartageEntreExpediteurs(): void
    {
        $destinataire = $this->signup();
        $this->signin($this->signup());
        $this->epuiserLeQuota($destinataire);

        $this->signin($this->signup());
        $this->envoyer($destinataire);

        $this->assertCount(1, $this->getMailerMessages());
    }

    public function testUnMessageInvalideNeComptePas(): void
    {
        $this->signin($this->signup());
        $destinataire = $this->signup();

        foreach (range(1, 6) as $_) {
            $this->envoyer($destinataire, message: 'court');
            $this->assertCount(0, $this->getMailerMessages());
            $this->assertFormulaireOuvert();
            $this->assertSelectorNotExists('.alerte');
        }

        $this->envoyer($destinataire);

        $this->assertCount(1, $this->getMailerMessages());
    }

    /**
     * Formulaire resté ouvert pendant que le quota s'épuise ailleurs, puis soumis avec une erreur.
     */
    public function testUnMessageInvalideApresLeQuotaGardeLeTexteEtLesErreurs(): void
    {
        $this->signin($this->signup());
        $destinataire = $this->signup();
        $this->epuiserLeQuota($destinataire);

        $this->envoyer($destinataire, message: 'court');

        $this->assertCount(0, $this->getMailerMessages());
        $this->assertSelectorTextContains('.alerte', 'Votre message n\'a pas été envoyé.');
        $this->assertSelectorTextContains('.alerte', self::LIMITE_ATTEINTE);
        $this->assertFormulaireOuvert();
        $this->assertSame('court', $this->client->getCrawler()->filter('#user_contact_message')->text());
        $this->assertSelectorTextContains('#trigger-userinfo', 'au minimum 10 caractères');
        $this->assertSelectorNotExists('input[value="> Envoyer mon message"]');
    }

    public function testLeDernierMessageEnvoyeNeRouvrePasLeFormulaire(): void
    {
        $this->signin($this->signup());
        $this->epuiserLeQuota($this->signup());

        $this->assertSelectorTextContains('.alerte', self::LIMITE_ATTEINTE);
        $this->assertSelectorTextNotContains('.alerte', 'n\'a pas été envoyé');
        $this->assertSelectorNotExists('form[name="user_contact"]');
    }

    /**
     * 23h30 à Paris, c'est encore la veille en UTC : le jour est celui de Paris.
     */
    public function testLeQuotaRepartAMinuitHeureDeParis(): void
    {
        $this->signin($this->signup());
        $destinataire = $this->signup();

        $this->mockTime(new \DateTimeImmutable('2026-07-10 23:30', new \DateTimeZone('Europe/Paris')));
        $this->epuiserLeQuota($destinataire);

        $this->mockTime(new \DateTimeImmutable('2026-07-10 23:59', new \DateTimeZone('Europe/Paris')));
        $this->envoyer($destinataire);
        $this->assertCount(0, $this->getMailerMessages());

        // 22h01 le 10 juillet en UTC
        $this->mockTime(new \DateTimeImmutable('2026-07-11 00:01', new \DateTimeZone('Europe/Paris')));
        $this->epuiserLeQuota($destinataire);
        $this->envoyer($destinataire);
        $this->assertCount(0, $this->getMailerMessages());
    }

    /**
     * Une requête calculée pour la veille peut s'exécuter après le premier envoi du nouveau jour.
     */
    public function testUneRequeteEnRetardDeLaVeilleNeRemetPasLeCompteurAZero(): void
    {
        $this->signin($this->signup());
        $destinataire = $this->signup();
        $veille = new \DateTimeImmutable('2026-07-10 23:59:59', new \DateTimeZone('Europe/Paris'));
        $lendemain = new \DateTimeImmutable('2026-07-11 00:00:01', new \DateTimeZone('Europe/Paris'));

        $this->mockTime($lendemain);
        foreach (range(1, 4) as $numero) {
            $this->envoyer($destinataire);
            $this->assertCount(1, $this->getMailerMessages(), "message n° $numero");
        }

        // comptée sur le nouveau jour, dont elle prend la dernière place
        $this->mockTime($veille);
        $this->envoyer($destinataire);
        $this->assertCount(1, $this->getMailerMessages());

        $this->envoyer($destinataire);
        $this->assertCount(0, $this->getMailerMessages());
        $this->assertSelectorTextContains('.alerte', self::LIMITE_ATTEINTE);

        $this->mockTime($lendemain);
        $this->envoyer($destinataire);
        $this->assertCount(0, $this->getMailerMessages());
    }

    public function testLaLimiteVientDeLaVariableDEnvironnement(): void
    {
        $valeurInitiale = $_ENV['MAX_MESSAGES_CONTACT_PAR_JOUR'];
        $_ENV['MAX_MESSAGES_CONTACT_PAR_JOUR'] = '2';

        try {
            $this->signin($this->signup());
            $destinataire = $this->signup();
            foreach ([1, 1, 0] as $envoisAttendus) {
                $this->envoyer($destinataire);
                $this->assertCount($envoisAttendus, $this->getMailerMessages());
            }
            $this->assertSelectorTextContains('.alerte', 'la limite de 2 messages par jour');
        } finally {
            $_ENV['MAX_MESSAGES_CONTACT_PAR_JOUR'] = $valeurInitiale;
        }
    }

    public function testLEmailGroupeAuxInscritsResteHorsQuota(): void
    {
        $encadrant = $this->signup();
        $event = $this->createEvent($encadrant);
        $this->addAttribute($encadrant, UserAttr::ENCADRANT, 'commission:' . $event->getCommission()->getCode());
        $this->signin($encadrant);
        $this->epuiserLeQuota($this->signup());

        $participationId = $event->getParticipations(null, null)[0]->getId();
        $this->client->request('POST', sprintf('/sortie/%d/contact-participants', $event->getId()), [
            'csrf_token_contact' => $this->generateCsrfToken($this->client, 'contact_participants'),
            'contact_participant' => [$participationId => $participationId],
            'objet' => 'Point de rendez-vous',
            'message' => 'Rendez-vous à 7 h',
        ]);

        $this->assertResponseStatusCodeSame(302);
        $this->assertCount(1, $this->getMailerMessages());
    }

    private function assertFormulaireOuvert(): void
    {
        $style = (string) $this->client->getCrawler()->filter('#trigger-userinfo')->first()->attr('style');
        $this->assertStringNotContainsString('display: none', $style);
    }

    private function epuiserLeQuota(User $destinataire): void
    {
        foreach (range(1, 5) as $numero) {
            $this->envoyer($destinataire);
            $this->assertCount(1, $this->getMailerMessages(), "message n° $numero");
        }
    }

    /**
     * Envoi direct au endpoint, comme le ferait un script : le formulaire n'est plus affiché une fois le quota atteint.
     */
    private function envoyer(User $destinataire, string $url = '/fiche-profil/%d', string $message = 'Un message assez long'): void
    {
        $this->client->request('POST', sprintf($url, $destinataire->getId()), [
            'user_contact' => [
                'objet' => 'Covoiturage',
                'message' => $message,
                'engagement' => '1',
                '_token' => $this->generateCsrfToken($this->client, 'user_contact'),
            ],
        ]);
    }
}
