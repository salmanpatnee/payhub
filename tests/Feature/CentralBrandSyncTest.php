<?php

use App\Models\Brand;
use App\Services\CentralBrands\SyncBrandsFromCentral;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

const BRANDS_BASE = 'https://central.example.com';
const BRANDS_TOKEN = 'plain-secret-brands-token';
const BRANDS_API = BRANDS_BASE.'/api/payhub/v1/brands';
const EXPORT_TOKEN = 'export-test-token';

function pngBytes(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
}

function brandRow(array $over = []): array
{
    return array_merge([
        'slug' => 'acme', 'name' => 'Acme', 'website_url' => 'https://acme.test',
        'primary_color' => '#112233', 'secondary_color' => null, 'archived' => false,
        'logo_url' => null, 'logo_hash' => null,
    ], $over);
}

function reply(array $rows, array $over = []): array
{
    return array_merge(['contract_version' => 'v1', 'generated_at' => now()->toIso8601String(), 'brands' => $rows], $over);
}

beforeEach(function () {
    Cache::flush();
    Storage::fake('public');
    config(['central.brands.url' => BRANDS_BASE, 'central.brands.token' => BRANDS_TOKEN]);
});

it('creates new brands and updates existing ones by slug (AC-4)', function () {
    Brand::factory()->create(['slug' => 'acme', 'name' => 'Old', 'primary_color' => '#000000', 'secondary_color' => '#FFFFFF']);
    Http::fake([BRANDS_API => Http::response(reply([brandRow(), brandRow(['slug' => 'beta', 'name' => 'Beta', 'secondary_color' => '#AABBCC'])]))]);

    $this->artisan('central:sync-brands')
        ->expectsOutput('Brand sync: 1 created, 1 updated, 0 logos downloaded, 0 local brands missing from Central.')
        ->assertExitCode(0);

    $acme = Brand::where('slug', 'acme')->first();
    expect($acme->name)->toBe('Acme')->and($acme->secondary_color)->toBeNull()->and($acme->primary_color)->toBe('#112233');
    expect(Brand::where('slug', 'beta')->value('secondary_color'))->toBe('#AABBCC');
    Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer '.BRANDS_TOKEN) && $r->url() === BRANDS_API);
});

it('does nothing when the url or token is missing (AC-2)', function () {
    config(['central.brands.token' => null]);
    Http::fake();

    $this->artisan('central:sync-brands')->assertExitCode(1);

    Http::assertNothingSent();
    expect(Brand::count())->toBe(0);
});

it('sets archived_at once, keeps it, and clears it (AC-4)', function () {
    Http::fake([BRANDS_API => Http::sequence()
        ->push(reply([brandRow(['archived' => true])]))
        ->push(reply([brandRow(['archived' => true])]))
        ->push(reply([brandRow(['archived' => false])]))]);

    app(SyncBrandsFromCentral::class)->run();
    $first = Brand::first()->archived_at;
    expect($first)->not->toBeNull();

    $this->travel(1)->hours();
    app(SyncBrandsFromCentral::class)->run();
    expect(Brand::first()->archived_at->equalTo($first))->toBeTrue();

    app(SyncBrandsFromCentral::class)->run();
    expect(Brand::first()->archived_at)->toBeNull();
});

it('changes nothing on a bad reply (AC-3)', function (string $case) {
    Brand::factory()->create(['slug' => 'acme', 'name' => 'Keep']);
    $bad = match ($case) {
        'v2' => reply([brandRow(['name' => 'Changed'])], ['contract_version' => 'v2']),
        'bad row' => reply([brandRow(['name' => 'Changed']), brandRow(['slug' => 'Bad Slug'])]),
        'bad color' => reply([brandRow(['name' => 'Changed', 'primary_color' => 'red'])]),
        'no list' => ['contract_version' => 'v1', 'brands' => 'nope'],
        'no archived flag' => reply([brandRow(['name' => 'Changed', 'archived' => 'no'])]),
    };
    Http::fake([BRANDS_API => Http::response($bad)]);

    $this->artisan('central:sync-brands')->assertExitCode(1);

    expect(Brand::where('slug', 'acme')->value('name'))->toBe('Keep')->and(Brand::count())->toBe(1);
})->with(['v2', 'bad row', 'bad color', 'no list', 'no archived flag']);

it('changes nothing on a non 200 or broken JSON (AC-3, AC-8)', function (int $status) {
    Brand::factory()->create(['slug' => 'acme', 'name' => 'Keep']);
    Http::fake([BRANDS_API => Http::response('not json', $status)]);

    $this->artisan('central:sync-brands')->assertExitCode(1);

    expect(Brand::value('name'))->toBe('Keep');
})->with([200, 403, 404, 500, 503]);

it('logs a fixed error line on 401 and never the token (AC-8)', function () {
    Http::fake([BRANDS_API => Http::response(['error' => 'unauthenticated'], 401)]);
    Log::spy();

    $this->artisan('central:sync-brands')->assertExitCode(1);

    Log::shouldHaveReceived('error')->once()->withArgs(fn ($m) => str_contains($m, 'refused the token') && ! str_contains($m, BRANDS_TOKEN));
});

