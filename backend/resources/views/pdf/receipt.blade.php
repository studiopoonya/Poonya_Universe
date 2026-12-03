@php($rp = fn ($n) => \App\Services\Receipt::rupiah($n))
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Invoice {{ $number }}</title>
<style>
  @page { margin: 28px 30px; }
  * { font-family: DejaVu Sans, sans-serif; }
  body { color: #1A1A2E; font-size: 10.5px; line-height: 1.45; }
  table { width: 100%; border-collapse: collapse; }
  .r { text-align: right; }
  .muted { color: #6b7280; }

  .head td { vertical-align: top; }
  .brand { font-size: 20px; font-weight: bold; color: #7C3AED; }
  .title { font-size: 22px; font-weight: bold; letter-spacing: 4px; }
  .bar { height: 5px; background: #7C3AED; margin: 12px 0 16px; border-bottom: 2px solid #1A1A2E; }

  .meta td { padding: 0 0 2px; vertical-align: top; }
  .label { font-size: 8.5px; font-weight: bold; text-transform: uppercase; letter-spacing: 1.5px; color: #7C3AED; margin-bottom: 3px; }
  .kv td { padding: 1.5px 0; }
  .kv td.l { color: #6b7280; width: 33%; }

  .items { margin-top: 18px; }
  .items th { text-align: left; font-size: 8.5px; text-transform: uppercase; letter-spacing: 1px; color: #fff; background: #1A1A2E; padding: 6px 8px; }
  .items td { padding: 9px 8px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
  .items th.r, .items td.r { text-align: right; }

  .sum td { padding: 3px 8px; }
  .total td { font-size: 14px; font-weight: bold; padding: 8px; background: #F5F3FF; border-top: 2px solid #1A1A2E; }
  .total td.r { color: #7C3AED; }

  /* Rubber stamp: rotated double frame, a little see-through so the text under it still reads */
  .stamp-wrap { position: relative; height: 0; }
  .stamp {
    position: absolute; left: 175px; top: -128px; width: 190px;
    transform: rotate(-14deg);
    border: 4px double #DC2626; border-radius: 10px; padding: 6px 4px 7px;
    color: #DC2626; text-align: center; opacity: .82;
  }
  .stamp .big { font-size: 34px; font-weight: bold; letter-spacing: 7px; line-height: 1.05; }
  .stamp .line { border-top: 1.5px solid #DC2626; margin: 3px 14px; }
  .stamp .small { font-size: 8px; font-weight: bold; letter-spacing: 1.5px; text-transform: uppercase; }

  .pay { margin-top: 16px; }
  .note { margin-top: 22px; padding: 10px 12px; background: #FFF8F0; border: 1px solid #F3D9C4; border-radius: 8px; font-size: 9.5px; }
  .foot { margin-top: 18px; text-align: center; color: #6b7280; font-size: 9px; }
</style>
</head>
<body>
  <table class="head">
    <tr>
      <td>
        <div class="brand">{{ config('app.name') }}</div>
        <div class="muted">Self Photo Studio</div>
      </td>
      <td class="r">
        <div class="title">INVOICE</div>
        <div class="muted">{{ $number }}</div>
      </td>
    </tr>
  </table>
  <div class="bar"></div>

  <table class="meta">
    <tr>
      <td style="width: 38%; padding-right: 14px;">
        <div class="label">Ditagihkan kepada</div>
        <strong>{{ $b->customer_name }}</strong><br>
        <span class="muted">{{ $b->customer_email }}</span>
        @if ($b->customer_phone)<br><span class="muted">{{ $b->customer_phone }}</span>@endif
      </td>
      <td>
        <div class="label">Detail</div>
        <table class="kv">
          <tr><td class="l">No. invoice</td><td>{{ $number }}</td></tr>
          <tr><td class="l">Order ID</td><td>{{ $b->order_id }}</td></tr>
          <tr><td class="l">Tanggal bayar</td><td>{{ $paidAt }} WIB</td></tr>
          <tr><td class="l">Status</td><td style="color:#16a34a; font-weight:bold;">Lunas</td></tr>
        </table>
      </td>
    </tr>
  </table>

  <table class="items">
    <thead><tr><th>Deskripsi</th><th class="r" style="width: 22%;">Jumlah</th></tr></thead>
    <tbody>
      <tr>
        <td>
          <strong>Sesi Foto · {{ $b->studio?->name }}</strong><br>
          <span class="muted">{{ $date }}, {{ $b->timeRange() }} WIB<br>{{ $b->isPhotobox() ? $b->sessions . ' sesi photobox' : $b->sessions . ' sesi × 30 menit' }}</span>
        </td>
        <td class="r">{{ $rp($sessionsPrice) }}</td>
      </tr>
      @foreach ($b->addons as $a)
        <tr>
          <td><strong>{{ $a->name }}</strong>@if ($a->qty > 1)<br><span class="muted">{{ $a->qty }} × {{ $rp($a->price) }}</span>@endif</td>
          <td class="r">{{ $rp($a->total()) }}</td>
        </tr>
      @endforeach
    </tbody>
  </table>

  <table class="sum" style="margin-top: 6px;">
    <tr><td class="muted">Subtotal</td><td class="r">{{ $rp($subtotal) }}</td></tr>
    @if ((int) $b->discount_amount > 0)
      <tr><td class="muted">Diskon{{ $b->promoCode ? ' (' . $b->promoCode->code . ')' : '' }}</td><td class="r">− {{ $rp($b->discount_amount) }}</td></tr>
    @endif
  </table>
  <table class="total" style="margin-top: 4px;">
    <tr><td>Total dibayar</td><td class="r">{{ $rp($p->amount) }}</td></tr>
  </table>

  <table class="sum pay">
    <tr><td class="muted">Metode pembayaran</td><td class="r">{{ $method }}</td></tr>
    @if ($p->cash_received !== null)
      <tr><td class="muted">Uang diterima</td><td class="r">{{ $rp($p->cash_received) }}</td></tr>
      <tr><td class="muted">Kembalian</td><td class="r">{{ $rp($p->cash_change) }}</td></tr>
    @endif
    @if ($p->gateway_ref && $p->gateway !== 'cash')
      <tr><td class="muted">Ref. transaksi</td><td class="r">{{ $p->gateway_ref }}</td></tr>
    @endif
  </table>

  {{-- LUNAS stamp, laid over the totals --}}
  <div class="stamp-wrap">
    <div class="stamp">
      <div class="small">{{ config('app.name') }}</div>
      <div class="line"></div>
      <div class="big">LUNAS</div>
      <div class="line"></div>
      <div class="small">{{ $paidDate }}</div>
    </div>
  </div>

  <div class="note">
    <strong>Sampai jumpa di studio!</strong> Tunjukkan invoice ini atau sebutkan Order ID <strong>{{ $b->order_id }}</strong> saat datang.
    Ubah jadwal bisa sekali, paling lambat 24 jam sebelum sesi, lewat menu Cek Booking.<br>
    <span class="muted">Kebijakan pembatalan: {{ $policy }}</span>
  </div>

  <div class="foot">
    Terima kasih sudah booking di {{ config('app.name') }}!<br>
    Invoice ini sah tanpa tanda tangan · dibuat {{ now()->locale('id')->translatedFormat('d F Y, H:i') }} WIB
  </div>
</body>
</html>
