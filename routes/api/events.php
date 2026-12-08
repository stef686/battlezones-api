<?php

use App\Http\Controllers\Events\CancelEventController;
use App\Http\Controllers\Events\ClaimInviteController;
use App\Http\Controllers\Events\CloseEventPollController;
use App\Http\Controllers\Events\DeleteAttendeeAvatarController;
use App\Http\Controllers\Events\DeleteAttendeeMemberController;
use App\Http\Controllers\Events\DeleteEventAttendeeController;
use App\Http\Controllers\Events\DeleteEventBannerController;
use App\Http\Controllers\Events\DeleteEventOrganiserController;
use App\Http\Controllers\Events\DeleteEventScheduleBlockController;
use App\Http\Controllers\Events\DropEventAttendeeController;
use App\Http\Controllers\Events\ExportEventFeedbackController;
use App\Http\Controllers\Events\FlagGameResultController;
use App\Http\Controllers\Events\GenerateRoundController;
use App\Http\Controllers\Events\ListCountriesController;
use App\Http\Controllers\Events\ListEventAttendeesController;
use App\Http\Controllers\Events\ListEventFactionsController;
use App\Http\Controllers\Events\ListEventFlaggedResultsController;
use App\Http\Controllers\Events\ListEventGalleryController;
use App\Http\Controllers\Events\ListEventInvitesController;
use App\Http\Controllers\Events\ListEventOrganisersController;
use App\Http\Controllers\Events\ListEventPollsController;
use App\Http\Controllers\Events\ListEventRoundsController;
use App\Http\Controllers\Events\ListEventScheduleController;
use App\Http\Controllers\Events\ListEventsController;
use App\Http\Controllers\Events\ListEventScoreTypesController;
use App\Http\Controllers\Events\ListEventStandingsController;
use App\Http\Controllers\Events\ListEventUpdatesController;
use App\Http\Controllers\Events\ListGameSystemsController;
use App\Http\Controllers\Events\ListOrganisedEventsController;
use App\Http\Controllers\Events\ListPollCandidatesController;
use App\Http\Controllers\Events\ListTimezonesController;
use App\Http\Controllers\Events\OpenEventPollController;
use App\Http\Controllers\Events\PublishAllRoundsController;
use App\Http\Controllers\Events\PublishEventController;
use App\Http\Controllers\Events\PublishRoundController;
use App\Http\Controllers\Events\RegenerateRoundController;
use App\Http\Controllers\Events\ReorderEventScheduleController;
use App\Http\Controllers\Events\ReplaceBallotController;
use App\Http\Controllers\Events\ReplaceEventScoreTypesController;
use App\Http\Controllers\Events\ResendAttendeeInviteController;
use App\Http\Controllers\Events\ResolveGameResultFlagController;
use App\Http\Controllers\Events\RevealArmyListsController;
use App\Http\Controllers\Events\SendEventFeedbackRequestsController;
use App\Http\Controllers\Events\ShowEventAttendeeController;
use App\Http\Controllers\Events\ShowEventController;
use App\Http\Controllers\Events\ShowEventFeedbackController;
use App\Http\Controllers\Events\ShowEventGameController;
use App\Http\Controllers\Events\ShowEventPollResultsController;
use App\Http\Controllers\Events\ShowEventPulseController;
use App\Http\Controllers\Events\ShowEventRoundController;
use App\Http\Controllers\Events\ShowEventSlugAvailabilityController;
use App\Http\Controllers\Events\ShowFeedbackFormController;
use App\Http\Controllers\Events\ShowInviteController;
use App\Http\Controllers\Events\ShowMyGameController;
use App\Http\Controllers\Events\StoreAttendeeAvatarController;
use App\Http\Controllers\Events\StoreAttendeeMemberController;
use App\Http\Controllers\Events\StoreEventAttendeeController;
use App\Http\Controllers\Events\StoreEventBannerController;
use App\Http\Controllers\Events\StoreEventController;
use App\Http\Controllers\Events\StoreEventInviteController;
use App\Http\Controllers\Events\StoreEventOrganiserController;
use App\Http\Controllers\Events\StoreEventPollController;
use App\Http\Controllers\Events\StoreEventScheduleBlockController;
use App\Http\Controllers\Events\StoreGameResultController;
use App\Http\Controllers\Events\StoreInviteSessionController;
use App\Http\Controllers\Events\SubmitFeedbackController;
use App\Http\Controllers\Events\SwapRoundPairingsController;
use App\Http\Controllers\Events\UndropEventAttendeeController;
use App\Http\Controllers\Events\UnlockArmyListController;
use App\Http\Controllers\Events\UnpublishEventController;
use App\Http\Controllers\Events\UnpublishRoundController;
use App\Http\Controllers\Events\UpdateArmyListController;
use App\Http\Controllers\Events\UpdateAttendeeMemberController;
use App\Http\Controllers\Events\UpdateEventAttendeeController;
use App\Http\Controllers\Events\UpdateEventController;
use App\Http\Controllers\Events\UpdateEventScheduleBlockController;
use App\Http\Controllers\Events\UpdateGameAdvancingController;
use App\Http\Controllers\Events\UpdateGameResultController;
use App\Http\Controllers\Events\UpdateMyFactionController;
use App\Http\Controllers\Events\UpdatePaintingEntryController;

