<?php

namespace App\Http\Controllers;

use App\Security\Receiver;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;

/** HTTP surface of the summary receiver process (/receiver/*). */
class ReceiverController extends BaseController
{
    public function health(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }

    public function inbox(Request $r, Receiver $receiver): JsonResponse
    {
        $body = json_decode(trim($r->getContent()), true);
        if (! is_array($body)) {
            throw new ApiError(400, 'INVALID_ENVELOPE', 'The message could not be authenticated.');
        }
        $result = $receiver->accept($body);

        return response()->json($result['body'], $result['status']);
    }
}
