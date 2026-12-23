<?php

namespace App\Exceptions\Negotiation;

use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class NegotiationDecisionRefused extends RuntimeException
{
    public function __construct(string $message, private readonly string $errorCode = 'invalid_transition')
    {
        parent::__construct($message);
    }

    public function report(): false
    {
        return false;
    }

    public function render(Request $request): Response
    {
        if ($request->expectsJson() || $request->routeIs('negotiations.*')) {
            return response()->json([
                'success' => false,
                'code' => $this->errorCode,
                'message' => $this->getMessage(),
                'errors' => ['action' => [$this->getMessage()]],
            ], 422)->header('Cache-Control', 'private, no-store');
        }

        return back()->with('error', $this->getMessage());
    }
}
