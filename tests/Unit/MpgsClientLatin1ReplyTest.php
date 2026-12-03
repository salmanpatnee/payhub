<?php

use App\Services\Mpgs\MpgsClient;
use Illuminate\Support\Facades\Http;

// The gateway answers with "application/json;charset=ISO-8859-1". A payer name
// such as "Efrén" arrives as a single Latin-1 byte, which is not valid UTF-8, so
// a plain json decode returns nothing and the whole reply used to read as empty.
function mpgsLatin1Client(): MpgsClient
{
    return new MpgsClient('PRISMCONSULT', 'secret', 100, 'https://gateway.test');
}

it('reads an order reply that is encoded as ISO-8859-1', function () {
    $json = json_encode(['id' => '177-1', 'result' => 'SUCCESS', 'billing' => ['name' => 'Efr@n']]);
    $latin1 = str_replace('@', "\xE9", $json);

    Http::fake(['*' => Http::response($latin1, 200, ['Content-Type' => 'application/json;charset=ISO-8859-1'])]);

    $result = mpgsLatin1Client()->retrieveOrder('177-1');

    expect($result['status'])->toBe(200)
        ->and($result['body']['result'])->toBe('SUCCESS')
        ->and($result['body']['billing']['name'])->toBe('Efrén');
});

it('still reads a normal UTF-8 reply', function () {
    Http::fake(['*' => Http::response(['id' => '177-1', 'result' => 'SUCCESS'], 200)]);

    expect(mpgsLatin1Client()->retrieveOrder('177-1')['body']['result'])->toBe('SUCCESS');
});
