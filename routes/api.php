<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\AttendeeDuplicateController;
use App\Http\Controllers\AttendanceShareController;
use App\Http\Controllers\AdminEmailLogController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\EventRegistrationEmailController;
use App\Http\Controllers\EventRegistrationImportController;
use App\Http\Controllers\EventSeatingController;
use App\Http\Controllers\NominationController;
use App\Http\Controllers\NominationTopicController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\PublicEventPollController;
use App\Http\Controllers\PublicNominationController;
use App\Http\Controllers\PublicRegistrationController;
use App\Http\Controllers\PublicTopicSubmissionController;
use App\Http\Controllers\PublicVotingController;
use App\Http\Controllers\RaffleController;
use App\Http\Controllers\ResendWebhookController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VotingResultController;
use App\Http\Controllers\VotingSubjectController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

Route::post('/webhooks/resend', ResendWebhookController::class)
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->middleware('throttle:300,1');

Route::post('/login', [AuthenticatedSessionController::class, 'store'])
    ->middleware('guest');

Route::prefix('registration/events')->group(function () {
    Route::get('/{event:slug}', [PublicRegistrationController::class, 'show']);
    Route::post('/{event:slug}', [PublicRegistrationController::class, 'store']);
});
Route::get('/registrations/{registration}/qr-download', [PublicRegistrationController::class, 'downloadQr'])
    ->middleware('signed')
    ->name('registrations.qr-download');

Route::get('/public/attendance/{token}', [AttendanceShareController::class, 'showPublic'])
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->middleware('throttle:public-attendance-view')
    ->where('token', '[A-Za-z0-9_-]{40,100}');
Route::get('/public/attendance/{token}/seating', [AttendanceShareController::class, 'seating'])
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->middleware('throttle:public-attendance-view')
    ->where('token', '[A-Za-z0-9_-]{40,100}');
Route::get('/public/attendance/{token}/registrations/{registrationKey}/answers', [AttendanceShareController::class, 'answers'])
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->middleware('throttle:public-attendance-view')
    ->where('token', '[A-Za-z0-9_-]{40,100}')
    ->where('registrationKey', '[A-Za-z0-9_-]{40,1000}');

Route::get('/voting/{subject:slug}', [PublicVotingController::class, 'show'])
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->middleware('throttle:public-voting-lookup')
    ->missing(fn () => response()->json(['message' => 'Not Found'], 404));
Route::post('/voting/{subject:slug}/votes', [PublicVotingController::class, 'store'])
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->middleware(['throttle:public-voting-submission', 'throttle:public-voting-registration'])
    ->missing(fn () => response()->json(['message' => 'Not Found'], 404));

Route::get('/nominations/{subject:slug}', [PublicNominationController::class, 'show'])
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->middleware('throttle:public-nomination-lookup')
    ->missing(fn () => response()->json(['message' => 'Not Found'], 404));
Route::get('/nominations/{subject:slug}/candidates', [PublicNominationController::class, 'candidates'])
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->middleware('throttle:public-nomination-lookup')
    ->missing(fn () => response()->json(['message' => 'Not Found'], 404));
Route::post('/nominations/{subject:slug}/submit', [PublicNominationController::class, 'submit'])
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->middleware(['throttle:public-nomination-submission', 'throttle:public-nomination-registration'])
    ->missing(fn () => response()->json(['message' => 'Not Found'], 404));

Route::get('/public/events/{event:slug}/poll', [PublicEventPollController::class, 'show'])
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->middleware('throttle:300,1,public-event-poll:')
    ->missing(fn () => response()->json(['message' => 'Not Found'], 404));

