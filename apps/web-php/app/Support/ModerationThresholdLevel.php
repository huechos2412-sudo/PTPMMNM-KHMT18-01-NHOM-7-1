<?php

namespace App\Support;

use InvalidArgumentException;

final class ModerationThresholdLevel
{
    private const LEVELS = [
        'low' => [
            'threshold' => 0.80,
            'short_label' => 'Nhẹ',
            'label' => 'Mức 1 — Thấp / Nhẹ',
            'description' => 'Chỉ đưa nội dung rất rõ ràng vào chờ duyệt; ưu tiên hội thoại tự nhiên.',
        ],
        'medium' => [
            'threshold' => 0.60,
            'short_label' => 'Trung bình',
            'label' => 'Mức 2 — Trung bình',
            'description' => 'Cân bằng giữa phát hiện spam/xúc phạm và giữ hội thoại tự nhiên.',
        ],
        'high' => [
            'threshold' => 0.40,
            'short_label' => 'Cao',
            'label' => 'Mức 3 — Cao / Mạnh',
            'description' => 'Kiểm duyệt chặt hơn; nhiều nội dung nghi ngờ sẽ chờ duyệt.',
        ],
        'strict' => [
            'threshold' => 0.25,
            'short_label' => 'Rất cao',
            'label' => 'Mức 4 — Rất cao / Nghiêm ngặt',
            'description' => 'Lọc tối đa; có thể đưa thêm nội dung mỉa mai hoặc nhạy cảm vào chờ duyệt.',
        ],
    ];

    public static function all(): array
    {
        return self::LEVELS;
    }

    public static function thresholdFor(string $level): float
    {
        if (! isset(self::LEVELS[$level])) {
            throw new InvalidArgumentException('Unsupported moderation threshold level.');
        }

        return self::LEVELS[$level]['threshold'];
    }

    public static function fromThreshold(float $threshold): string
    {
        $closestLevel = 'medium';
        $closestDistance = abs($threshold - self::LEVELS['medium']['threshold']);

        foreach (self::LEVELS as $level => $definition) {
            $distance = abs($threshold - $definition['threshold']);
            if ($distance < $closestDistance) {
                $closestLevel = $level;
                $closestDistance = $distance;
            }
        }

        return $closestLevel;
    }

    public static function maximumThreshold(): float
    {
        return max(array_column(self::LEVELS, 'threshold'));
    }
}
