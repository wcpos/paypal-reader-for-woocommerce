<?php

declare(strict_types=1);

namespace WCPOS\WooCommercePOS\PayPalReader;

/**
 * Writes to the WooCommerce log (WooCommerce → Status → Logs, source paypal-reader-for-woocommerce), one line per
 * event: "order=<id> trace=<trace id> <message> <context as JSON>". Secrets are redacted from the message and context.
 */
class Logger {
    public const WC_LOG_FILENAME = 'paypal-reader-for-woocommerce';

    /** A reader message is well under 1 KB, so 4 KB keeps one whole while a flood of garbage stays bounded. */
    public const MAX_LINE_BYTES = 4096;

    /** Keys whose values are credentials: access/OAuth tokens, the JWT assertion, cashier token, order key, nonce. */
    private const SECRET_KEY = '/token|secret|assertion|password|nonce|^authorization$|order_?key|api_?key|jwt/i';

    /** The same keys inside free text, as `key: value` or `"key":"value"`. */
    private const SECRET_PAIR = '/("?[\w-]*(?:token|secret|assertion|password|nonce|order_?key|api_?key|jwt)[\w-]*"?\s*[:=]\s*)("[^"]*"?|[^\s",&}]+)/i';
    /** Only an Authorization value leads with a scheme word (`Basic …`); on other keys that word may be the next key. */
    private const AUTHORIZATION_PAIR = '/("?authorization"?\s*[:=]\s*)("[^"]*"?|(?:[A-Za-z]+\s+)?[^\s",&}]+)/i';

    /** Deeper than any reader message; stops a hostile payload recursing without end. */
    private const MAX_DEPTH = 12;

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    public static function log($message): void {
        self::write('info', is_string($message) ? $message : print_r($message, true));
    }

    public static function info(string $message, array $context = []): void { self::write('info', $message, $context); }
    public static function warning(string $message, array $context = []): void { self::write('warning', $message, $context); }
    public static function error(string $message, array $context = []): void { self::write('error', $message, $context); }

    /** Never throws: a log line must not break a payment. */
    public static function write(string $level, string $message, array $context = []): void {
        try {
            if (!function_exists('wc_get_logger')) {
                return;
            }
            $line = '';
            foreach (['order_id' => 'order', 'trace' => 'trace'] as $key => $label) {
                if (isset($context[$key]) && is_scalar($context[$key]) && (string) $context[$key] !== '') {
                    $line .= $label . '=' . $context[$key] . ' ';
                }
                unset($context[$key]);
            }
            $line .= self::redact_text($message);
            if ($context) {
                $line .= ' ' . json_encode(self::redact($context), self::JSON_FLAGS);
            }
            $line = str_replace(["\r", "\n"], ' ', $line);
            if (strlen($line) > self::MAX_LINE_BYTES) {
                $line = substr($line, 0, self::MAX_LINE_BYTES - 12) . ' [truncated]';
            }
            wc_get_logger()->{$level}($line, ['source' => self::WC_LOG_FILENAME]);
        } catch (\Throwable $e) {
            unset($e);
        }
    }

    /** Replaces the value of every secret key at any depth, and scrubs every string. */
    public static function redact($value, int $depth = 0) {
        if (is_string($value)) {
            return self::redact_text($value, $depth);
        }
        if (!is_array($value)) {
            return $value;
        }
        if ($depth >= self::MAX_DEPTH) {
            return '[too deep]';
        }
        $clean = [];
        foreach ($value as $key => $item) {
            $clean[$key] = is_string($key) && preg_match(self::SECRET_KEY, $key) ? '[redacted]' : self::redact($item, $depth + 1);
        }
        return $clean;
    }

    /** JSON text (a raw reader message) is redacted by key; other text loses bearer values, JWTs, secret pairs and URL query strings. */
    public static function redact_text(string $text, int $depth = 0): string {
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return (string) json_encode(self::redact($decoded, $depth + 1), self::JSON_FLAGS);
        }
        return (string) preg_replace(
            ['/Bearer\s+[\w.~+\/-]+=*/i', '/eyJ[\w-]+\.[\w-]+\.[\w-]*/', '~((?:wss?|https?)://[^\s"\'?#]+)[?#][^\s"\']*~i', self::SECRET_PAIR, self::AUTHORIZATION_PAIR],
            ['Bearer [redacted]', '[redacted]', '$1?[redacted]', '$1"[redacted]"', '$1"[redacted]"'],
            $text
        );
    }
}
