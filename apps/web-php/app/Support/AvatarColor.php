<?php

namespace App\Support;

final class AvatarColor
{
    /**
     * Compute a deterministic HSL avatar background color matching chat-optimistic.js.
     */
    public static function for(?int $userId, ?string $name = null): string
    {
        if ($userId !== null && $userId > 0) {
            $hue = (($userId * 137) + 41) % 360;

            return "hsl({$hue} 42% 38%)";
        }

        $seed = trim((string) $name);
        $hash = 0;
        $length = mb_strlen($seed, 'UTF-8');
        for ($index = 0; $index < $length; $index++) {
            $char = mb_substr($seed, $index, 1, 'UTF-8');
            $code = mb_ord($char, 'UTF-8');
            $hash = (($hash * 31) + $code) & 0x7FFFFFFF;
        }

        $hue = $hash % 360;

        return "hsl({$hue} 42% 38%)";
    }
}
