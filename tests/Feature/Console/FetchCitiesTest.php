<?php

use App\Enums\BrazilianState;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->outputPath = storage_path('framework/testing/cities-fetch-test.json');
    File::delete($this->outputPath);
});

afterEach(function () {
    File::delete($this->outputPath);
});

it('fetches cities from IBGE as the primary source', function () {
    $ibgePayload = collect(BrazilianState::values())
        ->values()
        ->map(fn (string $uf, int $index) => [
            'id' => 1100000 + $index,
            'nome' => "Cidade D'Oeste {$uf}",
            'regiao-imediata' => [
                'regiao-intermediaria' => [
                    'UF' => [
                        'sigla' => $uf,
                    ],
                ],
            ],
        ])
        ->all();

    Http::fake([
        'https://servicodados.ibge.gov.br/api/v1/localidades/municipios' => Http::response($ibgePayload, 200),
        'https://brasilapi.com.br/*' => Http::response([], 500),
    ]);

    $this->artisan('cities:fetch', [
        '--force' => true,
        '--output' => $this->outputPath,
    ])->assertSuccessful();

    $catalog = json_decode(File::get($this->outputPath), true);

    expect($catalog)->toHaveCount(27)
        ->and($catalog[0])->toMatchArray([
            'ibge_code' => '1100000',
            'name' => "Cidade D'Oeste AC",
            'state' => 'AC',
        ]);

    Http::assertSentCount(1);
});

it('falls back to BrasilAPI when IBGE fails', function () {
    $ufPayload = collect(BrazilianState::values())
        ->map(fn (string $uf) => ['sigla' => $uf])
        ->all();

    $fakeResponses = [
        'https://servicodados.ibge.gov.br/api/v1/localidades/municipios' => Http::response(['error' => 'unavailable'], 500),
        'https://brasilapi.com.br/api/ibge/uf/v1' => Http::response($ufPayload, 200),
    ];

    foreach (BrazilianState::values() as $index => $uf) {
        $fakeResponses["https://brasilapi.com.br/api/ibge/municipios/v1/{$uf}"] = Http::response([
            [
                'codigo_ibge' => (string) (2200000 + $index),
                'nome' => "CIDADE DE {$uf}",
            ],
        ], 200);
    }

    Http::fake($fakeResponses);

    $this->artisan('cities:fetch', [
        '--force' => true,
        '--output' => $this->outputPath,
    ])->assertSuccessful();

    $catalog = json_decode(File::get($this->outputPath), true);

    expect($catalog)->toHaveCount(27)
        ->and($catalog[0])->toMatchArray([
            'ibge_code' => '2200000',
            'name' => 'Cidade de Ac',
            'state' => 'AC',
        ]);
});
