<?php

namespace Fleetbase\QuickBooks\Client;

/**
 * QuickBooks answered a call with an error status. It carries everything needed to say what kind
 * of failure it was (see `Support\QuickBooksErrorClassifier`) and to show it in the sync log.
 */
class QuickBooksRequestException extends \RuntimeException
{
    /**
     * @param array<string, string[]|string> $headers
     * @param string|null                    $transactionId Intuit's id for the request (`intuit_tid`), which its support asks for
     */
    public function __construct(
        public string $method,
        public string $url,
        public int $status,
        public string $body = '',
        public array $headers = [],
        public ?string $transactionId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct("QuickBooks answered {$method} {$url} with HTTP {$status}.", $status, $previous);
    }

    /**
     * One response header, whatever its case. Null when QuickBooks did not send it.
     */
    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                $value = is_array($value) ? ($value[0] ?? null) : $value;

                return $value === null ? null : (string) $value;
            }
        }

        return null;
    }

    /**
     * The body as JSON. Some errors (a gateway's 503) come as plain text or XML, which gives an
     * empty array here.
     *
     * @return array<int|string, mixed>
     */
    public function json(): array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The errors of the `Fault` the Accounting API answers with, each as code, message, detail
     * and the field it is about. The API writes the keys capitalised in most answers and in
     * lower case in a few (authentication), so both are read.
     *
     * @return array<int, array{code: string, message: string, detail: string, element: string}>
     */
    public function faults(): array
    {
        $body   = $this->json();
        $fault  = $body['Fault'] ?? $body['fault'] ?? null;
        $errors = is_array($fault) ? ($fault['Error'] ?? $fault['error'] ?? []) : [];
        $faults = [];

        foreach ((array) $errors as $error) {
            if (!is_array($error)) {
                continue;
            }

            $faults[] = [
                'code'    => (string) ($error['code'] ?? ''),
                'message' => trim((string) ($error['Message'] ?? $error['message'] ?? '')),
                'detail'  => trim((string) ($error['Detail'] ?? $error['detail'] ?? '')),
                'element' => (string) ($error['element'] ?? ''),
            ];
        }

        return $faults;
    }

    /**
     * Whether the fault carries one of these codes.
     */
    public function hasFaultCode(string ...$codes): bool
    {
        foreach ($this->faults() as $fault) {
            if (in_array($fault['code'], $codes, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fault's type (`ValidationFault`, `AuthenticationFault`, ...), or null.
     */
    public function faultType(): ?string
    {
        $body  = $this->json();
        $fault = $body['Fault'] ?? $body['fault'] ?? null;
        $type  = is_array($fault) ? ($fault['type'] ?? null) : null;

        return is_string($type) ? $type : null;
    }

    /**
     * The `error` of an answer from Intuit's token endpoint (`invalid_grant`, `invalid_client`).
     */
    public function oauthError(): ?string
    {
        $error = $this->json()['error'] ?? null;

        return is_string($error) ? $error : null;
    }
}