Route::get('game-systems', ListGameSystemsController::class)->name('game-systems.index');
Route::get('countries', ListCountriesController::class)->name('countries.index');
Route::get('timezones', ListTimezonesController::class)->name('timezones.index');

Route::get('events', ListEventsController::class)->name('events.index');
Route::get('events/{event:slug}', ShowEventController::class)->name('events.show');
Route::get('events/{event:slug}/updates', ListEventUpdatesController::class)->name('events.updates.index');
Route::get('events/{event:slug}/attendees', ListEventAttendeesController::class)->name('events.attendees.index');
Route::get('events/{event:slug}/factions', ListEventFactionsController::class)->name('events.factions.index');
Route::scopeBindings()->get('events/{event:slug}/attendees/{attendee}', ShowEventAttendeeController::class)
    ->name('events.attendees.show');
Route::get('events/{event:slug}/rounds', ListEventRoundsController::class)->name('events.rounds.index');
Route::scopeBindings()->get('events/{event:slug}/rounds/{round}', ShowEventRoundController::class)
    ->name('events.rounds.show');
Route::get('events/{event:slug}/games/{game}', ShowEventGameController::class)->name('events.games.show');
Route::get('events/{event:slug}/standings', ListEventStandingsController::class)->name('events.standings.index');

// Polled every few seconds during a live Event, so it must stay cheap.
Route::get('events/{event:slug}/pulse', ShowEventPulseController::class)->name('events.pulse');
Route::get('events/{event:slug}/gallery', ListEventGalleryController::class)->name('events.gallery.index');
Route::get('events/{event:slug}/schedule', ListEventScheduleController::class)->name('events.schedule.index');

// Budgeted per token rather than per address: a hall full of Players sharing
// one venue IP must not share one budget. See AppServiceProvider.
Route::get('feedback/{token}', ShowFeedbackFormController::class)->name('feedback.show')
    ->middleware('throttle:token-read');
Route::post('feedback/{token}', SubmitFeedbackController::class)->name('feedback.store')
    ->middleware('throttle:token-write');

Route::get('invites/{token}', ShowInviteController::class)->name('invites.show')
    ->middleware('throttle:token-read');
Route::post('invites/{token}/session', StoreInviteSessionController::class)->name('invites.session')
    ->middleware('throttle:token-write');
