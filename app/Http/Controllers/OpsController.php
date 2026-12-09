<?php

namespace App\Http\Controllers;

use App\Ops\Health;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class OpsController extends Controller
{
    /** For an uptime monitor: 200 when everything is fine, 503 with what isn't. */
    public function health(Request $request, Health $health): JsonResponse
    {
        $token = config('monitoring.health_token');
        abort_if($token && ! hash_equals((string) $token, (string) $request->query('token')), 404);

        $result = $health->check();

        return response()->json($result, $result['ok'] ? 200 : 503)->header('Cache-Control', 'no-store');
    }

    /** Errors from people's browsers, so a broken page is noticed without them having to report it. */
    public function clientError(Request $request): Response
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'source' => ['nullable', 'string', 'max:300'],
            'line' => ['nullable', 'integer'],
            'column' => ['nullable', 'integer'],
            'stack' => ['nullable', 'string', 'max:3000'],
            'page' => ['nullable', 'string', 'max:300'],
        ]);

        Log::channel('browser')->warning($data['message'], $data + [
            'user' => $request->user()?->id,
            'store' => $request->user()?->store_id,
            'agent' => str($request->userAgent())->limit(200)->toString(),
        ]);

        return response()->noContent();
    }
}
