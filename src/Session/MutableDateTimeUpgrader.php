<?php

namespace App\Session;

/**
 * Rewrites serialized \DateTime objects as \DateTimeImmutable ones, whose serialized form is otherwise identical.
 *
 * Works on session data in PHP's "php" session serialization format (key|serialized value, repeated). Symfony stores
 * the security token serialized separately, as a string under a "_security_<firewall>" key directly in its attribute
 * bag ("_sf2_attributes"): that string is rewritten too, with its length prefix corrected. Any other string is left
 * exactly as it is, whatever it contains, as it may be text a user typed.
 *
 * Anything this doesn't reach, such as a C: (\Serializable) payload, is caught by upgradeAndCheck() checking that the
 * result unserializes.
 */
final class MutableDateTimeUpgrader
{
    public const string MARKER = 'O:8:"DateTime":';

    // Messages from unserialize() that name only types, classes, properties and offsets, never session values
    private const array SAFE_MESSAGES = [
        '/^Cannot assign [\w\\\\?|]+ to property [\w\\\\]+::\$\w+ of type [\w\\\\?|]+$/',
        '/^unserialize\(\): Error at offset \d+ of \d+ bytes$/',
    ];

    /** @var list<string> */
    private array $securityTokens = [];

    private function __construct(private readonly string $s, private readonly int $referenceOffset = 0)
    {
    }

    /**
     * Upgrades session data written by the old code, and checks the result unserializes as PHP and Symfony will
     *
     * @return string The upgraded session data
     * @throws \UnexpectedValueException Saying why it can't be upgraded: never containing session data, as it's logged.
     *     The parser's messages are built only from the format's own symbols and offsets.
     */
    public static function upgradeAndCheck(string $data): string
    {
        try {
            $upgraded = self::upgrade($data);
        } catch (\UnexpectedValueException $e) {
            throw new \UnexpectedValueException("Not well-formed: {$e->getMessage()}", 0, $e);
        }

        $problem = self::unserializeProblem($upgraded['serializedValues']);
        if ($problem !== null) {
            throw new \UnexpectedValueException("Doesn't unserialize: {$problem}");
        }

        return $upgraded['data'];
    }