it('pauses after a 429 until Retry-After has passed (AC-8)', function () {
    Http::fake([BRANDS_API => Http::sequence()
        ->push('', 429, ['Retry-After' => '120'])
        ->push(reply([brandRow()]))]);

    expect(app(SyncBrandsFromCentral::class)->run()['ok'])->toBeFalse();
    expect(app(SyncBrandsFromCentral::class)->run()['line'])->toContain('paused');
    Http::assertSentCount(1);

    $this->travel(121)->seconds();
    expect(app(SyncBrandsFromCentral::class)->run()['ok'])->toBeTrue();
    expect(Brand::count())->toBe(1);
});

it('refuses a url that is not https (AC-2)', function () {
    config(['central.brands.url' => 'http://central.example.com']);
    Http::fake();

    $this->artisan('central:sync-brands')->assertExitCode(1);

    Http::assertNothingSent();
});

it('leaves a local brand missing from the reply alone and names it once (AC-7)', function () {
    Brand::factory()->create(['slug' => 'local-only', 'name' => 'Local']);
    Http::fake([BRANDS_API => Http::response(reply([brandRow()]))]);
    Log::spy();

    $this->artisan('central:sync-brands')->assertExitCode(0);

    expect(Brand::where('slug', 'local-only')->value('name'))->toBe('Local')->and(Brand::where('slug', 'local-only')->value('archived_at'))->toBeNull();
    Log::shouldHaveReceived('info')->once()->withArgs(fn ($m) => str_contains($m, 'local-only'));
});

it('downloads a changed logo, then deletes the old file after the commit (AC-5, AC-6)', function () {
    Storage::disk('public')->put('brands/old.png', 'old');
    Brand::factory()->create(['slug' => 'acme', 'logo_path' => 'brands/old.png', 'logo_hash' => str_repeat('a', 64)]);
    $hash = hash('sha256', pngBytes());
    Http::fake([
        BRANDS_API => Http::response(reply([brandRow(['logo_url' => BRANDS_BASE.'/logos/acme.png', 'logo_hash' => $hash])])),
        BRANDS_BASE.'/logos/acme.png' => Http::response(pngBytes(), 200, ['Content-Type' => 'image/png']),
    ]);

    $this->artisan('central:sync-brands')->expectsOutputToContain('1 logos downloaded')->assertExitCode(0);

    $brand = Brand::first();
    expect($brand->logo_hash)->toBe($hash)->and($brand->logo_path)->toStartWith('brands/')->and($brand->logo_path)->toEndWith('.png');
    Storage::disk('public')->assertExists($brand->logo_path);
    Storage::disk('public')->assertMissing('brands/old.png');
    Http::assertNotSent(fn ($r) => $r->url() === BRANDS_BASE.'/logos/acme.png' && $r->hasHeader('Authorization'));
});

it('skips the download when the hash is unchanged but fetches when the local hash is empty (AC-5)', function () {
    $hash = hash('sha256', pngBytes());
    Brand::factory()->create(['slug' => 'acme', 'logo_path' => 'brands/imported.png', 'logo_hash' => null]);
    Storage::disk('public')->put('brands/imported.png', 'x');
    Http::fake([
        BRANDS_API => Http::response(reply([brandRow(['logo_url' => BRANDS_BASE.'/l.png', 'logo_hash' => $hash])])),
        BRANDS_BASE.'/l.png' => Http::response(pngBytes()),
    ]);

    app(SyncBrandsFromCentral::class)->run();
    app(SyncBrandsFromCentral::class)->run();

    Http::assertSentCount(3); // list, logo, list
});

it('keeps the old logo and still syncs the others when a logo fails (AC-5, AC-6)', function (string $case) {
    Brand::factory()->create(['slug' => 'acme', 'name' => 'Old', 'logo_path' => 'brands/keep.png', 'logo_hash' => str_repeat('b', 64)]);
    Storage::disk('public')->put('brands/keep.png', 'keep');
    $bytes = pngBytes();
    $url = BRANDS_BASE.'/l.png';
    $hash = hash('sha256', $bytes);

    [$url, $body, $hash] = match ($case) {
        'other host' => ['https://evil.example.com/l.png', $bytes, $hash],
        'other port' => [BRANDS_BASE.':8443/l.png', $bytes, $hash],
        'http' => ['http://central.example.com/l.png', $bytes, $hash],
        'too big' => [$url, str_repeat('A', 2 * 1024 * 1024 + 10), hash('sha256', str_repeat('A', 2 * 1024 * 1024 + 10))],
        'wrong type' => [$url, 'plain text file', hash('sha256', 'plain text file')],
        'wrong hash' => [$url, $bytes, str_repeat('0', 64)],
        'script svg' => [$url, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', hash('sha256', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')],
    };

    Http::fake([
        BRANDS_API => Http::response(reply([brandRow(['name' => 'New', 'logo_url' => $url, 'logo_hash' => $hash]), brandRow(['slug' => 'other', 'name' => 'Other'])])),
        '*' => Http::response($body),
    ]);
    Http::fake([BRANDS_API => Http::response(reply([brandRow(['name' => 'New', 'logo_url' => $url, 'logo_hash' => $hash]), brandRow(['slug' => 'other', 'name' => 'Other'])]))]);

    app(SyncBrandsFromCentral::class)->run();

    $acme = Brand::where('slug', 'acme')->first();
    expect($acme->name)->toBe('New')->and($acme->logo_path)->toBe('brands/keep.png')->and($acme->logo_hash)->toBe(str_repeat('b', 64));
    expect(Brand::where('slug', 'other')->exists())->toBeTrue();
    Storage::disk('public')->assertExists('brands/keep.png');
    expect(Storage::disk('public')->allFiles('brands'))->toHaveCount(1);
})->with(['other host', 'other port', 'http', 'too big', 'wrong type', 'wrong hash', 'script svg']);

