<?php

namespace App\Services;

use App\Models\{Booking, PromoCode, Setting};
use App\Notifications\ReferralReward;
use Illuminate\Support\Facades\{DB, Notification};
use Illuminate\Support\Str;

/**
 * "Ajak teman": every customer with a confirmed booking gets a personal code. A new customer
 * using it gets a discount on their first booking; once that booking is paid, the code's owner
 * is emailed a one-time reward code for their next booking.
 *
 * Both codes are ordinary promo_codes rows (kind = referral / reward), so pricing, quotas and
 * reporting treat them like any other promo.
 */
class Referral
{
    public const REWARD_VALID_DAYS = 90;

    /** @return array{enabled:bool, friend_percent:int, reward_percent:int} */
    public static function settings(): array
    {
        return [
            'enabled'        => Setting::get('referral_enabled') === '1',
            'friend_percent' => (int) (Setting::get('referral_friend_percent') ?? 10),
            'reward_percent' => (int) (Setting::get('referral_reward_percent') ?? 10),
        ];
    }

    public static function saveSettings(bool $enabled, int $friendPercent, int $rewardPercent): void
    {
        Setting::set('referral_enabled', $enabled ? '1' : '0');
        Setting::set('referral_friend_percent', (string) $friendPercent);
        Setting::set('referral_reward_percent', (string) $rewardPercent);

        // Existing personal codes follow the new discount and on/off switch
        PromoCode::where('kind', 'referral')->update(['value' => $friendPercent, 'is_active' => $enabled]);
    }

    /** The customer's personal code, if they have one (and the program is on). */
    public static function codeFor(string $email): ?PromoCode
    {
        if (! self::settings()['enabled']) return null;

        return PromoCode::where('kind', 'referral')->where('owner_email', strtolower(trim($email)))->first();
    }

    /** Called whenever a booking becomes confirmed (paid online, cash at the desk, 100% promo). */
    public static function onConfirmed(Booking $booking): void
    {
        $s = self::settings();
        if (! $s['enabled']) return;

        try {
            self::ensureCode($booking, $s['friend_percent']);
            self::rewardReferrer($booking, $s['reward_percent']);
        } catch (\Throwable $e) {
            report($e); // a referral hiccup must never undo a confirmed payment
        }
    }

    private static function ensureCode(Booking $booking, int $percent): void
    {
        $email = strtolower(trim($booking->customer_email));
        if (PromoCode::where('kind', 'referral')->where('owner_email', $email)->exists()) return;

        // e.g. REF-BUDI7Q2X — readable, and the random tail keeps it unguessable
        $name = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', Str::ascii($booking->customer_name)), 0, 6)) ?: 'TEMAN';
        do {
            $code = "REF-{$name}" . strtoupper(Str::random(4));
        } while (PromoCode::where('code', $code)->exists());

        PromoCode::create([
            'code' => $code, 'kind' => 'referral', 'owner_email' => $email,
            'type' => 'percent', 'value' => $percent, 'is_active' => true,
        ]);
    }

    private static function rewardReferrer(Booking $booking, int $percent): void
    {
        $used = $booking->promoCode;
        if (! $used || $used->kind !== 'referral' || ! $used->owner_email) return;

        $reward = DB::transaction(function () use ($booking, $used, $percent) {
            // source_booking_id is unique: one reward per referred booking, however often this runs
            if (PromoCode::where('source_booking_id', $booking->id)->lockForUpdate()->exists()) return null;

            do {
                $code = 'HADIAH-' . strtoupper(Str::random(6));
            } while (PromoCode::where('code', $code)->exists());

            return PromoCode::create([
                'code' => $code, 'kind' => 'reward', 'owner_email' => $used->owner_email, 'source_booking_id' => $booking->id,
                'type' => 'percent', 'value' => $percent, 'max_uses' => 1, 'is_active' => true,
                'starts_at' => today(), 'ends_at' => today()->addDays(self::REWARD_VALID_DAYS),
            ]);
        });

        if (! $reward) return;

        Notification::route('mail', $used->owner_email)->notify(new ReferralReward($reward, $booking->customer_name));
        Activity::log('referral.rewarded', "Hadiah referral {$reward->code} ({$percent}%) untuk {$used->owner_email} karena {$booking->customer_name} booking pakai kode {$used->code}", $booking);
    }
}
