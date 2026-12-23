<?php

namespace App\Http\Controllers;

use App\Models\ToolSecret;
use App\Support\Tools\ToolSecretLimit;
use App\Support\Tools\ToolSecrets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tools → one-time secret (v1.56.0), the creator's side: the form, "My links", and "Delete now". What arrives
 * here is already encrypted by the browser; the link (with its key) only ever exists there.
 */
class ToolSecretController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Tools/Secrets', [
            'links' => ToolSecrets::listFor($request->user()),
            'limits' => [
                'textChars' => (int) config('tools.secrets.max_text_chars'),
                'fileKb' => (int) config('tools.secrets.max_file_kb'),
                'maxOpens' => ToolSecrets::MAX_OPENS,
                'keepDays' => (int) config('tools.secrets.retention_days'),
            ],
            'expiryOptions' => array_keys(ToolSecrets::EXPIRES),
            'defaultExpiry' => ToolSecrets::DEFAULT_EXPIRES,
        ]);
    }

    /**
     * Always answers JSON, also when validation fails: a redirect would flash the request (ciphertext, proofs)
     * into the session.
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ToolSecrets::rules(), ToolSecrets::messages());
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()->toArray()], 422);
        }

        try {
            [$secret, $id] = ToolSecrets::create($request->user(), $validator->validated(), $request->file('file'));
        } catch (ToolSecretLimit $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => [$e->field => [$e->getMessage()]]], 422);
        }

        return response()->json([
            // the browser adds "#<key>"; this is the only time the id leaves the server
            'url' => route('tools.secrets.open', ['id' => $id]),
            'link' => ToolSecrets::present($secret),
        ], 201)->header('Cache-Control', 'no-store, private');
    }

    public function destroy(ToolSecret $secret): RedirectResponse
    {
        $this->authorize('delete', $secret);

        ToolSecrets::destroy($secret);

        return back()->with('success', 'Deleted. Nobody can open this link any more.');
    }
}
