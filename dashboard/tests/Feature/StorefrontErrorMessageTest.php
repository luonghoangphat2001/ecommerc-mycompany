<?php

namespace Tests\Feature;

use App\Settings\MarketingSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class StorefrontErrorMessageTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_disabled_marketing_module_is_not_reported_as_a_server_error(): void
    {
        $settings = app(MarketingSettings::class);
        $settings->upsell_enabled = false;
        $settings->save();

        $this->getJson('/api/v1/products/1/upsells')
            ->assertForbidden()
            ->assertJsonPath('message', 'The marketing module [upsell_enabled] is currently disabled.');
    }

    public function test_an_unknown_menu_has_a_readable_message(): void
    {
        $this->getJson('/api/v1/menus/no-such-menu?locale=vi')->assertNotFound()->assertJsonPath('message', 'Không tìm thấy menu.');
        $this->getJson('/api/v1/menus/no-such-menu?locale=en')->assertNotFound()->assertJsonPath('message', 'Menu not found.');
    }
}
