<?php

namespace App\Traits;

use Illuminate\Http\JsonResponse;

trait ApiResponseTrait
{
    /** @param array<string, mixed>|null $meta */
    protected function success(mixed $data = null, string $message = 'Success.', int $status = 200, ?array $meta = null): JsonResponse
    {
        $response = [
            'success' => true,
            'message' => $message,
            'data' => $data,
        ];

        if ($meta !== null) {
            $response['meta'] = $meta;
        }

        return response()->json($response, $status);
    }

    protected function created(mixed $data = null, string $message = 'Created successfully.'): JsonResponse
    {
        return $this->success($data, $message, 201);
    }

    /**
     * Wrap an already-composed payload in the standard envelope without
     * reshaping it.
     *
     * Some services return payloads whose top-level keys are part of the
     * client contract (`count`, `summary`, `unresolved_count`, `url`, …).
     * Folding those into `data`/`meta` would be a breaking API change, so the
     * envelope is applied *around* them instead: `success` and `message` are
     * guaranteed, every payload key is preserved verbatim, and a payload that
     * already carries `success`/`message` wins over the defaults.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function respondWithPayload(array $payload, int $status = 200): JsonResponse
    {
        return response()->json(array_merge([
            'success' => true,
            'message' => 'Success.',
        ], $payload), $status);
    }

    protected function error(string $message = 'Error occurred.', int $status = 400, mixed $errors = null, ?string $code = null): JsonResponse
    {
        $response = [
            'success' => false,
            'message' => $message,
        ];

        if ($errors !== null) {
            $response['errors'] = $errors;
        }

        if ($code !== null) {
            $response['code'] = $code;
        }

        return response()->json($response, $status);
    }

    protected function notFound(string $message = 'Resource not found.', ?string $code = null): JsonResponse
    {
        return $this->error($message, 404, null, $code ?? 'NOT_FOUND');
    }

    protected function forbidden(string $message = 'Forbidden.', ?string $code = null): JsonResponse
    {
        return $this->error($message, 403, null, $code ?? 'FORBIDDEN');
    }

    protected function unauthorized(string $message = 'Unauthenticated.', ?string $code = null): JsonResponse
    {
        return $this->error($message, 401, null, $code ?? 'UNAUTHORIZED');
    }

    protected function validationError(string $message, mixed $errors = null): JsonResponse
    {
        return $this->error($message, 422, $errors, 'VALIDATION_ERROR');
    }

    /** @param array<string, mixed> $meta */
    protected function paginated(mixed $data, array $meta, string $message = 'Success.'): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => $meta,
        ]);
    }

    /** @param array<string, mixed>|null $meta */
    protected function respondWithResource(mixed $resource, string $message = 'Success.', int $status = 200, ?array $meta = null): JsonResponse
    {
        $response = [
            'success' => true,
            'message' => $message,
            'data' => $resource,
        ];

        if ($meta !== null) {
            $response['meta'] = $meta;
        }

        return response()->json($response, $status);
    }

    /** @param array<string, mixed> $meta */
    protected function respondWithCollection(mixed $collection, array $meta, string $message = 'Success.'): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $collection,
            'meta' => $meta,
        ]);
    }
}
