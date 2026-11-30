<?php

use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Support\Facades\DB;

/**
 * The live server once lost its temp directory (artisan serve strips TEMP/TMP
 * from the server it starts), and every larger SQLite write then failed with
 * "General error: 14 unable to open database file". Two layers keep that from
 * coming back: SQLite keeps its temp files in memory, and the served process
 * keeps its temp directory.
 */
test('sqlite keeps its temporary files in memory', function () {
    // 0 = compile-time default (files), 1 = file, 2 = memory.
    $tempStore = DB::selectOne('pragma temp_store')->temp_store;

    expect((int) $tempStore)->toBe(2);
});

test('artisan serve passes the temp directory on to the served process', function (string $variable) {
    expect(ServeCommand::$passthroughVariables)->toContain($variable);
})->with(['TEMP', 'TMP']);

test('registering the provider twice does not duplicate passthrough variables', function () {
    $this->app->register(AppServiceProvider::class, force: true);

    expect(array_count_values(ServeCommand::$passthroughVariables)['TEMP'])->toBe(1);
});
