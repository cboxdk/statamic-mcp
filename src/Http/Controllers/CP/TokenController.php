<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Http\Controllers\CP;

use Carbon\Carbon;
use Cboxdk\StatamicMcp\Auth\ScopeAvailability;
use Cboxdk\StatamicMcp\Auth\TokenExpiryRefused;
use Cboxdk\StatamicMcp\Auth\TokenScope;
use Cboxdk\StatamicMcp\Auth\TokenService;
use Cboxdk\StatamicMcp\Authorization\PersonalTokenConsent;
use Cboxdk\StatamicMcp\Http\Controllers\CP\Concerns\ResolvesUserId;
use Cboxdk\StatamicMcp\Storage\Tokens\McpTokenData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;

class TokenController extends CpController
{
    use ResolvesUserId;

    private TokenService $tokenService;

    public function __construct(Request $request, TokenService $tokenService)
    {
        parent::__construct($request);

        $this->tokenService = $tokenService;
    }

    /**
     * Create a new MCP token for the current user.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create mcp tokens');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['required', 'string', Rule::in(app(ScopeAvailability::class)->names())],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $scopes = array_values(array_unique($validated['scopes']));

        if ($refused = $this->refuseUnavailableScopes(User::current(), $scopes)) {
            return $refused;
        }

        // Full access is fixed to the scopes the user holds today.
        $scopes = app(ScopeAvailability::class)->expandFullAccess(User::current(), $scopes);

        $expiresAt = isset($validated['expires_at'])
            ? Carbon::parse($validated['expires_at'])
            : null;

        $userId = $this->resolveUserId();

        $result = $this->tokenService->createToken(
            $userId,
            $validated['name'],
            $scopes,
            $expiresAt,
            capabilities: app(PersonalTokenConsent::class)->approve($request, $scopes),
        );

        return response()->json([
            'token' => $result['token'],
            'model' => [
                'id' => $result['model']->id,
                'name' => $result['model']->name,
                'scopes' => $result['model']->scopes,
                'expires_at' => $result['model']->expiresAt?->toIso8601String(),
                'created_at' => $result['model']->createdAt->toIso8601String(),
            ],
            'message' => __('statamic-mcp::messages.token_created'),
        ], 201);
    }

    /**
     * Update an existing MCP token's name, scopes, or expiration.
     */
    public function update(Request $request, string $tokenId): JsonResponse
    {
        $this->authorize('create mcp tokens');

        $token = $this->findTokenWithPermission($tokenId, 'manage all mcp tokens');

        if ($token === null) {
            return response()->json([
                'message' => __('statamic-mcp::messages.token_not_found'),
            ], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'scopes' => ['sometimes', 'required', 'array', 'min:1'],
            'scopes.*' => ['required', 'string', Rule::in(array_merge(app(ScopeAvailability::class)->names(), $token->scopes))],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'clear_expiry' => ['sometimes', 'boolean'],
        ]);

        $scopes = null;

        if (isset($validated['scopes'])) {
            $scopes = array_values(array_unique($validated['scopes']));

            // Only scopes being added are checked: the edit form resends every
            // scope the token holds, so checking all of them would leave a
            // token minted before this cap (a `*`, or a scope whose permission
            // was since revoked) impossible to rename or re-date without also
            // stripping it.
            $added = array_values(array_filter(
                $scopes,
                fn (string $scope): bool => ! in_array($scope, $token->scopes, true),
            ));

            // An OAuth token holds what its user approved for the client. Taking
            // a scope away keeps it working; adding one needs that consent.
            if ($token->oauthClientId !== null && $added !== []) {
                $message = __('statamic-mcp::messages.token_errors.oauth_scopes');

                return response()->json(['message' => $message, 'errors' => ['scopes' => [$message]]], 422);
            }

            $owner = User::find($token->userId);
            $current = User::current();

            // Editing someone else's token must not grant authority the editor
            // lacks. Added scopes are capped by the owner (a scope the owner
            // cannot use is dead weight) and, when the token is not the editor's
            // own, by the editor too — otherwise a non-super admin could widen a
            // super admin's token to `*` and then impersonate them. A non-super
            // editor may not touch a super admin's token at all.
            if ($token->userId !== $this->resolveUserId()) {
                if ($owner !== null && $owner->isSuper() && ($current === null || ! $current->isSuper())) {
                    return response()->json([
                        'message' => __('statamic-mcp::messages.super_token'),
                    ], 403);
                }

                if ($refused = $this->refuseUnavailableScopes($current, $added)) {
                    return $refused;
                }
            }

            if ($refused = $this->refuseUnavailableScopes($owner ?? $current, $added)) {
                return $refused;
            }

            // Adding full access fixes it to the owner's scopes today. A `*`
            // the token already carries is kept as it is: it no longer
            // authorizes anything, and must be approved again to work.
            if (in_array(TokenScope::FullAccess->value, $added, true)) {
                $scopes = app(ScopeAvailability::class)->expandFullAccess($owner ?? $current, $scopes);
            }
        }

        $expiresAt = isset($validated['expires_at'])
            ? Carbon::parse($validated['expires_at'])
            : null;

        $clearExpiry = (bool) ($validated['clear_expiry'] ?? false);

        try {
            $updated = $this->tokenService->updateToken(
                $tokenId,
                $validated['name'] ?? null,
                $scopes,
                $expiresAt,
                $clearExpiry,
            );
        } catch (TokenExpiryRefused $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['expires_at' => [$e->getMessage()]]], 422);
        }

        if ($updated === null) {
            return response()->json([
                'message' => __('statamic-mcp::messages.update_failed'),
            ], 500);
        }

        return response()->json([
            'model' => [
                'id' => $updated->id,
                'name' => $updated->name,
                'scopes' => $updated->scopes,
                'expires_at' => $updated->expiresAt?->toIso8601String(),
                'created_at' => $updated->createdAt->toIso8601String(),
                'last_used_at' => $updated->lastUsedAt?->toIso8601String(),
                'is_expired' => $updated->isExpired(),
            ],
            'message' => __('statamic-mcp::messages.token_updated'),
        ]);
    }

    /**
     * Regenerate a token's secret. Returns the new plain-text token once.
     */
    public function regenerate(string $tokenId): JsonResponse
    {
        $this->authorize('create mcp tokens');

        $token = $this->findTokenWithPermission($tokenId, 'manage all mcp tokens');

        if ($token === null) {
            return response()->json([
                'message' => __('statamic-mcp::messages.token_not_found'),
            ], 404);
        }

        // Regenerating returns the new plaintext secret. Handing an admin the
        // secret of another user's token is impersonation of that user, so it
        // is restricted to the caller's own tokens; 'manage all mcp tokens'
        // still allows renaming, re-scoping (capped, see update) and revoking
        // another user's token, never obtaining a working credential for it.
        if ($token->userId !== $this->resolveUserId()) {
            return response()->json([
                'message' => __('statamic-mcp::messages.other_token_regenerate'),
            ], 403);
        }

        if ($token->oauthClientId !== null || str_contains($token->name, '(OAuth)')) {
            return response()->json([
                'message' => __('statamic-mcp::messages.oauth_regenerate'),
            ], 403);
        }

        $result = $this->tokenService->regenerateToken($tokenId);

        if ($result === null) {
            return response()->json([
                'message' => __('statamic-mcp::messages.regenerate_failed'),
            ], 500);
        }

        return response()->json([
            'token' => $result['token'],
            'model' => [
                'id' => $result['model']->id,
                'name' => $result['model']->name,
                'scopes' => $result['model']->scopes,
                'expires_at' => $result['model']->expiresAt?->toIso8601String(),
                'created_at' => $result['model']->createdAt->toIso8601String(),
                'last_used_at' => $result['model']->lastUsedAt?->toIso8601String(),
                'is_expired' => $result['model']->isExpired(),
            ],
            'message' => __('statamic-mcp::messages.token_regenerated'),
        ]);
    }

    /**
     * Revoke (delete) a specific token.
     *
     * Users with 'revoke mcp tokens' can revoke their own tokens.
     * Users with 'revoke all mcp tokens' can revoke any token (admin).
     */
    public function destroy(string $tokenId): JsonResponse
    {
        $this->authorize('revoke mcp tokens');

        $token = $this->findTokenWithPermission($tokenId, 'revoke all mcp tokens');

        if ($token === null) {
            return response()->json([
                'message' => __('statamic-mcp::messages.token_not_found'),
            ], 404);
        }

        $this->tokenService->revokeToken($tokenId);

        return response()->json([
            'message' => __('statamic-mcp::messages.token_revoked'),
        ]);
    }

    /**
     * A 422 naming the scopes the user cannot exercise, or null when every
     * scope is available to them.
     *
     * @param  list<string>  $scopes
     */
    private function refuseUnavailableScopes(?\Statamic\Contracts\Auth\User $user, array $scopes): ?JsonResponse
    {
        $availability = app(ScopeAvailability::class);
        $unavailable = array_values(array_diff($scopes, $availability->filterValues($user, $scopes)));

        if ($unavailable === []) {
            return null;
        }

        return response()->json([
            'message' => __('statamic-mcp::messages.scopes_unavailable', [
                'scopes' => implode(', ', $unavailable),
                'available' => implode(', ', $availability->filterValues($user, $availability->names())),
            ]),
        ], 422);
    }

    /**
     * Find a token by ID, respecting admin permissions.
     *
     * If the current user has the given admin permission (or is super),
     * searches all tokens. Otherwise, only searches the user's own tokens.
     */
    private function findTokenWithPermission(string $tokenId, string $adminPermission): ?McpTokenData
    {
        $user = User::current();
        $isAdmin = $user && ($user->isSuper() || $user->hasPermission($adminPermission));

        if ($isAdmin) {
            return $this->tokenService->listAllTokens()->firstWhere('id', $tokenId);
        }

        $userId = $this->resolveUserId();

        return $this->tokenService->listTokensForUser($userId)->firstWhere('id', $tokenId);
    }
}
