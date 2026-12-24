@php($egp = fn ($amount) => 'EGP '.number_format((float) $amount, 2))
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Kippis receipt #{{ $order->id }}</title>
    <style>
        @page { margin: 36px 40px; }
        h1 { margin: 0; }
        body { margin: 0; font-family: 'DejaVu Sans', sans-serif; font-size: 11px; line-height: 1.45; color: #1a1a1a; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; }
        .right { text-align: right; }
        .muted { color: #77717c; }
        .header { text-align: center; margin-bottom: 18px; }
        .header img { width: 54px; margin-bottom: 8px; }
        .header h1 { font-size: 17px; }
        .code { background: #f6edff; text-align: center; padding: 10px; margin-bottom: 16px; }
        .code strong { display: block; font-size: 22px; letter-spacing: 3px; color: #d16ef5; }
        .info td { padding: 4px 0; }
        .items { margin-top: 14px; border-top: 1px solid #e4dfe8; }
        .items td { padding: 9px 0; border-bottom: 1px solid #e4dfe8; }
        .items .quantity { width: 32px; color: #77717c; }
        .items .amount { width: 100px; }
        .extras { font-size: 9.5px; color: #77717c; }
        .totals { margin-top: 10px; }
        .totals td { padding: 3px 0; }
        .totals .grand td { padding-top: 8px; font-size: 15px; font-weight: bold; }
        .footer { margin-top: 26px; text-align: center; font-size: 10px; color: #77717c; }
    </style>
</head>
<body>
    <div class="header">
        <img src="{{ $logo }}" alt="Kippis">
        <h1>Receipt</h1>
        <div class="muted">{{ $storeName }}</div>
        @if($storeAddress)
            <div class="muted">{{ $storeAddress }}</div>
        @endif
    </div>

    @if($order->pickup_code)
        <div class="code">Pickup code<strong>{{ $order->pickup_code }}</strong></div>
    @endif

    <table class="info">
        <tr><td class="muted">Order</td><td class="right">#{{ $order->id }}</td></tr>
        <tr><td class="muted">Date</td><td class="right">{{ $placedAt }}</td></tr>
        <tr><td class="muted">Status</td><td class="right">{{ ucfirst(str_replace('_', ' ', $order->status)) }}</td></tr>
        @if($customerName)
            <tr><td class="muted">Name</td><td class="right">{{ $customerName }}</td></tr>
        @endif
        <tr><td class="muted">Payment</td><td class="right">{{ $paidWith }}</td></tr>
    </table>

    <table class="items">
        @foreach($lines as $line)
            <tr>
                <td class="quantity">{{ $line['quantity'] }}×</td>
                <td>
                    <strong>{{ $line['name'] }}</strong>
                    @if($line['extras'])
                        <div class="extras">{{ implode(' · ', $line['extras']) }}</div>
                    @endif
                </td>
                <td class="right amount">{{ $egp($line['total']) }}</td>
            </tr>
        @endforeach
    </table>

    <table class="totals">
        <tr><td>Subtotal</td><td class="right">{{ $egp($order->subtotal) }}</td></tr>
        @if($order->discount > 0)
            <tr>
                <td>Discount{{ $order->promoCode?->code ? ' ('.$order->promoCode->code.')' : '' }}</td>
                <td class="right">-{{ $egp($order->discount) }}</td>
            </tr>
        @endif
        @if($order->tax > 0)
            <tr><td>Tax</td><td class="right">{{ $egp($order->tax) }}</td></tr>
        @endif
        <tr class="grand"><td>Total</td><td class="right">{{ $egp($order->total) }}</td></tr>
    </table>

    <div class="footer">Thank you for your order!</div>
</body>
</html>
