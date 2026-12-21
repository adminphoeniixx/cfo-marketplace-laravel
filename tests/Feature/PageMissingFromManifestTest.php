<?php

use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;

/*
| A page that another page imports is folded into a shared chunk and gets no
| manifest entry. Opening it directly used to be a 500.
*/

afterEach(fn () => File::deleteDirectory(public_path('build-test')));

test('a page opens whether or not the build gave it an entry', function (bool $listed) {
    $page = 'resources/js/pages/admin/orders/Create.vue';
    $manifest = [
        'resources/css/app.css' => ['file' => 'assets/app.css', 'src' => 'resources/css/app.css'],
        'resources/js/app.ts' => ['file' => 'assets/app.js', 'src' => 'resources/js/app.ts'],
        ...($listed ? [$page => ['file' => 'assets/Create.js', 'src' => $page]] : []),
    ];

    File::ensureDirectoryExists(public_path('build-test'));
    File::put(public_path('build-test/manifest.json'), json_encode($manifest));
    // A fresh name each time: Vite remembers a manifest by its path.
    $name = 'manifest-'.($listed ? 'with' : 'without').'.json';
    File::move(public_path('build-test/manifest.json'), public_path("build-test/{$name}"));

    $this->withVite();
    Vite::useHotFile(public_path('build-test/no-hot'))->useBuildDirectory('build-test')->useManifestFilename($name);

    $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
        ->get('/admin/orders/create')
        ->assertOk()
        ->assertSee('assets/app.js', false);

    $listed ? $response->assertSee('assets/Create.js', false) : $response->assertDontSee('assets/Create.js', false);
})->with(['listed' => true, 'not listed' => false]);
