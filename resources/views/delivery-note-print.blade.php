@php($c = $note->content)
@php($p = fn ($k) => __('delivery_note.'.$k))
<!doctype html>
<html lang="{{ $locale }}" dir="{{ $dir }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $p('delivery_note') }} {{ $note->number }}</title>
<style>
body{font-family:system-ui,Arial,sans-serif;margin:0;padding:16px;color:#111;background:#fff;font-size:14px}
.sheet{max-width:820px;margin:0 auto}
h1{font-size:20px;margin:0 0 8px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:6px 16px;margin-bottom:12px}
.grid div span{display:block;font-size:12px;color:#555}
table{width:100%;border-collapse:collapse;margin:8px 0;display:block;overflow-x:auto}
th,td{border:1px solid #999;padding:4px 6px;text-align:start;vertical-align:top}
.sig{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin-top:12px}
.line{border-bottom:1px solid #000;min-height:28px;padding-top:4px}
.box{border:1px solid #999;min-height:70px;padding:6px;margin-top:6px}
.cancelled{border:2px solid #b00020;color:#b00020;padding:8px;margin:8px 0;font-weight:600}
.btn{margin-bottom:10px;padding:6px 14px}
@media print{.btn{display:none}body{padding:0}}
</style>
</head>
<body>
<div class="sheet">
<button class="btn" onclick="window.print()">{{ $p('print') }}</button>
<h1>{{ $p('delivery_note') }} · <bdi>{{ $note->number }}</bdi></h1>
@if($note->status === 'cancelled')
<div class="cancelled">{{ $p('cancelled') }}: {{ $p('cancelled_notice') }}<br>{{ $p('cancel_reason') }}: {{ $note->cancel_reason }}</div>
@endif
<div class="grid">
<div><span>{{ $p('delivery_date') }}</span><bdi>{{ $note->note_date?->format('Y-m-d') }}</bdi></div>
<div><span>{{ $p('customer') }}</span>{{ $c['customer'] ?? '' }}</div>
<div><span>{{ $p('shipment') }}</span><bdi>{{ $c['shipment_number'] ?? '' }}</bdi></div>
<div><span>{{ $p('order_ref') }}</span><bdi>{{ $c['order_number'] ?? '' }}</bdi></div>
<div><span>{{ $p('warehouse') }}</span>{{ $c['warehouse'] ?? '' }}</div>
<div><span>{{ $p('deliver_to') }}</span>{{ collect((array) ($c['ship_to'] ?? []))->filter()->implode(', ') }}</div>
<div><span>{{ $p('carrier') }}</span>{{ $c['carrier'] ?? '' }}</div>
<div><span>{{ $p('tracking') }}</span><bdi>{{ $c['tracking_number'] ?? '' }}</bdi></div>
</div>
<table>
<thead><tr><th>{{ $p('col_no') }}</th><th>{{ $p('col_code') }}</th><th>{{ $p('col_description') }}</th><th>{{ $p('col_unit') }}</th><th>{{ $p('col_delivered') }}</th><th>{{ $p('col_lot_serial') }}</th></tr></thead>
<tbody>
@foreach($c['lines'] as $i => $l)
<tr><td>{{ $i + 1 }}</td><td><bdi>{{ $l['code'] }}</bdi></td><td>{{ $l['name'] }}</td><td>{{ $l['unit_name'] ?? $l['unit'] }}</td><td><bdi>{{ $l['quantity'] }}</bdi></td><td><bdi>{{ implode(', ', array_merge($l['lots'], $l['serials'])) }}</bdi></td></tr>
@endforeach
</tbody>
</table>
<p><strong>{{ $p('goods_received_confirmation') }}</strong><br>{{ $p('acknowledgement') }}</p>
<div class="sig">
<div><span>{{ $p('receiver_name') }}</span><div class="line"><bdi>{{ $note->receiver_name }}</bdi></div></div>
<div><span>{{ $p('mobile') }}</span><div class="line"><bdi>{{ $note->receiver_mobile }}</bdi></div></div>
<div><span>{{ $p('receiver_signature') }}</span><div class="line"></div></div>
<div><span>{{ $p('received_date') }}</span><div class="line"><bdi>{{ $note->received_at?->format('Y-m-d') }}</bdi></div></div>
</div>
<p><strong>{{ $p('exceptions') }}</strong></p>
<div class="box">{{ $note->exceptions }}</div>
</div>
</body>
</html>
