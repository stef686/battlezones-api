<?php

use App\Enums\CustomFieldType;
use App\Enums\EventOrganiserRole;
use App\Enums\EventStatus;
use App\Enums\PairingFormat;
use App\Enums\SortDirection;
use App\Filament\Resources\Events\Pages\CreateEvent;
use App\Filament\Resources\Events\Pages\EditEvent;
use App\Filament\Resources\Events\Pages\ListEvents;
use App\Filament\Resources\Events\RelationManagers\AttendeesRelationManager;
use App\Filament\Resources\Events\RelationManagers\CustomFieldsRelationManager;
use App\Filament\Resources\Events\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Events\RelationManagers\OrganisersRelationManager;
use App\Filament\Resources\Events\RelationManagers\RoundsRelationManager;
use App\Filament\Resources\Events\RelationManagers\ScoreTypesRelationManager;
use App\Filament\Resources\Events\RelationManagers\UpdatesRelationManager;
use App\Models\Club;
use App\Models\Event;
use App\Models\EventAttendee;
use App\Models\EventCustomField;
use App\Models\EventDocument;
use App\Models\EventScoreType;
use App\Models\EventUpdate;
use App\Models\Game;
use App\Models\GameSystem;
use App\Models\Round;
use App\Models\User;
use App\Notifications\Events\EventCancelledNotification;
use App\Notifications\Events\RemovedFromEventNotification;
use App\Services\UploadStorage;
use Filament\Actions\AttachAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;

beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
});

test('list page renders and shows events', function () {
    $events = Event::factory()->count(3)->create();

    Livewire::test(ListEvents::class)
        ->assertOk()
        ->assertCanSeeTableRecords($events);
});

test('can search events by name', function () {
    $matching = Event::factory()->create(['name' => 'Grand Tournament 2026']);
    $other = Event::factory()->create(['name' => 'Casual Meetup']);

    Livewire::test(ListEvents::class)
        ->searchTable('Grand Tournament 2026')
        ->assertCanSeeTableRecords(collect([$matching]))
        ->assertCanNotSeeTableRecords(collect([$other]));
});

test('can filter events by status', function () {
    $draft = Event::factory()->draft()->create();
    $published = Event::factory()->published()->create();

    Livewire::test(ListEvents::class)
        ->filterTable('status', EventStatus::Draft->value)
        ->assertCanSeeTableRecords(collect([$draft]))
        ->assertCanNotSeeTableRecords(collect([$published]));
});

test('can filter events by game system', function () {
    $gameSystemA = GameSystem::factory()->create();
    $gameSystemB = GameSystem::factory()->create();
    $eventA = Event::factory()->for($gameSystemA, 'gameSystem')->create();
    $eventB = Event::factory()->for($gameSystemB, 'gameSystem')->create();

    Livewire::test(ListEvents::class)
        ->filterTable('game_system_id', $gameSystemA->id)
        ->assertCanSeeTableRecords(collect([$eventA]))
        ->assertCanNotSeeTableRecords(collect([$eventB]));
});

test('can create an event', function () {
    $gameSystem = GameSystem::factory()->create();
    $club = Club::factory()->create();
    $newEvent = Event::factory()->make();

    Livewire::test(CreateEvent::class)
        ->fillForm([
            'name' => $newEvent->name,
            'slug' => $newEvent->slug,
            'description' => $newEvent->description,
            'status' => $newEvent->status->value,
            'pairing_format' => $newEvent->pairing_format->value,
            'game_system_id' => $gameSystem->id,
            'club_id' => $club->id,
            'starts_at' => $newEvent->starts_at,
            'ends_at' => $newEvent->ends_at,
            'venue_name' => $newEvent->venue_name,
            'venue_address' => $newEvent->venue_address,
            'venue_city' => $newEvent->venue_city,
            'venue_country' => $newEvent->venue_country->value,
            'max_attendees' => $newEvent->max_attendees,
        ])
        ->call('create')
        ->assertNotified()
        ->assertRedirect();

    assertDatabaseHas(Event::class, [
        'name' => $newEvent->name,
        'slug' => $newEvent->slug,
        'game_system_id' => $gameSystem->id,
        'club_id' => $club->id,
    ]);
});

