<?php

namespace App\Services\Atlas\Usage;

/** In-memory buffer for tests and environments without Redis. */
class ArrayUsageBuffer implements UsageBuffer
{
    /** @var array<string,array<string,int>> */
    private array $data = [];

    public function increment(string $hourKey, string $field, int $by = 1): void
    {
        $this->data[$hourKey][$field] = ($this->data[$hourKey][$field] ?? 0) + $by;
    }

    public function incrementMany(string $hourKey, array $fields): void
    {
        foreach ($fields as $field => $by) {
            $this->data[$hourKey][$field] = ($this->data[$hourKey][$field] ?? 0) + $by;
        }
    }

    public function drain(string $hourKey): array
    {
        $fields = $this->data[$hourKey] ?? [];
        unset($this->data[$hourKey]);

        return $fields;
    }

    public function hourKeys(): array
    {
        return array_keys($this->data);
    }

    /** Read without removing (tests). @return array<string,int> */
    public function peek(string $hourKey): array
    {
        return $this->data[$hourKey] ?? [];
    }
}
