<?php

namespace App\Tests\MySQL;

use App\Entity\Domestic\Survey as DomesticSurvey;
use App\Entity\Domestic\SurveyNotification as DomesticSurveyNotification;
use App\Entity\International\Company;
use App\Entity\International\Survey as InternationalSurvey;
use App\Entity\International\SurveyNotification as InternationalSurveyNotification;
use App\Entity\NotifyApiResponse;
use App\Entity\PreEnquiry\PreEnquiry;
use App\Entity\PreEnquiry\PreEnquiryNotification;
use App\Entity\RoRoUser;
use App\Tests\DataFixtures\Domestic\SurveyFixtures as DomesticSurveyFixtures;
use App\Tests\DataFixtures\International\SurveyFixtures as InternationalSurveyFixtures;
use App\Tests\DataFixtures\PreEnquiry\SurveyFixtures as PreEnquirySurveyFixtures;
use App\Tests\DataFixtures\RoRo\UserFixtures as RoRoUserFixtures;
use App\Utility\Cleanup\LeftoverSweeper;
use App\Utility\Notification\NotificationChannel;
use App\Utility\Notification\NotificationType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ghost\GovUkCoreBundle\Messenger\AlphagovNotify\Email;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The cleanup's sweeps (LeftoverSweeper) on MySQL with the migrated schema: their list of Notify API response owners
 * is every foreign key to them, a response linked through any owner survives, and what's left over goes.
 */
class CleanupLeftoversTest extends KernelTestCase
{
    use RunsOnMySql;

    public function testTheSweepCoversEveryForeignKeyToNotifyApiResponses(): void
    {
        static::bootKernel();
        $connection = static::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $connection);

        $owners = $connection->fetchFirstColumn(
            "SELECT table_name FROM information_schema.key_column_usage
             WHERE table_schema = DATABASE() AND referenced_table_name = 'notify_api_response'"
        );

        $this->assertEqualsCanonicalizing(LeftoverSweeper::NOTIFY_API_RESPONSE_OWNERS, $owners);
    }

    public function testLinkedResponsesAndUsedCompaniesSurviveAndLeftoversGo(): void
    {
        static::bootKernel();
        $container = static::getContainer();
        $fixtures = $container->get(DatabaseToolCollection::class)->get()->loadFixtures([
            DomesticSurveyFixtures::class,
            InternationalSurveyFixtures::class,
            PreEnquirySurveyFixtures::class,
            RoRoUserFixtures::class,
        ])->getReferenceRepository();
        $entityManager = $container->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        // An old response linked through each owner
        $linked = [];
        foreach ([
            [$fixtures->getReference('survey:simple', DomesticSurvey::class), new DomesticSurveyNotification()],
            [$fixtures->getReference('survey:int:simple', InternationalSurvey::class), new InternationalSurveyNotification()],
            [$fixtures->getReference('pre-enquiry:survey', PreEnquiry::class), new PreEnquiryNotification()],
        ] as [$survey, $notification]) {
            $linked[] = $response = $this->notifyApiResponse();
            $notification->setType(NotificationType::INVITE)->setChannel(NotificationChannel::EMAIL)
                ->setSentAt($response->getTimestamp())->addNotifyApiResponse($response);
            $survey->addNotification($notification);
            $entityManager->persist($notification);
            $entityManager->persist($response);
        }
        $linked[] = $response = $this->notifyApiResponse();
        $fixtures->getReference('roro:user:1', RoRoUser::class)->addNotifyApiResponse($response);
        $entityManager->persist($response);

        $unlinked = $this->notifyApiResponse();
        $entityManager->persist($unlinked);
        $unusedCompany = (new Company())->setBusinessName('Left over Ltd');
        $entityManager->persist($unusedCompany);
        $entityManager->flush();
        $usedCompanyId = $fixtures->getReference('survey:int:simple', InternationalSurvey::class)->getCompany()->getId();
        $entityManager->clear();

        $sweeper = $container->get(LeftoverSweeper::class);
        $this->assertInstanceOf(LeftoverSweeper::class, $sweeper);
        $dayAgo = new \DateTimeImmutable('-1 day');

        $this->assertSame(1, $sweeper->deleteUnlinkedNotifyApiResponses($dayAgo));
        $this->assertSame(1, $sweeper->deleteUnusedInternationalCompanies());

        foreach ($linked as $response) {
            $this->assertNotNull($entityManager->find(NotifyApiResponse::class, $response->getId()));
        }
        $this->assertNull($entityManager->find(NotifyApiResponse::class, $unlinked->getId()));
        $this->assertNotNull($entityManager->find(Company::class, $usedCompanyId));
        $this->assertNull($entityManager->find(Company::class, $unusedCompany->getId()));

        // Idempotent
        $this->assertSame(0, $sweeper->deleteUnlinkedNotifyApiResponses($dayAgo));
        $this->assertSame(0, $sweeper->deleteUnusedInternationalCompanies());
    }

    private function notifyApiResponse(): NotifyApiResponse
    {
        return (new NotifyApiResponse())
            ->setEndpoint('/v2/notifications/email')
            ->setEventName('invite')
            ->setMessageClass(Email::class)
            ->setData(['id' => 'notify-id'])
            ->setTimestamp(new \DateTimeImmutable('-1 year'));
    }
}
