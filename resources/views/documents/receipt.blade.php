<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Receipt {{ $order->invoice_number ?? $order->order_code }}</title>
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: 'DejaVu Sans', Arial, sans-serif; color: #1c1917; background: #fafaf9; padding: 32px; }
  .sheet { max-width: 720px; margin: 0 auto; background: #fff; border: 1px solid #e7e5e4; border-radius: 16px; padding: 40px; }
  .brand { font-size: 22px; font-weight: 800; letter-spacing: -0.5px; }
  .brand span { color: #0d9488; }
  .muted { color: #78716c; font-size: 12px; }
  .head { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 24px; }
  .badge { display: inline-block; padding: 4px 12px; border-radius: 999px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; }
  .badge.paid { background: #ccfbf1; color: #0f766e; }
  .badge.pending { background: #fef3c7; color: #b45309; }
  .badge.failed, .badge.refunded { background: #ffe4e6; color: #be123c; }
  .seller { font-size: 12px; color: #44403c; line-height: 1.6; }
  .seller strong { font-size: 13px; }
  table { width: 100%; border-collapse: collapse; margin: 20px 0; }
  th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: #78716c; padding: 8px 0; border-bottom: 1px solid #e7e5e4; }
  td { padding: 12px 0; border-bottom: 1px solid #f5f5f4; font-size: 14px; }
  .total { display: flex; justify-content: space-between; font-size: 18px; font-weight: 800; padding-top: 16px; }
  .code { font-family: 'DejaVu Sans Mono', monospace; font-size: 13px; background: #f5f5f4; padding: 2px 8px; border-radius: 6px; }
  .qr { width: 110px; height: 110px; }
  .bottom { display: flex; justify-content: space-between; align-items: flex-end; margin-top: 28px; }
  .footer { margin-top: 32px; padding-top: 20px; border-top: 1px dashed #d6d3d1; font-size: 11px; color: #a8a29e; text-align: center; }
  .print-btn { display: block; margin: 20px auto 0; padding: 10px 28px; background: #0d9488; color: #fff; border: none; border-radius: 10px; font-weight: 700; cursor: pointer; }
  @media print { .print-btn { display: none; } body { background: #fff; padding: 0; } .sheet { border: none; } }
</style>
</head>
<body>
@php
  $company = [
      'name' => \App\Support\Settings::get('accounting.company.name'),
      'kra_pin' => \App\Support\Settings::get('accounting.company.kra_pin'),
      'address' => \App\Support\Settings::get('accounting.company.address'),
  ];
@endphp
<div class="sheet">
  <div class="head">
    <div>
      <div class="brand">{{ $company['name'] ?? 'Nipo' }}<span>.</span></div>
      <div class="muted">Tax invoice / receipt — East Africa</div>
      <div class="seller" style="margin-top:10px">
        @if($company['kra_pin'] ?? null)<div><strong>KRA PIN:</strong> {{ $company['kra_pin'] }}</div>@endif
        @if($company['address'] ?? null)<div>{{ $company['address'] }}</div>@endif
      </div>
    </div>
    <div style="text-align:right">
      <div class="badge {{ $order->status->value }}">{{ ucfirst($order->status->value) }}</div>
      <div class="code" style="margin-top:8px">{{ $order->invoice_number ?? $order->order_code }}</div>
      @if($order->invoice_number)<div class="muted" style="margin-top:4px">{{ $order->order_code }}</div>@endif
    </div>
  </div>

  <table>
    <tr><th>Event</th><td><strong>{{ $order->event?->title }}</strong></td></tr>
    <tr><th>Date</th><td>{{ $order->session?->starts_at?->format('l, j F Y • g:i A') ?? $order->event?->starts_at?->format('l, j F Y • g:i A') }}</td></tr>
    <tr><th>Venue</th><td>{{ $order->event?->venue }}{{ $order->event?->city ? ' — '.$order->event->city : '' }}</td></tr>
    <tr><th>Ticket</th><td>{{ $order->tier?->name }} × {{ $order->quantity }}</td></tr>
    <tr><th>Session</th><td>{{ $order->session?->label ?? 'All days' }}</td></tr>
    <tr><th>Buyer</th><td>{{ $order->user?->name }} — {{ $order->phone }}</td></tr>
    <tr><th>Paid via</th><td>{{ ucfirst(str_replace('_', ' ', $order->provider->value)) }}</td></tr>
    <tr><th>Order date</th><td>{{ $order->created_at?->format('j M Y, g:i A') }}</td></tr>
    @if($order->paid_at)<tr><th>Paid at</th><td>{{ $order->paid_at->format('j M Y, g:i A') }}</td></tr>@endif
  </table>

  <div class="total">
    <span>Total paid</span>
    <span>{{ $order->currency }} {{ number_format((float) $order->total, 2) }}</span>
  </div>
  @if((float) $order->refunded_amount > 0)
  <div style="display:flex; justify-content:space-between; font-size:14px; color:#be123c; padding-top:8px;">
    <span>Refunded / charged back</span>
    <span>{{ $order->currency }} {{ number_format((float) $order->refunded_amount, 2) }}</span>
  </div>
  @endif

  <div class="bottom">
    <div class="muted" style="max-width:300px">
      Scan to verify this receipt at the gate.<br>
      {{ $order->invoice_number ?? $order->order_code }}
    </div>
    <img class="qr" src="{{ $qrDataUri }}" alt="Receipt QR code">
  </div>

  <div class="footer">
    Generated {{ now()->format('j M Y, g:i A') }} · {{ $company['name'] ?? 'Nipo' }} · This is a computer-generated tax invoice.
  </div>
</div>
<button class="print-btn" onclick="window.print()">Print receipt</button>
</body>
</html>
