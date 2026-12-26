<?php

namespace PulseOps\LaravelSdk\Payload;

use BackedEnum;
use DateTimeInterface;
use UnitEnum;

class ClientScrubber
{
    public const REDACTED = '[SCRUBBED]';
    public const CARD_REDACTED = '[CARD_SCRUBBED]';
    public const TRUNCATED_DEPTH = '[TRUNCATED_DEPTH]';
    public const TRUNCATED_COLLECTION = '[TRUNCATED_COLLECTION]';

    private const MAX_DEPTH = 6;
    private const MAX_COLLECTION_SIZE = 50;
    private const MAX_STRING_LENGTH = 1000;
    private const MAX_MESSAGE_LENGTH = 5000;

    /**
     * @var list<string>
     */
    private array $normalizedKeys;

    /**
     * @param  list<string>  $sensitiveFields
     */
    public function __construct(array $sensitiveFields = [])
    {
        $defaults = [
            'password',
            'passwordconfirmation',
            'token',
            'secret',
            'authorization',
            'cookie',
            'cookies',
            'creditcard',
            'cardnumber',
            'cvv',
            'cvc',
            'ssn',
            'apikey',
            'accesstoken',
            'refreshtoken',
            'setcookie',
            'bearer',
            'privatekey',
            'xpulseopskey',
            'phpauthpw',
            'session',
            'sessionid',
            'csrf',
            'xsrf',
        ];

        $normalized = [];
        foreach (array_merge($defaults, $sensitiveFields) as $field) {
            if (! is_string($field)) {
                continue;
            }

            $key = $this->normalizeKey($field);
            if ($key !== '') {
                $normalized[$key] = $key;
            }
        }

        $this->normalizedKeys = array_values($normalized);
    }

    /**
     * Recursively scrub arbitrary context arrays with strict depth, size, and type guards.
     *
     * @param  array<mixed>  $data
     * @return array<int|string, mixed>
     */
    public function scrubArray(array $data, int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return ['_truncated' => self::TRUNCATED_DEPTH];
        }

        $result = [];
        $count = 0;

        foreach ($data as $key => $value) {
            if ($count >= self::MAX_COLLECTION_SIZE) {
                $result['_truncated'] = self::TRUNCATED_COLLECTION;
                break;
            }

            $safeKey = is_string($key) ? $this->truncateUtf8($this->ensureValidUtf8($key), 128) : $key;

            if (is_string($key) && $this->isSensitiveKey($key)) {
                $result[$safeKey] = self::REDACTED;
            } else {
                $result[$safeKey] = $this->scrubValue($value, $depth + 1);
            }

            $count++;
        }

        return $result;
    }

    /**
     * Scrub a single arbitrary value without invoking unsafe serialization or __toString().
     */
    public function scrubValue(mixed $value, int $depth = 0): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            if (is_float($value) && (is_nan($value) || is_infinite($value))) {
                return null;
            }

            return $value;
        }

        if (is_string($value)) {
            return $this->scrubFreeText($value, self::MAX_STRING_LENGTH);
        }

        if (is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                return self::TRUNCATED_DEPTH;
            }

            return $this->scrubArray($value, $depth);
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if ($value instanceof BackedEnum) {
            return is_string($value->value)
                ? $this->scrubFreeText($value->value, self::MAX_STRING_LENGTH)
                : $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if (is_object($value)) {
            return '[Object: ' . $this->truncateUtf8($value::class, 128) . ']';
        }

        if (is_resource($value)) {
            return '[Resource]';
        }

        return '[Unknown]';
    }

    /**
     * Scrub free-text exception messages and ensure valid, length-bounded UTF-8.
     */
    public function scrubMessage(string $message, int $maxLength = self::MAX_MESSAGE_LENGTH): string
    {
        return $this->scrubFreeText($message, $maxLength);
    }

    /**
     * Scrub common credential patterns from free-text strings.
     */
    public function scrubFreeText(string $text, int $maxLength = self::MAX_STRING_LENGTH): string
    {
        $text = $this->ensureValidUtf8($text);

        // PEM private key blocks
        $text = (string) preg_replace(
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?-----END [A-Z0-9 ]*PRIVATE KEY-----/s',
            '[PRIVATE_KEY_SCRUBBED]',
            $text
        );

        // Embedded URL credentials: scheme://user:pass@host
        $text = (string) preg_replace(
            '/(https?:\/\/)[^@\s\/:]+:[^@\s\/]+@/i',
            '$1[REDACTED]@',
            $text
        );

        // Bearer tokens
        $text = (string) preg_replace(
            '/(Bearer\s+)[A-Za-z0-9\-_\.\~\+\/=]{12,}/i',
            '$1' . self::REDACTED,
            $text
        );

        // PulseOps live API keys
        $text = (string) preg_replace(
            '/plx_live_[A-Za-z0-9]{12,}/',
            self::REDACTED,
            $text
        );

        // Inline key=value or key: value secrets
        $text = (string) preg_replace(
            '/\b(password|password_confirmation|api[_-]?key|access[_-]?token|refresh[_-]?token|secret|authorization|cookie|set-cookie|x-pulseops-key)\b(\s*[:=]\s*)([\'"]?)([^\s\'",&;]+)\3/i',
            '$1$2' . self::REDACTED,
            $text
        );

        // 16-digit payment card numbers
        $text = (string) preg_replace(
            '/\b(?:\d{4}[-\s]?){3}\d{4}\b/',
            self::CARD_REDACTED,
            $text
        );

        return $this->truncateUtf8($text, $maxLength);
    }

    /**
     * Case-insensitive and separator-insensitive sensitive key check.
     */
    public function isSensitiveKey(string $key): bool
    {
        $normalized = $this->normalizeKey($key);
        if ($normalized === '') {
            return false;
        }

        foreach ($this->normalizedKeys as $sensitive) {
            if ($normalized === $sensitive || str_contains($normalized, $sensitive)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Convert malformed byte sequences to valid UTF-8.
     */
    public function ensureValidUtf8(string $value): string
    {
        if (function_exists('mb_check_encoding') && mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        if (function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($value, 'UTF-8', 'UTF-8');
            if (is_string($converted)) {
                return $converted;
            }
        }

        $sanitized = @iconv('UTF-8', 'UTF-8//IGNORE', $value);

        return is_string($sanitized) ? $sanitized : '';
    }

    /**
     * Multibyte-safe UTF-8 truncation.
     */
    public function truncateUtf8(string $value, int $maxChars): string
    {
        if ($maxChars <= 0) {
            return '';
        }

        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($value, 'UTF-8') <= $maxChars) {
                return $value;
            }

            return mb_substr($value, 0, $maxChars, 'UTF-8');
        }

        if (strlen($value) <= $maxChars) {
            return $value;
        }

        return substr($value, 0, $maxChars);
    }

    private function normalizeKey(string $key): string
    {
        return strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $key));
    }
}
