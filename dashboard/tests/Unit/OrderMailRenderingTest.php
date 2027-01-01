<?php

namespace Tests\Unit;

use App\Mail\OrderAdminMail;
use App\Mail\OrderCustomerMail;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\OrderItem;
use Illuminate\Support\Collection;
use Tests\TestCase;

class OrderMailRenderingTest extends TestCase
{
    private function makeGuestOrder(): Order
    {
        $order = new Order([
            'user_id' => null,
            'number' => 'ORD-TEST123456',
            'subtotal' => 1700000,
            'shipping_total' => 35000,
            'tax_amount' => 170000,
            'total' => 1905000,
            'currency' => 'VND',
            'type' => 'shop',
            'customer_notes' => 'Giao giờ hành chính',
        ]);
        $order->id = 999;

        $address = new OrderAddress([
            'type' => 'shipping',
            'first_name' => 'Lương',
            'last_name' => 'Phát',
            'phone' => '0839207820',
            'email' => 'luonghoangphat2001@gmail.com',
            'country_code' => 'vn',
            'state_id' => 'Bắc Giang',
            'city_id' => 'Bắc Giang',
            'ward_id' => 'Hiệp Hòa',
            'address_detail' => '1073/23 cách mạng tháng 8, Châu Minh',
        ]);

        $item = new OrderItem([
            'name' => 'Vang đỏ Chateau Bordeaux cao cấp',
            'qty' => 2,
            'unit_price' => 850000,
            'total' => 1700000,
        ]);
        $item->setRelation('product', null);

        $order->setRelation('customer', null);
        $order->setRelation('shippingAddress', $address);
        $order->setRelation('items', new Collection([$item]));

        return $order;
    }

    public function test_customer_order_mail_renders_for_guest_order_without_errors(): void
    {
        $order = $this->makeGuestOrder();

        $html = (new OrderCustomerMail($order))->render();

        $this->assertStringContainsString('ORD-TEST123456', $html);
        $this->assertStringContainsString('Lương Phát', $html);
        $this->assertStringContainsString('0839207820', $html);
        $this->assertStringContainsString('1073/23 cách mạng tháng 8, Châu Minh', $html);
        $this->assertStringContainsString('1,905,000 VND', $html);
        $this->assertStringContainsString('Vang đỏ Chateau Bordeaux cao cấp', $html);
    }

    public function test_admin_order_mail_renders_for_guest_order_without_errors(): void
    {
        $order = $this->makeGuestOrder();

        $html = (new OrderAdminMail($order))->render();

        $this->assertStringContainsString('ORD-TEST123456', $html);
        $this->assertStringContainsString('Lương Phát', $html);
        $this->assertStringContainsString('luonghoangphat2001@gmail.com', $html);
        $this->assertStringContainsString('0839207820', $html);
        $this->assertStringContainsString('1,905,000 VND', $html);
        $this->assertStringContainsString('Giao giờ hành chính', $html);
    }
}
