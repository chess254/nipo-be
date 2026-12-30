<!DOCTYPE html>
<html>
<body style="font-family: sans-serif; color: #1a1a1a; max-width: 560px; margin: 0 auto; padding: 24px;">
    <h2 style="margin-bottom: 4px;">Payout #{{ $payout->id }} — {{ ucfirst($payout->status) }}</h2>
    <p style="color: #666; margin-top: 0;">{{ $payout->event?->title }}</p>

    <table style="width: 100%; border-collapse: collapse; margin: 16px 0;">
        <tr><td style="padding: 6px 0; color: #666;">Amount</td><td style="text-align: right;"><strong>{{ number_format((float) $payout->amount, 2) }} {{ $payout->currency }}</strong></td></tr>
        @if($payout->destination)
        <tr><td style="padding: 6px 0; color: #666;">Destination</td><td style="text-align: right;">{{ $payout->destination }}</td></tr>
        @endif
        @if($payout->paid_at)
        <tr><td style="padding: 6px 0; color: #666;">Paid at</td><td style="text-align: right;">{{ $payout->paid_at->format('D, j M Y H:i') }}</td></tr>
        @endif
    </table>

    @if($payout->status === 'rejected' && $payout->note)
    <p style="color: #b3261e;"><strong>Note:</strong> {{ $payout->note }}</p>
    @endif
</body>
</html>