test('can edit an event', function () {
    $event = Event::factory()->create();
    $newData = Event::factory()->make();

    Livewire::test(EditEvent::class, ['record' => $event->slug])
        ->fillForm([
            'name' => $newData->name,
            'slug' => $newData->slug,
            'status' => EventStatus::Published->value,
        ])
        ->call('save')
        ->assertNotified();

    assertDatabaseHas(Event::class, [
        'id' => $event->id,
        'name' => $newData->name,
        'slug' => $newData->slug,
        'status' => EventStatus::Published->value,
    ]);
});

test('an admin changing the pairing format lets go of the settings the new format cannot hold', function () {
    $event = Event::factory()
        ->published()
        ->settings(['requires_opposed_allegiance' => true, 'round_count' => 5])
        ->create(['pairing_format' => PairingFormat::Swiss]);

    Livewire::test(EditEvent::class, ['record' => $event->slug])
        ->assertFormFieldEnabled('pairing_format')
        ->fillForm(['pairing_format' => PairingFormat::Knockout->value])
        ->call('save')
        ->assertHasNoFormErrors();

    $event->refresh();

    expect($event->pairing_format)->toBe(PairingFormat::Knockout)
        ->and($event->settings->requiresOpposedAllegiance)->toBeFalse()
        ->and($event->settings->roundCount)->toBeNull();
});

test('an admin cannot change the pairing format once a round has been paired', function () {
    $event = Event::factory()->active()->create(['pairing_format' => PairingFormat::Swiss]);
    Round::factory()->for($event)->create(['number' => 1]);

    Livewire::test(EditEvent::class, ['record' => $event->slug])
        ->assertFormFieldDisabled('pairing_format');
});

test('cancelling an event in the admin panel goes through the cancel, so its players are told', function () {
    $event = Event::factory()->published()->create();
    $player = User::factory()->create();
    EventAttendee::factory()->for($event)->withMember($player)->create();
    Notifications::fake();

    Livewire::test(EditEvent::class, ['record' => $event->slug])
        ->fillForm(['name' => 'Renamed in passing', 'status' => EventStatus::Cancelled->value])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $event->refresh();
    expect($event->status)->toBe(EventStatus::Cancelled)
        ->and($event->cancelled_at)->not->toBeNull()
        ->and($event->name)->toBe('Renamed in passing');
    Notifications::assertSentTo($player, EventCancelledNotification::class);
});

test('a draft cannot be cancelled in the admin panel, and nothing is saved', function () {
    $event = Event::factory()->draft()->create(['name' => 'Unchanged']);

    Livewire::test(EditEvent::class, ['record' => $event->slug])
        ->fillForm(['name' => 'Renamed', 'status' => EventStatus::Cancelled->value])
        ->call('save')
        ->assertHasFormErrors(['status']);

    expect($event->refresh())
        ->status->toBe(EventStatus::Draft)
        ->name->toBe('Unchanged');
});

test('can delete an event', function () {
    $event = Event::factory()->create();

    Livewire::test(EditEvent::class, ['record' => $event->slug])
        ->callAction(DeleteAction::class)
        ->assertNotified()
        ->assertRedirect();

    assertDatabaseMissing(Event::class, ['id' => $event->id]);
});

