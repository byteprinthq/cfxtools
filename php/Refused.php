<?php

declare(strict_types=1);

namespace ToolsforFiveM;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** "No", as a key of the words and its values. The page says it in the reader's language. */
final class Refused extends RuntimeException
{
    /** @param array<string, string|int> $with */
    public function __construct(public readonly string $key, public readonly int $status = 422, public readonly array $with = [])
    {
        parent::__construct($key);
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['error' => $this->key, 'values' => (object) $this->with], $this->status);
    }

    /** A "no" is an answer, not a failure of the extension: the panel is not to note it down as one. */
    public function report(): bool
    {
        return true;
    }
}
