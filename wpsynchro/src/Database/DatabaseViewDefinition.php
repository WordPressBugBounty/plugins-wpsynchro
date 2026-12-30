<?php

namespace WPSynchro\Database;

use RuntimeException;

/**
 * Adapt server-generated CREATE VIEW statements while preserving the original SELECT text.
 */
class DatabaseViewDefinition
{
    private $source_schema;
    private $target_schema;
    private $source_prefix;
    private $target_prefix;
    private $collation_fallbacks;

    public function __construct(?string $source_schema, ?string $target_schema, string $source_prefix, string $target_prefix, ?string $target_version)
    {
        $this->source_schema = $source_schema;
        $this->target_schema = $target_schema;
        $this->source_prefix = $source_prefix;
        $this->target_prefix = $target_prefix;
        $this->collation_fallbacks = DatabaseHelperFunctions::getCollationFallbacks($target_version);
    }

    public function prepare(string $name, string $sql): array
    {
        // Keep byte offsets so changes never spill into comments, strings, or whitespace.
        $ansi_quotes = preg_match('/^CREATE VIEW\s+"/i', $sql);
        $double_quoted = $ansi_quotes ? '"(?:""|[^"])*"' : '"(?:""|\\\\.|[^"\\\\])*"';
        $pattern = <<<'SQL'
~(?:\s+|/\*.*?\*/|\#[^\r\n]*|--(?=\s)[^\r\n]*)(*SKIP)(*F)|`(?:``|[^`])*`|'(?:''|\\.|[^'\\])*'|DOUBLE_QUOTED|[\w$\x80-\xff]+|.~s
SQL;
        preg_match_all(str_replace('DOUBLE_QUOTED', $double_quoted, $pattern), $sql, $matches, PREG_OFFSET_CAPTURE);
        $tokens = array_column($matches[0], 0);
        $offsets = array_column($matches[0], 1);
        $replacements = [];
        if ($ansi_quotes) {
            foreach ($tokens as $index => $token) {
                if ($token[0] === '"') {
                    $tokens[$index] = self::quote(str_replace('""', '"', substr($token, 1, -1)));
                    $replacements[$index] = $tokens[$index];
                }
            }
        }
        $view_name = $this->mapName($name);

        if (strtoupper($tokens[0] ?? '') !== 'CREATE' || strtoupper($tokens[1] ?? '') !== 'VIEW') {
            throw new RuntimeException(__('Expected a CREATE VIEW definition.', 'wpsynchro'));
        }

        $name_index = ($tokens[3] ?? '') === '.' ? 4 : 2;
        if (self::identifier($tokens[$name_index] ?? '') !== $name) {
            throw new RuntimeException(__('The name in the view definition differs from the source view name.', 'wpsynchro'));
        }

        $body_start = $name_index + 1;
        if (($tokens[$body_start] ?? '') === '(') {
            $body_start = self::afterParentheses($tokens, $body_start);
        }
        if (strtoupper($tokens[$body_start] ?? '') !== 'AS') {
            throw new RuntimeException(__('Expected an AS clause in the view definition.', 'wpsynchro'));
        }

        $replacements = [
            1 => 'OR REPLACE VIEW',
            $name_index => self::quote($view_name),
        ] + $replacements;
        if ($name_index === 4) {
            $replacements[2] = '';
            $replacements[3] = '';
        }
        $dependencies = [];
        $scopes = [['select' => false, 'from' => false, 'ctes' => []]];
        $expect_relation = false;
        $count = count($tokens);

        for ($index = $body_start + 1; $index < $count; $index++) {
            $token = $tokens[$index];
            $keyword = strtoupper($token);
            $next = $tokens[$index + 1] ?? '';
            $depth = count($scopes) - 1;

            if ($token === '(') {
                // A parenthesized JOIN or comma list immediately after FROM is itself a table reference.
                $scopes[] = ['select' => false, 'from' => $expect_relation, 'ctes' => []];
                continue;
            }
            if ($token === ')') {
                if ($depth > 0) {
                    array_pop($scopes);
                }
                $expect_relation = false;
                continue;
            }
            if ($keyword === 'WITH' && ($ctes = self::findCommonTableExpressions($tokens, $index + 1))) {
                $scopes[$depth]['ctes'] = $ctes;
                $expect_relation = false;
                continue;
            }
            if ($keyword === 'SELECT') {
                $scopes[$depth]['select'] = true;
                $scopes[$depth]['from'] = false;
                $expect_relation = false;
                continue;
            }

            if ($expect_relation) {
                $expect_relation = false;
                $index = $this->rewriteRelation($tokens, $index, $scopes, $replacements, $dependencies);
                continue;
            }

            if ($keyword === 'FROM' && $scopes[$depth]['select']) {
                $scopes[$depth]['from'] = true;
                $expect_relation = true;
            } elseif ($scopes[$depth]['from'] && in_array($keyword, ['JOIN', 'STRAIGHT_JOIN', ','], true)) {
                $expect_relation = true;
            } elseif (in_array($keyword, ['WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'WINDOW', 'UNION', 'EXCEPT', 'INTERSECT'], true)) {
                $scopes[$depth]['from'] = false;
            } elseif ($keyword === 'COLLATE' && ($collation = self::identifier($next) ?? trim($next, "'\"")) !== '') {
                $adapted = DatabaseHelperFunctions::adaptCollation($collation, $this->collation_fallbacks);
                if ($adapted !== $collation) {
                    $replacements[$index + 1] = strpos("'\"`", $next[0]) !== false ? $next[0] . $adapted . $next[0] : $adapted;
                }
                $index++;
            } elseif ($next === '.' && ($tokens[$index + 3] ?? '') === '.' && ($tokens[$index - 1] ?? '') !== '.') {
                // A renamed relation keeps its original qualifier as an alias.
                if ($this->isSourceSchema(self::identifier($token))) {
                    $table_name = self::identifier($tokens[$index + 2]);
                    if ($table_name !== null && $this->mapName($table_name) === $table_name && $this->target_schema) {
                        $replacements[$index] = self::quote($this->target_schema);
                    } else {
                        $replacements[$index] = '';
                        $replacements[$index + 1] = '';
                    }
                }
                $index += 4;
            }
        }

        krsort($replacements);
        foreach ($replacements as $index => $replacement) {
            $sql = substr_replace($sql, $replacement, $offsets[$index], strlen($matches[0][$index][0]));
        }

        return ['name' => $view_name, 'sql' => $sql, 'dependencies' => $dependencies];
    }

    private function rewriteRelation(array $tokens, int $index, array $scopes, array &$replacements, array &$dependencies): int
    {
        $name_index = ($tokens[$index + 1] ?? '') === '.' ? $index + 2 : $index;
        $name = self::identifier($tokens[$name_index] ?? '');
        $qualified = $index !== $name_index;
        $next = $tokens[$name_index + 1] ?? '';

        if ($name === null || $next === '(' || strtoupper($tokens[$name_index]) === 'DUAL') {
            return $name_index;
        }
        if ($qualified && !$this->isSourceSchema(self::identifier($tokens[$index]))) {
            return $name_index;
        }
        if (!$qualified && self::isCommonTableExpression($name, $index, $scopes)) {
            return $name_index;
        }

        $target_name = $this->mapName($name);
        $dependencies[$target_name] = true;
        $keep_schema = self::isCommonTableExpression($target_name, $index, $scopes);
        if ($keep_schema && !$this->target_schema) {
            throw new RuntimeException(__('The target database name is needed to distinguish a table from a common table expression.', 'wpsynchro'));
        }
        if ($qualified) {
            $replacements[$index] = $this->target_schema ? self::quote($this->target_schema) : '';
            if (!$this->target_schema) {
                $replacements[$index + 1] = '';
            }
        }

        if ($target_name !== $name || ($keep_schema && !$qualified)) {
            $replacement = self::quote($target_name);
            if ($keep_schema && !$qualified) {
                $replacement = self::quote($this->target_schema) . '.' . $replacement;
            }
            $replacements[$name_index] = $replacement;
            // Keep the implicit qualifier used by SELECT and JOIN expressions when the table moves.
            if ($target_name !== $name) {
                $after_relation = $name_index + 1;
                if (strtoupper($next) === 'PARTITION' && ($tokens[$after_relation + 1] ?? '') === '(') {
                    $after_relation = self::afterParentheses($tokens, $after_relation + 1);
                }
                if (!self::hasAlias($tokens[$after_relation] ?? '')) {
                    $alias_after = $after_relation - 1;
                    $replacements[$alias_after] = ($replacements[$alias_after] ?? $tokens[$alias_after]) . ' AS ' . self::quote($name);
                }
            }
        }

        return $name_index;
    }

    private static function hasAlias(string $next): bool
    {
        return self::identifier($next) !== null && !in_array(strtoupper($next), [
            'ON', 'USING', 'JOIN', 'INNER', 'CROSS', 'LEFT', 'RIGHT', 'NATURAL', 'STRAIGHT_JOIN',
            'WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'WINDOW', 'UNION', 'EXCEPT', 'INTERSECT',
            'WITH', 'FOR', 'LOCK', 'INTO', 'PARTITION', 'USE', 'IGNORE', 'FORCE',
        ], true);
    }

    private static function findCommonTableExpressions(array $tokens, int $index): array
    {
        $ctes = [];
        $recursive = strtoupper($tokens[$index] ?? '') === 'RECURSIVE';
        if ($recursive) {
            $index++;
        }

        do {
            $name = self::identifier($tokens[$index] ?? '');
            $index++;
            if (($tokens[$index] ?? '') === '(') {
                $index = self::afterParentheses($tokens, $index);
            }
            if ($name === null || strtoupper($tokens[$index] ?? '') !== 'AS' || ($tokens[$index + 1] ?? '') !== '(') {
                break;
            }
            $body_start = ++$index;
            $index = self::afterParentheses($tokens, $body_start);
            $ctes[strtolower($name)] = $recursive ? $body_start : $index;
        } while (($tokens[$index++] ?? '') === ',');

        return $ctes;
    }

    private static function isCommonTableExpression(string $name, int $index, array $scopes): bool
    {
        $name = strtolower($name);
        foreach ($scopes as $scope) {
            if (($scope['ctes'][$name] ?? PHP_INT_MAX) <= $index) {
                return true;
            }
        }
        return false;
    }

    private static function afterParentheses(array $tokens, int $index): int
    {
        $depth = 0;
        $count = count($tokens);
        for (; $index < $count; $index++) {
            if ($tokens[$index] === '(') {
                $depth++;
            } elseif ($tokens[$index] === ')' && --$depth === 0) {
                return $index + 1;
            }
        }
        return $count;
    }

    private static function identifier(string $token): ?string
    {
        if (($token[0] ?? '') === '`') {
            return str_replace('``', '`', substr($token, 1, -1));
        }
        return preg_match('/^[\w$\x80-\xff]+$/D', $token) ? $token : null;
    }

    private static function quote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private function mapName(string $name): string
    {
        return DatabaseHelperFunctions::handleTablePrefixChange($name, $this->source_prefix, $this->target_prefix);
    }

    private function isSourceSchema(?string $schema): bool
    {
        return $schema !== null && $schema === $this->source_schema;
    }
}
