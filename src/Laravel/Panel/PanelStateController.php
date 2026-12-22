<?php

namespace Shirahcan\AiClient\Laravel\Panel;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * GET / PUT the signed-in person's panel state ({@see PanelRoutes}). Only ever their own: there is no id in the path.
 */
class PanelStateController extends Controller
{
    public function __construct(private readonly PanelStates $states) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->states->for($this->ref($request))]);
    }

    public function update(Request $request): JsonResponse
    {
        $valid = $request->validate([
            'open' => ['required', 'boolean'],
            'origin' => ['nullable', 'string', 'max:64'],
        ]);

        return response()->json(['data' => $this->states->set($this->ref($request), (bool) $valid['open'], $valid['origin'] ?? null)]);
    }

    private function ref(Request $request): string
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return (string) $user->getAuthIdentifier();
    }
}