Route::post('invites/{token}/claim', ClaimInviteController::class)->name('invites.claim')
    ->middleware('throttle:token-write');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('events/{event:slug}/organisers', ListEventOrganisersController::class)
        ->name('events.organisers.index');
    Route::post('events/{event:slug}/organisers', StoreEventOrganiserController::class)
        ->name('events.organisers.store');
    Route::delete('events/{event:slug}/organisers/{user}', DeleteEventOrganiserController::class)
        ->name('events.organisers.destroy');

    Route::get('events/{event:slug}/invites', ListEventInvitesController::class)
        ->name('events.invites.index');
    Route::post('events/{event:slug}/invites', StoreEventInviteController::class)
        ->name('events.invites.store');

    Route::post('events/{event:slug}/feedback/requests', SendEventFeedbackRequestsController::class)
        ->name('events.feedback.invite');
    Route::get('events/{event:slug}/feedback', ShowEventFeedbackController::class)
        ->name('events.feedback.index');
    Route::get('events/{event:slug}/feedback/export', ExportEventFeedbackController::class)
        ->name('events.feedback.export');

    Route::get('events/{event:slug}/polls', ListEventPollsController::class)
        ->name('events.polls.index');
    Route::post('events/{event:slug}/polls', StoreEventPollController::class)
        ->name('events.polls.store');
    Route::scopeBindings()->post('events/{event:slug}/polls/{poll}/open', OpenEventPollController::class)
        ->name('events.polls.open');
    Route::scopeBindings()->get('events/{event:slug}/polls/{poll}/candidates', ListPollCandidatesController::class)
        ->name('events.polls.candidates');
    Route::scopeBindings()->get('events/{event:slug}/polls/{poll}/results', ShowEventPollResultsController::class)
        ->name('events.polls.results');
    Route::scopeBindings()->post('events/{event:slug}/polls/{poll}/close', CloseEventPollController::class)
        ->name('events.polls.close');

    Route::scopeBindings()->put('events/{event:slug}/polls/{poll}/ballot', ReplaceBallotController::class)
        ->name('events.polls.ballot.update');

    Route::scopeBindings()->patch('events/{event:slug}/attendees/{attendee}/painting', UpdatePaintingEntryController::class)
        ->name('events.attendees.painting.update');

    Route::get('organised-events', ListOrganisedEventsController::class)->name('organised-events.index');
    Route::post('events', StoreEventController::class)->name('events.store');
    // Not under events/: any word there is a slug some Event could hold.
    // Throttled per account: the answer reveals whether a Draft exists.
    Route::get('event-slug-availability', ShowEventSlugAvailabilityController::class)
        ->name('event-slugs.availability')
        ->middleware('throttle:slug-check');
    Route::patch('events/{event:slug}', UpdateEventController::class)->name('events.update');
    Route::post('events/{event:slug}/publish', PublishEventController::class)->name('events.publish');
    Route::delete('events/{event:slug}/publish', UnpublishEventController::class)->name('events.unpublish');
    Route::post('events/{event:slug}/cancel', CancelEventController::class)->name('events.cancel');

    // Multipart, and so a route of its own: PHP does not populate uploaded
    // files for a PATCH body. See docs/adr/0003.
    Route::post('events/{event:slug}/banner', StoreEventBannerController::class)
        ->name('events.banner.store');
    Route::delete('events/{event:slug}/banner', DeleteEventBannerController::class)
        ->name('events.banner.destroy');

    Route::post('events/{event:slug}/schedule', StoreEventScheduleBlockController::class)
        ->name('events.schedule.store');
    Route::post('events/{event:slug}/schedule/reorder', ReorderEventScheduleController::class)
        ->name('events.schedule.reorder');
    Route::patch('events/{event:slug}/schedule/{block}', UpdateEventScheduleBlockController::class)
        ->name('events.schedule.update');
    Route::delete('events/{event:slug}/schedule/{block}', DeleteEventScheduleBlockController::class)
        ->name('events.schedule.destroy');

    Route::get('events/{event:slug}/my-game', ShowMyGameController::class)
        ->name('events.my-game.show');
    Route::patch('events/{event:slug}/my-faction', UpdateMyFactionController::class)
        ->name('events.my-faction.update');

    Route::post('events/{event:slug}/games/{game}/result', StoreGameResultController::class)
        ->name('events.games.result.store');
    Route::put('events/{event:slug}/games/{game}/result', UpdateGameResultController::class)
        ->name('events.games.result.update');
    Route::put('events/{event:slug}/games/{game}/advancing', UpdateGameAdvancingController::class)
        ->name('events.games.advancing.update');
    Route::post('events/{event:slug}/games/{game}/flag', FlagGameResultController::class)
        ->name('events.games.flag.store');
    Route::post('events/{event:slug}/games/{game}/flag/resolve', ResolveGameResultFlagController::class)
        ->name('events.games.flag.resolve');
    Route::get('events/{event:slug}/flags', ListEventFlaggedResultsController::class)
        ->name('events.flags.index');

    Route::get('events/{event:slug}/score-types', ListEventScoreTypesController::class)
        ->name('events.score-types.index');
    Route::put('events/{event:slug}/score-types', ReplaceEventScoreTypesController::class)
        ->name('events.score-types.replace');

    Route::post('events/{event:slug}/rounds', GenerateRoundController::class)
        ->name('events.rounds.generate');
    Route::post('events/{event:slug}/rounds/publish-all', PublishAllRoundsController::class)
        ->name('events.rounds.publish-all');
    Route::scopeBindings()->post('events/{event:slug}/rounds/{round}/publish', PublishRoundController::class)
        ->name('events.rounds.publish');
    Route::scopeBindings()->post('events/{event:slug}/rounds/{round}/swap', SwapRoundPairingsController::class)
        ->name('events.rounds.swap');
    Route::scopeBindings()->post('events/{event:slug}/rounds/{round}/regenerate', RegenerateRoundController::class)
        ->name('events.rounds.regenerate');
    Route::scopeBindings()->delete('events/{event:slug}/rounds/{round}/publish', UnpublishRoundController::class)
        ->name('events.rounds.unpublish');

    Route::put('events/{event:slug}/army-list', UpdateArmyListController::class)
        ->name('events.army-list.update');

    Route::scopeBindings()->post('events/{event:slug}/attendees/{attendee}/army-lists/reveal', RevealArmyListsController::class)
        ->name('events.army-lists.reveal');
    Route::scopeBindings()->post('events/{event:slug}/attendees/{attendee}/members/{member}/army-list/unlock', UnlockArmyListController::class)
        ->name('events.army-list.unlock');

    Route::post('events/{event:slug}/attendees', StoreEventAttendeeController::class)
        ->name('events.attendees.store');
    Route::scopeBindings()->patch('events/{event:slug}/attendees/{attendee}', UpdateEventAttendeeController::class)
        ->name('events.attendees.update');
    Route::scopeBindings()->delete('events/{event:slug}/attendees/{attendee}', DeleteEventAttendeeController::class)
        ->name('events.attendees.destroy');
    // A transition with its own endpoint rather than a field on the Attendee
    // PATCH, which the team's own Players can reach.
    Route::scopeBindings()->post('events/{event:slug}/attendees/{attendee}/drop', DropEventAttendeeController::class)
        ->name('events.attendees.drop');
    Route::scopeBindings()->delete('events/{event:slug}/attendees/{attendee}/drop', UndropEventAttendeeController::class)
        ->name('events.attendees.undrop');
    // Its own multipart routes rather than a field on the Attendee PATCH,
    // exactly as the Banner is: PHP does not populate uploaded files for a
    // PATCH body.
    Route::scopeBindings()->post('events/{event:slug}/attendees/{attendee}/avatar', StoreAttendeeAvatarController::class)
        ->name('events.attendees.avatar.store');
    Route::scopeBindings()->delete('events/{event:slug}/attendees/{attendee}/avatar', DeleteAttendeeAvatarController::class)
        ->name('events.attendees.avatar.destroy');
    Route::scopeBindings()->post('events/{event:slug}/attendees/{attendee}/members', StoreAttendeeMemberController::class)
        ->name('events.attendees.members.store');
    Route::scopeBindings()->delete('events/{event:slug}/attendees/{attendee}/members/{member}', DeleteAttendeeMemberController::class)
        ->name('events.attendees.members.destroy');
    // Keyed on the membership rather than the Player, because the membership
    // is what they amend: the seat carries the Faction and the army list, and
    // a corrected address moves that seat to another account.
    Route::scopeBindings()->patch('events/{event:slug}/attendees/{attendee}/members/{membership}', UpdateAttendeeMemberController::class)
        ->name('events.attendees.members.update');
    Route::scopeBindings()->post('events/{event:slug}/attendees/{attendee}/members/{membership}/invite', ResendAttendeeInviteController::class)
        ->name('events.attendees.members.invite');
});