it('clears the logo when the reply has no logo url (AC-6)', function () {
    Storage::disk('public')->put('brands/gone.png', 'x');
    Brand::factory()->create(['slug' => 'acme', 'logo_path' => 'brands/gone.png', 'logo_hash' => str_repeat('c', 64)]);
    Http::fake([BRANDS_API => Http::response(reply([brandRow()]))]);

    app(SyncBrandsFromCentral::class)->run();

    expect(Brand::first()->logo_path)->toBeNull()->and(Brand::first()->logo_hash)->toBeNull();
    Storage::disk('public')->assertMissing('brands/gone.png');
});

it('leaves no new logo file behind when the transaction fails (AC-4)', function () {
    $hash = hash('sha256', pngBytes());
    // The second row clashes with itself on slug case, so the save throws.
    Brand::factory()->create(['slug' => 'acme']);
    Http::fake([
        BRANDS_API => Http::response(reply([brandRow(['logo_url' => BRANDS_BASE.'/l.png', 'logo_hash' => $hash, 'name' => str_repeat('x', 1)])])),
        BRANDS_BASE.'/l.png' => Http::response(pngBytes()),
    ]);
    Brand::saving(fn () => throw new RuntimeException('boom'));

    $result = app(SyncBrandsFromCentral::class)->run();

    expect($result['ok'])->toBeFalse();
    expect(Storage::disk('public')->allFiles('brands'))->toBeEmpty();
    Brand::flushEventListeners();
});

describe('temporary export (AC-14)', function () {
    beforeEach(function () {
        RateLimiter::clear('central-ip');
        config(['central.token_hash_current' => hash('sha256', EXPORT_TOKEN), 'central.token_hash_next' => null, 'central.require_https' => false]);
    });

    it('returns every brand, archived included, sorted by name, and writes nothing', function () {
        Brand::factory()->create(['slug' => 'zed', 'name' => 'Zed', 'logo_path' => 'brands/z.png']);
        Brand::factory()->archived()->create(['slug' => 'abc', 'name' => 'Abc']);

        $response = $this->getJson('/api/central/v1/brands', ['Authorization' => 'Bearer '.EXPORT_TOKEN]);

        $response->assertOk()->assertJsonPath('contract_version', 'v1')->assertJsonCount(2, 'brands')
            ->assertJsonPath('brands.0.slug', 'abc')->assertJsonPath('brands.0.logo_url', null)
            ->assertJsonPath('brands.1.logo_url', asset('storage/brands/z.png'));
        expect(array_keys($response->json('brands.0')))->toBe(['slug', 'name', 'website_url', 'primary_color', 'secondary_color', 'logo_url']);
    });

    it('needs a valid token and https', function () {
        $this->getJson('/api/central/v1/brands')->assertStatus(401);
        $this->getJson('/api/central/v1/brands', ['Authorization' => 'Bearer nope'])->assertStatus(401);

        config(['central.require_https' => true]);
        $this->getJson('http://localhost/api/central/v1/brands', ['Authorization' => 'Bearer '.EXPORT_TOKEN])->assertStatus(403);
    });

    it('is off without a token hash', function () {
        config(['central.token_hash_current' => null]);

        $this->getJson('/api/central/v1/brands', ['Authorization' => 'Bearer '.EXPORT_TOKEN])->assertStatus(404);
    });

    it('answers 503 when the database fails', function () {
        Brand::factory()->create();
        Brand::retrieved(fn () => throw new RuntimeException('db down'));

        $this->getJson('/api/central/v1/brands', ['Authorization' => 'Bearer '.EXPORT_TOKEN])
            ->assertStatus(503)->assertExactJson(['error' => 'brands_unavailable']);
        Brand::flushEventListeners();
    });
});

it('has no route that creates, edits or deletes a brand (AC-13)', function () {
    $names = collect(app('router')->getRoutes()->getRoutes())->map->getName()->filter();

    expect($names->filter(fn ($n) => str_starts_with($n, 'admin.brands')))->toBeEmpty();
});
