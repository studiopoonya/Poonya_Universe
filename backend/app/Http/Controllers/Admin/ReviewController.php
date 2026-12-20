<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Booking, Setting};
use App\Notifications\ReviewRequest;
use App\Services\{Activity, MailSettings};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Notification;

/** Admin → Review Bisnis: the day-after email that asks customers for a Google review. */
class ReviewController extends Controller
{
    private const LINK_RULES = ['string', 'url:https', 'max:500'];

    private const MESSAGES = [
        'url.required_if' => 'Isi link review dulu sebelum menyalakannya.',
        'url.required'    => 'Isi link review dulu.',
        'url.url'         => 'Link review harus lengkap, diawali https://',
    ];

    public function index(): JsonResponse
    {
        return response()->json([
            'enabled'         => Setting::get('review_enabled') === '1',
            'url'             => Setting::get('review_url') ?? '',
            'message'         => ReviewRequest::message(),
            'default_message' => ReviewRequest::DEFAULT_MESSAGE,
            'sent_30_days'    => Booking::where('review_asked_at', '>=', now()->subDays(30))->count(),
            'last_sent_at'    => Booking::max('review_asked_at'),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'url'     => ['nullable', 'required_if:enabled,true', ...self::LINK_RULES],
            'message' => ['nullable', 'string', 'max:1000'],
        ], self::MESSAGES);

        Setting::set('review_enabled', $data['enabled'] ? '1' : '0');
        Setting::set('review_url', $data['url'] ?? null);
        Setting::set('review_message', $data['message'] ?? null);
        Activity::log('settings.review', 'Email minta review ' . ($data['enabled'] ? 'dinyalakan' : 'dimatikan') . ' / diubah');

        return response()->json(['message' => $data['enabled'] ? 'Disimpan. Email review aktif.' : 'Disimpan. Email review mati.']);
    }

    /** The email as a customer would get it, with what is in the form now. */
    public function test(Request $request): JsonResponse
    {
        $data = $request->validate([
            'to'      => ['required', 'email'],
            'url'     => ['required', ...self::LINK_RULES],
            'message' => ['nullable', 'string', 'max:1000'],
        ], self::MESSAGES);

        MailSettings::apply();
        try {
            Notification::route('mail', $data['to'])->notifyNow(new ReviewRequest($request->user()->name, $data['url'], $data['message'] ?? null));
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Gagal mengirim: ' . $e->getMessage()], 422);
        }

        return response()->json(['message' => "Contoh email terkirim ke {$data['to']}."]);
    }
}
