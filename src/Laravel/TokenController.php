<?php

namespace Sait\Rtc\Laravel;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TokenController
{
    public function __invoke(Request $request, RtcManager $rtc): JsonResponse
    {
        $user = $request->user();
        $answer = $user
            ? new JsonResponse(['token' => $rtc->tokenFor($user)])
            : new JsonResponse(['error' => 'unauthorized'], 401);
        $answer->headers->set('Cache-Control', 'no-store, private');
        return $answer;
    }
}
