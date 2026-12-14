<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\Integrations\UnrecoverableProvisioningException;
use App\Models\User;
use App\Services\Provisioning\LearnerKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ProfileCheckMiddleware
{
    public function handle(Request $request, Closure $next, ?string $purpose = null): Response
    {
        $user = auth('user')->user();
        if ($user && (($purpose === 'sso' && ! $this->hasLearnerKey($user)) || ! $user->profileCompleted())) {
            return response()->json([
                'message'    => __('shop.profile_incomplete_message'),
                'error_code' => 'PROFILE_INCOMPLETE',
            ], 403);
        }

        return $next($request);
    }

    private function hasLearnerKey(User $user): bool
    {
        try {
            LearnerKey::for($user);
        } catch (UnrecoverableProvisioningException) {
            return false;
        }

        return true;
    }
}
