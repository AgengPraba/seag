<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExternalAccessRequest;
use App\Models\GatewayServiceClient;
use App\Models\SimrsUserMapping;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\IpUtils;

class AccessVerificationController extends Controller
{
    /**
     * Verify employee external access eligibility for CI3.
     */
    public function verify(Request $request): JsonResponse
    {
        // 0. Optional IP allowlist check for Internal API
        $allowedIps = config('gateway.internal_api.allowed_ips', []);
        if ($allowedIps !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowedIps)) {
            AuditLogService::log(
                eventType: 'internal_api.ip_blocked',
                actorType: 'service',
                actorId: (string) ($request->header('X-Gateway-Service-ID') ?? 'unknown'),
                eventStatus: 'denied',
                description: 'Akses ke Internal API ditolak: IP sumber tidak termasuk dalam daftar yang diizinkan.',
                metadata: ['ip' => $request->ip()]
            );

            return response()->json([
                'allowed' => false,
                'status' => 'forbidden',
                'message' => 'Source IP is not allowed.',
            ], 403);
        }

        // 1. Authenticate Service Client (CI3)
        $serviceId = $request->header('X-Gateway-Service-ID');
        $serviceSecret = (string) $request->header('X-Gateway-Service-Secret', '');
        $configuredInternalSecret = (string) config('gateway.internal_api.service_secret', '');

        $isAuthorized = false;

        if ($configuredInternalSecret !== '' && $serviceSecret !== '' && hash_equals($configuredInternalSecret, $serviceSecret)) {
            $isAuthorized = true;
        } elseif ($serviceId && $serviceSecret !== '') {
            $client = GatewayServiceClient::where('client_id', $serviceId)
                ->where('status', 'active')
                ->first();

            if ($client && Hash::check($serviceSecret, $client->client_secret)) {
                $clientAllowedIps = is_array($client->allowed_ips) ? $client->allowed_ips : [];
                if ($clientAllowedIps === [] || IpUtils::checkIp((string) $request->ip(), $clientAllowedIps)) {
                    $isAuthorized = true;
                }
            }
        }

        if (! $isAuthorized) {
            AuditLogService::log(
                eventType: 'internal_api.unauthorized',
                actorType: 'service',
                actorId: $serviceId ?? 'unknown',
                eventStatus: 'denied',
                description: 'Akses ke Internal API ditolak: kredensial service tidak valid.',
                metadata: ['ip' => $request->ip()]
            );

            return response()->json([
                'allowed' => false,
                'status' => 'unauthorized',
                'message' => 'Service client authentication failed.',
            ], 401);
        }

        // 2. Validate Request Payload
        $validated = $request->validate([
            'issuer' => 'required|url',
            'subject' => 'required|string|max:255',
        ]);

        $issuer = rtrim($validated['issuer'], '/');
        $subject = $validated['subject'];

        // 3. Find Stable Identity Mapping
        $mapping = SimrsUserMapping::with('accessRequest')
            ->where(function ($q) use ($issuer) {
                $q->where('issuer', $issuer)
                  ->orWhere('issuer', $issuer . '/');
            })
            ->where('subject', $subject)
            ->first();

        if (! $mapping || ! $mapping->isActive()) {
            AuditLogService::log(
                eventType: 'access.eligibility_denied',
                actorType: 'service',
                actorId: $serviceId ?? 'ci3',
                targetUserId: $subject,
                eventStatus: 'denied',
                description: "Verifikasi akses eksternal ditolak: mapping untuk sub={$subject} tidak ditemukan atau non-aktif.",
                metadata: ['issuer' => $issuer, 'subject' => $subject]
            );

            return response()->json([
                'allowed' => false,
                'status' => 'not_mapped',
                'message' => 'User identity is not mapped to any SIMRS account.',
            ], 200);
        }

        // 4. Verify Approval & Expiration
        $accessRequest = $mapping->accessRequest;

        if (! $accessRequest) {
            // Check by employee_id if not directly linked
            $accessRequest = ExternalAccessRequest::where('employee_id', $mapping->simrs_user_id)
                ->latest('created_at')
                ->first();
        }

        if (! $accessRequest || ! $accessRequest->isApproved()) {
            $status = $accessRequest ? $accessRequest->status : 'no_request';

            if ($accessRequest && $accessRequest->expires_at && $accessRequest->expires_at->isPast()) {
                $status = 'expired';
            }

            AuditLogService::log(
                eventType: 'access.eligibility_denied',
                actorType: 'service',
                actorId: $serviceId ?? 'ci3',
                targetUserId: $mapping->simrs_user_id,
                eventStatus: 'denied',
                description: "Verifikasi akses eksternal ditolak untuk SIMRS User ID {$mapping->simrs_user_id}. Status: {$status}",
                metadata: ['subject' => $subject, 'status' => $status]
            );

            return response()->json([
                'allowed' => false,
                'status' => $status,
                'message' => 'External access is not approved, has expired, or was revoked.',
            ], 200);
        }

        // 5. Eligible!
        AuditLogService::log(
            eventType: 'access.eligibility_granted',
            actorType: 'service',
            actorId: $serviceId ?? 'ci3',
            targetUserId: $mapping->simrs_user_id,
            eventStatus: 'success',
            description: "Verifikasi akses eksternal berhasil untuk SIMRS User ID {$mapping->simrs_user_id}.",
            metadata: ['subject' => $subject, 'simrs_user_id' => $mapping->simrs_user_id]
        );

        return response()->json([
            'allowed' => true,
            'status' => 'approved',
            'simrs_user_id' => $mapping->simrs_user_id,
            'expires_at' => $accessRequest->expires_at ? $accessRequest->expires_at->toIso8601String() : null,
        ], 200);
    }
}

