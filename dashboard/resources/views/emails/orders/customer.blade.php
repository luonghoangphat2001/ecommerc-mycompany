@php
    $recipientName = trim(($order->shippingAddress?->first_name ?? '') . ' ' . ($order->shippingAddress?->last_name ?? ''))
        ?: ($order->customer?->name ?? 'Quý khách');
    $recipientPhone = $order->shippingAddress?->phone ?? $order->customer?->phone ?? 'N/A';
    $addressParts = array_filter([
        $order->shippingAddress?->address_detail,
        $order->shippingAddress?->ward_id,
        $order->shippingAddress?->city_id,
        $order->shippingAddress?->state_id,
    ]);
    $formattedAddress = ! empty($addressParts) ? implode(', ', array_unique($addressParts)) : 'N/A';
@endphp

<x-mail::message>
# Cảm ơn bạn đã đặt hàng!

Chào {{ $recipientName }},

Chúng tôi đã nhận được đơn hàng **#{{ $order->number }}** của bạn. Dưới đây là chi tiết đơn hàng:

<x-mail::table>
| Sản phẩm | Số lượng | Đơn giá | Thành tiền |
| :--- | :---: | :---: | :--- |
@foreach ($order->items as $item)
| {{ $item->name ?: optional($item->product)->name ?? 'Sản phẩm' }} | {{ $item->qty }} | {{ number_format((float) $item->unit_price) }} | {{ number_format((float) ($item->qty * $item->unit_price)) }} |
@endforeach
| **Tổng cộng** | | | **{{ number_format((float) $order->total) }} {{ $order->currency ?: 'VND' }}** |
</x-mail::table>

**Thông tin giao hàng:**
- **Người nhận:** {{ $recipientName }}
- **Số điện thoại:** {{ $recipientPhone }}
- **Địa chỉ:** {{ $formattedAddress }}

Chúng tôi sẽ sớm liên hệ với bạn để xác nhận và giao hàng.

<x-mail::button :url="config('app.url')">
Xem trạng thái đơn hàng
</x-mail::button>

Trân trọng,<br>
{{ config('app.name') }}
</x-mail::message>
