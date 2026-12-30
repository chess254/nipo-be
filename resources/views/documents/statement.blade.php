<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Settlement Statement — {{ $event->title }}</title>
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: 'DejaVu Sans', Arial, sans-serif; color: #1c1917; background: #fafaf9; padding: 32px; }
  .sheet { max-width: 780px; margin: 0 auto; background: #fff; border: 1px solid #e7e5e4; border-radius: 16px; padding: 40px; }
  .brand { font-size: 22px; font-weight: 800; letter-spacing: -0.5px; }
  .brand span { color: #0d9488; }
  .muted { color: #78716c; font-size: 12px; }
  h2 { font-size: 13px; text-transform: uppercase; letter-spacing: 1px; color: #78716c; margin: 28px 0 10px; }
  table { width: 100%; border-collapse: collapse; }
  th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: #78716c; padding: 8px 0; border-bottom: 1px solid #e7e5e4; }
  td { padding: 10px 0; border-bottom: 1px solid #f5f5f4; font-size: 13px; }
  .num { text-align: right; font-family: 'DejaVu Sans Mono', monospace; }
  .tot { font-weight: 800; }
  .pos { color: #0f766e; } .neg { color: #be123c; }
  .cards { display: flex; gap: 12px; margin: 20px 0; }
  .card { flex: 1; border: 1px solid #e7e5e4; border-radius: 12px; padding: 14px; }
  .card .k { font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: #78716c; }
  .card .v { font-size: 20px; font-weight: 800; margin-top: 4px; }
  .footer { margin-top: 32px; padding-top: 20px; border-top: 1px dashed #d6d3d1; font-size: 11px; color: #a8a29e; }
  .print-btn { display: block; margin: 20px auto 0; padding: 10px 28px; background: #0d9488; color: #fff; border: none; border-radius: 10px; font-weight: 700; cursor: pointer; }
  @media print { .print-btn { display: none; } body { background: #fff; padding: 0; } .sheet { border: none; } }
</style>
</head>
<body>
<div class="sheet">
  <div style="display:flex; justify-content:space-between; align-items:flex-start">
    <div>
      <div class="brand">Nipo<span>.</span></div>
      <div class="muted">Host settlement statement</div>
    </div>
    <div style="text-align:right" class="muted">
      Generated {{ now()->format('j M Y') }}<br>
      {{ $event->currency }}
      @if($from || $to)<br>Period: {{ $from ?? 'start' }} → {{ $to ?? 'present' }}@endif
    </div>
  </div>

  <h2>Event</h2>
  <table>
    <tr><th>Title</th><td>{{ $event->title }}</td></tr>
    <tr><th>Host</th><td>{{ $event->host?->name }}{{ $event->host?->venue_name ? ' — '.$event->host->venue_name : '' }}</td></tr>
    <tr><th>Date</th><td>{{ $event->starts_at?->format('l, j F Y • g:i A') }}</td></tr>
    <tr><th>Venue</th><td>{{ $event->venue }}{{ $event->city ? ', '.$event->city : '' }}</td></tr>
  </table>

  <h2>Summary</h2>
  <div class="cards">
    <div class="card"><div class="k">Gross sales</div><div class="v">{{ number_format($summary['gross'], 2) }}</div></div>
    <div class="card"><div class="k">Commission ({{ $commissionPercent }}%)</div><div class="v">{{ number_format($summary['commission'], 2) }}</div></div>
    <div class="card"><div class="k">Host payable</div><div class="v pos">{{ number_format($summary['host_payable'], 2) }}</div></div>
  </div>

  <h2>Account balances ({{ $event->currency }})</h2>
  <table>
    <tr><th>Code</th><th>Account</th><th>Type</th><th class="num">Debit</th><th class="num">Credit</th><th class="num">Balance</th></tr>
    @foreach($accounts as $row)
    <tr>
      <td class="muted">{{ $row['account']->code }}</td>
      <td>{{ $row['account']->name }}</td>
      <td class="muted">{{ $row['account']->type }}</td>
      <td class="num">{{ number_format($row['debit'], 2) }}</td>
      <td class="num">{{ number_format($row['credit'], 2) }}</td>
      <td class="num {{ $row['balance'] < 0 ? 'neg' : 'pos' }}">{{ number_format($row['balance'], 2) }}</td>
    </tr>
    @endforeach
  </table>

  <h2>Payouts</h2>
  @if(count($payouts))
  <table>
    <tr><th>Date</th><th>Status</th><th>Destination</th><th class="num">Amount</th></tr>
    @foreach($payouts as $p)
    <tr>
      <td>{{ $p->created_at?->format('j M Y') }}</td>
      <td>{{ ucfirst($p->status) }}</td>
      <td class="muted">{{ $p->destination ?? '—' }}</td>
      <td class="num">{{ number_format((float) $p->amount, 2) }}</td>
    </tr>
    @endforeach
  </table>
  @else
  <p class="muted">No payouts recorded yet.</p>
  @endif

  <div class="footer">
    Nipo platform settlement statement · {{ $event->currency }} · All amounts in {{ $event->currency }}.
    Commission rate: {{ $commissionPercent }}%.
  </div>
</div>
<button class="print-btn" onclick="window.print()">Print statement</button>
</body>
</html>
