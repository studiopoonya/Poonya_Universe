<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Booking, PromoCode};
use App\Services\{Activity, Referral};
use Illuminate\Http\{JsonResponse, Request};

/** "Ajak teman" settings and how well it's doing (shown on the Promo page). */
class ReferralController extends Controller
{
    public function index(): JsonResponse
    {
        $referralIds = PromoCode::where('kind', 'referral')->pluck('id');

        return response()->json([
            ...Referral::settings(),
            'stats' => [
                'codes'          => $referralIds->count(),
                'referred_paid'  => Booking::whereIn('promo_code_id', $referralIds)->where('status', 'confirmed')->count(),
                'rewards_issued' => PromoCode::where('kind', 'reward')->count(),
                'rewards_used'   => Booking::whereIn('promo_code_id', PromoCode::where('kind', 'reward')->select('id'))->where('status', 'confirmed')->count(),
            ],
            // Most recent referred bookings, to see who brings in friends
            'recent' => Booking::with('promoCode:id,code,owner_email')
                ->whereIn('promo_code_id', $referralIds)
                ->whereIn('status', ['confirmed', 'onsite', 'pending'])
                ->latest()->limit(10)
                ->get(['id', 'order_id', 'customer_name', 'status', 'promo_code_id', 'discount_amount', 'created_at']),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled'        => ['required', 'boolean'],
            'friend_percent' => ['required', 'integer', 'between:1,100'],
            'reward_percent' => ['required', 'integer', 'between:1,100'],
        ]);

        Referral::saveSettings($data['enabled'], $data['friend_percent'], $data['reward_percent']);
        Activity::log('referral.settings', 'Program referral ' . ($data['enabled'] ? "aktif (teman {$data['friend_percent']}%, hadiah {$data['reward_percent']}%)" : 'dimatikan'));

        return response()->json(['message' => 'Pengaturan referral disimpan.']);
    }
}
