<?php

namespace App\Console\Commands;

use App\Models\{Booking, Setting};
use App\Notifications\ReviewRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class SendReviewRequests extends Command
{
    /** Regulars aren't asked after every visit. */
    private const ASK_AGAIN_AFTER_DAYS = 90;

    protected $signature = 'bookings:ask-review';

    protected $description = 'Thank customers who came yesterday and ask for a Google review (only when turned on in Admin → Review Bisnis)';

    public function handle(): int
    {
        $url = Setting::get('review_url');
        if (! $url || Setting::get('review_enabled') !== '1') {
            $this->info('Email review mati.');

            return self::SUCCESS;
        }

        $sent = 0;
        Booking::where('status', 'confirmed')
            ->whereNotNull('checked_in_at')
            ->whereNull('review_asked_at')
            // A few days back, in case the server was down yesterday
            ->whereHas('slot', fn ($q) => $q->whereDate('date', '<', today())->whereDate('date', '>=', today()->subDays(3)))
            ->eachById(function (Booking $b) use (&$sent, $url) {
                $askedBefore = Booking::where('customer_email', $b->customer_email)
                    ->where('review_asked_at', '>', now()->subDays(self::ASK_AGAIN_AFTER_DAYS))->exists();
                if ($askedBefore) return;

                Notification::route('mail', $b->customer_email)->notify(new ReviewRequest($b->customer_name, $url));
                $b->update(['review_asked_at' => now()]);
                $sent++;
            });

        $this->info("Permintaan review terkirim: {$sent}");

        return self::SUCCESS;
    }
}
