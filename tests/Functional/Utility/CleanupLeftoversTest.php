<?php

namespace App\Tests\Functional\Utility;

use App\Entity\AuditLog\AuditLog;
use App\Entity\Domestic\Survey as DomesticSurvey;
use App\Entity\Domestic\SurveyNotification as DomesticSurveyNotification;
use App\Entity\International\Company;
use App\Entity\International\Survey as InternationalSurvey;
use App\Entity\International\SurveyNotification as InternationalSurveyNotification;
use App\Entity\Feedback;
use App\Entity\NotifyApiResponse;
use App\Entity\PreEnquiry\PreEnquiry;
use App\Entity\RoRo\Survey as RoRoSurvey;
use App\Entity\RoRoUser;
use App\Entity\SurveyStateInterface;
use App\Tests\DataFixtures\Domestic\SurveyFixtures as DomesticSurveyFixtures;
use App\Tests\DataFixtures\International\SurveyFixtures as InternationalSurveyFixtures;
use App\Tests\DataFixtures\RoRo\UserFixtures as RoRoUserFixtures;
use App\Tests\Functional\AbstractFunctionalTestCase;
use App\Utility\Cleanup\SurveyDeleteUtility;
use App\Utility\Notification\NotificationChannel;
use App\Utility\Notification\NotificationType;
use Doctrine\ORM\EntityManagerInterface;
use Ghost\GovUkCoreBundle\Messenger\AlphagovNotify\Email;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The survey cleanup also deletes what only existed for the surveys (and RoRo users) that are gone: their Notify API
 * responses (the database deletes their notifications and links, leaving the responses linked to nothing) and an
 * international survey's company.
 */
