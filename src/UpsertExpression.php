<?php

declare(strict_types=1);

namespace Switon\Db;

/**
 * Internal value object for explicit raw UPSERT assignment expressions.
 *
 * @internal
 */
class UpsertExpression
{
    /** @param array<string, mixed> $bind Parameters used by the update expression only. */
    public function __construct(public string $sql, public array $bind = [])
    {
    }
}
