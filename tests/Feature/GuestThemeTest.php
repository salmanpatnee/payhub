<?php

use App\Enums\GuestTheme;
use App\Models\Brand;
use App\Models\Payment;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Stripe\PaymentIntent;
use Stripe\StripeClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    foreach (['admin', 'agent', 'account'] as $role) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    }

    // Server side rendering would count as a sent request; nothing here may reach a real provider.
    config(['inertia.ssr.enabled' => false]);
    Http::preventStrayRequests();
});

/** Stripe, Revolut and Viva create their order while the pay page loads. */
function gtFakeProviders(): void
{
    $intents = Mockery::mock();
    $intents->shouldReceive('create', 'retrieve')->andReturn(PaymentIntent::constructFrom([
        'id' => 'pi_gt', 'client_secret' => 'pi_gt_secret', 'status' => 'requires_payment_method',
    ]));
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->paymentIntents = $intents;
    app()->bind(StripeClient::class, fn () => $stripe);

    Http::fake([
        '*revolut.com/api/orders*' => Http::response(['id' => 'ord_gt', 'token' => 'tok_gt', 'state' => 'pending']),
        '*vivapayments.com/connect/token' => Http::response(['access_token' => 'tok_gt', 'expires_in' => 3600]),
        '*vivapayments.com/api/orders' => Http::response(['orderCode' => 1234567890123456]),
    ]);
}

function gtUser(string $role): User
{
    return User::factory()->create()->syncRoles([$role]);
}

function gtSave(string $value): void
{
    SiteSetting::query()->updateOrCreate(['key' => SiteSetting::GUEST_THEME], ['value' => $value]);
}

function gtHasTheme(string $theme): Closure
{
    return fn (AssertableInertia $page) => $page->where('guestTheme', $theme)->etc();
}

// ---- Saved choice and fallbacks (AC-1, AC-2) ----

it('has six themes, each with its three layout files', function () {
    expect(array_column(GuestTheme::cases(), 'value'))->toBe(['classic', 'ledger', 'midnight', 'banner', 'steps', 'poster']);

    foreach (GuestTheme::cases() as $theme) {
        foreach (['AuthTheme', 'PayTheme', 'ErrorTheme'] as $file) {
            expect(resource_path("js/layouts/guest/{$theme->value}/{$file}.vue"))->toBeFile();
        }
        expect(public_path("images/themes/{$theme->value}.webp"))->toBeFile();
    }
});

it('uses classic when nothing or an unknown value is saved', function () {
    $this->get('/login')->assertOk()->assertInertia(gtHasTheme('classic'));

    gtSave('neon');

    $this->get('/login')->assertOk()->assertInertia(gtHasTheme('classic'));
});

it('still loads guest pages as classic when the table is missing', function () {
    $payment = Payment::factory()->kurv()->create();
    Schema::drop('site_settings');
    Exceptions::fake();

    $this->get('/login')->assertOk()->assertInertia(gtHasTheme('classic'));
    Exceptions::assertReported(QueryException::class);
    $this->get("/pay/{$payment->uuid}")->assertOk()->assertInertia(gtHasTheme('classic'));

    app()->detectEnvironment(fn () => 'production');
    $this->get('/no-such-page')->assertNotFound()->assertInertia(gtHasTheme('classic'));
});

// ---- Settings page (AC-3, AC-4) ----

it('lets an admin save a theme that the next guest pages use', function () {
    $payment = Payment::factory()->kurv()->create();
    $admin = gtUser('admin');

    $this->actingAs($admin)->get('/settings/theme')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('settings/Theme')->where('themes', fn ($themes) => $themes->pluck('value')->all() === ['classic', 'ledger', 'banner'])
        ->where('current', 'classic'));

    $this->actingAs($admin)->put('/settings/theme', ['theme' => 'ledger'])
        ->assertSessionHasNoErrors()->assertRedirect('/settings/theme');

    $this->actingAs($admin)->get('/settings/theme')->assertInertia(fn (AssertableInertia $page) => $page->where('current', 'ledger'));

    auth()->logout();
    $this->get('/login')->assertInertia(gtHasTheme('ledger'));
    $this->get("/pay/{$payment->uuid}")->assertInertia(gtHasTheme('ledger'));
});