test('organisers relation manager renders on edit page', function () {
    $organiser = User::factory()->create();
    $event = Event::factory()
        ->hasAttached($organiser, ['role' => EventOrganiserRole::Lead->value], 'organisers')
        ->create();

    Livewire::test(OrganisersRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->assertOk()
        ->assertCanSeeTableRecords($event->organisers);
});

test('can attach an organiser via relation manager', function () {
    $event = Event::factory()->create();
    $user = User::factory()->create();

    Livewire::test(OrganisersRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(AttachAction::class)->table(), [
            'recordId' => $user->id,
            'role' => EventOrganiserRole::Organiser->value,
        ])
        ->assertNotified();

    expect($event->organisers()->whereKey($user->id)->exists())->toBeTrue();
    expect($event->organisers()->whereKey($user->id)->first()->pivot->role)->toBe(EventOrganiserRole::Organiser->value);
});

test('can detach an organiser via relation manager', function () {
    $organiser = User::factory()->create();
    $event = Event::factory()
        ->hasAttached($organiser, ['role' => EventOrganiserRole::Organiser->value], 'organisers')
        ->create();

    Livewire::test(OrganisersRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(DetachAction::class)->table($organiser))
        ->assertNotified();

    expect($event->organisers()->whereKey($organiser->id)->exists())->toBeFalse();
});

test('attendees relation manager renders on edit page', function () {
    $event = Event::factory()
        ->has(EventAttendee::factory()->count(3), 'attendees')
        ->create();

    Livewire::test(AttendeesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->assertOk()
        ->assertCanSeeTableRecords($event->attendees);
});

test('can create an attendee via relation manager', function () {
    $event = Event::factory()->create();

    Livewire::test(AttendeesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(CreateAction::class)->table(), [
            'name' => 'Sons of Terra',
        ])
        ->assertNotified();

    assertDatabaseHas(EventAttendee::class, [
        'event_id' => $event->id,
        'name' => 'Sons of Terra',
    ]);
});

test('can edit an attendee via relation manager', function () {
    $event = Event::factory()->create();
    $attendee = EventAttendee::factory()->for($event)->withMember()->create();

    Livewire::test(AttendeesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(EditAction::class)->table($attendee), [
            'name' => 'Legio Custodes',
        ])
        ->assertNotified();

    assertDatabaseHas(EventAttendee::class, [
        'id' => $attendee->id,
        'name' => 'Legio Custodes',
    ]);
});

test('can delete an attendee via relation manager', function () {
    $event = Event::factory()->create();
    $attendee = EventAttendee::factory()->for($event)->withMember()->create();

    Livewire::test(AttendeesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(DeleteAction::class)->table($attendee))
        ->assertNotified();

    assertDatabaseMissing(EventAttendee::class, ['id' => $attendee->id]);
});

test('deleting an attendee via relation manager tells its players, single and bulk', function (bool $bulk) {
    Notifications::fake();

    $event = Event::factory()->published()->create();
    $player = User::factory()->create();
    $attendee = EventAttendee::factory()->for($event)->withMember($player)->create();

    Livewire::test(AttendeesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->selectTableRecords([$attendee])
        ->callAction($bulk
            ? TestAction::make(DeleteBulkAction::class)->table()->bulk()
            : TestAction::make(DeleteAction::class)->table($attendee));

    Notifications::assertSentTo($player, RemovedFromEventNotification::class, fn (RemovedFromEventNotification $notification): bool => $notification->removedBy->is(auth()->user()));
})->with(['single' => false, 'bulk' => true]);

test('deleting an attendee via relation manager removes its avatar file', function () {
    Storage::fake(UploadStorage::name());

    $event = Event::factory()->create();
    $attendee = EventAttendee::factory()->for($event)->withMember()->create();
    $path = "avatars/{$attendee->id}/badge.webp";
    UploadStorage::disk()->put($path, 'badge');
    $attendee->forceFill(['avatar_path' => $path])->save();

    Livewire::test(AttendeesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(DeleteAction::class)->table($attendee));

    expect(UploadStorage::disk()->exists($path))->toBeFalse();
});

test('a paired attendee is refused deletion via relation manager', function () {
    $event = Event::factory()->active()->create();
    $attendee = EventAttendee::factory()->for($event)->withMember()->create();
    $round = Round::factory()->for($event)->live()->create(['number' => 1]);
    Game::factory()->for($round)->create()->attendees()->attach($attendee);

    Livewire::test(AttendeesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(DeleteAction::class)->table($attendee))
        ->assertNotified('This team has been paired, so it cannot be deleted. Drop it instead.');

    assertDatabaseHas(EventAttendee::class, ['id' => $attendee->id]);
});

test('a bulk delete removes unpaired attendees and reports the paired ones as refused', function () {
    $event = Event::factory()->active()->create();
    $unpaired = EventAttendee::factory()->for($event)->withMember()->create();
    $paired = EventAttendee::factory()->for($event)->withMember()->create(['name' => 'The Iron Warband']);
    $round = Round::factory()->for($event)->live()->create(['number' => 1]);
    Game::factory()->for($round)->create()->attendees()->attach($paired);

    Livewire::test(AttendeesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->selectTableRecords([$unpaired, $paired])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertNotified(
            Notification::make()
                ->warning()
                ->title('Deleted 1 of 2')
                ->body('<p>Already paired, so not deleted: The Iron Warband. Drop them instead.</p>')
                ->persistent(),
        );

    assertDatabaseMissing(EventAttendee::class, ['id' => $unpaired->id]);
    assertDatabaseHas(EventAttendee::class, ['id' => $paired->id]);
});

test('a bulk delete of only paired attendees deletes none and reports every one as refused', function () {
    $event = Event::factory()->active()->create();
    $first = EventAttendee::factory()->for($event)->withMember()->create(['name' => 'The Iron Warband']);
    $second = EventAttendee::factory()->for($event)->withMember()->create(['name' => 'The Ashen Host']);
    $round = Round::factory()->for($event)->live()->create(['number' => 1]);
    Game::factory()->for($round)->create()->attendees()->attach([$first->id, $second->id]);

    Livewire::test(AttendeesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->selectTableRecords([$first, $second])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertNotified(
            Notification::make()
                ->danger()
                ->title('Failed to delete')
                ->body('<p>Already paired, so not deleted: The Iron Warband, The Ashen Host. Drop them instead.</p>')
                ->persistent(),
        );

    assertDatabaseHas(EventAttendee::class, ['id' => $first->id]);
    assertDatabaseHas(EventAttendee::class, ['id' => $second->id]);
});

test('can search attendees by the name they compete under', function () {
    $event = Event::factory()->create();
    $matching = EventAttendee::factory()
        ->for($event)
        ->withMember()
        ->create(['name' => 'John Smith']);
    $other = EventAttendee::factory()
        ->for($event)
        ->withMember()
        ->create(['name' => 'Jane Doe']);

    Livewire::test(AttendeesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->searchTable('John Smith')
        ->assertCanSeeTableRecords(collect([$matching]))
        ->assertCanNotSeeTableRecords(collect([$other]));
});

test('rounds relation manager renders on edit page', function () {
    $event = Event::factory()
        ->has(Round::factory()->count(3), 'rounds')
        ->create();

    Livewire::test(RoundsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->assertOk()
        ->assertCanSeeTableRecords($event->rounds);
});

test('can create a round via relation manager', function () {
    $event = Event::factory()->create();

    Livewire::test(RoundsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(CreateAction::class)->table(), [
            'number' => 1,
            'name' => 'Round One',
        ])
        ->assertNotified();

    assertDatabaseHas(Round::class, [
        'event_id' => $event->id,
        'number' => 1,
        'name' => 'Round One',
    ]);
});

test('can edit a round via relation manager', function () {
    $event = Event::factory()->create();
    $round = Round::factory()->for($event)->create();

    Livewire::test(RoundsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(EditAction::class)->table($round), [
            'name' => 'Updated Round',
        ])
        ->assertNotified();

    assertDatabaseHas(Round::class, [
        'id' => $round->id,
        'name' => 'Updated Round',
    ]);
});

test('can delete a round via relation manager', function () {
    $event = Event::factory()->create();
    $round = Round::factory()->for($event)->create();

    Livewire::test(RoundsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(DeleteAction::class)->table($round))
        ->assertNotified();

    assertDatabaseMissing(Round::class, ['id' => $round->id]);
});

test('custom fields relation manager renders on edit page', function () {
    $event = Event::factory()
        ->has(EventCustomField::factory()->count(3), 'customFields')
        ->create();

    Livewire::test(CustomFieldsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->assertOk()
        ->assertCanSeeTableRecords($event->customFields);
});

test('can create a custom field via relation manager', function () {
    $event = Event::factory()->create();

    Livewire::test(CustomFieldsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(CreateAction::class)->table(), [
            'name' => 'Favorite Color',
            'type' => CustomFieldType::Text->value,
            'display_order' => 1,
        ])
        ->assertNotified();

    assertDatabaseHas(EventCustomField::class, [
        'event_id' => $event->id,
        'name' => 'Favorite Color',
        'type' => CustomFieldType::Text->value,
        'display_order' => 1,
    ]);
});

test('can edit a custom field via relation manager', function () {
    $event = Event::factory()->create();
    $field = EventCustomField::factory()->for($event)->create();

    Livewire::test(CustomFieldsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(EditAction::class)->table($field), [
            'name' => 'Updated Field',
            'type' => CustomFieldType::Select->value,
        ])
        ->assertNotified();

    assertDatabaseHas(EventCustomField::class, [
        'id' => $field->id,
        'name' => 'Updated Field',
        'type' => CustomFieldType::Select->value,
    ]);
});

test('can delete a custom field via relation manager', function () {
    $event = Event::factory()->create();
    $field = EventCustomField::factory()->for($event)->create();

    Livewire::test(CustomFieldsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(DeleteAction::class)->table($field))
        ->assertNotified();

    assertDatabaseMissing(EventCustomField::class, ['id' => $field->id]);
});

test('score types relation manager renders on edit page', function () {
    $event = Event::factory()
        ->has(EventScoreType::factory()->count(3), 'scoreTypes')
        ->create();

    Livewire::test(ScoreTypesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->assertOk()
        ->assertCanSeeTableRecords($event->scoreTypes);
});

test('can create a score type via relation manager', function () {
    $event = Event::factory()->create();

    Livewire::test(ScoreTypesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(CreateAction::class)->table(), [
            'name' => 'Battle Points',
            'abbreviation' => 'BP',
            'slug' => 'battle-points',
            'sort_direction' => SortDirection::Desc->value,
            'display_order' => 1,
        ])
        ->assertNotified();

    assertDatabaseHas(EventScoreType::class, [
        'event_id' => $event->id,
        'name' => 'Battle Points',
        'abbreviation' => 'BP',
        'slug' => 'battle-points',
        'sort_direction' => SortDirection::Desc->value,
        'display_order' => 1,
    ]);
});

test('can edit a score type via relation manager', function () {
    $event = Event::factory()->create();
    $scoreType = EventScoreType::factory()->for($event)->create();

    Livewire::test(ScoreTypesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(EditAction::class)->table($scoreType), [
            'name' => 'VP Difference',
            'slug' => 'vp-difference',
            'sort_direction' => SortDirection::Asc->value,
        ])
        ->assertNotified();

    assertDatabaseHas(EventScoreType::class, [
        'id' => $scoreType->id,
        'name' => 'VP Difference',
        'slug' => 'vp-difference',
        'sort_direction' => SortDirection::Asc->value,
    ]);
});

test('can delete a score type via relation manager', function () {
    $event = Event::factory()->create();
    $scoreType = EventScoreType::factory()->for($event)->create();

    Livewire::test(ScoreTypesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(DeleteAction::class)->table($scoreType))
        ->assertNotified();

    assertDatabaseMissing(EventScoreType::class, ['id' => $scoreType->id]);
});

test('updates relation manager renders on edit page', function () {
    $event = Event::factory()
        ->has(EventUpdate::factory()->count(3), 'updates')
        ->create();

    Livewire::test(UpdatesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->assertOk()
        ->assertCanSeeTableRecords($event->updates);
});

test('can create an update via relation manager', function () {
    $event = Event::factory()->create();
    $author = User::factory()->create();
    $publishedAt = now()->startOfMinute();

    Livewire::test(UpdatesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(CreateAction::class)->table(), [
            'title' => 'Round 1 Results',
            'body' => '<p>Results are in!</p>',
            'user_id' => $author->id,
            'published_at' => $publishedAt,
            'pinned_at' => null,
        ])
        ->assertNotified();

    assertDatabaseHas(EventUpdate::class, [
        'event_id' => $event->id,
        'title' => 'Round 1 Results',
        'body' => '<p>Results are in!</p>',
        'user_id' => $author->id,
    ]);
});

test('can edit an update via relation manager', function () {
    $event = Event::factory()->create();
    $update = EventUpdate::factory()->for($event)->create([
        'published_at' => now(),
    ]);

    Livewire::test(UpdatesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(EditAction::class)->table($update), [
            'title' => 'Updated Title',
            'body' => '<p>Updated body</p>',
        ])
        ->assertNotified();

    assertDatabaseHas(EventUpdate::class, [
        'id' => $update->id,
        'title' => 'Updated Title',
        'body' => '<p>Updated body</p>',
    ]);
});

test('can delete an update via relation manager', function () {
    $event = Event::factory()->create();
    $update = EventUpdate::factory()->for($event)->create([
        'published_at' => now(),
    ]);

    Livewire::test(UpdatesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(DeleteAction::class)->table($update))
        ->assertNotified();

    assertDatabaseMissing(EventUpdate::class, ['id' => $update->id]);
});

test('documents relation manager renders on edit page', function () {
    $event = Event::factory()
        ->has(EventDocument::factory()->count(3), 'documents')
        ->create();

    Livewire::test(DocumentsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->assertOk()
        ->assertCanSeeTableRecords($event->documents);
});

test('can delete a document via relation manager', function () {
    $event = Event::factory()->create();
    $document = EventDocument::factory()->for($event)->create();

    Livewire::test(DocumentsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->callAction(TestAction::make(DeleteAction::class)->table($document))
        ->assertNotified();

    assertDatabaseMissing(EventDocument::class, ['id' => $document->id]);
});

test('once results are in, an admin cannot add, remove or switch a column players enter', function () {
    [$event] = submittedGame();
    $victoryPoints = $event->scoreTypes()->where('slug', 'victory-points')->sole();
    $matchPoints = EventScoreType::factory()->matchPoints()->for($event)->create();

    Livewire::test(ScoreTypesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->assertActionHidden(TestAction::make(CreateAction::class)->table())
        ->assertActionHidden(TestAction::make(DeleteAction::class)->table($victoryPoints))
        ->assertActionVisible(TestAction::make(DeleteAction::class)->table($matchPoints))
        ->assertActionHidden(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->mountAction(TestAction::make(EditAction::class)->table($victoryPoints))
        ->assertFormFieldDisabled('is_derived', 'mountedActionSchema0');
});

test('before any result, an admin can still add, remove and switch columns', function () {
    $event = Event::factory()->create();
    $scoreType = EventScoreType::factory()->for($event)->create();

    Livewire::test(ScoreTypesRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => EditEvent::class,
    ])
        ->assertActionVisible(TestAction::make(CreateAction::class)->table())
        ->assertActionVisible(TestAction::make(DeleteAction::class)->table($scoreType))
        ->mountAction(TestAction::make(EditAction::class)->table($scoreType))
        ->assertFormFieldEnabled('is_derived', 'mountedActionSchema0');
});
