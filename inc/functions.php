<?php
/**
 * Public integration functions.
 *
 * @package Chubes4\WpAiGateway
 */

declare(strict_types=1);

use Chubes4\WpAiGateway\AiClientBridge;
use Chubes4\WpAiGateway\ProviderRouter;
use Chubes4\WpAiGateway\RestController;
use Chubes4\WpAiGateway\TokenAuthenticator;
use const Chubes4\WpAiGateway\MODEL_SITE_DEFAULT;

if (!function_exists('wp_ai_gateway_issue_runtime_credential')) {
    /**
     * Issues a short-lived, user-bound credential with a model allowlist.
     *
     * @param list<string> $models Allowed model aliases. Defaults to site-default only.
     * @return array{token:string,client:array<string,mixed>}
     */
    function wp_ai_gateway_issue_runtime_credential(int $user_id, int $expires_in = 300, string $label = 'Agent runtime', array $models = [MODEL_SITE_DEFAULT]): array
    {
        if ($user_id < 1 || $expires_in < 1 || $expires_in > 3600) {
            throw new InvalidArgumentException('Runtime credentials require a user and a lifetime between 1 and 3600 seconds.');
        }

        if ([] === $models || $models !== array_values($models)) {
            throw new InvalidArgumentException('Runtime credential models must be a non-empty list of strings.');
        }

        $allowed_models = [];
        $registered_providers = null;
        foreach ($models as $model) {
            if (!is_string($model)) {
                throw new InvalidArgumentException('Runtime credential models must be a non-empty list of strings.');
            }
            $model = trim($model);
            if (MODEL_SITE_DEFAULT === $model) {
                $allowed_models[] = MODEL_SITE_DEFAULT;
                continue;
            }
            if ('*' === $model) {
                throw new InvalidArgumentException('Runtime credentials do not allow wildcard models.');
            }

            $alias = ProviderRouter::policy_model_id($model);
            $parts = explode(':', $alias, 2);
            if (2 !== count($parts) || '' === $parts[0] || '' === $parts[1]) {
                throw new InvalidArgumentException('Runtime credential models must be site-default or provider:model-id aliases.');
            }

            if (null === $registered_providers) {
                $registry = AiClientBridge::registry();
                if (!$registry || !method_exists($registry, 'getRegisteredProviderIds')) {
                    throw new InvalidArgumentException('The WordPress AI Client provider registry is not available.');
                }
                $registered_providers = $registry->getRegisteredProviderIds();
            }
            if (!in_array($parts[0], $registered_providers, true)) {
                throw new InvalidArgumentException(sprintf('Runtime credential provider "%s" is not registered with the WordPress AI Client.', $parts[0]));
            }
            $allowed_models[] = $alias;
        }

        return TokenAuthenticator::generate_client_token($label, $expires_in, $allowed_models, $user_id);
    }
}

if (!function_exists('wp_ai_gateway_revoke_runtime_credential')) {
    /** Revokes a runtime credential by its non-secret client ID. */
    function wp_ai_gateway_revoke_runtime_credential(string $client_id): bool
    {
        return TokenAuthenticator::revoke_client($client_id);
    }
}

if (!function_exists('wp_ai_gateway_dispatch_openai_request')) {
    /**
     * Dispatches an OpenAI-compatible request inside the current WordPress process.
     *
     * This lets trusted site-owned control planes mediate requests without exposing
     * a proxy-private WordPress site to the workload network.
     *
     * @param array<string,mixed>|null $payload JSON request payload.
     * @return WP_REST_Response|WP_Error
     */
    function wp_ai_gateway_dispatch_openai_request(string $method, string $path, ?array $payload, string $token)
    {
        $method = strtoupper($method);
        $path = '/' . ltrim($path, '/');
        $handlers = [
            'GET /models' => [RestController::class, 'handle_models'],
            'POST /responses' => [RestController::class, 'handle_responses'],
            'POST /embeddings' => [RestController::class, 'handle_embeddings'],
        ];
        $handler = $handlers[$method . ' ' . $path] ?? null;
        if (null === $handler) {
            return new WP_Error('wp_ai_gateway_route_unsupported', 'Unsupported gateway route.');
        }

        $request = new WP_REST_Request($method, '/wp-ai-gateway/v1' . $path);
        $request->set_header('Authorization', 'Bearer ' . $token);
        if (null !== $payload) {
            $body = wp_json_encode($payload);
            if (!is_string($body)) {
                return Chubes4\WpAiGateway\OpenAiResponse::error('invalid_request_error', 'Request body could not be encoded.', 400);
            }
            $request->set_header('Content-Type', 'application/json');
            $request->set_body($body);
        }

        return call_user_func($handler, $request);
    }
}
