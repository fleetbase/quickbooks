<?php

namespace Fleetbase\QuickBooks\Client;

/**
 * A successful answer from QuickBooks: the decoded body, and what the sync log wants to keep.
 */
final class QuickBooksResponse
{
    /**
     * @param array<string, mixed>           $data          the decoded JSON body (empty when QuickBooks sent none)
     * @param array<string, string[]|string> $headers
     * @param string|null                    $transactionId Intuit's id for the request (`intuit_tid`), which its support asks for
     */
    public function __construct(
        public int $status,
        public array $data = [],
        public array $headers = [],
        public ?string $transactionId = null,
    ) {
    }

    /**
     * The record QuickBooks returned under its type's name (`Invoice`, `Customer`, ...).
     *
     * @return array<string, mixed>|null
     */
    public function entity(string $name): ?array
    {
        $record = $this->data[$name] ?? null;

        return is_array($record) ? $record : null;
    }

    /**
     * The records a query returned for a type.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(string $name): array
    {
        $records = $this->data['QueryResponse'][$name] ?? [];

        return is_array($records) ? array_values(array_filter($records, 'is_array')) : [];
    }
}
