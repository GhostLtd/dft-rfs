<?php

namespace App\Tests\Utility;

use App\Entity\Embeddable\LongAddress;
use App\Entity\PreEnquiry\PreEnquiry;
use App\Entity\SurveyInterface;
use App\Repository\NotificationInterceptionRepository;
use App\Utility\EmailBlacklistService;
use App\Utility\NotificationInterceptionService;
use PHPUnit\Framework\TestCase;

/**
 * Notification interceptions only hold CSRGT, IRHS and DVLA emails: a pre-enquiry has none, rather than being an error.
 */
class NotificationInterceptionServicePreEnquiryTest extends TestCase
{
    public function testAPreEnquiryHasNoInterception(): void
    {
        $repository = $this->createMock(NotificationInterceptionRepository::class);
        $repository->expects($this->never())->method('findOneByBusinessName');
        $blacklist = $this->createStub(EmailBlacklistService::class);
        $blacklist->method('filterBlacklistedEmails')->willReturnArgument(0);
        $service = new NotificationInterceptionService($repository, $blacklist);

        // An embedded address is always an object, even when nothing's been entered
        $preEnquiry = (new PreEnquiry())->setInvitationAddress(new LongAddress());

        $service->checkAndInterceptSurvey($preEnquiry);
        $this->assertNull($preEnquiry->getTransientNotificationInterception());
        $this->assertSame([], $service->getAllEmailsForSurvey($preEnquiry));
    }

    public function testASurveyClassItDoesNotKnowIsStillAnError(): void
    {
        $service = new NotificationInterceptionService(
            $this->createStub(NotificationInterceptionRepository::class),
            $this->createStub(EmailBlacklistService::class),
        );
        $survey = $this->createStub(SurveyInterface::class);
        $survey->method('getInvitationAddress')->willReturn(new LongAddress());

        $this->expectException(\InvalidArgumentException::class);
        $service->checkAndInterceptSurvey($survey);
    }
}