it('refuses a hidden theme but keeps it on a site that already uses it', function (string $theme) {
    gtSave($theme);
    $admin = gtUser('admin');

    $this->get('/login')->assertInertia(gtHasTheme($theme));
    $this->actingAs($admin)->put('/settings/theme', ['theme' => 'ledger'])->assertSessionHasNoErrors();
    $this->actingAs($admin)->put('/settings/theme', ['theme' => $theme])->assertSessionHasErrors('theme');

    expect(SiteSetting::query()->whereKey(SiteSetting::GUEST_THEME)->value('value'))->toBe('ledger');
})->with(['midnight', 'steps', 'poster']);

it('refuses a value that is not a theme', function (mixed $value) {
    $this->actingAs(gtUser('admin'))->put('/settings/theme', ['theme' => $value])->assertSessionHasErrors('theme');

    expect(SiteSetting::count())->toBe(0);
})->with(['neon', '', null, [['midnight']]]);

it('keeps agents, account users and visitors out', function () {
    foreach (['agent', 'account'] as $role) {
        $user = gtUser($role);
        $this->actingAs($user)->get('/settings/theme')->assertForbidden();
        $this->actingAs($user)->put('/settings/theme', ['theme' => 'midnight'])->assertForbidden();
        $this->actingAs($user)->get('/settings/theme/preview/midnight/pay')->assertForbidden();
    }

    auth()->logout();
    $this->get('/settings/theme')->assertRedirect('/login');
    $this->put('/settings/theme', ['theme' => 'midnight'])->assertRedirect('/login');
    $this->get('/settings/theme/preview/midnight/pay')->assertRedirect('/login');
    expect(SiteSetting::count())->toBe(0);
});

// ---- Preview (AC-5) ----

it('previews every theme and page without saving or calling anyone', function () {
    Http::fake();
    $admin = gtUser('admin');
    Brand::factory()->create(['name' => 'Aaa archived', 'archived_at' => now()]);

    foreach (GuestTheme::cases() as $theme) {
        foreach (['login', 'pay', 'thanks'] as $name) {
            $this->actingAs($admin)->get("/settings/theme/preview/{$theme->value}/{$name}")->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('theme-preview/Show')
                    ->where('guestTheme', $theme->value)->where('page', $name)->where('brand.name', 'Sample brand')->etc());
        }
    }

    Brand::factory()->create(['name' => 'Zeta']);
    Brand::factory()->create(['name' => 'Beta']);
    $this->actingAs($admin)->get('/settings/theme/preview/ledger/pay')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('brand.name', 'Beta')->etc());

    expect(SiteSetting::count())->toBe(0)->and(Payment::count())->toBe(0);
    Http::assertNothingSent();
});

it('gives 404 for an unknown preview theme or page', function (string $path) {
    $this->actingAs(gtUser('admin'))->get("/settings/theme/preview/{$path}")->assertNotFound();
})->with(['neon/pay', 'ledger/admin']);

// ---- Every pay page and theme (AC-6, AC-9, AC-11) ----

