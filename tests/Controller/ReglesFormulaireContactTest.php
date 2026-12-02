<?php

namespace App\Tests\Controller;

use App\Entity\ContentInline;
use App\Entity\User;
use App\Tests\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * Formulaire « Contacter » : rappel des règles, engagement à respecter la charte éthique et pied du mail reçu.
 * Le lien vers la charte et le destinataire des signalements se règlent dans Admin > Contenus.
 */
class ReglesFormulaireContactTest extends WebTestCase
{
    public function testLeFormulaireRappelleLesReglesEtDemandeLEngagement(): void
    {
        $this->signin($this->signup());

        $this->client->request('GET', sprintf('/fiche-profil/%d', $this->signup()->getId()));

        $this->assertSelectorTextContains('.regles-contact', 'bénévoles');
        $this->assertSelectorExists('input[type="checkbox"]#user_contact_engagement[required]');
        $this->assertSelectorTextContains('.engagement-contact', 'Je m\'engage à respecter la charte éthique du club');
        // Sans adresse renseignée, la charte est citée sans lien
        $this->assertSelectorNotExists('.regles-contact a');
        $this->assertSelectorNotExists('.engagement-contact a');
    }

    public function testLaCharteEstUnLienQuandSonAdresseEstRenseignee(): void
    {
        $this->modifierContenu('charte-ethique-url', 'https://exemple.org/charte-ethique.pdf');
        $this->signin($this->signup());

        $this->client->request('GET', sprintf('/fiche-profil/%d', $this->signup()->getId()));

        $this->assertSelectorExists('.regles-contact a[href="https://exemple.org/charte-ethique.pdf"]');
        $this->assertSelectorExists('.engagement-contact a[href="https://exemple.org/charte-ethique.pdf"]');
    }

    public function testUneAdresseDeCharteNonWebNEstPasUnLien(): void
    {
        $this->modifierContenu('charte-ethique-url', 'javascript:alert(1)');
        $this->signin($this->signup());

        $this->client->request('GET', sprintf('/fiche-profil/%d', $this->signup()->getId()));

        $this->assertSelectorNotExists('.regles-contact a');
        $this->assertSelectorTextContains('.regles-contact', 'la charte éthique du club');
    }

    public function testDepuisUneSortieLeFormulaireRenvoieALaFicheSortie(): void
    {
        $encadrant = $this->signup();
        $event = $this->createEvent($encadrant);
        $this->signin($this->signup());

        $this->client->request('GET', sprintf('/fiche-profil/%d?id_event=%d', $encadrant->getId(), $event->getId()));
        $this->assertSelectorTextContains('.regles-contact', 'vérifie d\'abord les informations de la fiche sortie');

        $this->client->request('GET', sprintf('/fiche-profil/%d', $encadrant->getId()));
        $this->assertSelectorTextNotContains('.regles-contact', 'fiche sortie');
    }

    public function testSansEngagementLeMessageNEstPasEnvoye(): void
    {
        $this->signin($this->signup());
        $destinataire = $this->signup();

        $this->envoyer($destinataire, engagement: false);

        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $this->getMailerMessages());
        $this->assertSelectorTextContains('#trigger-userinfo', 'Coche la case pour t\'engager à respecter la charte éthique du club.');
        $this->assertSame('Un message assez long', $this->client->getCrawler()->filter('#user_contact_message')->text());

        // le message refusé ne compte pas dans le quota du jour
        foreach (range(1, 5) as $numero) {
            $this->envoyer($destinataire);
            $this->assertCount(1, $this->getMailerMessages(), "message n° $numero");
        }
    }

    public function testLeMailRecuIndiqueAQuiSignalerUnAbus(): void
    {
        $this->signin($this->signup());

        $this->envoyer($this->signup());

        $mail = $this->seulMail();
        foreach ([$mail->getHtmlBody(), $mail->getTextBody()] as $corps) {
            $corps = html_entity_decode((string) $corps, \ENT_QUOTES);
            $this->assertStringContainsString('ne respecte pas la charte éthique du club', $corps);
            $this->assertStringContainsString('tu peux le signaler en le transférant à ce contact : la présidence du club.', $corps);
        }
    }

    public function testLeDestinataireDesSignalementsSeRegleDansLesContenus(): void
    {
        $this->modifierContenu('contact-signalement-abus', 'la commission éthique (ethique@exemple.org)');
        $this->signin($this->signup());

        $this->envoyer($this->signup());

        $mail = $this->seulMail();
        $this->assertStringContainsString(
            'tu peux le signaler en le transférant à ce contact : la commission éthique (ethique@exemple.org).',
            html_entity_decode((string) $mail->getTextBody(), \ENT_QUOTES),
        );
    }

    public function testUnDestinataireDesSignalementsVideRevientALaPresidence(): void
    {
        $this->modifierContenu('contact-signalement-abus', '  ');
        $this->signin($this->signup());

        $this->envoyer($this->signup());

        $this->assertStringContainsString(
            'tu peux le signaler en le transférant à ce contact : la présidence du club.',
            html_entity_decode((string) $this->seulMail()->getTextBody(), \ENT_QUOTES),
        );
    }

    private function modifierContenu(string $code, string $contenu): void
    {
        $em = $this->getContainer()->get('doctrine')->getManager();
        $contenuInline = $em->getRepository(ContentInline::class)->findOneBy(['code' => $code]);
        $this->assertInstanceOf(ContentInline::class, $contenuInline, "contenu « $code » créé par la migration");
        $contenuInline->setContenu($contenu);
        $em->flush();
    }

    private function seulMail(): Email
    {
        $mails = $this->getMailerMessages();
        $this->assertCount(1, $mails);
        $this->assertInstanceOf(Email::class, $mails[0]);

        return $mails[0];
    }

    private function envoyer(User $destinataire, bool $engagement = true): void
    {
        $donnees = [
            'objet' => 'Covoiturage',
            'message' => 'Un message assez long',
            '_token' => $this->generateCsrfToken($this->client, 'user_contact'),
        ];
        if ($engagement) {
            $donnees['engagement'] = '1';
        }

        $this->client->request('POST', sprintf('/fiche-profil/%d', $destinataire->getId()), ['user_contact' => $donnees]);
    }
}
