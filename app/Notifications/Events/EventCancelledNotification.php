<?php

namespace App\Notifications\Events;

use App\Models\Event;
use App\Models\User;
use App\Notifications\Concerns\EscapesMarkdown;
use App\Services\Frontend;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An Event this User had a stake in has been called off.
 *
 * Transactional, like RemovedFromEventNotification: email goes to everyone,
 * claimed or not, because email is the only way to reach an unclaimed Player.
 * A claimed User gets an in-app entry too. There is no NotificationType for
 * it, so it never shows as a preference and cannot be switched off.
 *
 * The reason is read from the Event when the mail is rendered rather than
 * carried: a Cancelled Event takes no changes, so it cannot have moved.
 * The names and the reason are typed by Users, so they are kept literal in
 * the mail's Markdown lines.
 */
class EventCancelledNotification extends Notification implements ShouldQueue
{
    use EscapesMarkdown;
    use Queueable;

    public const TYPE = 'event_cancelled';

    private const UNNAMED_CANCELLER = 'An organiser';

    /**
     * Built through cancelledBy(), which resolves the canceller's name at the
     * moment of the cancel.
     */
    private function __construct(
        public Event $event,
        public User $cancelledBy,
        public string $cancellerName,
    ) {}

    /**
     * The canceller is named when the recipients know them, as an Organiser
     * of the Event; a platform admin reads as "An organiser".
     */
    public static function cancelledBy(Event $event, User $cancelledBy): self
    {
        $cancellerName = $event->isOrganisedBy($cancelledBy) ? $cancelledBy->public_name : self::UNNAMED_CANCELLER;

        return new self($event, $cancelledBy, $cancellerName);
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        /** @var User $notifiable */
        return $notifiable->isClaimed() ? ['mail', 'database'] : ['mail'];
    }

    /**
     * @return array{type: string, event_id: int, actor_id: int}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => self::TYPE,
            'event_id' => $this->event->id,
            'actor_id' => $this->cancelledBy->id,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $cancellerName = self::escapeMarkdown($this->cancellerName);
        $eventName = self::escapeMarkdown($this->event->name);

        $mail = (new MailMessage())
            ->subject("{$this->event->name} has been cancelled")
            ->line("{$cancellerName} has cancelled {$eventName}.");

        if ($this->event->cancellation_reason !== null) {
            $mail->line('“'.self::escapeMarkdown($this->event->cancellation_reason).'”');
        }

        return $mail
            ->action('View the event', Frontend::eventUrl($this->event))
            ->salutation('The Battlezones Team');
    }
}
