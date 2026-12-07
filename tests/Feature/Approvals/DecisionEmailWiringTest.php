<?php

namespace Tests\Feature\Approvals;

use ReflectionMethod;
use Tests\TestCase;

/** Every decision path that sends no email of its own calls the shared decision notifier. */
class DecisionEmailWiringTest extends TestCase
{
    public static function paths(): array
    {
        $s = 'App\\Services\\';
        $c = 'App\\Http\\Controllers\\';

        return array_map(fn ($p) => [$p[0], $p[1], $p[2] ?? 'ApprovalDecisionNotifier::send'], [
            [$s.'FacultyLoading\\ClassScheduleApprovalService', 'approve'],
            [$s.'FacultyLoading\\ClassScheduleApprovalService', 'returnForRevision'],
            [$s.'ComputerLabScheduleApprovalService', 'approve'],
            [$s.'ComputerLabScheduleApprovalService', 'returnForRevision'],
            [$s.'ClassRecord\\IlaComplianceSummaryService', 'approve'],
            [$s.'ClassRecord\\IlaComplianceSummaryService', 'returnReview'],
            [$s.'ClassRecord\\IlaMonitoringReportService', 'approve'],
            [$s.'ClassRecord\\IlaMonitoringReportService', 'returnReview'],
            [$s.'SubmissionRating\\SubmissionRatingReportService', 'approve'],
            [$s.'SubmissionRating\\SubmissionRatingReportService', 'returnReview'],
            [$s.'WorkSubstitution\\WorkSubstitutionPlanService', 'approve'],
            [$s.'WorkSubstitution\\WorkSubstitutionPlanService', 'returnToTeacher'],
            [$s.'HR\\HrDocumentRequestService', 'approveByOcd'],
            [$s.'HR\\HrDocumentRequestService', 'reject'],
            [$s.'HR\\HrDocumentRequestService', 'returnToEmployee'],
            [$s.'SCM\\ScmPacketService', 'lock', 'emailSubmitter'],
            [$s.'SCM\\ScmPacketService', 'returnToDraft', 'emailSubmitter'],
            [$s.'ALP\\AlpWorkflowService', 'transition'],
            [$c.'ALP\\AlpController', 'activityAction'],
            [$c.'ClassRecord\\ClassRecordAssessmentController', 'approveDeletionRequest'],
            [$c.'ClassRecord\\ClassRecordAssessmentController', 'declineDeletionRequest'],
            [$c.'PMSController', 'approveByOCD'],
            [$c.'PMSController', 'declineByOCD'],
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('paths')]
    public function test_decision_path_sends_the_email(string $class, string $method, string $needle): void
    {
        $m = new ReflectionMethod($class, $method);
        $body = implode('', array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));

        $this->assertStringContainsString($needle, $body);
    }
}
