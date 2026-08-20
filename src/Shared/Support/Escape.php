<?php

declare(strict_types=1);

namespace App\Shared\Support;

final class Escape
{
    public static function html(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

