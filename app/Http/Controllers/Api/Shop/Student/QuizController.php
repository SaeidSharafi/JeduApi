<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shop\Student;

use App\Actions\Shop\Student\RedactStudentQuizResultsAction;
use App\Contracts\Cache\CacheStore;
use App\Contracts\Integrations\MoodleClientContract;
use App\Enums\System\CacheKey;
use App\Exceptions\Integrations\RecoverableProvisioningException;
use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;

/**
 * @group Shop - Student - Quizzes
 *
 * @authenticated user
 */
final class QuizController extends Controller
{
    public function __construct(private readonly CacheStore $cache) {}

    /**
     * Return List of Quizzes (on Moodle) for the authenticated user.
     *
     * For each quiz activity, `cid` is Moodle's course-module ID (cmid). Pass that
     * value as `courseModuleId` to the quiz Moodle SSO endpoint.
     *
     * @responseFile 200 resources/responses/shop/student/quizzes.json
     */
    public function __invoke(
        MoodleClientContract $moodleService,
        RedactStudentQuizResultsAction $redactResults,
    ): \App\Contracts\ApiResponseInterface {
        $user = auth()->user();

        // An unreachable or misconfigured Moodle is our problem, not the
        // student's: they get an empty list (the page then says no quiz is
        // assigned yet) instead of a dead-end error they cannot act on. The
        // failure is still reported, so the outage stays visible to us.
        try {
            $quizzes = $this->cache->flexible(
                CacheKey::StudentQuizzes,
                ['userId' => $user->id],
                function () use ($moodleService, $user): array {
                    [$moodleUserId] = $moodleService->findOrCreateUser($user);

                    return $moodleService->getAllQuizzes($moodleUserId);
                });
        } catch (ConnectionException|RecoverableProvisioningException|UnrecoverableProvisioningException $exception) {
            report($exception);

            $quizzes = [];
        }

        return apiResponse()->success($redactResults->handle($user, $quizzes));
    }
}
