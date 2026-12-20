<?php

namespace App\Tests\Bridge\Doctrine;

use App\Bridge\Doctrine\ReconnectingConnection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionLost;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as MessengerConnection;

/**
 * Reproduit la coupure vue en production (« MySQL server has gone away ») en tuant la connexion côté serveur.
 *
 * Les connexions sont ouvertes à part, hors de la transaction de dama/doctrine-test-bundle,
 * et le test n'écrit rien en base.
 */
class ReconnectingConnectionTest extends KernelTestCase
{
    /** @var array<string, mixed> */
    private array $params;

    /** @var list<Connection> */
    private array $connexions = [];

    protected function setUp(): void
    {
        self::bootKernel();
        /** @var Connection $connexionDuSite */
        $connexionDuSite = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->params = $connexionDuSite->getParams();
        unset($this->params['wrapperClass']);
    }

    protected function tearDown(): void
    {
        foreach ($this->connexions as $connexion) {
            $connexion->close();
        }
        parent::tearDown();
    }

    public function testLaConnexionDuSiteUtiliseLaReconnexion(): void
    {
        self::assertInstanceOf(ReconnectingConnection::class, self::getContainer()->get('doctrine.dbal.default_connection'));
    }

    public function testSansLaReconnexionBeginTransactionPlanteSurUneConnexionCoupee(): void
    {
        $connexion = $this->ouvrir(Connection::class);
        $this->couper($connexion);

        $this->expectException(DriverException::class);
        $connexion->beginTransaction();
    }

    public function testBeginTransactionSeReconnecteSurUneConnexionCoupee(): void
    {
        $connexion = $this->ouvrir(ReconnectingConnection::class);
        $idAvant = $this->couper($connexion);

        self::assertTrue($connexion->beginTransaction());
        self::assertSame(1, $connexion->getTransactionNestingLevel());
        self::assertNotEquals($idAvant, $connexion->fetchOne('SELECT CONNECTION_ID()'));

        $connexion->rollBack();
        self::assertFalse($connexion->isTransactionActive());
    }

    public function testLeTransportMessengerNePlantePlusSurUneConnexionCoupee(): void
    {
        $connexion = $this->ouvrir(ReconnectingConnection::class);
        $transport = new MessengerConnection([
            'table_name' => 'messenger_messages',
            'queue_name' => 'test_reconnexion_' . bin2hex(random_bytes(4)),
            'redeliver_timeout' => 3600,
            'auto_setup' => false,
        ], $connexion);
        $this->couper($connexion);

        // file vide : get() lit sans rien trouver, au lieu de planter comme le worker en production
        self::assertNull($transport->get());
    }

    public function testUneCoupurePendantUneTransactionOuverteRemonteToujours(): void
    {
        $connexion = $this->ouvrir(ReconnectingConnection::class);
        $connexion->setNestTransactionsWithSavepoints(true);
        $connexion->beginTransaction();
        $this->couper($connexion);

        // le travail de la transaction en cours est perdu : on ne doit pas le masquer en rejouant
        $this->expectException(ConnectionLost::class);
        $connexion->beginTransaction();
    }

    /**
     * @param class-string<Connection> $classe
     */
    private function ouvrir(string $classe): Connection
    {
        $connexion = DriverManager::getConnection(['wrapperClass' => $classe] + $this->params);
        $this->connexions[] = $connexion;

        return $connexion;
    }

    /**
     * Tue la connexion côté serveur depuis une autre connexion, comme une coupure réseau.
     */
    private function couper(Connection $connexion): mixed
    {
        $id = $connexion->fetchOne('SELECT CONNECTION_ID()');
        $this->ouvrir(Connection::class)->executeStatement('KILL ' . (int) $id);

        return $id;
    }
}
