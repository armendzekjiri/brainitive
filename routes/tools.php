<?php

use App\Http\Controllers\PublicToolSecretController;
use App\Http\Controllers\ToolController;
use App\Http\Controllers\ToolSecretController;
use App\Http\Middleware\SecretLinkHeaders;
use App\Support\Tools\ToolSecrets;
use Illuminate\Support\Facades\Route;

/*
| Tools (v1.56.0): small helpers on the level of the signed-in person — no workspace, no project in the URL.
| Loaded from routes/web.php (web middleware group).
*/

Route::middleware(['auth', 'verified'])->prefix('tools')->group(function () {
    Route::get('/', [ToolController::class, 'index'])->name('tools.index');

    // One-time secret: the browser encrypts, these routes only ever see ciphertext
    Route::get('secrets', [ToolSecretController::class, 'index'])->name('tools.secrets.index');
    Route::post('secrets', [ToolSecretController::class, 'store'])->middleware('throttle:30,1,tools.secrets.store')->name('tools.secrets.store');
    Route::delete('secrets/{secret}', [ToolSecretController::class, 'destroy'])->name('tools.secrets.destroy');
});

/*
| The recipient's side of a secret link: public, no account. /s/ is shared with the doc / issue share links
| (share.show, letters and digits only); a secret's id always has a "-" after its format digit, so the two
| patterns can never match the same URL. Only the GET has a pattern: an id that does not fit gets the same
| "no longer available" answer from the controller as an unknown one.
|
| The page never spends an open; only `reveal` does. Each route has its own throttle counter, stricter where
| something can be guessed (reveal: passphrase and code attempts) or sent (code: an email).
*/
Route::prefix('s/{id}')->middleware(SecretLinkHeaders::class)->group(function () {
    Route::get('/', [PublicToolSecretController::class, 'show'])->where('id', ToolSecrets::ID_PATTERN)->middleware('throttle:60,1,tools.secrets.open')->name('tools.secrets.open');
    Route::post('code', [PublicToolSecretController::class, 'code'])->middleware('throttle:6,1,tools.secrets.code')->name('tools.secrets.code');
    Route::post('reveal', [PublicToolSecretController::class, 'reveal'])->middleware('throttle:12,1,tools.secrets.reveal')->name('tools.secrets.reveal');
});
