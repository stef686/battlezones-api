<?php

namespace Database\Factories;

use App\Models\Event;
use App\Models\FeedbackInvitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<FeedbackInvitation>
 */
class FeedbackInvitationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // One reading of the clock for both: two would drift a second apart
        // whenever it ticks between them, and the lifetime with them (#278).
        $sentAt = now();

        return [
            'event_id' => Event::factory(),
            'user_id' => User::factory(),
            'token' => FeedbackInvitation::hashToken(Str::random(64)),
            'sent_at' => $sentAt,
            'expires_at' => $sentAt->copy()->addDays(FeedbackInvitation::LIFETIME_DAYS),
            'submitted_at' => null,
        ];
    }

    public function expired(): self
    {
        return $this->state(function (): array {
            $expiredAt = now()->subDay();

            return [
                'sent_at' => $expiredAt->copy()->subDays(FeedbackInvitation::LIFETIME_DAYS),
                'expires_at' => $expiredAt,
            ];
        });
    }
}
