<?php

namespace Fleetbase\QuickBooks\Support;

/**
 * Intuit's webhook deliveries: their signature, and the companies whose payments they say changed.
 *
 * The `intuit-signature` header is base64(HMAC-SHA256(raw body, the app's verifier token)).
 * Intuit sends a list of CloudEvents (`{type: "qbo.payment.created.v1", intuitaccountid}`); the
 * older `{eventNotifications: [{realmId, dataChangeEvent: {entities}}]}` body is read too.
 */
final class IntuitWebhook
{
    public const SIGNATURE_HEADER = 'intuit-signature';

    public static function verifies(string $body, ?string $signature, ?string $token): bool
    {
        if ($signature === null || $signature === '' || $token === null || trim($token) === '') {
            return false;
        }

        return hash_equals(base64_encode(hash_hmac('sha256', $body, $token, true)), $signature);
    }

    /**
     * The companies (realm ids) with a payment change, each once, in the order they came.
     *
     * @return array<int, string>
     */
    public static function paymentRealms(string $body): array
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return [];
        }

        $realms = [];
        if (array_key_exists('eventNotifications', $decoded)) {
            foreach (is_array($decoded['eventNotifications']) ? $decoded['eventNotifications'] : [] as $notification) {
                $entities = is_array($notification) ? ($notification['dataChangeEvent']['entities'] ?? null) : null;
                foreach (is_array($entities) ? $entities : [] as $entity) {
                    if (is_array($entity) && strcasecmp((string) ($entity['name'] ?? ''), 'Payment') === 0) {
                        $realms[] = $notification['realmId'] ?? null;
                    }
                }
            }
        } elseif (array_is_list($decoded)) {
            foreach ($decoded as $event) {
                // namespace.entity.event.version
                $parts = is_array($event) && is_string($event['type'] ?? null) ? explode('.', strtolower($event['type'])) : [];
                if (count($parts) >= 3 && $parts[0] === 'qbo' && $parts[1] === 'payment') {
                    $realms[] = $event['intuitaccountid'] ?? null;
                }
            }
        }

        $realms = array_map(fn ($realm) => is_scalar($realm) ? trim((string) $realm) : '', $realms);

        return array_values(array_unique(array_filter($realms, fn (string $realm) => $realm !== '')));
    }
}
