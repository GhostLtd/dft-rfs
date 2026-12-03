<?php

namespace App\Tests\Functional\Utility;

use App\Entity\Embeddable\LongAddress;
use App\Entity\International\Company;
use App\Entity\International\Survey;
use App\Entity\International\SurveyNotification;
use App\Entity\NotifyApiResponse;
use App\Entity\PasscodeUser;
use App\Entity\SurveyStateInterface;
use App\Utility\Notification\NotificationChannel;
use App\Utility\Notification\NotificationType;
use Ghost\GovUkCoreBundle\Messenger\AlphagovNotify\Letter;

class IrhsPersonalDataCleanupTest extends AbstractPersonalDataCleanupTestCase
{
    public static function dataCleanup(): array
    {
        return [
            // Q1 2021 -> Q1 2020
            //   Testing boundary of Q1 2020
            ['2021-01-01 00:00:00', '2019-12-31 00:00:00', false, true],  // Q4 2019 should be deleted
            ['2021-01-01 00:00:00', '2020-01-01 00:00:00', false, false], // Q1 2020 should NOT be deleted

            // Q1 2021 -> Q1 2020
            //   Testing boundary of Q1 2021
            ['2021-01-01 00:00:00', '2019-10-01 00:00:00', false, true],  // This is Q1 2021, so Q4 2019 should be deleted
            ['2020-12-31 00:00:00', '2019-10-01 00:00:00', false, false], // This is Q4 2020, so Q4 2019 should NOT be deleted

            // Now again, but with an audit log entry flagging a cleanup as having occurred
            // Since it's already happened, we shouldn't do another cleanup
            ['2021-01-01 00:00:00', '2019-12-31 00:00:00', true, false],
            ['2021-01-01 00:00:00', '2020-01-01 00:00:00', true, false],
            ['2020-12-28 00:00:00', '2019-10-01 00:00:00', true, false],
            ['2020-12-27 00:00:00', '2019-10-01 00:00:00', true, false],
        ];
    }

    protected function createSurveyFixture(\DateTimeImmutable $surveyPeriodEnd, bool $createAuditLogEntry): Survey
    {
        $user = $this->fixtureReferenceRepository->getReference('user:frontend', PasscodeUser::class);
        $surveyPeriodStart = $surveyPeriodEnd->modify('-7 days');

        $address = (new LongAddress())
            ->setLine1('Whatever');

        $company = (new Company())
            ->setBusinessName('Ghost Transport');

        $this->entityManager->persist($company);

        $survey = (new Survey())
            ->setSurveyPeriodStart($surveyPeriodStart)
            ->setSurveyPeriodEnd($surveyPeriodEnd)
            ->setInvitationAddress($address)
            ->setReferenceNumber('123')
            ->setCompany($company)
            ->setPasscodeUser($user)
            ->setState(SurveyStateInterface::STATE_NEW);

        $this->entityManager->persist($survey);

        /** @var SurveyNotification $invite */
        $invite = $survey->createNotification()
            ->setType(NotificationType::INVITE)
            ->setChannel(NotificationChannel::LETTER)
            ->setSentAt(new \DateTimeImmutable('-30 days'));
        $survey->addNotification($invite);
        $invite->addNotifyApiResponse((new NotifyApiResponse())
            ->setEventName('invite')
            ->setMessageClass(Letter::class)
            ->setEndpoint('/v2/notifications/letter')
            ->setTimestamp(new \DateTimeImmutable('-30 days'))
            ->setData(['content' => ['body' => 'Dear Whatever']]));
        $this->entityManager->persist($invite);

        if ($createAuditLogEntry) {
            $this->createAuditLogEntry($survey);
        }

        $this->entityManager->flush();
        return $survey;
    }
}
