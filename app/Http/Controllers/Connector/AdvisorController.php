<?php

namespace App\Http\Controllers\Connector;

use App\Advisor\Advisor;
use App\Advisor\Refused;
use App\Http\Controllers\Controller;
use App\Models\SiteConnector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The public advisor's API (docs/ADVISOR.md), called by the company's site,
 * which relays its visitors' questions. Every request passed
 * VerifyConnectorSignature, so the company is the connector's.
 *
 * Refusals answer {"error": code} (and Retry-After for rate limits); the
 * site's widget then offers the contact form. Codes: advisor_off, limited,
 * not_found, ended, question, too_fast, rate_limited, busy, invalid.
 * Briefs and leads are answered for ended conversations too: a visitor may
 * fill in the enquiry form long after the last question.
 */
class AdvisorController extends Controller
{
    private const VISITOR = ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,64}$/'];

    private const PAGE = ['nullable', 'string', 'max:2000'];

    /** Whether the widget should show, and what the advisor knows about. */
    public function status(Request $request): JsonResponse
    {
        return response()->json(Advisor::status($this->connector($request)->tenant));
    }

    /** A visitor opened the advisor and accepted the consent line. */
    public function start(Request $request): JsonResponse
    {
        $data = $this->validated($request, ['visitor' => self::VISITOR, 'page' => self::PAGE, 'consent' => ['required', 'accepted']]);

        return $this->attempt(fn () => response()->json(
            Advisor::start($this->connector($request)->tenant, $data['visitor'], $data['page'] ?? null), 201));
    }

    /** One question; answers within about 20 seconds. */
    public function message(Request $request, string $handle): JsonResponse
    {
        $data = $this->validated($request, ['visitor' => self::VISITOR, 'question' => ['required', 'string', 'max:2000'], 'page' => self::PAGE]);
        $company = $this->connector($request)->tenant;

        return $this->attempt(fn () => response()->json(
            Advisor::reply($company, Advisor::find($company, $handle, $data['visitor']), $data['question'], $data['page'] ?? null)));
    }

    /** Helpful or not, for one answer; null takes the rating back. */
    public function feedback(Request $request, string $handle): JsonResponse
    {
        $data = $this->validated($request, ['visitor' => self::VISITOR, 'turn' => ['required', 'integer', 'min:1', 'max:1000'], 'rating' => ['present', 'nullable', 'in:up,down']]);
        $company = $this->connector($request)->tenant;

        return $this->attempt(function () use ($company, $handle, $data) {
            $conversation = Advisor::find($company, $handle, $data['visitor']);

            return Advisor::rate($conversation, (int) $data['turn'], $data['rating'])
                ? response()->json(['ok' => true])
                : response()->json(['error' => 'not_found'], 404);
        });
    }

    /** The enquiry brief the site puts into its own form (docs/ADVISOR.md, "Handoff"). */
    public function brief(Request $request, string $handle): JsonResponse
    {
        $data = $this->validated($request, ['visitor' => self::VISITOR]);
        $company = $this->connector($request)->tenant;

        return $this->attempt(fn () => response()->json(Advisor::brief(Advisor::find($company, $handle, $data['visitor']))));
    }

    /** The visitor sent the site's enquiry form with this conversation. */
    public function lead(Request $request, string $handle): JsonResponse
    {
        $data = $this->validated($request, ['visitor' => self::VISITOR]);
        $company = $this->connector($request)->tenant;

        return $this->attempt(function () use ($company, $handle, $data) {
            $conversation = Advisor::find($company, $handle, $data['visitor']);
            $first = Advisor::lead($conversation);

            return response()->json(['ok' => true, 'ref' => Advisor::ref($conversation), 'first' => $first]);
        });
    }

    private function attempt(callable $work): JsonResponse
    {
        try {
            return $work();
        } catch (Refused $e) {
            $headers = $e->retryAfter !== null ? ['Retry-After' => (string) $e->retryAfter] : [];

            return response()->json(['error' => $e->reason], $e->status, $headers);
        }
    }

    private function validated(Request $request, array $rules): array
    {
        $validator = Validator::make($request->json()->all(), $rules);
        if ($validator->fails()) {
            // Field names only: a visitor's words are never echoed back.
            abort(response()->json(['error' => 'invalid', 'fields' => array_keys($validator->errors()->toArray())], 422));
        }

        return $validator->validated();
    }

    private function connector(Request $request): SiteConnector
    {
        return $request->attributes->get(SiteConnector::class);
    }
}
