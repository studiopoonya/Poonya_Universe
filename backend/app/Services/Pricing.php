<?php

namespace App\Services;

use App\Models\{Addon, Booking, PromoCode, Slot, Studio};
use Carbon\Carbon;

/**
 * Single source of truth for what a booking costs: weekday/weekend studio price
 * minus an optional promo code, plus add-ons. Used by the quote endpoint, customer
 * booking and walk-in booking, so the price shown is always the price charged.
 *
 * The promo discount applies to the studio sessions only, not to add-ons.
 */
class Pricing
{
    /**
     * @param  array<int|string, int>  $addons  addon id => quantity
     * @param  string|null  $email  customer's email: needed to check referral / reward codes
     * @return array{per_session:int, sessions:int, base_price:int, is_weekend:bool, discount:int, addons:array, addons_total:int, addons_error:?string, total:int, promo:?PromoCode, promo_error:?string}
     */
    public static function quote(Studio $studio, Slot $slot, ?string $promoCode = null, int $sessions = 1, array $addons = [], ?string $email = null): array
    {
        $isWeekend = Carbon::parse($slot->date)->isWeekend();
        $perSession = $isWeekend && $studio->weekend_price ? (int) $studio->weekend_price : (int) $studio->price;
        $base       = $perSession * max(1, $sessions); // promo applies to the whole run of sessions

        $promo = null;
        $error = null;
        $code  = strtoupper(trim((string) $promoCode));

        if ($code !== '') {
            $promo = PromoCode::where('code', $code)->first();
            $error = $promo ? ($promo->unusableReason() ?? self::studioTypeError($promo, $studio) ?? self::personalCodeError($promo, $email)) : 'Kode promo tidak ditemukan.';
            if ($error) $promo = null;
        }

        $discount = $promo ? $promo->discountFor($base) : 0;
        [$lines, $addonsError] = self::addonLines($addons, $studio);
        $addonsTotal = array_sum(array_column($lines, 'total'));

        return [
            'per_session'  => $perSession,
            'sessions'     => max(1, $sessions),
            'base_price'   => $base,
            'is_weekend'   => $isWeekend && (bool) $studio->weekend_price,
            'discount'     => $discount,
            'addons'       => $lines,
            'addons_total' => $addonsTotal,
            'addons_error' => $addonsError,
            'total'        => $base - $discount + $addonsTotal,
            'promo'        => $promo,
            'promo_error'  => $error,
        ];
    }

    /** A promo limited to self studios / photobox used on the other kind. */
    private static function studioTypeError(PromoCode $promo, Studio $studio): ?string
    {
        if ($studio->accepts($promo->studio_type)) return null;

        return 'Kode promo ini hanya berlaku untuk ' . ($promo->studio_type === 'photobox' ? 'Photobox' : 'Self Studio') . '.';
    }

    /**
     * Referral codes are for a friend's first booking (never the owner's own);
     * reward codes only work for the person who earned them.
     * Without an email (price preview before the details step) they're accepted and checked again at checkout.
     */
    private static function personalCodeError(PromoCode $promo, ?string $email): ?string
    {
        $email = strtolower(trim((string) $email));
        if ($email === '' || $promo->kind === 'promo') return null;

        if ($promo->kind === 'reward') {
            return $email === strtolower((string) $promo->owner_email) ? null : 'Kode hadiah ini hanya bisa dipakai pemiliknya (email yang menerima kode).';
        }

        if ($email === strtolower((string) $promo->owner_email)) {
            return 'Kode referral tidak bisa dipakai sendiri. Bagikan ke teman supaya kamu dapat hadiah!';
        }
        $returning = Booking::whereRaw('LOWER(customer_email) = ?', [$email])->where('status', 'confirmed')->exists();

        return $returning ? 'Kode referral hanya untuk customer baru (booking pertama).' : null;
    }

    /**
     * @param  array<int|string, int>  $wanted  addon id => quantity (0 / missing = not taken)
     * @return array{0: list<array{addon_id:int, name:string, price:int, qty:int, total:int}>, 1: ?string}
     */
    private static function addonLines(array $wanted, Studio $studio): array
    {
        $wanted = array_filter(array_map('intval', $wanted), fn ($q) => $q > 0);
        if (! $wanted) return [[], null];

        $found = Addon::active()->whereIn('id', array_keys($wanted))->get()->keyBy('id');
        $lines = [];
        $error = null;

        foreach ($wanted as $id => $qty) {
            $addon = $found->get((int) $id);
            if (! $addon || ! $studio->accepts($addon->studio_type)) {
                $error = 'Salah satu add-on sudah tidak tersedia. Silakan pilih ulang.';
                continue;
            }
            if ($qty > $addon->max_qty) {
                $error = "Jumlah {$addon->name} maksimal {$addon->max_qty}.";
                $qty   = $addon->max_qty;
            }
            $lines[] = ['addon_id' => $addon->id, 'name' => $addon->name, 'price' => $addon->price, 'qty' => $qty, 'total' => $addon->price * $qty];
        }

        return [$lines, $error];
    }
}
