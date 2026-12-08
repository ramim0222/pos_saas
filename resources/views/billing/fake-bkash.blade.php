<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Test bKash payment</title>
    <style>
        body { margin: 0; font-family: system-ui, sans-serif; background: #f4f4f5; color: #18181b; display: grid; place-items: center; min-height: 100vh; }
        .card { background: #fff; border-radius: 16px; padding: 28px; width: min(380px, 90vw); box-shadow: 0 10px 30px rgba(0,0,0,.08); }
        .tag { display: inline-block; background: #fef3c7; color: #92400e; font-size: 12px; font-weight: 600; padding: 4px 10px; border-radius: 999px; }
        h1 { font-size: 20px; margin: 14px 0 4px; }
        .muted { color: #71717a; font-size: 14px; margin: 0; }
        .amount { font-size: 32px; font-weight: 700; margin: 18px 0; }
        button { width: 100%; border: 0; border-radius: 10px; padding: 12px; font-size: 15px; font-weight: 600; cursor: pointer; margin-top: 8px; }
        .pay { background: #e2136e; color: #fff; }
        .other { background: #f4f4f5; color: #18181b; }
    </style>
</head>
<body>
    <div class="card">
        <span class="tag">Test mode — no real money moves</span>
        <h1>bKash payment</h1>
        <p class="muted">Invoice {{ $payment['invoice'] }} · {{ $paymentId }}</p>
        <p class="amount">৳ {{ $payment['amount'] }}</p>

        @if ($payment['status'] === 'Initiated')
            <form method="POST" action="{{ route('billing.bkash.fake.decide', $paymentId) }}">
                @csrf
                <button class="pay" name="decision" value="success">Approve payment</button>
                <button class="other" name="decision" value="cancel">Cancel</button>
                <button class="other" name="decision" value="failure">Fail (insufficient balance)</button>
            </form>
        @else
            <p class="muted">This payment is {{ strtolower($payment['status']) }}.</p>
        @endif
    </div>
</body>
</html>
