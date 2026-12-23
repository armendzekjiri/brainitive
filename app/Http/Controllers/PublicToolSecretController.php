<?php

namespace App\Http\Controllers;

use App\Models\ToolSecret;
use App\Models\User;
use App\Notifications\ToolSecretOpenedNotification;
use App\Support\Tools\SecretReveal;
use App\Support\Tools\ToolSecrets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * Tools → one-time secret (v1.56.0), the recipient's side: public, no account. The key is in the link's
 * fragment and never reaches these routes; what they hand out is ciphertext.
 *
 * - `show` only describes the link. Chat apps and mail scanners fetch links, so opening the page uses nothing up.
 * - `reveal` is the only request that spends an open and the only one that returns ciphertext.
 * - Unknown, used up, expired and deleted links get one and the same answer.
 */
class PublicToolSecretController extends Controller
{
    public function show(Request $request, #[SensitiveParameter] string $id): SymfonyResponse
    {
        $secret = ToolSecrets::find($id);

        return Inertia::render('Tools/SecretOpen', [
            'secret' => $secret ? ToolSecrets::describe($secret) : null,
        ])->toResponse($request)->setStatusCode($secret ? 200 : 404);
    }

    /** Email a code to the address the creator named (never shown here). */
    public function code(Request $request, #[SensitiveParameter] string $id): JsonResponse
    {
        $result = ToolSecrets::sendCode($id, $request->input('access'));

        return response()->json(
            ['state' => $result['status'], 'retry_after' => $result['retry_after'] ?? null],
            match ($result['status']) {
                'sent' => 200,
                SecretReveal::GONE => 404,
                'wait', 'limited', 'exhausted' => 429,
                'failed' => 503,
                default => 422,
            },
        );
    }

    /**
     * 200: `uint32 header length ‖ header JSON ‖ encrypted file` (docs/ai/tasks/feat-tools.md). Everything
     * else is JSON with a `state`.
     */
    public function reveal(Request $request, #[SensitiveParameter] string $id): SymfonyResponse
    {
        $reveal = ToolSecrets::reveal($id, $request->input('access'), $request->input('proof'), $request->input('code'));

        if (! $reveal->ok()) {
            return response()->json(['state' => $reveal->status, 'attempts_left' => $reveal->attemptsLeft], match ($reveal->status) {
                SecretReveal::GONE => 404,
                SecretReveal::DESTROYED => 410,
                SecretReveal::UNAVAILABLE => 503,
                default => 422,
            });
        }

        $this->tellCreator($request, $reveal);

        $disk = Storage::disk(ToolSecret::DISK);
        $file = $reveal->file;
        $path = $reveal->deleteFile;
        if ($path !== null) {
            // the last open: gone from the disk before the answer leaves (the open handle still reads it)
            try {
                $disk->delete($path);
            } catch (Throwable) {
                // a file system that cannot delete an open file: deleted after sending, below
            }
        }

        $fileBytes = is_resource($file) ? (int) (fstat($file)['size'] ?? 0) : 0;
        $header = json_encode(['v' => 1, 'payload' => $reveal->payload, 'opens_left' => $reveal->opensLeft, 'file_bytes' => $fileBytes], JSON_THROW_ON_ERROR);

        return response()->stream(function () use ($header, $file, $path, $disk) {
            ignore_user_abort(true); // a recipient who closes the tab must not keep the file from being deleted
            try {
                echo pack('N', strlen($header)).$header;
                if (is_resource($file)) {
                    fpassthru($file);
                }
            } finally {
                if (is_resource($file)) {
                    fclose($file);
                }
                if ($path !== null && $disk->exists($path)) {
                    $disk->delete($path);
                }
            }
        }, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) (4 + strlen($header) + $fileBytes),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** "Tell me when it is opened": which link and when, never anything about its content or the opener. */
    private function tellCreator(Request $request, SecretReveal $reveal): void
    {
        $notice = $reveal->notice;
        // the creator trying their own link is the actor, and nobody is told about what they did themselves
        if ($notice === null || (int) $request->user()?->id === $notice['user_id']) {
            return;
        }

        try {
            User::find($notice['user_id'])?->notify(new ToolSecretOpenedNotification(
                $notice['label'], $notice['created_at'], $notice['opens'], $notice['max_opens'], $notice['opened_at'],
            ));
        } catch (Throwable $e) {
            report($e); // the open is spent: a notification that fails must not lose the recipient their secret
        }
    }
}
