<!DOCTYPE html>
<html>
<body style="font-family: sans-serif; color: #1a1a1a; max-width: 560px; margin: 0 auto; padding: 24px;">
    <h2 style="margin-bottom: 4px;">Receipt {{ $order->invoice_number ?? $order->order_code }}</h2>
    <p style="color: #666; margin-top: 0;">Thank you for your purchase on Nipo.</p>

    <table style="width: 100%; border-collapse: collapse; margin: 16px 0;">
        <tr><td style="padding: 6px 0; color: #666;">Event</td><td style="text-align: right;"><strong>{{ $order->event?->title }}</strong></td></tr>
        @if($order->session)
        <tr><td style="padding: 6px 0; color: #666;">Session</td><td style="text-align: right;">{{ $order->session->label ?? $order->session->starts_at?->format('D, j M Y') }}</td></tr>
        @endif
        <tr><td style="padding: 6px 0; color: #666;">Tickets</td><td style="text-align: right;">{{ $order->tier?->name }} × {{ $order->quantity }}</td></tr>
        <tr><td style="padding: 6px 0; color: #666;">Order</td><td style="text-align: right;">{{ $order->order_code }}</td></tr>
        <tr><td style="padding: 8px 0; border-top: 1px solid #ddd;"><strong>Total</strong></td>
            <td style="text-align: right; border-top: 1px solid #ddd;"><strong>{{ number_format((float) $order->total, 2) }} {{ $order->currency }}</strong></td></tr>
    </table>

    <p style="color: #888; font-size: 12px;">
        Questions? Reply to this email or contact the event host.
    </p>
</body>
</html>
