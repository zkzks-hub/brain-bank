<?php

namespace App\Http\Middleware;

use App\Connector\Signature;
use App\Models\SiteConnector;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request from a client site through only when it is signed with that
 * company's connector secret, within five minutes of the server's clock, and
 * its request id has not been used before (docs/CONNECTOR.md). The company's
 * contract must cover today, as for its people.
 *
 * Refusals answer with a short reason code and no detail. The last refusal is
 * kept on the connector (when the id is known) for the connection screen, at
 * most once a minute for the same reason, so a flood of bad requests does not
 * become a flood of writes. A body announced as too large is refused before it
 * is read (quality review L4).
 */
class VerifyConnectorSignature
{
    /** Request bodies above this are refused before any work. */
    public const MAX_BODY_BYTES = 8 * 1024 * 1024;

    /** The same refusal is written to the connector at most this often. */
    public const REFUSAL_WRITE_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $publicId = (string) $request->header(Signature::HEADER_CONNECTOR);
        $connector = $publicId !== '' && strlen($publicId) <= 24
            ? SiteConnector::query()->where('public_id', $publicId)->with('tenant.subscriptions')->first()
            : null;
        if (! $connector) {
            return $this->refuse(null, 'unknown_connector', 401);
        }
        if (! $connector->active) {
            return $this->refuse($connector, 'connector_off', 403);
        }
        $secret = $connector->readableSecret();
        if ($secret === null) {
            return $this->refuse($connector, 'no_secret', 403);
        }

        $time = (string) $request->header(Signature::HEADER_TIME);
        $nonce = (string) $request->header(Signature::HEADER_NONCE);
        $signature = strtolower((string) $request->header(Signature::HEADER_SIGNATURE));
        if (! ctype_digit($time) || ! preg_match(Signature::NONCE_PATTERN, $nonce) || ! preg_match('/^[0-9a-f]{64}$/', $signature)) {
            return $this->refuse($connector, 'bad_headers', 401);
        }
        if (abs(time() - (int) $time) > Signature::WINDOW_SECONDS) {
            return $this->refuse($connector, 'clock', 401);
        }

        // The size the client announces first, so a body that is too large is never read.
        $announced = $request->headers->get('Content-Length');
        if ($announced !== null && ! ctype_digit($announced)) {
            return $this->refuse($connector, 'bad_headers', 401);
        }
        if ((int) $announced > self::MAX_BODY_BYTES) {
            return $this->refuse($connector, 'too_large', 413);
        }
        $body = $request->getContent();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return $this->refuse($connector, 'too_large', 413);
        }
        $expected = Signature::sign($secret, (int) $time, $nonce, $request->method(), '/'.$request->path(), $body);
        if (! hash_equals($expected, $signature)) {
            return $this->refuse($connector, 'signature', 401);
        }

        try {
            DB::table('connector_nonces')->insert(['tenant_id' => $connector->tenant_id, 'nonce' => $nonce, 'seen_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            return $this->refuse($connector, 'replayed', 401);
        }

        if (! $connector->tenant->hasAccess()) {
            return $this->refuse($connector, 'paused', 403);
        }

        $connector->forceFill(['last_contact_at' => now(), 'last_contact_ip' => $request->ip()])->save();
        $request->attributes->set(SiteConnector::class, $connector);

        return $next($request);
    }

    private function refuse(?SiteConnector $connector, string $reason, int $status): JsonResponse
    {
        $last = $connector?->last_refused_at;
        $recent = $last && $connector->last_refused_reason === $reason && $last->diffInSeconds(now(), true) < self::REFUSAL_WRITE_SECONDS;
        if ($connector && ! $recent) {
            $connector->forceFill(['last_refused_at' => now(), 'last_refused_reason' => $reason])->save();
        }

        return response()->json(['error' => $reason], $status);
    }
}
