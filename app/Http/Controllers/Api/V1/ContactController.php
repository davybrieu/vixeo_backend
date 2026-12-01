<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ResolvesSocialProfiles;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Social\ContactMatchRequest;
use App\Services\Social\ContactMatches;
use Illuminate\Http\JsonResponse;

/**
 * « Retrouver mes amis » (docs/social.md): the members among the contacts of the phone.
 *
 * @tags Social
 */
class ContactController extends Controller
{
    use ResolvesSocialProfiles;

    /**
     * Find the members among my contacts.
     *
     * `hashes`: SHA-256 of the contacts' addresses (trimmed, lower case) and numbers (E.164),
     * 1,000 at most per request; nothing is kept. Answers the members who let their friends find
     * them (`discoverable_by_contacts`): by their address, or their number verified by SMS; never
     * the active profile, a blocked or a suspended one. Each with `follow_status` (`none`,
     * `requested`, `following`), by name, 200 at most.
     */
    public function match(ContactMatchRequest $request, ContactMatches $matches): JsonResponse
    {
        /** @var list<string> $hashes */
        $hashes = $request->validated('hashes');

        return response()->json(['data' => $matches->find($this->author($request), $hashes)]);
    }
}
