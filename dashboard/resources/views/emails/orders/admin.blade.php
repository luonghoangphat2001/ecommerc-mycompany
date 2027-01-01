@php
    $customerName = $order->customer_display_name;
    $customerEmail = $order->shippingAddress?->email ?? $order->customer?->email ?? 'N/A';
    $customerPhone = $order->shippingAddress?->phone ?? $order->customer?->phone ?? 'N/A';
@endphp

<x-mail::message>
# Thông báo đơn hàng mới #{{ $order->number }}

Chào Admin,

Hệ thống vừa nhận được một đơn hàng mới. Dưới đây là thông báo chi tiết:

- **Loại đơn:** {{ ucfirst((string) $order->type) }}
- **Khách hàng:** {{ $customerName }}
- **Email:** {{ $customerEmail }}
- **Số điện thoại:** {{ $customerPhone }}
- **Tổng số tiền:** **{{ number_format((float) $order->total) }} {{ $order->currency ?: 'VND' }}**

<x-mail::table>
| Sản phẩm | Số lượng | Thành tiền |
| :--- | :---: | :--- |
@foreach ($order->items as $item)
| {{ $item->name ?: optional($item->product)->name ?? 'Sản phẩm đã xóa' }} | {{ $item->qty }} | {{ number_format((float) ($item->qty * $item->unit_price)) }} |
@endforeach
</x-mail::table>

**Ghi chú từ khách:**
{{ $order->customer_notes ?: 'Không có' }}

<x-mail::button :url="config('app.url') . '/' . trim((string) config('app.admin_prefix', 'admin'), '/') . '/shop/orders/' . $order->id . '/edit'">
Xử lý đơn hàng ngay
</x-mail::button>

Trân trọng,<br>
Hệ thống {{ config('app.name') }}
</x-mail::message>