it('loads the pay page of each provider in each theme without the app name', function (?string $state) {
    config(['app.name' => 'PayHub']);
    gtFakeProviders();
    $payment = ($state ? Payment::factory()->{$state}() : Payment::factory())->create();

    foreach (GuestTheme::cases() as $theme) {
        gtSave($theme->value);
        $response = $this->get("/pay/{$payment->uuid}")->assertOk()->assertInertia(gtHasTheme($theme->value));

        preg_match('/<title[^>]*>(.*?)<\/title>/s', $response->getContent(), $title);
        expect(html_entity_decode($title[1], ENT_QUOTES))->toBe($payment->brand->name);
        expect(json_encode($response->viewData('page')['props']))->not->toContain('PayHub');
        $response->assertSee('href="data:,"', false)->assertDontSee('favicon.svg');
    }
})->with([
    'stripe' => null, 'revolut' => 'revolut', 'square' => 'square', 'viva' => 'viva', 'clover' => 'clover', 'mpgs' => 'mpgs',
    'authorizenet' => 'authorizenet', 'whop' => 'whop', 'kurv' => 'kurv', 'nmi' => 'nmi', 'worldpay' => 'worldpay',
    'dodo' => 'dodo', 'paddle' => 'paddle', 'ziina' => 'ziina',
]);

it('hides the app name and icon in the browser tab on every page', function () {
    config(['app.name' => 'PayHub']);

    $login = $this->get('/login')->assertOk()->assertSee('<title>Log in</title>', false)->assertDontSee('favicon.svg');
    expect($login->viewData('page')['props'])->not->toHaveKey('name');

    $this->actingAs(gtUser('admin'))->get('/settings/theme')->assertOk()
        ->assertSee('href="data:,"', false)->assertDontSee('PayHub</title>', false)->assertDontSee('favicon.svg');

    app()->detectEnvironment(fn () => 'production');
    $this->get('/no-such-page')->assertNotFound()->assertDontSee('PayHub</title>', false)->assertDontSee('favicon.svg');
});

it('does not name the app on the Paddle link page of an unknown payment', function () {
    $this->get('/paddle/checkout?_ptxn=txn_unknown')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('brand.name', 'Payment')->where('brand.slug', 'payment')->etc());
});

// ---- Error pages (AC-14) ----

it('uses the saved theme on error pages', function () {
    gtSave('poster');
    app()->detectEnvironment(fn () => 'production');

    $this->get('/no-such-page')->assertNotFound()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Error')->where('guestTheme', 'poster')->where('status', 404)->etc());
    $this->actingAs(gtUser('agent'))->get('/settings/theme')->assertForbidden()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Error')->where('guestTheme', 'poster')->etc());
});

// ---- Fonts (AC-2, AC-15) ----

it('has every theme font in the committed build', function () {
    $families = json_decode(file_get_contents(public_path('build/fonts-manifest.json')), true)['families'];

    foreach (GuestTheme::cases() as $theme) {
        expect($families)->toHaveKeys($theme->fontAliases());
    }
});

it('loads only the font of the page in view', function () {
    gtSave('midnight');

    $this->get('/login')->assertSee('font-family: "Sora"', false)
        ->assertDontSee('font-family: "Instrument Sans"', false)->assertDontSee('font-family: "Archivo"', false);
    app()->forgetInstance(Vite::class);
    $this->actingAs(gtUser('admin'))->get('/settings/theme')
        ->assertSee('font-family: "Instrument Sans"', false)->assertDontSee('font-family: "Sora"', false);
});

it('does not repeat the page files in a Link header', function () {
    // Ledger lists about 60 files. As a header that is over 8 KB, and the web server answers 500 by itself.
    $this->withVite();
    app(Vite::class)->useHotFile(storage_path('framework/testing/no-hot-file'));
    gtSave('ledger');

    $this->get('/login')->assertOk()->assertSee('rel="modulepreload"', false)->assertHeaderMissing('Link');
});

it('still opens the pay page when the theme font is missing from the build', function () {
    Exceptions::fake();
    $payment = Payment::factory()->kurv()->create();
    gtSave('ledger');
    $this->swap(Vite::class, new class extends Vite
    {
        public function fonts($aliases = null)
        {
            if ($aliases !== ['instrument-sans']) {
                throw new RuntimeException('Font alias missing');
            }

            return parent::fonts($aliases);
        }
    });

    $this->get("/pay/{$payment->uuid}")->assertOk()->assertSee('font-family: "Instrument Sans"', false);
    Exceptions::assertReportedCount(1);
});