class CleanupLeftoversTest extends AbstractFunctionalTestCase
{
    private EntityManagerInterface $entityManager;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
    }

    public function testDeletesWhatOnlyExistedForTheDeletedSurveys(): void
    {
        // Both surveys' periods ended in 2021: due for deletion
        $this->loadFixtures([DomesticSurveyFixtures::class, InternationalSurveyFixtures::class]);
        $oldDomestic = $this->fixtureReferenceRepository->getReference('survey:simple', DomesticSurvey::class);
        $oldInternational = $this->fixtureReferenceRepository->getReference('survey:int:simple', InternationalSurvey::class);

        $oldSurveysResponse = $this->notifyApiResponse('2021-04-28');
        $this->notify($oldDomestic, new DomesticSurveyNotification(), $oldSurveysResponse);

        $recentCompany = (new Company())->setBusinessName('Recent Ltd');
        $recent = (new InternationalSurvey())
            ->setSurveyPeriodStart(new \DateTimeImmutable('-2 weeks'))
            ->setSurveyPeriodEnd(new \DateTimeImmutable('-1 week'))
            ->setState(SurveyStateInterface::STATE_NEW)
            ->setCompany($recentCompany)
            ->setReferenceNumber('202020-5059');
        $this->entityManager->persist($recentCompany);
        $this->entityManager->persist($recent);
        $recentSurveysResponse = $this->notifyApiResponse('-1 week');
        $this->notify($recent, new InternationalSurveyNotification(), $recentSurveysResponse);

        // As an earlier deletion (e.g. the admin's) left one, and one written moments ago, ahead of its link
        $leftByEarlierDeletion = $this->notifyApiResponse('-3 days');
        $justWritten = $this->notifyApiResponse('-1 hour');
        $this->entityManager->persist($leftByEarlierDeletion);
        $this->entityManager->persist($justWritten);
        $this->entityManager->flush();

        $oldCompanyId = $oldInternational->getCompany()->getId();
        $this->entityManager->clear();

        $this->assertSame(Command::SUCCESS, $this->runCleanup());

        $this->assertNull($this->entityManager->find(NotifyApiResponse::class, $oldSurveysResponse->getId()));
        $this->assertNull($this->entityManager->find(Company::class, $oldCompanyId));
        $this->assertNull($this->entityManager->find(NotifyApiResponse::class, $leftByEarlierDeletion->getId()));

        $this->assertNotNull($this->entityManager->find(NotifyApiResponse::class, $recentSurveysResponse->getId()));
        $this->assertNotNull($this->entityManager->find(Company::class, $recentCompany->getId()));
        $this->assertNotNull($this->entityManager->find(NotifyApiResponse::class, $justWritten->getId()));
    }

    public function testDeletesTheNotifyApiResponsesOfADeletedRoRoUser(): void
    {
        $this->loadFixtures([RoRoUserFixtures::class]);
        $user = $this->fixtureReferenceRepository->getReference('roro:user:1', RoRoUser::class);
        $response = $this->notifyApiResponse('-3 days');
        $user->addNotifyApiResponse($response);
        $this->entityManager->persist($response);
        $this->entityManager->flush();

        // As the admin's "delete user" does
        $this->entityManager->remove($user);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $this->assertSame(Command::SUCCESS, $this->runCleanup());

        $this->assertNull($this->entityManager->find(NotifyApiResponse::class, $response->getId()));
    }

    public function testDeletesAuditEntriesOfSurveysThatAreGoneOnceMoreThan48HoursOld(): void
    {
        $this->loadFixtures([DomesticSurveyFixtures::class]);
        $survivor = $this->fixtureReferenceRepository->getReference('survey:simple', DomesticSurvey::class);
        $clock = new \DateTimeImmutable('2026-12-09 10:00:00');

        $expected = [];
        foreach ([DomesticSurvey::class, InternationalSurvey::class, PreEnquiry::class, RoRoSurvey::class] as $class) {
            // The sweep's cutoff is strictly more than 48 hours
            $expected[$this->auditEntry($class, 'gone-' . $class, $clock->modify('-49 hours'))] = false;
            $expected[$this->auditEntry($class, 'gone-' . $class, $clock->modify('-48 hours'))] = true;
        }
        $expected[$this->auditEntry(DomesticSurvey::class, $survivor->getId(), $clock->modify('-2 years'))] = true;
        $expected[$this->auditEntry(Feedback::class, 'not-a-survey', $clock->modify('-2 years'))] = true;
        $this->entityManager->flush();
        $this->entityManager->clear();

        $this->sweep($clock);

        foreach ($expected as $id => $kept) {
            $this->assertSame($kept, $this->entityManager->find(AuditLog::class, $id) !== null, $id);
        }
    }

    private function auditEntry(string $entityClass, string $entityId, \DateTimeImmutable $at): string
    {
        $entry = (new AuditLog())
            ->setCategory('survey-qa')
            ->setUsername('test')
            ->setEntityClass($entityClass)
            ->setEntityId($entityId)
            ->setTimestamp($at)
            ->setData([]);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();

        return $entry->getId();
    }

    private function sweep(\DateTimeImmutable $clock): void
    {
        $deleteUtility = static::getContainer()->get(SurveyDeleteUtility::class);
        $this->assertInstanceOf(SurveyDeleteUtility::class, $deleteUtility);
        $deleteUtility->setCurrentDateForTesting($clock)->sweepLeftovers();
        $this->entityManager->clear();
    }

    private function notifyApiResponse(string $sentAt): NotifyApiResponse
    {
        return (new NotifyApiResponse())
            ->setEndpoint('/v2/notifications/email')
            ->setEventName('invite')
            ->setMessageClass(Email::class)
            ->setData(['id' => 'notify-id'])
            ->setTimestamp(new \DateTimeImmutable($sentAt));
    }

    private function notify(
        DomesticSurvey|InternationalSurvey $survey,
        DomesticSurveyNotification|InternationalSurveyNotification $notification,
        NotifyApiResponse $response,
    ): void {
        $notification
            ->setType(NotificationType::INVITE)
            ->setChannel(NotificationChannel::EMAIL)
            ->setSentAt($response->getTimestamp())
            ->addNotifyApiResponse($response);
        $survey->addNotification($notification);
        $this->entityManager->persist($notification);
        $this->entityManager->persist($response);
    }

    private function runCleanup(): int
    {
        $application = new Application(static::$kernel);
        $tester = new CommandTester($application->find('app:cron:cleanup:surveys'));
        $exitCode = $tester->execute([]);
        // The sweeps delete with SQL: forget anything the cleanup loaded
        $this->entityManager->clear();

        return $exitCode;
    }
}
