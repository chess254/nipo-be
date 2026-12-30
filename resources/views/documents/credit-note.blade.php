<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Credit Note {{ $order->order_code }}</title>
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: 'DejaVu Sans', Arial, sans-serif; color: #1c1917; background: #fafaf9; padding: 32px; }
  .sheet { max-width: 720px; margin: 0 auto; background: #fff; border: 1px solid #e7e5e4; border-radius: 16px; padding: 40px; }
  .brand { font-size: 22px; font-weight: 800; letter-spacing: -0.5px; }
  .brand span { color: #0d9488; }
  .muted { color: #78716c; font-size: 12px; }
  .head { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 24px; }
  .badge { display: inline-block; padding: 4px 12px; border-radius: 999px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; background: #ffe4e6; color: #be123c; }
  .seller { font-size: 12px; color: #44403c; line-height: 1.6; }
  .seller strong { font-size: 13px; }
  table { width: 100%; border-collapse: collapse; margin: 20px 0; }
  th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: #78716c; padding: 8px 0; border-bottom: 1px solid #e7e5e4; }
  td { padding: 12px 0; border-bottom: 1px solid #f5f5f4; font-size: 14px; }
  .num { text-align: right; font-family: 'DejaVu Sans Mono', monospace; }
  .total { display: flex; justify-content: space-between; font-size: 18px; font-weight: 800; padding-top: 16px; }
  .code { font-family: 'DejaVu Sans Mono', monospace; font-size: 13px; background: #f5f5f4; padding: 2px 8px; border-radius: 6px; }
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
      <div class="muted">Credit note — issued against tax invoice</div>
      <div class="seller" style="margin-top:10px">
        @if($company['kra_pin'] ?? null)<div><strong>KRA PIN:</strong> {{ $company['kra_pin'] }}</div>@endif
        @if($company['address'] ?? null)<div>{{ $company['address'] }}</div>@endif
      </div>
    </div>
    <div style="text-align:right">
      <div class="badge">Credit note</div>
      <div class="code" style="margin-top:8px">CN-{{ $order->order_code }}</div>
    </div>
  </div>

  <table>
    <tr><th>Original invoice</th><td>{{ $order->invoice_number ?? $order->order_code }}</td></tr>
    <tr><th>Event</th><td><strong>{{ $order->event?->title }}</strong></td></tr>
    <tr><th>Ticket</th><td>{{ $order->tier?->name }} × {{ $order->quantity }}</td></tr>
    <tr><th>Buyer</th><td>{{ $order->user?->name }} — {{ $order->phone }}</td></tr>
  </table>

  <h2 style="font-size:13px;text-transform:uppercase;letter-spacing:1px;color:#78716c;margin:20px 0 8px;">Adjustments</h2>
  <table>
    <tr><th>Date</th><th>Type</th><th>Reason</th><th class="num">Amount</th></tr>
    @foreach($order->refunds->sortBy('created_at') as $refund)
    <tr>
      <td>{{ $refund->created_at->format('j M Y') }}</td>
      <td>{{ ucfirst($refund->kind) }}</td>
      <td class="muted">{{ $refund->reason ?? '—' }}</td>
      <td class="num">{{ $order->currency }} {{ number_format((float) $refund->amount, 2) }}</td>
    </tr>
    @endforeach
    <tr>
      <td colspan="3" class="tot">Total credited</td>
      <td class="num tot">{{ $order->currency }} {{ number_format((float) $order->refunds->sum('amount'), 2) }}</td>
    </tr>
  </table>

  <div class="footer">
    Generated {{ now()->format('j M Y, g:i A') }} · {{ $company['name'] ?? 'Nipo' }} · Credit note for {{ $order->invoice_number ?? $order->order_code }}.
  </div>
</div>
<button class="print-btn" onclick="window.print()">Print credit note</button>
</body>
</html>
