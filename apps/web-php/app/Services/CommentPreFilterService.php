<?php

namespace App\Services;

use App\Models\Stream;
use Carbon\CarbonInterface;

class CommentPreFilterService
{
    public const REPEAT_WINDOW_SECONDS = 30;

    /**
     * Match full URLs (http/https/www), bare domains with common/risky TLDs
     * (e.g. bet88.net, bet88.ph/, t.me/abc, bit.ly/xyz), and bare IPv4 links.
     */
    public const LINK_PATTERN = '/(?:'
        .'https?:\/\/[^\s]+|'
        .'www\.[^\s]+|'
        .'(?<![\p{L}\p{N}@._-])(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+'
        .'(?:com\.vn|net\.vn|org\.vn|edu\.vn|gov\.vn|co\.uk|com\.ph|'
        .'com|net|org|info|biz|edu|gov|vn|ph|cc|tv|io|me|ly|co|gg|ai|app|dev|'
        .'site|online|store|shop|club|vip|bet|xyz|top|click|icu|work|loan|buzz|'
        .'casino|live|pro|win|fun|us|uk|ru|cn|jp|kr|sg|th|id|tw|hk|my|la|kh|'
        .'tk|ml|ga|cf|gq|zip|mov|link|page|to|gd|gy|at|gl|is|be|ws|su|pw|one|'
        .'asia|tech|game|games|news|blog|media|cloud|world|today|plus|zone|'
        .'team|gold|cash|money|play|slots|poker|space|website|press|host|fans|'
        .'ink|art|bar|pub|bio|run|lol|wtf|lat|bond|cfd|sbs|cyou|monster|rest|'
        .'quest|fit|pics|mom|cam|sex|xxx|adult|porn)'
        .'(?::\d{1,5})?(?:[\/?#][^\s]*)?(?![\p{L}\p{N}-])|'
        .'(?<![\p{L}\p{N}.])(?:\d{1,3}\.){3}\d{1,3}(?::\d{1,5})?(?:\/[^\s]*)?(?![\d.])'
        .')/iu';

    public static function countLinks(string $body): int
    {
        $normalized = self::normalizeObfuscatedLinkText($body);

        return preg_match_all(self::LINK_PATTERN, $normalized) ?: 0;
    }

    public static function containsLink(string $body): bool
    {
        return self::countLinks($body) >= 1;
    }

    public static function normalizeObfuscatedLinkText(string $body): string
    {
        $normalized = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $body) ?? $body;
        $normalized = preg_replace('/\s*(?:\(\s*(?:\.|dot|chấm)\s*\)|\[\s*(?:\.|dot|chấm)\s*\]|\{\s*(?:\.|dot|chấm)\s*\})\s*/iu', '.', $normalized) ?? $normalized;

