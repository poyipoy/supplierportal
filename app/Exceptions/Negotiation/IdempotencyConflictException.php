<?php

namespace App\Exceptions\Negotiation;

use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when an Idempotency-Key or client_message_id is reused by the same
 * actor with a different payload (HTTP 422 idempotency_key_reused).
 */
class IdempotencyConflictException extends RuntimeException
{
    public function report(): false
    {
        return false;
    }

    public function render(Request $request): Response
    {
        if ($request->expectsJson() || $request->is('negotiations/*', '_test/negotiations/*')) {
            return response()->json([
                'success' => false,
                'code' => 'idempotency_key_reused',
                'message' => $this->getMessage(),
            ], 422);
        }

        return back()
            ->withInput($request->except(['password', 'password_confirmation', 'current_password']))
            ->with('error', $this->getMessage());
    }
}

