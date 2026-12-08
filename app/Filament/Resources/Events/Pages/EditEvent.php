<?php

namespace App\Filament\Resources\Events\Pages;

use App\Actions\Events\CancelEvent;
use App\Enums\EventStatus;
use App\Filament\Resources\Events\EventResource;
use App\Models\Event;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditEvent extends EditRecord
{
    protected static string $resource = EventResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /**
     * A move into Cancelled goes through CancelEvent, as the API's does, so
     * everyone with a stake is told, `cancelled_at` is set and every Poll is
     * closed. It runs before the rest is saved, so a refused cancel (a Draft,
     * a Completed Event) saves nothing and shows why against the status.
     *
     * Any other move, out of Cancelled included, is the admin's plain write.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Event $record */
        $status = $data['status'] instanceof EventStatus ? $data['status'] : EventStatus::from($data['status']);

        if ($status === EventStatus::Cancelled && $record->status !== EventStatus::Cancelled) {
            try {
                app(CancelEvent::class)->execute($record, self::admin());
            } catch (ValidationException $refusal) {
                throw ValidationException::withMessages(['data.status' => $refusal->errors()['status']]);
            }

            unset($data['status']);
        }

        return parent::handleRecordUpdate($record, $data);
    }

    private static function admin(): User
    {
        $admin = Filament::auth()->user();

        throw_unless($admin instanceof User, AuthenticationException::class);

        return $admin;
    }
}
