<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsMobileApiShop;
use Tests\TestCase;

class MobileApiAuthTest extends TestCase
{
    use BuildsMobileApiShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMobileApiShop();
    }

    public function test_a_user_signs_in_with_email_and_password_and_gets_a_bearer_token(): void
    {
        $response = $this->postJson(route('api.v1.auth.login'), [
            'login' => 'admin@mobile.test',
            'password' => 'secret-password',
            'device_name' => 'Pixel 9',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.id', $this->user->id)
            ->assertJsonPath('data.user.shop.id', $this->shop->id)
            ->assertJsonPath('data.user.abilities.sales.create', true)
            ->assertJsonPath('data.user.abilities.dashboard.sales', true);

        $this->asApiUser(token: $response->json('data.token'))
            ->getJson(route('api.v1.auth.me'))
            ->assertOk()
            ->assertJsonPath('data.email', 'admin@mobile.test');
    }

    public function test_a_user_signs_in_with_username_and_pin(): void
    {
        $this->postJson(route('api.v1.auth.login'), ['login' => 'mobileadmin', 'password' => '1234'])
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->user->id);
    }

    public function test_a_user_signs_in_with_phone_number_and_password(): void
    {
        $this->postJson(route('api.v1.auth.login'), ['login' => '01711000000', 'password' => 'secret-password'])
            ->assertOk()
            ->assertJsonPath('data.user.id', $this->user->id);
    }

    public function test_wrong_credentials_are_rejected(): void
    {
        $this->postJson(route('api.v1.auth.login'), ['login' => 'admin@mobile.test', 'password' => 'wrong'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('login');

        $this->postJson(route('api.v1.auth.login'), ['login' => 'nobody@mobile.test', 'password' => 'secret-password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('login');
    }

    public function test_the_support_pin_cannot_sign_in_to_the_app(): void
    {
        $this->postJson(route('api.v1.auth.login'), ['login' => 'admin@mobile.test', 'password' => $this->user->support_pin])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('login');
    }

    public function test_requests_without_a_valid_token_are_unauthenticated(): void
    {
        $this->getJson(route('api.v1.auth.me'))->assertUnauthorized();

        $this->asApiUser(token: 'not-a-real-token')->getJson(route('api.v1.auth.me'))->assertUnauthorized();

        $this->asApiUser(token: substr($this->tokenFor($this->user), 0, -4).'abcd')
            ->getJson(route('api.v1.auth.me'))
            ->assertUnauthorized();
    }

    public function test_signing_out_revokes_the_token(): void
    {
        $token = $this->tokenFor($this->user);

        $this->asApiUser(token: $token)->postJson(route('api.v1.auth.logout'))->assertOk();

        $this->asApiUser(token: $token)->getJson(route('api.v1.auth.me'))->assertUnauthorized();
    }

    public function test_changing_the_password_signs_every_device_out(): void
    {
        $token = $this->tokenFor($this->user);

        $this->user->update(['password' => 'a-new-password']);

        $this->asApiUser(token: $token)->getJson(route('api.v1.auth.me'))->assertUnauthorized();
    }

    public function test_tokens_expire(): void
    {
        $token = $this->tokenFor($this->user);

        $this->travel(config('auth.guards.api.ttl_days') + 1)->days();

        $this->asApiUser(token: $token)->getJson(route('api.v1.auth.me'))->assertUnauthorized();
    }

    public function test_a_user_with_several_shops_selects_one_before_working(): void
    {
        $secondShop = $this->createShop('Second Shop');
        $user = User::create([
            'name' => 'Two Shop User',
            'email' => 'two@mobile.test',
            'email_verified_at' => now(),
            'password' => 'secret-password',
        ]);
        $user->shops()->attach([$this->shop->id => ['role' => 'Admin'], $secondShop->id => ['role' => 'Admin']]);

        $login = $this->postJson(route('api.v1.auth.login'), ['login' => 'two@mobile.test', 'password' => 'secret-password'])
            ->assertOk()
            ->assertJsonPath('data.user.shop', null)
            ->assertJsonCount(2, 'data.user.shops');
        $token = $login->json('data.token');

        $this->asApiUser(token: $token)
            ->getJson(route('api.v1.dashboard.sales'))
            ->assertForbidden()
            ->assertJsonPath('code', 'shop_required');

        $this->asApiUser(token: $token)
            ->postJson(route('api.v1.shops.select', $secondShop->id))
            ->assertOk()
            ->assertJsonPath('data.shop.id', $secondShop->id);

        $this->assertSame($secondShop->id, $user->fresh()->shop_id);
    }

    public function test_a_user_cannot_select_a_shop_they_do_not_belong_to(): void
    {
        $otherShop = $this->createShop('Other Shop');

        $this->asApiUser()
            ->postJson(route('api.v1.shops.select', $otherShop->id))
            ->assertForbidden();

        $this->assertSame($this->shop->id, $this->user->fresh()->shop_id);
    }
}