    /**
     * @return array{data: string, serializedValues: list<string>}|null The rewritten session data, along with what
     *     PHP and Symfony will unserialize from it: the whole session, as one serialized array, and each security
     *     token. Or null if it isn't well-formed.
     */
    public static function upgradeSession(string $data): ?array
    {
        try {
            return self::upgrade($data);
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    /**
     * @param list<string> $serializedValues
     * @return string|null Why they don't all unserialize (containing no session data), or null if they do
     */
    public static function unserializeProblem(array $serializedValues): ?string
    {
        // unserialize() reports malformed data as a warning or notice, rather than throwing
        set_error_handler(static function (int $level, string $message): bool {
            if (($level & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
                return true;
            }
            throw new \ErrorException($message, 0, $level);
        });

        try {
            foreach ($serializedValues as $value) {
                unserialize($value);
            }
            return null;
        } catch (\Throwable $e) {
            foreach (self::SAFE_MESSAGES as $pattern) {
                if (preg_match($pattern, $e->getMessage())) {
                    return $e::class . ': ' . $e->getMessage();
                }
            }

            // Any other message may quote the session (e.g. an unknown enum case's name): give only the class
            return $e::class;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return array{data: string, serializedValues: list<string>}
     * @throws \UnexpectedValueException If it isn't well-formed
     */
    private static function upgrade(string $data): array
    {
        $upgrader = new self($data);
        [$upgraded] = $upgrader->session();

        // PHP decodes a session's values as one stream, so a reference (r:/R:, counting values from 1) can point
        // into an earlier key's value. Wrapped in an array, they're preceded by the array itself: one more value.
        [, $values] = (new self($upgraded, 1))->session();

        $wholeSession = 'a:' . count($values) . ':{';
        foreach ($values as $i => $value) {
            $wholeSession .= "i:{$i};{$value}";
        }
        $wholeSession .= '}';

        return ['data' => $upgraded, 'serializedValues' => [$wholeSession, ...$upgrader->securityTokens]];
    }

    /**
     * @return array{string, list<string>} The rewritten session data, and its values
     */
    private function session(): array
    {
        $out = '';
        $values = [];
        $pos = 0;

        while ($pos < strlen($this->s)) {
            $bar = strpos($this->s, '|', $pos);
            if ($bar === false) {
                throw new \UnexpectedValueException('Session key without a value');
            }

            $key = substr($this->s, $pos, $bar - $pos);
            $out .= "{$key}|";
            $pos = $bar + 1;
            $out .= $values[] = $this->value($pos, isAttributeBag: $key === '_sf2_attributes');
        }

        return [$out, $values];
    }

    /**
     * Reads one serialized value starting at $pos, leaving $pos just after it, and returns it rewritten
     *
     * @param bool $isAttributeBag Whether the value is Symfony's session attribute bag, whose "_security_<firewall>"
     *     entries hold serialized security tokens
     * @param bool $isSecurityToken Whether the value is a string holding a serialized security token
     */
    private function value(int &$pos, bool $isAttributeBag = false, bool $isSecurityToken = false): string
    {
        $start = $pos;

        switch ($this->s[$pos] ?? '') {
            case 'N':
                $this->expect($pos, 'N;');
                return 'N;';

            case 'r':
            case 'R':
                // Rewriting never adds or removes values, so the positions that references count are unchanged
                $type = $this->s[$pos];
                $this->expect($pos, "{$type}:");
                if (!preg_match('/\G([1-9][0-9]*);/', $this->s, $match, 0, $pos)) {
                    throw new \UnexpectedValueException("Expected a reference at {$pos}");
                }
                $pos += strlen($match[0]);
                return "{$type}:" . ((int) $match[1] + $this->referenceOffset) . ';';

            case 'b':
            case 'i':
            case 'd':
                $this->expect($pos, $this->s[$pos].':');
                $end = strpos($this->s, ';', $pos);
                if ($end === false || $end === $pos) {
                    throw new \UnexpectedValueException("Unterminated value at {$start}");
                }
                $pos = $end + 1;
                return substr($this->s, $start, $pos - $start);

            case 's':
                $string = $this->lengthPrefixed($pos, 's', '"', '";');
                if ($isSecurityToken) {
                    $string = $this->upgradeSecurityToken($string);
                }
                return self::lengthPrefix('s', '"', '";', $string);

            case 'E':
                $this->lengthPrefixed($pos, 'E', '"', '";');
                return substr($this->s, $start, $pos - $start);

            case 'C':
                $this->lengthPrefixed($pos, 'C', '"', '":');
                $this->lengthPrefixed($pos, '', '{', '}');
                return substr($this->s, $start, $pos - $start);

            case 'a':
                $count = $this->length($pos, 'a');
                $this->expect($pos, '{');
                $out = '';
                for ($i = 0; $i < $count; $i++) {
                    $key = $this->value($pos);
                    $isSecurityToken = $isAttributeBag && preg_match('/^s:\d+:"_security_/', $key);
                    $out .= $key . $this->value($pos, isSecurityToken: $isSecurityToken);
                }
                $this->expect($pos, '}');
                return "a:{$count}:{{$out}}";

            case 'O':
                $class = $this->lengthPrefixed($pos, 'O', '"', '":');
                $count = $this->length($pos, '');
                $this->expect($pos, '{');
                $out = '';
                for ($i = 0; $i < $count * 2; $i++) {
                    $out .= $this->value($pos);
                }
                $this->expect($pos, '}');
                $class = $class === 'DateTime' ? 'DateTimeImmutable' : $class;
                return self::lengthPrefix('O', '"', '":', $class) . "{$count}:{{$out}}";

            default:
                throw new \UnexpectedValueException("Unknown type at {$start}");
        }
    }

    private function upgradeSecurityToken(string $token): string
    {
        $nested = new self($token);
        $pos = 0;
        $upgraded = $nested->value($pos);
        if ($pos !== strlen($token)) {
            throw new \UnexpectedValueException('Trailing data after the security token');
        }

        $this->securityTokens[] = $upgraded;

        return $upgraded;
    }

    /**
     * Reads e.g. 's:5:"hello";' (type s, open ", close ";) or '5:{.....}' (no type, open {, close }), returning the
     * content
     */
    private function lengthPrefixed(int &$pos, string $type, string $open, string $close): string
    {
        $length = $this->length($pos, $type);
        $this->expect($pos, $open);
        if ($pos + $length > strlen($this->s)) {
            throw new \UnexpectedValueException("Length {$length} at {$pos} runs past the end");
        }
        $content = substr($this->s, $pos, $length);
        $pos += $length;
        $this->expect($pos, $close);

        return $content;
    }

    private static function lengthPrefix(string $type, string $open, string $close, string $content): string
    {
        return "{$type}:" . strlen($content) . ":{$open}{$content}{$close}";
    }

    // Reads e.g. 'a:3:' (or just '3:' without a type)
    private function length(int &$pos, string $type): int
    {
        if ($type !== '') {
            $this->expect($pos, "{$type}:");
        }
        if (!preg_match('/\G(0|[1-9][0-9]*):/', $this->s, $match, 0, $pos)) {
            throw new \UnexpectedValueException("Expected a length at {$pos}");
        }
        $pos += strlen($match[0]);

        return (int) $match[1];
    }

    private function expect(int &$pos, string $expected): void
    {
        if (substr($this->s, $pos, strlen($expected)) !== $expected) {
            throw new \UnexpectedValueException("Expected '{$expected}' at {$pos}");
        }
        $pos += strlen($expected);
    }
}
