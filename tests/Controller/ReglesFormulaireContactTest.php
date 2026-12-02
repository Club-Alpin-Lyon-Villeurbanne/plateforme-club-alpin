<?php

namespace App\Tests\Controller;

use App\Entity\ContentHtml;
use App\Entity\ContentInline;
use App\Entity\User;
use App\Entity\UserAttr;
use App\Tests\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * Formulaire « Contacter » : encart rédigé par le club, engagement à respecter la charte éthique et pied du mail reçu.
 * L'adresse de la charte se règle dans Admin > Contenus ; les encarts sont des blocs de contenu éditables.
 */
class ReglesFormulaireContactTest extends WebTestCase
{
    public function testLeFormulaireDemandeLEngagementSansEncartParDefaut(): void
    {
        $this->signin($this->signup());

        $this->client->request('GET', sprintf('/fiche-profil/%d', $this->signup()->getId()));

        $this->assertSelectorExists('input[type="checkbox"]#user_contact_engagement[required]');
        $this->assertSelectorTextContains('.engagement-contact', 'Je m\'engage à respecter la charte éthique du club');
        // Sans adresse renseignée, la charte est citée sans lien
        $this->assertSelectorNotExists('.engagement-contact a');
        // Encart vide tant que le club ne l'a pas rédigé
        $encart = $this->client->getCrawler()->filter('#contact-intro-profil')->text();
        $this->assertSame('', trim(str_replace("\u{a0}", ' ', $encart)));
    }

    public function testLaCharteEstUnLienQuandSonAdresseEstRenseignee(): void
    {
        $this->modifierContenu('charte-ethique-url', 'https://exemple.org/charte-ethique.pdf');
        $this->signin($this->signup());

        $this->client->request('GET', sprintf('/fiche-profil/%d', $this->signup()->getId()));

        $this->assertSelectorExists('.engagement-contact a[href="https://exemple.org/charte-ethique.pdf"]');
    }

    public function testUneAdresseDeCharteNonWebNEstPasUnLien(): void
    {
        $this->modifierContenu('charte-ethique-url', 'javascript:alert(1)');
        $this->signin($this->signup());

        $this->client->request('GET', sprintf('/fiche-profil/%d', $this->signup()->getId()));

        $this->assertSelectorNotExists('.engagement-contact a');
        $this->assertSelectorTextContains('.engagement-contact', 'la charte éthique du club');
    }

    public function testLEncartDependDeLOrigineDuMessage(): void
    {
        $this->rediger('contact-intro-profil', '<p>Encart profil</p>');
        $this->rediger('contact-intro-sortie', '<p>Encart sortie</p>');
        $encadrant = $this->signup();
        $event = $this->createEvent($encadrant);
        // la fiche complète n'est accessible qu'avec des droits étendus
        $expediteur = $this->signup();
        $this->addAttribute($expediteur, UserAttr::PRESIDENT);
        $this->signin($expediteur);

        foreach (['/fiche-profil/%d', '/user-full/%d.html'] as $url) {
            $this->client->request('GET', sprintf($url, $encadrant->getId()));
            $this->assertSelectorTextContains('#contact-intro-profil', 'Encart profil', $url);
            $this->assertSelectorNotExists('#contact-intro-sortie');
        }

        $this->client->request('GET', sprintf('/fiche-profil/%d?id_event=%d', $encadrant->getId(), $event->getId()));
        $this->assertSelectorTextContains('#contact-intro-sortie', 'Encart sortie');
        $this->assertSelectorNotExists('#contact-intro-profil');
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

    public function testLeMailRecuIndiqueCommentSignalerUnAbus(): void
    {
        $this->signin($this->signup());

        $this->envoyer($this->signup());

        $mail = $this->seulMail();
        foreach ([$mail->getHtmlBody(), $mail->getTextBody()] as $corps) {
            $corps = (string) preg_replace('/\s+/', ' ', html_entity_decode((string) $corps, \ENT_QUOTES));
            $this->assertStringContainsString(
                'Ton adresse e-mail n\'a pas été communiquée à l\'expéditeur, sauf si tu lui réponds. '
                . 'Si ce message ne respecte pas la charte éthique du club, tu peux le signaler en le transférant à la présidence du club.',
                $corps,
            );
        }
    }

    private function modifierContenu(string $code, string $contenu): void
    {
        $em = $this->getContainer()->get('doctrine')->getManager();
        $contenuInline = $em->getRepository(ContentInline::class)->findOneBy(['code' => $code]);
        $this->assertInstanceOf(ContentInline::class, $contenuInline, "contenu « $code » créé par la migration");
        $contenuInline->setContenu($contenu);
        $em->flush();
    }

    private function rediger(string $code, string $html): void
    {
        $em = $this->getContainer()->get('doctrine')->getManager();
        $em->persist((new ContentHtml())
            ->setCode($code)
            ->setLang('fr')
            ->setContenu($html)
            ->setDate((string) time())
            ->setLinkedtopage('')
            ->setCurrent(true)
            ->setVis(true));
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