Route::prefix('/public/events/{event:slug}/topics/{topic}')
    ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
    ->middleware(['throttle:public-topic-submission', 'throttle:public-topic-registration'])
    ->whereNumber('topic')
    ->group(function () {
        Route::post('/nominations', [PublicTopicSubmissionController::class, 'nominations'])
            ->name('public-topic.nominations')
            ->missing(fn () => response()->json(['message' => 'Not Found'], 404));
        Route::post('/votes', [PublicTopicSubmissionController::class, 'votes'])
            ->name('public-topic.votes')
            ->missing(fn () => response()->json(['message' => 'Not Found'], 404));
    });

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy']);
    Route::put('/password', [PasswordController::class, 'update']);

    Route::middleware('role:Admin,Scanner')->group(function () {
        Route::get('/scanner/events', [EventController::class, 'scannerEvents']);
        Route::post('/events/{event:slug}/check-ins', [EventController::class, 'checkIn']);
    });

    Route::middleware('role:Admin')->group(function () {
        Route::get('/email-logs', [AdminEmailLogController::class, 'index']);
        Route::apiResource('users', UserController::class)->except(['show']);
        Route::get('/events', [EventController::class, 'index']);
        Route::get('/events/history', [EventController::class, 'history']);
        Route::get('/attendees/duplicates', [AttendeeDuplicateController::class, 'index']);
        Route::post('/events', [EventController::class, 'store']);
        Route::delete('/events/{event:slug}', [EventController::class, 'destroy']);
        Route::get('/events/{event:slug}/nomination-candidates', [NominationController::class, 'candidates']);
        Route::post('/events/{event:slug}/nominations', [NominationController::class, 'store']);
        Route::patch('/events/{event:slug}/nominations/{subject:slug}', [NominationController::class, 'update'])->withoutScopedBindings();
        Route::post('/events/{event:slug}/nominations/{subject:slug}/open', [NominationController::class, 'open'])->withoutScopedBindings();
        Route::post('/events/{event:slug}/nominations/{subject:slug}/close', [NominationController::class, 'close'])->withoutScopedBindings();
        Route::get('/events/{event:slug}/nomination-topics', [NominationTopicController::class, 'index']);
        Route::post('/events/{event:slug}/nomination-topics', [NominationTopicController::class, 'store']);
        Route::post('/events/{event:slug}/nomination-topics/{topic}/open', [NominationTopicController::class, 'open'])->whereNumber('topic');
        Route::post('/events/{event:slug}/nomination-topics/{topic}/close-nominations', [NominationTopicController::class, 'closeNominations'])->whereNumber('topic');
        Route::post('/events/{event:slug}/nomination-topics/{topic}/close-voting', [NominationTopicController::class, 'closeVoting'])->whereNumber('topic');
        Route::get('/events/{event:slug}/voting-subjects', [VotingSubjectController::class, 'index']);
        Route::post('/events/{event:slug}/voting-subjects', [VotingSubjectController::class, 'store']);
        Route::get('/events/{event:slug}/voting-subjects/{subject}', [VotingSubjectController::class, 'show']);
        Route::get('/events/{event:slug}/voting-subjects/{subject:slug}/results', [VotingResultController::class, 'show']);
        Route::patch('/events/{event:slug}/voting-subjects/{subject}', [VotingSubjectController::class, 'update']);
        Route::delete('/events/{event:slug}/voting-subjects/{subject}', [VotingSubjectController::class, 'destroy']);
        Route::post('/events/{event:slug}/voting-subjects/{subject}/activate', [VotingSubjectController::class, 'activate']);
        Route::post('/events/{event:slug}/voting-subjects/{subject}/close', [VotingSubjectController::class, 'close']);
        Route::get('/events/{event:slug}', [EventController::class, 'show']);
        Route::get('/events/{event:slug}/raffle', [RaffleController::class, 'show']);
        Route::put('/events/{event:slug}/raffle/settings', [RaffleController::class, 'updateSettings']);
        Route::post('/events/{event:slug}/raffle/logo', [RaffleController::class, 'uploadLogo']);
        Route::delete('/events/{event:slug}/raffle/logo', [RaffleController::class, 'removeLogo']);
        Route::post('/events/{event:slug}/raffle/draws', [RaffleController::class, 'store']);
        Route::post('/events/{event:slug}/raffle/draws/{draw}/confirm', [RaffleController::class, 'confirm']);
        Route::delete('/events/{event:slug}/raffle/draws/{draw}', [RaffleController::class, 'destroy']);
        Route::match(['put', 'patch'], '/events/{event:slug}', [EventController::class, 'update']);
        Route::patch('/events/{event:slug}/registration', [EventController::class, 'updateRegistrationAvailability']);
        Route::get('/events/{event:slug}/registrations', [EventController::class, 'registrations']);
        Route::post('/events/{event:slug}/registrations/import/preview', [EventRegistrationImportController::class, 'preview']);
        Route::post('/events/{event:slug}/registrations/import', [EventRegistrationImportController::class, 'store']);
        Route::get('/events/{event:slug}/seating', [EventSeatingController::class, 'show']);
        Route::patch('/events/{event:slug}/registrations/{registrationId}/seat', [EventSeatingController::class, 'assign']);
        Route::delete('/events/{event:slug}/registrations/{registrationId}/seat', [EventSeatingController::class, 'unassign']);
        Route::patch('/events/{event:slug}/registrations/{registrationId}/answers', [EventController::class, 'updateRegistrationAnswers']);
        Route::delete('/events/{event:slug}/registrations/{registrationId}', [EventController::class, 'destroyRegistration'])->whereNumber('registrationId');
        Route::post('/events/{event:slug}/registrations/{registrationId}/resend-confirmation', [EventRegistrationEmailController::class, 'resendConfirmation'])->whereNumber('registrationId');
        Route::get('/events/{event:slug}/registrations/export', [EventController::class, 'registrationExport']);
        Route::get('/events/{event:slug}/attendance-share-link', [AttendanceShareController::class, 'status']);
        Route::post('/events/{event:slug}/attendance-share-link', [AttendanceShareController::class, 'create']);
        Route::delete('/events/{event:slug}/attendance-share-link', [AttendanceShareController::class, 'revoke']);
        Route::get('/events/{event:slug}/invitations', [EventController::class, 'invitations']);
        Route::post('/events/{event:slug}/invitations', [EventController::class, 'sendInvitation']);
    });
});
