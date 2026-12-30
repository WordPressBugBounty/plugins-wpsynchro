<?php

namespace WPSynchro\Database;

use WPSynchro\Database\Exception\SerializedStringException;

/**
 * Handle serialized strings
 */
class SerializedStringHandler
{
    const MAX_TIME_ALLOWED = 500; // ms

    public function searchReplaceValue(string &$data, array $search_replaces, ?callable $observe = null): void
    {
        // WordPress does not recognize legacy custom objects and older versions omit enums.
        if (
            is_serialized($data) || (
                preg_match('/\A[CE]:[0-9]+:"/', $data) === 1
                && ($data[0] === 'C' ? substr($data, -1) === '}' : substr($data, -2) === '";')
            )
        ) {
            $this->searchReplaceSerialized($data, $search_replaces, $observe);
        } else {
            $data = $this->replaceText($data, $search_replaces, $observe);
        }
    }

    private function replaceText(string $data, array $search_replaces, ?callable $observe): string
    {
        foreach ($search_replaces as $rule) {
            if ($rule->case_sensitive ?? true) {
                if ($observe !== null && $rule->from !== '' && $rule->from !== $rule->to) {
                    $this->observeMatches($data, '~' . preg_quote($rule->from, '~') . '~', $rule->to, $observe);
                }
                $data = str_replace($rule->from, $rule->to, $data);
            } else {
                $pattern = '~' . preg_quote($rule->from, '~') . '~i';
                $replaced = preg_replace_callback($pattern . 'u', static function () use ($rule) {
                    return $rule->to;
                }, $data);
                if ($observe !== null && $rule->from !== '') {
                    $this->observeMatches($data, $replaced === null ? $pattern : $pattern . 'u', $rule->to, $observe);
                }
                $data = $replaced ?? str_ireplace($rule->from, $rule->to, $data);
            }
        }
        return $data;
    }

    private function observeMatches(string $data, string $pattern, string $replacement, callable $observe): void
    {
        $offset = 0;
        while (preg_match($pattern, $data, $matches, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$match, $start] = $matches[0];
            if ($match !== $replacement && !$observe($data, $start, $match, $replacement)) {
                break;
            }
            $offset = $start + strlen($match);
        }
    }

    /**
     * Do search/replaces in serialized data
     * @throws SerializedStringException Throws exception when serialized data cannot be processed
     */
    public function searchReplaceSerialized(string &$data, array $search_replaces, ?callable $observe = null)
    {
        $start_time = microtime(true);
        $rounds = 0;
        $offset = 0;
        $data_length = strlen($data);
        $result = '';
        $copied_until = 0;

        // The root holds one value. Each open array or object holds alternating keys and values.
        $remaining = [1];
        $depth = 0;

        while (true) {
            if ($remaining[$depth] === 0) {
                if ($depth === 0) {
                    break;
                }
                $this->consume($data, $offset, '}');
                array_pop($remaining);
                $depth--;
                continue;
            }

            if (++$rounds % 10000 === 0 && (microtime(true) - $start_time) * 1000 > self::MAX_TIME_ALLOWED) {
                throw new SerializedStringException(
                    'Skipping large serialized value that could not be search/replaced within reasonable time. First part of string:',
                    0,
                    substr($data, 0, 200)
                );
            }

            $token_start = $offset;
            $type = $data[$offset] ?? '';
            if ($remaining[$depth] % 2 === 0 && $type !== 'i' && $type !== 's') {
                throw $this->invalidData($data);
            }
            $remaining[$depth]--;

            switch ($type) {
                case 's':
                    $this->consume($data, $offset, 's:');
                    [$string_start, $string_length] = $this->readQuotedBytes($data, $offset);
                    $this->consume($data, $offset, ';');

                    $string_value = substr($data, $string_start, $string_length);
                    $replacement = $this->replaceText($string_value, $search_replaces, $observe);

                    if ($replacement !== $string_value) {
                        $result .= substr($data, $copied_until, $token_start - $copied_until)
                            . 's:' . strlen($replacement) . ':"' . $replacement . '";';
                        $copied_until = $offset;
                    }
                    break;

                case 'O':
                case 'a':
                    $this->consume($data, $offset, $type . ':');
                    if ($type === 'O') {
                        $this->readQuotedBytes($data, $offset);
                        $this->consume($data, $offset, ':');
                    }
                    $pairs = $this->readLength($data, $offset);
                    $this->consume($data, $offset, '{');
                    if ($pairs > intdiv($data_length - $offset, 2)) {
                        throw $this->invalidData($data);
                    }
                    $remaining[++$depth] = $pairs * 2;
                    break;

                case 'C':
                    $this->consume($data, $offset, 'C:');
                    $this->readQuotedBytes($data, $offset);
                    $this->consume($data, $offset, ':');
                    $payload_length = $this->readLength($data, $offset);
                    $this->consume($data, $offset, '{');
                    // Legacy Serializable objects define their own payload format.
                    if ($payload_length >= $data_length - $offset) {
                        throw $this->invalidData($data);
                    }
                    $offset += $payload_length;
                    $this->consume($data, $offset, '}');
                    break;

                case 'E':
                    $this->consume($data, $offset, 'E:');
                    $this->readQuotedBytes($data, $offset);
                    $this->consume($data, $offset, ';');
                    break;

                default:
                    $scalar = '/\G(?:N|b:[01]|i:[+-]?[0-9]+|[rR]:[1-9][0-9]*'
                        . '|d:(?:NAN|-?INF|[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[Ee][+-]?[0-9]+)?));/';
                    if (preg_match($scalar, $data, $matches, 0, $offset) !== 1) {
                        throw $this->invalidData($data);
                    }
                    $offset += strlen($matches[0]);
                    break;
            }
        }

        if ($offset !== $data_length) {
            throw $this->invalidData($data);
        }
        if ($copied_until > 0) {
            $data = $result . substr($data, $copied_until);
        }
    }

    private function readLength(string $data, int &$offset): int
    {
        if (preg_match('/\G([0-9]+):/', $data, $matches, 0, $offset) !== 1) {
            throw $this->invalidData($data);
        }
        $offset += strlen($matches[0]);
        return (int) $matches[1];
    }

    private function readQuotedBytes(string $data, int &$offset): array
    {
        $length = $this->readLength($data, $offset);
        $this->consume($data, $offset, '"');
        if ($length >= strlen($data) - $offset) {
            throw $this->invalidData($data);
        }
        $start = $offset;
        $offset += $length;
        $this->consume($data, $offset, '"');
        return [$start, $length];
    }

    private function consume(string $data, int &$offset, string $expected): void
    {
        $length = strlen($expected);
        if (substr($data, $offset, $length) !== $expected) {
            throw $this->invalidData($data);
        }
        $offset += $length;
    }

    private function invalidData(string $data): SerializedStringException
    {
        return new SerializedStringException(
            'Skipping serialized value that is broken, so no search/replaces could be done in this value.',
            0,
            $data
        );
    }
}