        return $normalized;
    }

    /**
     * Critical self-harm / suicide encouragement patterns including the
     * Vietnamese coded slang "44" ("tứ tử" -> "tự tử") ONLY in hostile or
     * encouragement context (standalone "44", "44k", "44 tuổi", "1944" are allowed).
     *
     * @var list<string>
     */
    public const SELF_HARM_PATTERNS = [
        '/(?<!\d)(?:đi|di|nên|nen|tự|tu|hãy|hay|kêu|keu|bảo|bao|thôi|thoi|mày|may|bạn|ban|cứ|cu|muốn|muon|định|dinh|chết|chet)\s+(?:mà\s+)?4[\W_]*4(?!\d)/iu',
        '/(?<!\d)4[\W_]*4\s+(?:đi|di|luôn|luon|cho\s+rồi|cho\s+roi|ngay|đê|de|đi\s+bạn|đi\s+mày)(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])t[\W_]*ự[\W_]*t[\W_]*ử(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])t[\W_]*ử[\W_]*t[\W_]*ự(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])t[\W_]*ự[\W_]*s[\W_]*á[\W_]*t(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])(?:đi|di)\s+ch[\W_]*ế[\W_]*t(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])ch[\W_]*ế[\W_]*t\s+(?:đi|di)(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])nh[\W_]*ả[\W_]*y\s+c[\W_]*ầ[\W_]*u(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])tr[\W_]*e[\W_]*o\s+c[\W_]*ổ(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])u[\W_]*ố[\W_]*ng\s+thu[\W_]*ố[\W_]*c\s+s[\W_]*â[\W_]*u(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])đ[\W_]*ă[\W_]*ng\s+x[\W_]*u[\W_]*ấ[\W_]*t\s+kh[\W_]*ỏ[\W_]*i\s+(?:tr[\W_]*á[\W_]*i\s+đ[\W_]*ấ[\W_]*t|cu[\W_]*ộ[\W_]*c\s+đ[\W_]*ờ[\W_]*i|th[\W_]*ế\s+gi[\W_]*ớ[\W_]*i)(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])t[\W_]*ứ\s+t[\W_]*ử(?![\p{L}\p{N}])/iu',
    ];

    public static function containsSelfHarmOrThreatCode(string $body): bool
    {
        $cleaned = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $body) ?? $body;
        foreach (self::SELF_HARM_PATTERNS as $pattern) {
            if (preg_match($pattern, $cleaned) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Common Vietnamese spoonerisms ("nói lái" / đảo vần) that disguise obscene
     * insults (e.g. "ngôn lù" -> "ngu lồn", "lái cồn" -> "cái lồn",
     * "bầu đuồi" -> "đầu buồi"). Diacritics are preserved where folding would
     * collide with benign words ("lại còn", "lãi vốn", "củ bự").
     *
     * @var list<string>
     */
    public const SPOONERISM_PATTERNS = [
        '/(?<![\p{L}\p{N}])ng[\W_]*ôn[\W_]+l[\W_]*ù(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])ng[\W_]*on[\W_]+l[\W_]*u(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])b[\W_]*ầu[\W_]+đ[\W_]*uồi(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])l[\W_]*ái[\W_]+c[\W_]*ồn(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])l[\W_]*ãi[\W_]+v[\W_]*ồn(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])m[\W_]*ịt[\W_]+đ[\W_]*ẹ(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])đ[\W_]*ẹ[\W_]+m[\W_]*ĩ(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])l[\W_]*ú[\W_]+b[\W_]*ồn(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])đ[\W_]*ù[\W_]+ng[\W_]*o(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])c[\W_]*ăn[\W_]+c[\W_]*ọc(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])c[\W_]*ắc[\W_]+c[\W_]*ủ(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])c[\W_]*ãi[\W_]+v[\W_]*ặc(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])ó[\W_]*c[\W_]+ch[\W_]*õ(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])đ[\W_]*ò[\W_]+ch[\W_]*ố(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])m[\W_]*ồn[\W_]+l[\W_]*ặt(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])c[\W_]*ồm[\W_]+m[\W_]*âm(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])(?:đkm|dkm|clmm|dcm|dclm|dmm|cmm|vkl)(?![\p{L}\p{N}])/iu',
    ];

    public static function containsSpoonerismInsult(string $body): bool
    {
        $cleaned = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $body) ?? $body;
        foreach (self::SPOONERISM_PATTERNS as $pattern) {
            if (preg_match($pattern, $cleaned) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Conservative local keyword/phrase signals that warrant holding a comment
     * in pending_review until async AI moderation evaluates it.
     * Never used to auto-hide or auto-ban directly.
     *
     * @var list<string>
     */
    private const SUSPICIOUS_PATTERNS = [
        // Obvious spam phrases
        '/\b(?:free\s+money|crypto\s+giveaway|make\s+money\s+fast|buy\s+followers|100%\s*guaranteed|send\s+money|click\s+here)\b/iu',
        // Adult content keywords
        '/\b(?:porn|porno|pornhub|sex|18\+)\b/iu',
        '/(?<![\p{L}\p{N}])(?:ảnh|video|clip)\s+(?:nóng|khiêu\s*dâm|nhạy\s*cảm)(?![\p{L}\p{N}])/iu',
        // Explicit Vietnamese profanity & severe insults (Unicode word boundaries)
        '/(?<![\p{L}\p{N}])đ[\W_]*ị[\W_]*t(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])đ[\W_]*ụ(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])đ[\W_]*é[\W_]*o(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])đ[\W_]*m{1,2}(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])d[\W_]*m{1,2}(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])v[\W_]*c[\W_]*l(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])c[\W_]*ặ[\W_]*c(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])l[\W_]*ồ[\W_]*n(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])bu[\W_]*ồ[\W_]*i(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])ó[\W_]*c[\W_]+ch[\W_]*ó(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])(?:con|đồ|thằng|đứa)\s+chó(?![\p{L}\p{N}])/iu',
        '/(?<![\p{L}\p{N}])(?:mất\s*dạy|vô\s*dụng|khốn\s*nạn|phế\s*vật|đầu\s*trâu|óc\s*lợn|thằng\s*ngu|đứa\s*ngu|con\s*ngu|ngu\s*lỏm|ngu|dốt)(?![\p{L}\p{N}])/iu',
    ];

    public static function normalizeBody(string $body): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($body)) ?? trim($body);

        return mb_strtolower($collapsed, 'UTF-8');
    }

    /**
     * Count exact normalized repeats by the same author in the same stream
     * within the short rolling time window (never substring matching).
     */
    public function countRecentExactRepeats(
        Stream $stream,
        ?int $authorId,
        string $body,
        ?int $beforeCommentId = null,
        ?CarbonInterface $referenceTime = null,
    ): int {
        if ($authorId === null) {
            return 0;
        }

        $targetNormalized = self::normalizeBody($body);
        if ($targetNormalized === '') {
            return 0;
        }

        $anchor = $referenceTime ?? now();
        $windowStart = $anchor->copy()->subSeconds(self::REPEAT_WINDOW_SECONDS);

        $recentBodies = $stream->comments()
            ->where('user_id', $authorId)
            ->when($beforeCommentId !== null, fn ($query) => $query->where('id', '<', $beforeCommentId))
            ->where('created_at', '>=', $windowStart)
            ->orderByDesc('id')
            ->limit(50)
            ->pluck('body');

        $count = 0;
        foreach ($recentBodies as $recentBody) {
            if (self::normalizeBody((string) $recentBody) === $targetNormalized) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Quickly inspect a comment before initial persistence (<5ms, no network calls).
     *
     * @return array{flagged: bool, reasons: list<string>, repeat_count: int}
     */
    public function inspect(Stream $stream, ?int $authorId, string $body): array
    {
        $reasons = [];
        $repeatCount = $this->countRecentExactRepeats($stream, $authorId, $body);

        if ($repeatCount >= 1) {
            $reasons[] = 'repeat_comment';
        }

        $linkCount = self::countLinks($body);
        if ($linkCount >= 1) {
            $reasons[] = $linkCount >= 2 ? 'multiple_links' : 'link_detected';
        }

        if (self::containsSelfHarmOrThreatCode($body)) {
            $reasons[] = 'self_harm_code';
        }

        if (self::containsSpoonerismInsult($body)) {
            $reasons[] = 'spoonerism_insult';
        }

        foreach (self::SUSPICIOUS_PATTERNS as $pattern) {
            if (preg_match($pattern, $body) === 1) {
                $reasons[] = 'suspicious_keyword';
                break;
            }
        }

        if (preg_match('/(.)\1{9,}/u', $body) === 1 || preg_match('/\S{60,}/u', $body) === 1) {
            $reasons[] = 'repeated_chars';
        }

        if (mb_strlen($body) > 800) {
            $reasons[] = 'long_comment';
        }

        return [
            'flagged' => $reasons !== [],
            'reasons' => $reasons,
            'repeat_count' => $repeatCount,
        ];
    }
}
