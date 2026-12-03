<?php

namespace App\Support;

use App\Models\Booking;
use App\Services\Receipt;
use Carbon\Carbon;
use Illuminate\Support\HtmlString;

/**
 * Building blocks for the coloured booking emails (styles live in the mail theme CSS).
 * Each returns one line of HTML — no blank lines — so it survives the Markdown step
 * of MailMessage::line(). Every value is escaped.
 */
class MailDetails
{
    private const HIDDEN_COLON = '<span style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:0;">: </span>';

    /** Status pill at the top of an email. $tone: success | info | warning | error | brand */
    public static function badge(string $text, string $tone = 'brand'): HtmlString
    {
        return new HtmlString('<div><span class="badge badge-' . e($tone) . '">' . e($text) . '</span></div>');
    }

    /**
     * Booking "ticket": label → value rows. A null value skips the row; the key '---' draws a divider.
     * Values wrapped as ['mono' => '…'] are shown in a code font (order IDs).
     *
     * @param  array<string, string|array{mono:string}|null>  $rows
     */
    public static function ticket(array $rows): HtmlString
    {
        $html = '';
        foreach ($rows as $label => $value) {
            if ($value === null || $value === '') continue;
            if (str_starts_with((string) $label, '---')) {
                $html .= "<tr class=\"divider\"><td colspan=\"2\">&nbsp;</td></tr>\n";
                continue;
            }
            $mono  = is_array($value);
            // The hidden ": " and the line break only show in the plain-text copy of the email
            // (tags are stripped there), so it reads "Studio: Studio A" instead of "StudioStudio A"
            $html .= '<tr><td class="label">' . e($label) . self::HIDDEN_COLON . '</td><td class="' . ($mono ? 'value-mono' : 'value') . '">'
                . e($mono ? $value['mono'] : $value) . "</td></tr>\n";
        }

        // Single newlines are fine inside an HTML block; only a blank line would end it
        return new HtmlString("<table class=\"details\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" role=\"presentation\">\n" . $html . '</table>');
    }

    /** The standard rows for a booking, plus any extra ones. */
    public static function booking(Booking $b, array $extra = []): HtmlString
    {
        $b->loadMissing(['studio', 'slot', 'addons']);

        return self::ticket([
            'Studio'   => $b->studio?->name,
            'Tanggal'  => $b->slot ? Carbon::parse($b->slot->date)->locale('id')->translatedFormat('l, d F Y') : null,
            ($b->isPhotobox() ? 'Jam datang' : 'Waktu') => $b->slot ? $b->timeRange() . ' WIB (' . $b->lengthLabel() . ')' : null,
            'Add-on'   => $b->addons->isNotEmpty() ? $b->addons->map(fn ($a) => $a->qty > 1 ? "{$a->name} ×{$a->qty}" : $a->name)->implode(', ') : null,
            ...$extra,
            '---'      => true,
            'Order ID' => ['mono' => $b->order_id],
        ]);
    }

    /** Yellow call-out for something the reader must not miss. */
    public static function note(string $text): HtmlString
    {
        return new HtmlString('<div class="note">' . e($text) . '</div>');
    }

    /** Referral / reward box with a big code. */
    public static function gift(string $title, string $text, string $code): HtmlString
    {
        return new HtmlString('<div class="gift"><strong>' . e($title) . '</strong><br><span style="font-size:13px;">' . e($text) . '</span><br><span class="gift-code">' . e($code) . '</span></div>');
    }

    public static function rupiah(?int $n): string
    {
        return Receipt::rupiah($n);
    }
}
