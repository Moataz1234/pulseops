<?php

namespace App\Services\Ingestion;

class SensitiveDataScrubber
{
    /**
     * Normalized sensitive key patterns (lowercase, alphanumeric only).
     *
     * @var list<string>
     */
    protected const SENSITIVE_KEYS = [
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
    ];

    /**
     * Recursively scrub sensitive keys and values from the payload.
     *
     * @param  mixed  $data
     * @param  int  $depth
     * @return mixed
     */
    public function scrub(mixed $data, int $depth = 0): mixed
    {
        if ($depth > 8) {
            return '[TRUNCATED_DEPTH]';
        }

        if (is_string($data)) {
            return $this->scrubFreeText($data);
        }

        if (! is_array($data)) {
            return $data;
        }

        $scrubbed = [];

        foreach ($data as $key => $value) {
            if ($this->isSensitiveKey((string) $key)) {
                $scrubbed[$key] = '[SCRUBBED]';
            } else {
                $scrubbed[$key] = $this->scrub($value, $depth + 1);
            }
        }

        return $scrubbed;
    }

    /**
     * Determine if a key name matches any sensitive pattern.
     */
    public function isSensitiveKey(string $key): bool
    {
        // Normalize: lowercase and remove hyphens, underscores, dots, and spaces
        $normalized = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $key));

        foreach (self::SENSITIVE_KEYS as $sensitive) {
            if ($normalized === $sensitive || str_contains($normalized, $sensitive)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scrub common secrets from free-text strings (e.g. Bearer tokens, basic credit card formats).
     */
    public function scrubFreeText(string $text): string
    {
        // Truncate excessively long strings to 10,000 chars for safety
        if (strlen($text) > 10000) {
            $text = substr($text, 0, 10000) . '... [TRUNCATED]';
        }

        // Mask Authorization Bearer tokens: Bearer <token>
        $text = (string) preg_replace(
            '/(Bearer\s+)[A-Za-z0-9\-_\.\~\+\/]{16,}/i',
            '$1[SCRUBBED]',
            $text
        );

        // Mask potential 16-digit credit card numbers
        $text = (string) preg_replace(
            '/\b(?:\d{4}[-\s]?){3}\d{4}\b/',
            '[CARD_SCRUBBED]',
            $text
        );

        return $text;
    }
}
